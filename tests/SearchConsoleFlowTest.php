<?php

declare(strict_types=1);

namespace App\Tests;

use App\Project\Project;
use App\Project\ProjectRepository;
use App\SearchConsole\CollectSearchConsole;
use App\SearchConsole\CollectSearchConsoleHandler;
use App\SearchConsole\SearchConsoleClient;
use App\SearchConsole\SearchConsoleComparison;
use App\SearchConsole\SearchConsoleImport;
use App\SearchConsole\SearchConsolePeriod;
use App\SearchConsole\SearchConsoleStore;
use App\Source\CredentialVault;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Uid\Uuid;

final class SearchConsoleFlowTest extends WebTestCase
{
    private const string CREDENTIAL = 'SEARCH_CONSOLE_FLOW_FIXTURE';
    private const string NORTH = 'sc-domain:north.example';
    private const string SOUTH = 'https://south.example/';

    private KernelBrowser $browser;
    private Connection $db;
    private MockClock $clock;
    private SearchConsoleStore $store;

    /** @var list<Project> */
    private array $projects = [];
    /** @var list<CollectSearchConsole> */
    private array $jobs = [];

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->db = self::getContainer()->get(Connection::class);
        $this->clock = new MockClock('2026-11-30T07:30:00Z');
        $this->store = new SearchConsoleStore($this->db, $this->clock);
        putenv(self::CREDENTIAL.'={"client_id":"test-id","client_secret":"test-secret","refresh_token":"test-refresh"}');
    }

    protected function tearDown(): void
    {
        foreach ($this->projects as $project) {
            foreach (['search_console_run', 'search_console_snapshot', 'search_console_connection'] as $table) {
                $this->db->delete($table, ['project_id' => $project->id]);
            }
            $this->db->delete('project', ['id' => $project->id]);
        }
        putenv(self::CREDENTIAL);
        parent::tearDown();
    }

    public function testLatestFinalDaysUseSourceTimezoneAndIndependentTotals(): void
    {
        $north = $this->project('Projekt Sever', self::NORTH, 'web', ['country' => 'CZE', 'device' => 'MOBILE']);
        $south = $this->project('Projekt Jih', self::SOUTH, 'image');
        $sourceDate = SearchConsolePeriod::sourceDate($this->clock->now());
        self::assertSame('2026-11-29', $sourceDate->format('Y-m-d'));
        $bus = $this->recordingBus();
        self::assertTrue($this->store->enqueue($north->id, '2026-11-28', '2026-11-29', $bus));
        self::assertFalse($this->store->enqueue($north->id, '2026-11-28', '2026-11-29', $bus));
        self::assertTrue($this->store->enqueue($south->id, '2026-11-28', '2026-11-29', $bus));

        $northClient = $this->fixtureClient(self::NORTH, 'web', '2026-11-26', '2026-11-28', 101, filtered: true);
        $northHandler = $this->handler($northClient);
        $northHandler($this->jobs[0]);
        $northHandler($this->jobs[0]);
        self::assertSame(9, $northClient->getRequestsCount());
        $this->handler($this->fixtureClient(self::SOUTH, 'image', '2026-11-25', '2026-11-28', 222))($this->jobs[1]);

        $snapshot = $this->store->dashboard($north)['snapshot'];
        self::assertSame(self::NORTH, $snapshot['property']);
        self::assertSame('America/Los_Angeles', $snapshot['source_timezone']);
        self::assertSame('2026-11-20', $snapshot['current_start']);
        self::assertSame('2026-11-26', $snapshot['current_end']);
        self::assertSame('2026-11-13', $snapshot['previous_start']);
        self::assertSame('2026-11-19', $snapshot['previous_end']);
        self::assertSame(101, $snapshot['payload']['current']['total']['clicks']);
        self::assertSame(10, $snapshot['payload']['current']['pages'][0]['clicks']);
        self::assertSame(101, $snapshot['payload']['comparison']['clicks']);
        self::assertNull($snapshot['payload']['comparison']['clicks_percent']);
        self::assertSame(6, $snapshot['payload']['changes']['pages'][0]['delta']);
        self::assertNull($snapshot['payload']['changes']['queries'][0]['previous_clicks']);
        self::assertNull($snapshot['payload']['changes']['queries'][0]['delta']);
        self::assertSame(222, $this->store->dashboard($south)['snapshot']['payload']['current']['total']['clicks']);

        $url = sprintf('/projects/%s/search-console/evidence/%d', $north->slug, $snapshot['id']);
        $this->browser->request('GET', $url);
        self::assertResponseRedirects('/login');
        $this->browser->followRedirect();
        $this->browser->submitForm('Přihlásit se', ['_username' => 'admin', '_password' => 'local-test-password']);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', self::NORTH);
        $this->browser->request('GET', sprintf('/projects/%s/search-console/evidence/%d', $south->slug, $snapshot['id']));
        self::assertResponseStatusCodeSame(404);
    }

    public function testMissingDaysNeverBecomeZerosOrReplaceCompletedEvidence(): void
    {
        $project = $this->project('Projekt Sever', self::NORTH, 'web');
        $bus = $this->recordingBus();
        self::assertTrue($this->store->enqueue($project->id, '2026-11-26', null, $bus));
        $this->handler($this->fixtureClient(self::NORTH, 'web', '2026-11-26', '2026-11-26', 101))($this->jobs[0]);
        $original = $this->store->dashboard($project)['snapshot'];

        $this->clock->modify('+2 seconds');
        self::assertTrue($this->store->enqueue($project->id, '2026-11-27', null, $bus));
        $http = $this->fixtureClient(self::NORTH, 'web', '2026-11-26', '2026-11-27', 102);
        $this->handler($http)($this->jobs[1]);
        self::assertSame(5, $http->getRequestsCount());
        $data = $this->store->dashboard($project);
        self::assertSame('incomplete', $data['attempt']['outcome']);
        self::assertSame($original['id'], $data['snapshot']['id']);

        $partial = $this->store->evidence($project, (int) $data['history'][0]['id']);
        self::assertSame('2026-11-27', $partial['current_end']);
        self::assertCount(6, $partial['payload']['current']['coverage']);
        self::assertNull($partial['payload']['current']['total']);
        self::assertNull($partial['payload']['comparison']);
        self::assertSame(0, $partial['payload']['previous']['total']['clicks']);

        $this->clock->modify('+2 seconds');
        self::assertTrue($this->store->enqueue($project->id, '2026-11-20', null, $bus));
        $this->handler($this->fixtureClient(self::NORTH, 'web', '2026-11-20', '2026-11-20', 99))($this->jobs[2]);
        $afterBackfill = $this->store->dashboard($project);
        self::assertSame('success', $afterBackfill['attempt']['outcome']);
        self::assertSame('incomplete', $afterBackfill['comparison_attempt']['outcome']);
        self::assertSame($original['id'], $afterBackfill['snapshot']['id']);

        $this->browser->request('GET', '/projects/'.$project->slug);
        $this->browser->followRedirect();
        $this->browser->submitForm('Přihlásit se', ['_username' => 'admin', '_password' => 'local-test-password']);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#search-console', 'je neúplný nebo selhal');
        self::assertSelectorNotExists('.seo-comparison');
        self::assertSelectorTextSame('#gsc-clicks', '—');
        self::assertSelectorExists('#search-console a[href="/projects/'.$project->slug.'/search-console/evidence/'.$original['id'].'"]');
    }

    public function testScopedGapCannotMoveTheComparisonToAnOlderDate(): void
    {
        $project = $this->project('Projekt Sever', self::NORTH, 'web', ['country' => 'CZE', 'device' => 'MOBILE']);
        $bus = $this->recordingBus();
        self::assertTrue($this->store->enqueue($project->id, '2026-11-28', '2026-11-29', $bus));
        $client = $this->fixtureClient(
            self::NORTH, 'web', '2026-11-26', '2026-11-28', 101,
            filtered: true, missingScopedDay: '2026-11-25',
        );
        $this->handler($client)($this->jobs[0]);

        $snapshot = $this->store->dashboard($project)['snapshot'];
        self::assertSame('2026-11-26', $snapshot['current_end']);
        self::assertSame('incomplete', $snapshot['outcome']);
        self::assertNotContains('2026-11-25', $snapshot['payload']['current']['coverage']);
        self::assertNull($snapshot['payload']['comparison']);

        $this->clock->modify('+2 seconds');
        self::assertTrue($this->store->enqueue($project->id, '2026-11-26', null, $bus));
        $this->handler($this->fixtureClient(
            self::NORTH, 'web', '2026-11-26', '2026-11-26', 101, filtered: true, exactEnd: true,
        ))($this->jobs[1]);
        $repaired = $this->store->dashboard($project);
        self::assertSame('success', $repaired['snapshot']['outcome']);
        self::assertSame('success', $repaired['comparison_attempt']['outcome']);

        $this->browser->request('GET', '/projects/'.$project->slug);
        $this->browser->followRedirect();
        $this->browser->submitForm('Přihlásit se', ['_username' => 'admin', '_password' => 'local-test-password']);
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.seo-comparison');
        self::assertSelectorTextSame('#gsc-clicks', '101');
    }

    public function testIdenticalBackfillReusesSnapshotAndCorrectionsKeepOldVersions(): void
    {
        $project = $this->project('Projekt Sever', self::NORTH, 'web');
        $bus = $this->recordingBus();
        foreach ([101, 101, 99] as $index => $clicks) {
            self::assertTrue($this->store->enqueue($project->id, '2026-11-26', null, $bus));
            $this->handler($this->fixtureClient(self::NORTH, 'web', '2026-11-26', '2026-11-26', $clicks))($this->jobs[$index]);
            $this->clock->modify('+1 second');
        }

        $data = $this->store->dashboard($project);
        self::assertCount(2, $data['history']);
        self::assertSame(99, $data['snapshot']['payload']['current']['total']['clicks']);
        $original = $this->store->evidence($project, (int) $data['history'][1]['id']);
        self::assertSame(101, $original['payload']['current']['total']['clicks']);
        self::assertSame(3, (int) $this->db->fetchOne('SELECT COUNT(*) FROM search_console_run WHERE project_id = ?', [$project->id]));

        $this->store->configure($project, self::NORTH, self::CREDENTIAL, 'image', []);
        self::assertNull($this->store->dashboard($project)['snapshot']);
        self::assertSame($original, $this->store->evidence($project, $original['id']));
    }

    public function testOlderQueuedRunDoesNotReplaceCorrectedDataForSamePeriod(): void
    {
        $project = $this->project('Projekt Sever', self::NORTH, 'web');
        $bus = $this->recordingBus();
        self::assertTrue($this->store->enqueue($project->id, '2026-11-26', null, $bus));
        self::assertTrue($this->store->enqueue($project->id, '2026-11-26', null, $bus));

        $this->handler($this->fixtureClient(self::NORTH, 'web', '2026-11-26', '2026-11-26', 99))($this->jobs[1]);
        $this->clock->modify('+1 second');
        $this->handler($this->fixtureClient(self::NORTH, 'web', '2026-11-26', '2026-11-26', 101))($this->jobs[0]);

        self::assertSame(99, $this->store->dashboard($project)['snapshot']['payload']['current']['total']['clicks']);
    }

    public function testConfiguredProjectEnqueuesOnDatabaseTransportAndMissingCredentialsAvoidHttp(): void
    {
        $project = $this->project('Projekt Sever', self::NORTH, 'web');
        putenv(self::CREDENTIAL);
        /** @var MessageBusInterface $bus */
        $bus = self::getContainer()->get('messenger.default_bus');
        /** @var TransportInterface $transport */
        $transport = self::getContainer()->get('messenger.transport.search_console');
        self::assertTrue($this->store->enqueue($project->id, '2026-11-28', '2026-11-29', $bus));

        foreach ($transport->get() as $envelope) {
            try {
                $message = $envelope->getMessage();
                self::assertInstanceOf(CollectSearchConsole::class, $message);
                self::assertSame($project->id, $message->projectId);
                $http = new MockHttpClient([]);
                $this->handler($http)($message);
                self::assertSame(0, $http->getRequestsCount());
                self::assertSame('configuration', $this->store->dashboard($project)['attempt']['outcome']);
            } finally {
                $transport->ack($envelope);
            }

            return;
        }

        self::fail('No Search Console collection was enqueued.');
    }

    public function testCalendarWindowsAcrossDstAndRatesWithNoImpressions(): void
    {
        $period = SearchConsolePeriod::ending(SearchConsolePeriod::parse('2026-11-05'));
        self::assertSame(['2026-10-30', '2026-10-31', '2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05'], $period->days());
        $comparison = SearchConsoleComparison::totals(
            ['clicks' => 1, 'impressions' => 1, 'ctr' => 1.0, 'position' => 1.0],
            ['clicks' => 0, 'impressions' => 0, 'ctr' => 0.0, 'position' => 0.0],
        );
        self::assertSame(1, $comparison['clicks']);
        self::assertSame(1, $comparison['impressions']);
        self::assertNull($comparison['ctr_pp']);
        self::assertNull($comparison['position']);
    }

    /** @param array<string,string> $filters */
    private function project(string $name, string $property, string $type, array $filters = []): Project
    {
        $id = Uuid::v4()->toRfc4122();
        $project = new Project($id, 'search-fixture-'.$id, $name, 'Europe/Prague', true);
        self::getContainer()->get(ProjectRepository::class)->add($project);
        $this->projects[] = $project;
        $this->store->configure($project, $property, self::CREDENTIAL, $type, $filters);

        return $project;
    }

    private function recordingBus(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (CollectSearchConsole $message): Envelope {
            $this->jobs[] = $message;

            return new Envelope($message);
        });

        return $bus;
    }

    private function handler(MockHttpClient $http): CollectSearchConsoleHandler
    {
        $import = new SearchConsoleImport(new SearchConsoleClient($http, $this->clock));

        return new CollectSearchConsoleHandler($this->store, $import, $this->clock, new CredentialVault($this->db, ''));
    }

    private function fixtureClient(
        string $property,
        string $type,
        string $lastFinal,
        string $requestedEnd,
        int $clicks,
        bool $filtered = false,
        ?string $missingScopedDay = null,
        bool $exactEnd = false,
    ): MockHttpClient {
        return new MockHttpClient(static function (string $method, string $url, array $options) use ($property, $type, $lastFinal, $requestedEnd, $clicks, $filtered, $missingScopedDay, $exactEnd): MockResponse {
            self::assertSame('POST', $method);
            if ($url === 'https://oauth2.googleapis.com/token') {
                return new MockResponse('{"access_token":"test-access","token_type":"Bearer","scope":"https://www.googleapis.com/auth/webmasters.readonly"}');
            }

            self::assertSame('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($property).'/searchAnalytics/query', $url);
            $request = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('final', $request['dataState']);
            self::assertSame($type, $request['type']);
            $dimension = $request['dimensions'][0] ?? null;
            $scopeProbe = $dimension === 'date' && $request['endDate'] === $requestedEnd;
            if ($filtered && (!$scopeProbe || $exactEnd)) {
                self::assertSame(
                    [['dimension' => 'country', 'operator' => 'equals', 'expression' => 'CZE'], ['dimension' => 'device', 'operator' => 'equals', 'expression' => 'MOBILE']],
                    $request['dimensionFilterGroups'][0]['filters'],
                );
            } else {
                self::assertArrayNotHasKey('dimensionFilterGroups', $request);
            }

            $current = $request['endDate'] === $lastFinal;
            $rows = match ($dimension) {
                'date' => self::dateRows($request['startDate'], $request['endDate'], $lastFinal, $scopeProbe ? null : $missingScopedDay),
                'page' => [self::row($current ? 10 : 4, ['https://fixture.example/page'])],
                'query' => $current ? [self::row(5, ['pouze v aktuálním výběru'])] : [],
                default => [self::row($current ? $clicks : 0)],
            };
            if ($dimension === 'date' && !$scopeProbe) {
                self::assertSame($lastFinal, $request['endDate']);
            }
            self::assertSame($dimension === 'page' ? 'auto' : 'byProperty', $request['aggregationType']);

            return new MockResponse(json_encode([
                'rows' => $rows,
                'responseAggregationType' => $dimension === 'page' ? 'byPage' : 'byProperty',
            ], JSON_THROW_ON_ERROR));
        });
    }

    /** @return list<array<string,mixed>> */
    private static function dateRows(string $start, string $end, string $lastFinal, ?string $missingDay): array
    {
        $day = SearchConsolePeriod::parse($start);
        $last = min($end, $lastFinal);
        $rows = [];
        while ($day->format('Y-m-d') <= $last) {
            if ($day->format('Y-m-d') !== $missingDay) {
                $rows[] = self::row(4, [$day->format('Y-m-d')]);
            }
            $day = $day->modify('+1 day');
        }

        return $rows;
    }

    /**
     * @param list<string> $keys
     * @return array<string,mixed>
     */
    private static function row(int $clicks, array $keys = []): array
    {
        return ['keys' => $keys, 'clicks' => $clicks, 'impressions' => 500, 'ctr' => $clicks / 500, 'position' => 4.5];
    }
}
