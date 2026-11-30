<?php

declare(strict_types=1);

namespace App\Tests;

use App\Brief\BriefEvidence;
use App\Brief\BriefModel;
use App\Brief\BriefPresentation;
use App\Brief\BriefSettings;
use App\Brief\DailyBriefStore;
use App\Brief\GenerateDailyBrief;
use App\Brief\GenerateDailyBriefHandler;
use App\ProductMetrics\IntakePayload;
use App\ProductMetrics\ProductMetricsRead;
use App\ProductMetrics\ProductMetricsStore;
use App\Project\Project;
use App\Project\ProjectRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

final class ProductMetricsFlowTest extends WebTestCase
{
    private const string PATH = '/api/v1/product-metrics';

    private KernelBrowser $browser;
    private Connection $db;
    private MockClock $clock;
    private ProductMetricsStore $store;
    private ProductMetricsRead $read;
    /** @var list<Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->db = self::getContainer()->get(Connection::class);
        $this->clock = new MockClock('2026-11-30T06:55:00Z');
        $this->store = new ProductMetricsStore($this->db, $this->clock);
        $this->read = new ProductMetricsRead($this->db);
    }

    protected function tearDown(): void
    {
        foreach ($this->projects as $project) {
            foreach (['daily_brief_product_metrics', 'daily_brief_run', 'product_metrics_receipt',
                'product_metrics_snapshot', 'product_metrics_definition', 'product_metrics_dataset'] as $table
            ) {
                $this->db->delete($table, ['project_id' => $project->id]);
            }
            $this->db->delete('project', ['id' => $project->id]);
        }
        parent::tearDown();
    }

    public function testTwoDifferentProductsUseTheSameApiAndTokensOnlyWriteToTheirScope(): void
    {
        [$saas, $saasToken] = $this->saas();
        $catalog = $this->project('Catalog');
        $this->store->configure($catalog, 'catalog', 'Etc/UTC', 1, [
            'net_collections' => ['unit' => 'minor_EUR', 'aggregation' => 'sum', 'dimensions' => []],
            'published_listings' => ['unit' => 'count', 'aggregation' => 'end_of_day', 'dimensions' => []],
        ]);
        $catalogToken = $this->token($catalog, 'catalog');
        $this->configureSaas($catalog);
        $sharedNameToken = $this->token($catalog, 'saas');
        $this->post(null, $this->fixture('saas'));
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer realm="product-metrics"');

        $this->post($saasToken, $this->fixture('catalog'));
        self::assertResponseStatusCodeSame(403);
        self::assertSame('dataset_forbidden', $this->response()['error']);
        self::assertNull($this->read->dashboard($catalog)[0]['id']);
        $this->post($saasToken, $this->fixture('saas'));
        self::assertResponseStatusCodeSame(201);
        $saasId = $this->response()['snapshot_id'];
        $this->post($catalogToken, $this->fixture('catalog'));
        self::assertResponseStatusCodeSame(201);
        $catalogId = $this->response()['snapshot_id'];
        self::assertNotSame($saasId, $catalogId);
        $this->post($sharedNameToken, $this->fixture('saas'));
        self::assertResponseStatusCodeSame(201);
        self::assertNotSame($saasId, $this->response()['snapshot_id']);
        self::assertNull($this->read->evidence($catalog, $saasId));
        self::assertNull($this->read->evidence($saas, $catalogId));
        self::assertSame([-2400, null], array_column($this->read->evidence($catalog, $catalogId)['metrics'], 'value'));

        $url = sprintf('/projects/%s/product-metrics/evidence/%d', $saas->slug, $saasId);
        $this->browser->request('GET', $url, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$saasToken]);
        self::assertResponseRedirects('/login');
        $this->login();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'active_accounts');
        $this->browser->request('GET', sprintf('/projects/%s/product-metrics/evidence/%d', $catalog->slug, $saasId));
        self::assertResponseStatusCodeSame(404);
        $this->post(null, $this->fixture('saas'));
        self::assertResponseStatusCodeSame(401);
        $this->browser->request('GET', '/projects/'.$catalog->slug);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[aria-labelledby="product-metrics-title"]', 'Částečné podle zdroje');
        self::assertSelectorTextContains('[aria-labelledby="product-metrics-title"]', 'Nedostupné');
    }

    public function testReplayNormalizesRowsAndNeverRewindsACorrection(): void
    {
        [$project, $token] = $this->saas();
        $original = $this->fixture('saas');
        $this->post($token, $original);
        self::assertResponseStatusCodeSame(201);
        $id = $this->response()['snapshot_id'];
        $payload = $this->payload('saas');
        $payload['metrics'] = array_reverse($payload['metrics']);
        $this->post($token, $this->json($payload));
        self::assertResponseStatusCodeSame(200);
        self::assertSame($id, $this->response()['snapshot_id']);
        $this->post($token, $this->json($payload), 'same-content-new-key');
        self::assertResponseStatusCodeSame(200);
        self::assertSame($id, $this->response()['snapshot_id']);
        $payload['metrics'][0]['value'] = 106;
        $this->post($token, $this->json($payload));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('idempotency_conflict', $this->response()['error']);
        $this->post($token, $this->json($payload), 'wrong-revision');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('revision_conflict', $this->response()['error']);
        $payload['revision'] = 3;
        $this->post($token, $this->json($payload), 'revision-skipped');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('revision_out_of_order', $this->response()['error']);
        $payload['revision'] = 2;
        $this->post($token, $this->json($payload), 'corrected-second');
        self::assertResponseStatusCodeSame(201);
        $correctionId = $this->response()['snapshot_id'];
        $this->post($token, $original, 'old-snapshot-new-key');
        self::assertResponseStatusCodeSame(200);
        self::assertSame($id, $this->response()['snapshot_id']);
        self::assertSame($correctionId, $this->read->dashboard($project)[0]['id']);
        self::assertSame(97, $this->read->evidence($project, $id)['metrics'][0]['value']);
        self::assertSame(106, $this->read->evidence($project, $correctionId)['metrics'][0]['value']);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM product_metrics_snapshot WHERE project_id = ?', [$project->id]));
    }

    public function testTokenRotationAndDefinitionChangesKeepExistingReceiptsReadable(): void
    {
        [$project, $token] = $this->saas();
        $this->post($token, $this->fixture('saas'));
        self::assertResponseStatusCodeSame(201);
        $id = $this->response()['snapshot_id'];
        $definitions = ['registrations' => ['unit' => 'count', 'aggregation' => 'sum', 'dimensions' => []]];
        self::assertFalse($this->store->configure($project, 'saas', 'Europe/Prague', 1, $definitions));
        self::assertTrue($this->store->configure($project, 'saas', 'Europe/Prague', 2, $definitions));
        self::assertSame(['platform'], $this->read->evidence($project, $id)['definitions']['registrations']['dimensions']);

        $replacement = $this->token($project, 'saas');
        $this->post($token, $this->fixture('saas'));
        self::assertResponseStatusCodeSame(401);
        $this->post($replacement, $this->fixture('saas'));
        self::assertResponseStatusCodeSame(200);
        self::assertSame($id, $this->response()['snapshot_id']);
        $payload = $this->payload('saas');
        $payload['revision'] = 2;
        $this->post($replacement, $this->json($payload), 'second-revision');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('unknown_definition_version', $this->response()['error']);
        $payload['definition_version'] = 2;
        $payload['metrics'] = [$payload['metrics'][0]];
        $this->post($replacement, $this->json($payload), 'second-revision');
        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, $this->response()['revision']);
    }

    public function testDailyBriefPinsOnlyEvidenceAvailableByCutoffAndAvoidsPartialNumbers(): void
    {
        [$project, $token] = $this->saas();
        $definitions = ['listings' => ['unit' => 'count', 'aggregation' => 'sum', 'dimensions' => []]];
        self::assertTrue($this->store->configure($project, 'other', 'UTC', 1, $definitions));
        $id = $this->store->receive($token, hash('sha256', 'original-brief'), fn () => IntakePayload::parse($this->fixture('saas')))['id'];

        $bus = $this->createMock(MessageBusInterface::class);
        $job = null;
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (GenerateDailyBrief $message) use (&$job): Envelope {
            $job = $message;

            return new Envelope($message);
        });
        $briefs = new DailyBriefStore($this->db, $this->clock, $this->read);
        self::assertContains($project->id, array_column($briefs->connectedProjects(), 'id'));
        $cutoff = new \DateTimeImmutable('2026-11-30T08:10:00+01:00');
        self::assertTrue($briefs->enqueue($project->id, $cutoff, $bus));
        self::assertInstanceOf(GenerateDailyBrief::class, $job);

        $this->clock->modify('+20 minutes');
        $payload = $this->payload('saas');
        $payload['revision'] = 2;
        $payload['completeness'] = 'partial';
        $payload['metrics'][0]['value'] = 0;
        $correctedId = $this->store->receive($token, hash('sha256', 'corrected-brief'), fn () => IntakePayload::parse($this->json($payload)))['id'];

        $model = $this->createMock(BriefModel::class);
        $model->expects(self::never())->method('generate');
        $handler = new GenerateDailyBriefHandler($briefs, new BriefEvidence($this->db, $this->read), new BriefPresentation(), new BriefSettings(false, 0, 1), $model);
        $handler($job);
        $handler($job);
        $brief = $briefs->latest($project);
        self::assertSame(['missing', 'complete'], array_column($brief['product_metrics'], 'state'));
        self::assertSame($id, $brief['product_metrics'][1]['id']);
        self::assertSame($correctedId, $this->read->dashboard($project)[1]['id']);
        self::assertSame(['missing', 'partial'], array_column($this->read->atCutoff($project->id, $this->clock->now()), 'state'));

        $this->browser->request('GET', '/projects/'.$project->slug);
        $this->login();
        self::assertSelectorTextContains('#daily-brief', 'Do uzávěrky nedorazily podklady.');
        self::assertSelectorTextContains('#daily-brief', '97');
        self::assertSelectorTextContains('[aria-labelledby="product-metrics-title"]', 'Nedostupné');
        self::assertSelectorTextContains('[aria-labelledby="product-metrics-title"]', 'revize 2');
    }

    public function testCutoffUsesTheDefinitionActiveAtThatTime(): void
    {
        $project = $this->project('Time zones');
        $definitions = ['registrations' => ['unit' => 'count', 'aggregation' => 'sum', 'dimensions' => []]];
        self::assertTrue($this->store->configure($project, 'saas', 'America/Los_Angeles', 1, $definitions));
        $token = $this->token($project, 'saas');
        $payload = $this->payload('saas');
        $payload['metrics'] = [$payload['metrics'][0]];
        $payload['period'] = ['start' => '2026-11-28', 'end' => '2026-11-29', 'timezone' => 'America/Los_Angeles'];
        $id = $this->store->receive($token, hash('sha256', 'timezone-before'), fn () => IntakePayload::parse($this->json($payload)))['id'];

        $oldCutoff = $this->clock->now()->modify('+1 minute');
        $this->clock->modify('+2 minutes');
        self::assertTrue($this->store->configure($project, 'saas', 'Europe/Prague', 2, $definitions));
        self::assertSame([['dataset' => 'saas', 'snapshot_id' => $id, 'state' => 'complete']], $this->read->atCutoff($project->id, $oldCutoff));
        self::assertSame([['dataset' => 'saas', 'snapshot_id' => null, 'state' => 'missing']], $this->read->atCutoff($project->id, $this->clock->now()));

        $payload['definition_version'] = 2;
        $payload['period'] = $this->payload('saas')['period'];
        $current = $this->store->receive($token, hash('sha256', 'timezone-after'), fn () => IntakePayload::parse($this->json($payload)))['id'];
        self::assertSame([['dataset' => 'saas', 'snapshot_id' => $current, 'state' => 'complete']], $this->read->atCutoff($project->id, $this->clock->now()));
        self::assertSame('America/Los_Angeles', $this->read->evidence($project, $id)['source_timezone']);

        $this->clock->modify('+1 minute');
        self::assertTrue($this->store->configure($project, 'saas', 'America/Los_Angeles', 3, $definitions));
        self::assertSame($current, $this->read->dashboard($project)[0]['id']);
        $payload['definition_version'] = 3;
        $payload['revision'] = 2;
        $payload['period'] = ['start' => '2026-11-28', 'end' => '2026-11-29', 'timezone' => 'America/Los_Angeles'];
        $replacement = $this->store->receive($token, hash('sha256', 'timezone-again'), fn () => IntakePayload::parse($this->json($payload)))['id'];
        self::assertSame($replacement, $this->read->dashboard($project)[0]['id']);
    }

    public function testConcurrentWriterCannotPassTheDatasetLock(): void
    {
        [$project, $token] = $this->saas();
        $other = DriverManager::getConnection($this->db->getParams());
        $other->beginTransaction();
        $other->executeQuery('SELECT 1 FROM product_metrics_dataset WHERE project_id = ? AND dataset = ? FOR UPDATE', [$project->id, 'saas']);
        $this->db->executeStatement("SET lock_timeout TO '100ms'");
        $read = fn () => IntakePayload::parse($this->fixture('saas'));
        try {
            $this->store->receive($token, hash('sha256', 'concurrent-one'), $read);
            self::fail('Expected another transaction to hold the dataset lock.');
        } catch (DriverException $failure) {
            self::assertSame('55P03', $failure->getSQLState());
        } finally {
            $other->rollBack();
            $this->db->executeStatement('RESET lock_timeout');
        }

        $one = (new ProductMetricsStore($other, $this->clock))->receive($token, hash('sha256', 'concurrent-two'), $read);
        $two = $this->store->receive($token, hash('sha256', 'concurrent-one'), $read);
        self::assertTrue($one['created']);
        self::assertFalse($two['created']);
        self::assertSame($one['id'], $two['id']);
    }

    #[DataProvider('invalidFields')]
    public function testRejectsUnspecifiedFieldsAndInvalidData(string $case, string $error): void
    {
        [$project, $token] = $this->saas();
        $payload = $this->payload('saas');
        match ($case) {
            'project' => $payload['project_id'] = 'placeholder',
            'personal' => $payload['metrics'][0]['email'] = 'placeholder',
            'unknown_metric' => $payload['metrics'][0]['metric'] = 'other_metric',
            'dimension' => $payload['metrics'][1]['dimensions'] = ['country' => 'XX'],
            'dimension_value' => $payload['metrics'][1]['dimensions'] = ['platform' => 'unsupported'],
            'dimension_metric' => $payload['metrics'][2]['dimensions'] = ['platform' => 'web'],
            'duplicate' => $payload['metrics'][] = $payload['metrics'][0],
            'bad_date' => $payload['period']['start'] = '2026-11-31',
            'future' => $payload['period'] = ['start' => '2099-01-01', 'end' => '2099-01-02', 'timezone' => 'Europe/Prague'],
            'timezone' => $payload['period']['timezone'] = 'UTC',
            'invalid_timezone' => $payload['period']['timezone'] = 'leapseconds',
            'range' => $payload['period']['start'] = '2026-11-28',
            'string' => $payload['metrics'][0]['value'] = '17',
            'decimal' => $payload['metrics'][0]['value'] = 17.5,
            'negative' => $payload['metrics'][0]['value'] = -1,
            'large_int' => $payload['metrics'][0]['value'] = 9007199254740992,
            'null_complete' => $payload['metrics'][0]['value'] = null,
            default => self::fail('Unknown fixture case.'),
        };
        $this->post($token, $this->json($payload));
        self::assertResponseStatusCodeSame(422);
        self::assertSame($error, $this->response()['error']);
        self::assertNull($this->read->dashboard($project)[0]['id']);
    }

    /** @return iterable<array{string,string}> */
    public static function invalidFields(): iterable
    {
        yield ['project', 'invalid_payload'];
        yield ['personal', 'invalid_metric'];
        yield ['unknown_metric', 'unknown_metric'];
        yield ['dimension', 'invalid_dimension'];
        yield ['dimension_value', 'invalid_dimension'];
        yield ['dimension_metric', 'invalid_dimension'];
        yield ['duplicate', 'duplicate_metric'];
        yield ['bad_date', 'invalid_period'];
        yield ['future', 'invalid_period'];
        yield ['timezone', 'invalid_period'];
        yield ['invalid_timezone', 'invalid_period'];
        yield ['range', 'invalid_period'];
        yield ['string', 'invalid_value'];
        yield ['decimal', 'invalid_value'];
        yield ['negative', 'invalid_value'];
        yield ['large_int', 'invalid_value'];
        yield ['null_complete', 'invalid_value'];
    }

