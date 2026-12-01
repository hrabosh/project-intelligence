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
use App\Ga4\CollectGa4;
use App\Ga4\CollectGa4Handler;
use App\Ga4\Ga4Client;
use App\Ga4\Ga4Period;
use App\Ga4\Ga4Store;
use App\Google\GoogleReadApi;
use App\ProductMetrics\ProductMetricsRead;
use App\Project\Project;
use App\Project\ProjectRepository;
use App\Source\CredentialVault;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

final class Ga4FlowTest extends WebTestCase
{
    private const string CREDENTIAL = 'GA4_FLOW_FIXTURE';
    private const string TIMEZONE = 'America/Los_Angeles';
    private const string END = '2026-11-21';

    private KernelBrowser $browser;
    private Connection $db;
    private MockClock $clock;
    private Ga4Store $store;

    /** @var list<Project> */
    private array $projects = [];
    /** @var list<CollectGa4|GenerateDailyBrief> */
    private array $jobs = [];

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->db = self::getContainer()->get(Connection::class);
        $this->clock = new MockClock('2026-11-30T06:55:00Z');
        $this->store = new Ga4Store($this->db, $this->clock);
        putenv(self::CREDENTIAL.'={"client_id":"fixture-id","client_secret":"fixture-secret","refresh_token":"fixture-refresh"}');
    }

    protected function tearDown(): void
    {
        foreach ($this->projects as $project) {
            foreach (['daily_brief_run', 'ga4_run', 'ga4_snapshot', 'ga4_connection', 'project'] as $table) {
                $this->db->delete($table, [$table === 'project' ? 'id' : 'project_id' => $project->id]);
            }
        }
        putenv(self::CREDENTIAL);
        parent::tearDown();
    }

    public function testScopedReportUsesExplicitPropertyAggregatesAndPersistsImmutableBriefEvidence(): void
    {
        $north = $this->project('11111');
        $south = $this->project('22222');
        $bus = $this->bus();
        self::assertSame('2026-11-21', Ga4Period::eligibleEnd($this->clock->now(), self::TIMEZONE));
        self::assertSame('2026-11-22', Ga4Period::eligibleEnd($this->clock->now(), 'Europe/Prague'));
        self::assertTrue($this->store->enqueue($north->id, null, $bus));
        self::assertFalse($this->store->enqueue($north->id, null, $bus));
        self::assertTrue($this->store->enqueue($south->id, null, $bus));
        $client = $this->fixture('11111', 18);
        $handler = $this->handler($client);
        $handler(new CollectGa4($south->id, $this->jobs[0]->runId));
        self::assertSame(0, $client->getRequestsCount());
        $handler($this->jobs[0]);
        $handler($this->jobs[0]);
        self::assertSame(7, $client->getRequestsCount());
        $this->handler($this->fixture('22222', 73))($this->jobs[1]);

        $snapshot = $this->store->dashboard($north)['snapshot'];
        self::assertSame(18, $snapshot['payload']['current']['sessions']);
        self::assertSame(73, $this->store->dashboard($south)['snapshot']['payload']['current']['sessions']);
        self::assertSame('2026-11-15', $snapshot['current_start']);
        self::assertSame('2026-11-14', $snapshot['previous_end']);
        self::assertSame('0', $snapshot['payload']['previous']['events']['accepted']);
        self::assertSame('2.5', $snapshot['payload']['current']['events']['accepted']);
        self::assertNull($this->store->evidence($south, $snapshot['id']));

        $briefs = new DailyBriefStore($this->db, $this->clock, new ProductMetricsRead($this->db));
        $cutoff = new \DateTimeImmutable('2026-11-30T08:10:00+01:00');
        self::assertTrue($briefs->enqueue($north->id, $cutoff, $bus));
        $model = $this->createMock(BriefModel::class);
        $model->expects(self::never())->method('generate');
        (new GenerateDailyBriefHandler($briefs, new BriefEvidence($this->db, new ProductMetricsRead($this->db)), new BriefPresentation(), new BriefSettings(false, 0, 1), $model))($this->jobs[2]);
        $brief = $briefs->latest($north);
        self::assertSame($snapshot['id'], (int) $brief['ga4_snapshot_id']);
        self::assertStringContainsString('18 v aktuálním období', $brief['presentation']['observations'][0]['text']);
        self::assertStringContainsString('0 za předchozí a 2,5 za aktuální', $brief['presentation']['observations'][1]['text']);
        $briefInput = $this->briefEvidence($north)['input'];
        $presentation = new BriefPresentation();
        $sessionRef = $briefInput['findings'][0]['ref'];
        $eventRef = $briefInput['findings'][1]['ref'];
        self::assertSame([$sessionRef], array_column($presentation->modelInput($briefInput)['findings'], 'ref'));
        foreach ([$sessionRef, $eventRef] as $ref) {
            $modelResponse = json_encode([
                'observations' => [['ref' => $ref, 'template' => 'fact']],
                'hypotheses' => [], 'recommendations' => [],
            ], JSON_THROW_ON_ERROR);
            $rendered = $presentation->validate($modelResponse, $briefInput);
            if ($ref === $sessionRef) {
                self::assertCount(2, $rendered['observations']);
            } else {
                self::assertNull($rendered);
            }
        }

        $this->clock->modify('+20 minutes');
        self::assertTrue($this->store->enqueue($north->id, self::END, $bus));
        $this->handler($this->fixture('11111', 18, reorderedMetadata: true))($this->jobs[3]);
        self::assertSame($snapshot['id'], $this->store->dashboard($north)['snapshot']['id']);
        self::assertNotSame($snapshot['imported_at'], $this->store->dashboard($north)['last_success_at']);
        $this->clock->modify('+1 minute');
        self::assertTrue($this->store->enqueue($north->id, self::END, $bus));
        $this->handler($this->fixture('11111', 19))($this->jobs[4]);
        self::assertNotSame($snapshot['id'], $this->store->dashboard($north)['snapshot']['id']);
        self::assertSame($snapshot['id'], (int) $briefs->latest($north)['ga4_snapshot_id']);
        self::assertSame(18, $this->store->evidence($north, $snapshot['id'])['payload']['current']['sessions']);

        $url = sprintf('/projects/%s/ga4/evidence/%d', $north->slug, $snapshot['id']);
        $this->browser->request('GET', $url);
        self::assertResponseRedirects('/login');
        $this->browser->followRedirect();
        $this->browser->submitForm('Přihlásit se', ['_username' => 'admin', '_password' => 'local-test-password']);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', '2,5');
        $this->browser->request('GET', '/projects/'.$north->slug);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#daily-brief', '18 v aktuálním období');
        self::assertSelectorTextContains('[aria-labelledby="ga4-title"]', '11111');
        $this->browser->request('GET', sprintf('/projects/%s/ga4/evidence/%d', $south->slug, $snapshot['id']));
        self::assertResponseStatusCodeSame(404);
    }

    public function testPartialOrThresholdedEvidenceIsRetainedWithoutImputingADeclineOrZero(): void
    {
        $project = $this->project('11111');
        $bus = $this->bus();
        self::assertTrue($this->store->enqueue($project->id, null, $bus));
        $this->handler($this->fixture('11111', 0, limited: true))($this->jobs[0]);
        $dashboard = $this->store->dashboard($project);
        self::assertSame('limited', $dashboard['attempt']['outcome']);
        $snapshot = $dashboard['snapshot'];
        self::assertNull($snapshot['payload']['current']['sessions']);
        self::assertNull($snapshot['payload']['current']['events']['accepted']);
        self::assertSame(['missing_days'], $snapshot['payload']['current']['sessions_quality']);
        self::assertSame(['thresholded'], $snapshot['payload']['current']['events_quality']);
        self::assertTrue($snapshot['payload']['current']['events_metadata']['subjectToThresholding']);
        $input = $this->briefEvidence($project)['input'];
        self::assertSame([], $input['findings']);
        self::assertContains('ga4_thresholded', $input['gaps']);
        self::assertContains('ga4_missing_days', $input['gaps']);
        self::assertContains('ga4_missing_events', $input['gaps']);
    }

    public function testPublishedAggregateRemainsVisibleWhenDailyCoverageIsPartial(): void
    {
        $project = $this->project('11111');
        self::assertTrue($this->store->enqueue($project->id, null, $this->bus()));
        $this->handler($this->fixture('11111', 17, limited: true))($this->jobs[0]);

        $dashboard = $this->store->dashboard($project);
        self::assertSame('limited', $dashboard['attempt']['outcome']);
        $current = $dashboard['snapshot']['payload']['current'];
        self::assertSame(6, $current['days']);
        self::assertSame(17, $current['sessions']);
        self::assertSame(['missing_days'], $current['sessions_quality']);
        $input = $this->briefEvidence($project)['input'];
        self::assertSame([], $input['findings']);
        self::assertContains('ga4_missing_days', $input['gaps']);

        $this->browser->request('GET', '/projects/'.$project->slug);
        $this->browser->followRedirect();
        $this->browser->submitForm('Přihlásit se', ['_username' => 'admin', '_password' => 'local-test-password']);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[aria-labelledby="ga4-title"] tbody tr:first-child td:last-child', '17');
        self::assertSelectorTextContains('[aria-labelledby="ga4-title"] tbody tr:first-child td:last-child', 'Hodnota s omezením');
    }

    public function testMissingMetadataNeverQualifiesAReportAndExplicitZeroCanBeShown(): void
    {
        $project = $this->project('11111');
        $bus = $this->bus();
        self::assertTrue($this->store->enqueue($project->id, self::END, $bus));
        $this->handler($this->fixture('11111', 0, missingMetadata: true))($this->jobs[0]);
        $evidence = $this->briefEvidence($project);
        self::assertSame([], $evidence['input']['findings']);
        self::assertContains('ga4_metadata_missing', $evidence['input']['gaps']);
        self::assertNull($this->store->dashboard($project)['snapshot']['payload']['current']['sessions']);
        self::assertNull($this->store->dashboard($project)['snapshot']['payload']['previous']['events']['accepted']);
        $this->browser->request('GET', '/projects/'.$project->slug);
        $this->browser->followRedirect();
        $this->browser->submitForm('Přihlásit se', ['_username' => 'admin', '_password' => 'local-test-password']);
        $page = $this->browser->followRedirect();
        self::assertSame(['20 Hodnota s omezením', 'Nedostupné'], $page->filter('[aria-labelledby="ga4-title"] tbody tr')->eq(0)->filter('td')->each(static fn ($cell) => $cell->text()));
        self::assertSame(['Nedostupné', '2,5'], $page->filter('[aria-labelledby="ga4-title"] tbody tr')->eq(1)->filter('td')->each(static fn ($cell) => $cell->text()));

        $this->clock->modify('+1 minute');
        self::assertTrue($this->store->enqueue($project->id, self::END, $bus));
        $this->handler($this->fixture('11111', 0))($this->jobs[1]);
        $evidence = $this->briefEvidence($project);
        self::assertSame(0, $evidence['input']['findings'][0]['values']['current']);
    }

    public function testManualImportCannotBypassPropertyLocalProcessingWindow(): void
    {
        $project = $this->project('11111');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('2026-11-21');
        $this->store->enqueue($project->id, '2026-11-26', $this->bus());
    }

    #[DataProvider('httpFailures')]
    public function testFailedRequestPreservesLastStoredImport(int $status, string $outcome, bool $deferred): void
    {
        $project = $this->project('11111');
        $bus = $this->bus();
        self::assertTrue($this->store->enqueue($project->id, self::END, $bus));
        $this->handler($this->fixture('11111', 7))($this->jobs[0]);
        $original = $this->store->dashboard($project)['snapshot'];
        $this->clock->modify('+1 minute');
        self::assertTrue($this->store->enqueue($project->id, self::END, $bus));
        $this->handler($this->fixture('11111', 9, failure: $status))($this->jobs[1]);

        $current = $this->store->dashboard($project);
        self::assertSame($outcome, $current['attempt']['outcome']);
        self::assertSame($original['id'], $current['snapshot']['id']);
        self::assertSame($original['imported_at'], $current['last_success_at']);
        self::assertSame($deferred, $current['attempt']['retry_at'] !== null);
        self::assertSame([], $this->briefEvidence($project)['input']['findings']);
        self::assertContains('ga4_failed', $this->briefEvidence($project)['input']['gaps']);
        if ($deferred) {
            self::assertFalse($this->store->enqueue($project->id, self::END, $bus));
        }
    }

    /** @return iterable<string, array{int,string,bool}> */
    public static function httpFailures(): iterable
    {
        yield 'authorization' => [403, 'configuration', false];
        yield 'quota' => [429, 'rate_limited', true];
        yield 'retry-after' => [503, 'unavailable', true];
    }

    private function fixture(
        string $property,
        int $currentSessions,
        bool $limited = false,
        bool $missingMetadata = false,
        ?int $failure = null,
        bool $reorderedMetadata = false,
    ): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use ($property, $currentSessions, $limited, $missingMetadata, $failure, $reorderedMetadata): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame(0, $options['max_redirects']);
            if ($url === 'https://oauth2.googleapis.com/token') {
                return self::jsonResponse([
                    'access_token' => 'fixture-access', 'token_type' => 'Bearer',
                    'scope' => 'https://www.googleapis.com/auth/analytics.readonly',
                ]);
            }
            self::assertSame('https://analyticsdata.googleapis.com/v1beta/properties/'.$property.':runReport', $url);
            self::assertContains('Authorization: Bearer fixture-access', $options['headers']);
            $request = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            $dimension = $request['dimensions'][0]['name'] ?? null;
            $metric = $request['metrics'][0]['name'];
            $end = $request['dateRanges'][0]['endDate'];
            self::assertContains($end, [self::END, '2026-11-14']);
            $current = $end === self::END;
            $metadata = ['timeZone' => self::TIMEZONE, 'currencyCode' => 'CZK'];
            if ($reorderedMetadata) {
                $metadata = array_reverse($metadata, true);
            }
            $values = [];
            if ($dimension === 'date') {
                $last = new \DateTimeImmutable($end);
                $start = $last->modify('-6 days');
                self::assertSame($start->format('Y-m-d'), $request['dateRanges'][0]['startDate']);
                for ($day = $start; $day <= $last; $day = $day->modify('+1 day')) {
                    if (!$limited || !$current || $day !== $start) {
                        $values[$day->format('Ymd')] = '3';
                    }
                }
            } elseif ($dimension === null) {
                self::assertSame('sessions', $metric);
                $values[''] = $current ? (string) $currentSessions : '20';
            } else {
                self::assertSame('eventName', $dimension);
                self::assertSame('keyEvents', $metric);
                self::assertSame(['accepted'], $request['dimensionFilter']['filter']['inListFilter']['values']);
                if ($failure !== null) {
                    return self::jsonResponse([], ['http_code' => $failure, 'response_headers' => ['Retry-After: 120']]);
                }
                if ($limited && $current) {
                    $metadata['subjectToThresholding'] = true;
                } else {
                    $values['accepted'] = $current ? '2.50' : '0';
                }
            }
            $rows = [];
            foreach ($values as $key => $value) {
                $row = ['metricValues' => [['value' => $value]]];
                if ($dimension !== null) {
                    $row['dimensionValues'] = [['value' => (string) $key]];
                }
                $rows[] = $row;
            }

            return self::jsonResponse([
                'rowCount' => count($rows),
                'rows' => $rows,
                'dimensionHeaders' => $dimension === null ? [] : [['name' => $dimension]],
                'metricHeaders' => [['name' => $metric]],
            ] + ($missingMetadata ? [] : ['metadata' => $metadata]));
        });
    }

    /** @param array<string,mixed> $payload
     *  @param array<string,mixed> $options
     */
    private static function jsonResponse(array $payload, array $options = []): MockResponse
    {
        return new MockResponse(json_encode($payload, JSON_THROW_ON_ERROR), $options);
    }

    /** @return array<string,mixed> */
    private function briefEvidence(Project $project): array
    {
        return (new BriefEvidence($this->db, new ProductMetricsRead($this->db)))->load($project->id, '2026-11-30', $project->timezone,
            new \DateTimeImmutable('2026-11-30T08:10:00+01:00'), null, $this->store->connection($project->id)['generation']);
    }

    private function handler(MockHttpClient $http): CollectGa4Handler
    {
        return new CollectGa4Handler($this->store, new Ga4Client(new GoogleReadApi($http, $this->clock)), $this->clock, new CredentialVault($this->db, ''));
    }

    private function project(string $property): Project
    {
        $id = Uuid::v4()->toRfc4122();
        $project = new Project($id, 'ga4-'.$id, 'Fixture '.$property, 'Europe/Prague', false);
        self::getContainer()->get(ProjectRepository::class)->add($project);
        $this->projects[] = $project;
        $this->store->configure($project, $property, self::CREDENTIAL, self::TIMEZONE, ['accepted']);

        return $project;
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->jobs[] = $message;

            return new Envelope($message);
        });

        return $bus;
    }
}
