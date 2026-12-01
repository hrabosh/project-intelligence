<?php

declare(strict_types=1);

namespace App\Tests;

use App\Operations\BetterStackClient;
use App\Operations\CollectOperations;
use App\Operations\CollectOperationsHandler;
use App\Operations\OperationsScheduler;
use App\Operations\OperationsStore;
use App\Project\Project;
use App\Project\ProjectRepository;
use App\Source\CredentialVault;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Uid\Uuid;

final class OperationsFlowTest extends WebTestCase
{
    private const string TOKEN_ENV = 'BETTER_STACK_OPERATIONS_FIXTURE';

    private KernelBrowser $browser;
    private Connection $db;
    private MockClock $clock;
    private OperationsStore $operations;

    /** @var list<Project> */
    private array $projects = [];
    /** @var list<CollectOperations> */
    private array $jobs = [];

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->db = self::getContainer()->get(Connection::class);
        $this->clock = new MockClock('2026-11-30T07:04:00Z');
        $this->operations = new OperationsStore($this->db, $this->clock);
        putenv(self::TOKEN_ENV.'=synthetic-test-token');
    }

    protected function tearDown(): void
    {
        foreach ($this->projects as $project) {
            foreach (['operations_brief', 'operations_run', 'operations_snapshot', 'better_stack_connection'] as $table) {
                $this->db->delete($table, ['project_id' => $project->id]);
            }
            $this->db->delete('project', ['id' => $project->id]);
        }

        putenv(self::TOKEN_ENV);
        parent::tearDown();
    }

    public function testPartialRunPreservesEvidenceAndCorrectionCreatesAnImmutableRevision(): void
    {
        $north = $this->project('Sever', 'Europe/Prague');
        $south = $this->project('Jih', 'Pacific/Auckland');
        $bus = $this->recordingBus();
        $scheduler = new OperationsScheduler($this->operations, $bus, $this->clock);
        $this->clock->modify('+1 minute');

        self::assertTrue($this->operations->enqueue($north, $this->clock->now(), $bus));
        self::assertFalse($this->operations->enqueue($north, $this->clock->now(), $bus));
        $firstClient = new MockHttpClient($this->responses('Monitor Sever', 'up', 'Started'));
        $handler = $this->handler($firstClient);
        $handler($this->jobs[0]);
        $handler($this->jobs[0]);
        self::assertSame(2, $firstClient->getRequestsCount());
        self::assertTrue($scheduler->writeBrief($north));
        self::assertFalse($scheduler->writeBrief($north));
        self::assertFalse($scheduler->writeBrief($north, revise: true));
        $first = $this->operations->dashboard($north);
        self::assertSame('success', $first['attempt']['outcome']);
        self::assertSame('complete', $first['briefs'][0]['outcome']);
        self::assertSame($first['snapshot']['id'], $first['briefs'][0]['snapshot_id']);

        self::assertTrue($this->operations->enqueue($south, $this->clock->now(), $bus));
        $this->handler(new MockHttpClient($this->responses('Monitor Jih', 'down', 'Started')))($this->jobs[1]);
        $other = $this->operations->dashboard($south);
        self::assertSame('Monitor Jih', $other['snapshot']['payload']['monitors'][0]['name']);
        self::assertSame('37', $other['snapshot']['payload']['incidents'][0]['id']);
        self::assertNull($this->operations->evidence($south, $first['snapshot']['id']));
        $this->assertEvidencePages($north, $south, $first['snapshot']['id']);

        $this->browser->request('GET', '/projects/'.$north->slug.'/source-status');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#better-stack', 'Úplný import');
        self::assertSelectorExists('#better-stack a[href="/projects/'.$north->slug.'/operations/evidence/'.$first['snapshot']['id'].'"]');

        $this->clock->modify('+5 minutes');
        self::assertTrue($this->operations->enqueue($north, $this->clock->now(), $bus));
        $partial = $this->responses('Vynechat částečné údaje', 'down', 'Started', next: 'https://incidents.betterstack.com/api/v5/incidents?page=2');
        $partial[] = new MockResponse('{"data":[]}', ['http_code' => 200]);
        $this->handler(new MockHttpClient($partial))($this->jobs[2]);
        $failed = $this->operations->dashboard($north);
        self::assertSame('incomplete', $failed['attempt']['outcome']);
        self::assertSame($first['last_success_at'], $failed['last_success_at']);
        self::assertSame($first['snapshot']['id'], $failed['snapshot']['id']);
        self::assertSame('Monitor Sever', $failed['snapshot']['payload']['monitors'][0]['name']);

        $this->browser->request('GET', '/projects/'.$north->slug);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#operations', 'Aktuální stav není ověřený');
        self::assertSelectorNotExists('#operations .incident-axis');
        self::assertSelectorExists('#operations a[href="/projects/'.$north->slug.'/operations/evidence/'.$first['snapshot']['id'].'"]');

        $this->clock->modify('+5 minutes');
        self::assertTrue($this->operations->enqueue($north, $this->clock->now(), $bus));
        $this->handler(new MockHttpClient($this->responses('Monitor Sever', 'down', 'Resolved')))($this->jobs[3]);
        self::assertTrue($scheduler->writeBrief($north, revise: true));
        self::assertFalse($scheduler->writeBrief($north, revise: true));
        $updated = $this->operations->dashboard($north);
        self::assertSame([2, 1], array_column($updated['briefs'], 'revision'));
        self::assertSame($updated['snapshot']['id'], $updated['briefs'][0]['snapshot_id']);
        self::assertSame($first['snapshot']['id'], $updated['briefs'][1]['snapshot_id']);
        self::assertSame($first['snapshot']['payload'], $this->operations->evidence($north, $first['snapshot']['id'])['payload']);
    }

    public function testOverviewRequiresCurrentChecksEvenWhenTheImportIsFresh(): void
    {
        $this->clock = new MockClock(new \DateTimeImmutable('-3 minutes'));
        $this->operations = new OperationsStore($this->db, $this->clock);
        $project = $this->project('Sever', 'Europe/Prague');
        $url = '/projects/'.$project->slug;
        $bus = $this->recordingBus();
        $this->browser->request('GET', $url);
        $this->browser->followRedirect();
        $this->browser->submitForm('Přihlásit se', ['_username' => 'admin', '_password' => 'local-test-password']);

        foreach ([null, $this->clock->now()->modify('-30 minutes')->format(DATE_ATOM), $this->clock->now()->format(DATE_ATOM)] as $index => $checkedAt) {
            self::assertTrue($this->operations->enqueue($project, $this->clock->now(), $bus));
            $this->handler(new MockHttpClient($this->responses('Monitor Sever', 'up', 'Started', checkedAt: $checkedAt)))($this->jobs[$index]);
            self::assertSame('success', $this->operations->dashboard($project)['attempt']['outcome']);
            $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('#available-monitors', $index === 2 ? '1/1' : '—');
            $this->clock->modify('+30 seconds');
        }
    }

    public function testOldJobsAndChangedConfigurationCannotOverwriteTheActiveSnapshot(): void
    {
        $project = $this->project('Sever', 'Europe/Prague');
        $bus = $this->recordingBus();
        self::assertTrue($this->operations->enqueue($project, $this->clock->now(), $bus));
        $this->clock->modify('+5 minutes');
        self::assertTrue($this->operations->enqueue($project, $this->clock->now(), $bus));

        $client = new MockHttpClient($this->responses('Novější', 'up', 'Started'));
        $handler = $this->handler($client);
        $handler($this->jobs[1]);
        $handler($this->jobs[0]);
        self::assertSame(2, $client->getRequestsCount());
        $snapshot = $this->operations->dashboard($project)['snapshot'];
        self::assertSame('Novější', $snapshot['payload']['monitors'][0]['name']);

        $this->clock->modify('+5 minutes');
        self::assertTrue($this->operations->enqueue($project, $this->clock->now(), $bus));
        $this->operations->configure($project, ['12'], self::TOKEN_ENV);
        $handler($this->jobs[2]);
        self::assertSame(2, $client->getRequestsCount());
        self::assertNull($this->operations->dashboard($project)['snapshot']);
        self::assertSame('Novější', $this->operations->evidence($project, $snapshot['id'])['payload']['monitors'][0]['name']);
    }

    public function testRateLimitDefersTheNextSlotAndMissingTokenIsAConfigurationError(): void
    {
        $project = $this->project('Sever', 'Europe/Prague');
        $bus = $this->recordingBus();
        self::assertTrue($this->operations->enqueue($project, $this->clock->now(), $bus));
        $response = new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after: 1200']]);
        $this->handler(new MockHttpClient([$response]))($this->jobs[0]);
        $state = $this->operations->dashboard($project);
        self::assertSame('rate_limited', $state['attempt']['outcome']);
        self::assertNotNull($state['attempt']['retry_at']);
        self::assertNull($state['snapshot']);

        $this->clock->modify('+5 minutes');
        self::assertFalse($this->operations->enqueue($project, $this->clock->now(), $bus));
        $this->operations->configure($project, ['11'], 'BETTER_STACK_NOT_CONFIGURED_FIXTURE');
        self::assertTrue($this->operations->enqueue($project, $this->clock->now(), $bus));
        $client = new MockHttpClient([]);
        $this->handler($client)($this->jobs[1]);
        self::assertSame(0, $client->getRequestsCount());
        self::assertSame('configuration', $this->operations->dashboard($project)['attempt']['outcome']);
    }

    public function testProjectLockAndDurableQueueDeduplicateConcurrentScheduling(): void
    {
        $project = $this->project('Sever', 'Europe/Prague');
        $other = $this->project('Jih', 'Pacific/Auckland');
        $second = new OperationsStore(DriverManager::getConnection($this->db->getParams()), $this->clock);
        self::assertTrue($this->operations->tryLock($project->id));
        try {
            self::assertFalse($second->tryLock($project->id));
            self::assertTrue($second->tryLock($other->id));
            $second->unlock($other->id);
        } finally {
            $this->operations->unlock($project->id);
        }

        /** @var MessageBusInterface $bus */
        $bus = self::getContainer()->get('messenger.default_bus');
        /** @var TransportInterface $transport */
        $transport = self::getContainer()->get('messenger.transport.operations');
        self::assertTrue($this->operations->enqueue($project, $this->clock->now(), $bus));
        self::assertFalse($second->enqueue($project, $this->clock->now(), $bus));
        foreach ($transport->get() as $envelope) {
            try {
                $message = $envelope->getMessage();
                self::assertInstanceOf(CollectOperations::class, $message);
                self::assertSame($project->id, $message->projectId);
            } finally {
                $transport->ack($envelope);
            }
            self::assertSame([], iterator_to_array($transport->get()));

            return;
        }

        self::fail('The Doctrine queue did not contain the scheduled collection.');
    }

    public function testDailyReportUsesProjectDayAcrossTheClockChangeAndRestart(): void
    {
        $this->clock = new MockClock('2026-10-22T00:00:00Z');
        $this->operations = new OperationsStore($this->db, $this->clock);
        $project = $this->project('Sever', 'Europe/Prague');
        $bus = $this->recordingBus();
        $before = new MockClock('2026-10-25T07:04:00Z');
        $store = new OperationsStore($this->db, $before);
        $scheduler = new OperationsScheduler($store, $bus, $before);
        self::assertFalse($scheduler->writeBrief($project));

        $before->modify('+1 minute');
        self::assertTrue($scheduler->writeBrief($project));
        $newWorker = new OperationsScheduler($store, $bus, $before);
        self::assertFalse($newWorker->writeBrief($project));
        $briefs = $store->dashboard($project)['briefs'];
        self::assertCount(1, $briefs);
        self::assertSame('2026-10-25', $briefs[0]['local_date']);
        self::assertSame('partial', $briefs[0]['outcome']);
        self::assertNull($briefs[0]['snapshot_id']);

        self::assertTrue($newWorker->writeBrief($project, '2026-10-24'));
        self::assertSame(['2026-10-25', '2026-10-24'], array_column($store->dashboard($project)['briefs'], 'local_date'));
    }

    public function testDelayedSchedulerKeepsTheDeadlineAndAllowsSameDayCorrection(): void
    {
        $project = $this->project('Sever', 'Europe/Prague');
        $bus = $this->recordingBus();
        $this->clock->modify('+11 minutes');
        self::assertTrue($this->operations->enqueue($project, $this->clock->now(), $bus));
        $this->handler(new MockHttpClient($this->responses('Monitor Sever', 'up', 'Started')))($this->jobs[0]);

        $scheduler = new OperationsScheduler($this->operations, $bus, $this->clock);
        self::assertTrue($scheduler->writeBrief($project));
        $brief = $this->operations->dashboard($project)['briefs'][0];
        self::assertSame('partial', $brief['outcome']);
        self::assertNull($brief['snapshot_id']);

        self::assertTrue($scheduler->writeBrief($project, revise: true));
        $briefs = $this->operations->dashboard($project)['briefs'];
        self::assertSame('complete', $briefs[0]['outcome']);
        self::assertNotNull($briefs[0]['snapshot_id']);
        self::assertSame('partial', $briefs[1]['outcome']);
    }

    public function testDailyReportWaitsAfterARecentPartialImport(): void
    {
        $project = $this->project('Sever', 'Europe/Prague');
        $bus = $this->recordingBus();
        self::assertTrue($this->operations->enqueue($project, $this->clock->now(), $bus));
        $this->handler(new MockHttpClient($this->responses('Monitor Sever', 'up', 'Started')))($this->jobs[0]);
        $prior = $this->operations->dashboard($project)['snapshot'];

        $this->clock->modify('+30 seconds');
        self::assertTrue($this->operations->enqueue($project, $this->clock->now(), $bus));
        $this->handler(new MockHttpClient([new MockResponse('{"data":null}')]))($this->jobs[1]);
        $scheduler = new OperationsScheduler($this->operations, $bus, $this->clock);
        self::assertFalse($scheduler->writeBrief($project));

        $this->clock->modify('+30 seconds');
        self::assertTrue($scheduler->writeBrief($project));
        $brief = $this->operations->dashboard($project)['briefs'][0];
        self::assertSame('partial', $brief['outcome']);
        self::assertSame($prior['id'], $brief['snapshot_id']);
    }

    private function project(string $name, string $timezone): Project
    {
        $id = Uuid::v4()->toRfc4122();
        $project = new Project($id, 'ops-fixture-'.$id, $name, $timezone, true);
        self::getContainer()->get(ProjectRepository::class)->add($project);
        $this->projects[] = $project;
        $this->operations->configure($project, ['11'], self::TOKEN_ENV);

        return $project;
    }

    private function recordingBus(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (CollectOperations $message): Envelope {
            $this->jobs[] = $message;

            return new Envelope($message);
        });

        return $bus;
    }

    private function handler(MockHttpClient $http): CollectOperationsHandler
    {
        return new CollectOperationsHandler($this->operations, new BetterStackClient($http, $this->clock), $this->clock, new CredentialVault($this->db, ''));
    }

    /** @return list<MockResponse> */
    private function responses(
        string $name,
        string $status,
        string $incidentStatus,
        ?string $next = null,
        ?string $checkedAt = '2026-11-30T07:00:00Z',
    ): array {
        return [
            new MockResponse(json_encode(['data' => [
                'id' => '11',
                'type' => 'monitor',
                'attributes' => [
                    'pronounceable_name' => $name,
                    'status' => $status,
                    'last_checked_at' => $checkedAt,
                ],
            ]], JSON_THROW_ON_ERROR)),
            new MockResponse(json_encode([
                'data' => [[
                    'id' => '37',
                    'type' => 'incident',
                    'attributes' => [
                        'status' => $incidentStatus,
                        'started_at' => '2026-11-29T08:00:00Z',
                        'resolved_at' => $incidentStatus === 'Resolved' ? '2026-11-30T07:06:00Z' : null,
                    ],
                    'relationships' => ['monitor' => ['data' => ['id' => '11', 'type' => 'monitor']]],
                ]],
                'pagination' => ['next' => $next],
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    private function assertEvidencePages(Project $north, Project $south, int $id): void
    {
        $northUrl = sprintf('/projects/%s/operations/evidence/%d', $north->slug, $id);
        $southUrl = sprintf('/projects/%s/operations/evidence/%d', $south->slug, $id);
        $this->browser->request('GET', $northUrl);
        self::assertResponseRedirects('/login');
        $this->browser->followRedirect();
        $this->browser->submitForm('Přihlásit se', ['_username' => 'admin', '_password' => 'local-test-password']);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Monitor Sever');
        $this->browser->request('GET', $southUrl);
        self::assertResponseStatusCodeSame(404);
    }
}