    public function testRejectsOversizeMalformedWrongTypeAndUnkeyedRequests(): void
    {
        [$project, $token] = $this->saas();
        $original = $this->fixture('saas');
        $this->post($token, str_pad($original, 32769, ' '));
        self::assertResponseStatusCodeSame(413);
        $this->post($token, '{"unclosed"');
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_json', $this->response()['error']);
        $this->post($token, $original, 'good-key', 'text/plain');
        self::assertResponseStatusCodeSame(415);
        $this->post($token, $original, '', rawKey: true);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_idempotency_key', $this->response()['error']);
        $this->post($token, $original, '192.0.2.123', rawKey: true);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_idempotency_key', $this->response()['error']);
        self::assertNull($this->read->dashboard($project)[0]['id']);
    }

    /** @return array{Project,string} */
    private function saas(): array
    {
        $project = $this->project('SAAS');
        $this->configureSaas($project);

        return [$project, $this->token($project, 'saas')];
    }

    private function project(string $name): Project
    {
        $id = Uuid::v4()->toRfc4122();
        $project = new Project($id, 'product-metrics-'.$id, $name, 'Europe/Prague', false);
        self::getContainer()->get(ProjectRepository::class)->add($project);
        $this->projects[] = $project;

        return $project;
    }

    private function configureSaas(Project $project): void
    {
        self::assertTrue($this->store->configure($project, 'saas', 'Europe/Prague', 1, [
            'registrations' => ['unit' => 'count', 'aggregation' => 'sum', 'dimensions' => ['platform']],
            'active_accounts' => ['unit' => 'count', 'aggregation' => 'end_of_day', 'dimensions' => []],
        ]));
    }

    private function token(Project $project, string $dataset): string
    {
        $token = $this->store->rotateToken($project, $dataset);
        self::assertIsString($token);

        return $token;
    }

    private function fixture(string $name): string
    {
        $content = file_get_contents(__DIR__.'/Fixtures/ProductMetrics/'.$name.'.json');
        self::assertIsString($content);

        return $content;
    }

    private function post(?string $token, string $json, string $key = 'opaque-key-0001', string $contentType = 'application/json', bool $rawKey = false): void
    {
        $headers = ['CONTENT_TYPE' => $contentType, 'HTTP_IDEMPOTENCY_KEY' => $rawKey ? $key : hash('sha256', $key)];
        if ($token !== null) {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        $this->browser->request('POST', self::PATH, server: $headers, content: $json);
    }

    private function login(): void
    {
        $this->browser->followRedirect();
        $this->browser->submitForm('Přihlásit se', ['_username' => 'admin', '_password' => 'local-test-password']);
        $this->browser->followRedirect();
    }

    /** @return array<string,mixed> */
    private function response(): array
    {
        $content = $this->browser->getResponse()->getContent();
        self::assertIsString($content);

        return json_decode($content, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed> */
    private function payload(string $name): array
    {
        return json_decode($this->fixture($name), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $payload */
    private function json(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR);
    }
}
