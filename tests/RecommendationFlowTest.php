<?php

declare(strict_types=1);

namespace App\Tests;

use App\Brief\BriefPresentation;
use App\Project\Project;
use App\Project\ProjectRepository;
use App\Recommendation\RecommendationDecision;
use App\Recommendation\RecommendationStore;
use App\Recommendation\RecommendationTracker;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class RecommendationFlowTest extends WebTestCase
{
    private KernelBrowser $browser;
    private Connection $db;
    private MockClock $clock;
    private RecommendationStore $store;
    private RecommendationTracker $tracker;

    /** @var list<Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->db = self::getContainer()->get(Connection::class);
        $this->clock = new MockClock('2026-11-30T08:20:00Z');
        $this->store = new RecommendationStore($this->db, $this->clock);
        $this->tracker = new RecommendationTracker($this->db, $this->store, $this->clock);
    }

    protected function tearDown(): void
    {
        foreach ($this->projects as $project) {
            foreach (['recommendation_event', 'recommendation', 'daily_brief_run', 'operations_snapshot'] as $table) {
                $this->db->delete($table, ['project_id' => $project->id]);
            }
            $this->db->delete('project', ['id' => $project->id]);
        }
        parent::tearDown();
    }

    public function testSameMeasuredProblemDeduplicatesDespiteDifferentWordingAndProjectsStaySeparate(): void
    {
        $north = $this->project('Sever');
        $south = $this->project('Jih');
        $first = $this->snapshot($north, '2026-11-30', 'down');
        $second = $this->snapshot($north, '2026-12-01', 'down');
        $other = $this->snapshot($south, '2026-11-30', 'down');
        $this->brief($north, '2026-11-30', $first, true);
        $this->brief($south, '2026-11-30', $other, true);
        self::assertSame(2, $this->tracker->sync());
        self::assertSame(0, $this->tracker->sync());
        $northItem = $this->store->forProject($north)[0];
        $southItem = $this->store->forProject($south)[0];
        self::assertSame($northItem['subject'], $southItem['subject']);
        self::assertNotSame($northItem['id'], $southItem['id']);
        self::assertNull($this->store->find($south, (int) $northItem['id']));
        self::assertSame([], $this->store->history($south, (int) $northItem['id']));

        $this->brief($north, '2026-12-01', $second, true, 'Přeformulované doporučení bez vlivu na identitu');
        $this->brief($north, '2026-12-02', $second, true);
        self::assertSame(2, $this->tracker->sync());
        self::assertCount(1, $this->store->forProject($north));
        $item = $this->store->forProject($north)[0];
        self::assertSame($northItem['id'], $item['id']);
        self::assertSame($second, (int) $item['snapshot_id']);
        self::assertSame(['observed', 'created'], array_column($this->store->history($north, (int) $item['id']), 'event_type'));
    }

    public function testRejectedIssueStaysClosedUntilProvenRecoveryAndRecurrence(): void
    {
        $project = $this->project('Sever');
        $this->brief($project, '2026-11-30', $this->snapshot($project, '2026-11-30', 'down'), true);
        $this->tracker->sync();
        $item = $this->store->forProject($project)[0];
        $id = (int) $item['id'];
        self::assertSame('updated', $this->store->decide($project, $id, (int) $item['version'], RecommendationDecision::Reject, null, 'Plánovaná výluka', 'admin'));

        $this->brief($project, '2026-12-01', $this->snapshot($project, '2026-12-01', 'down'), true);
        $this->brief($project, '2026-12-02', $this->snapshot($project, '2026-12-02', 'paused'), false);
        $this->brief($project, '2026-12-03', null, false);
        $this->tracker->sync();
        self::assertSame('rejected', $this->store->find($project, $id)['status']);
        self::assertSame('active', $this->store->find($project, $id)['condition']);
        self::assertSame(1, (int) $this->store->find($project, $id)['episode']);

        $this->brief($project, '2026-12-04', $this->snapshot($project, '2026-12-04', 'up'), false);
        $this->tracker->sync();
        self::assertSame('cleared', $this->store->find($project, $id)['condition']);
        self::assertSame('rejected', $this->store->find($project, $id)['status']);
        $this->brief($project, '2026-12-05', $this->snapshot($project, '2026-12-05', 'down'), false);
        $this->tracker->sync();

        $row = $this->store->find($project, $id);
        self::assertSame('new', $row['status']);
        self::assertSame(2, (int) $row['episode']);
        $history = $this->store->history($project, $id);
        self::assertSame(['returned', 'cleared', 'observed', 'rejected', 'created'], array_column($history, 'event_type'));
        self::assertSame('Plánovaná výluka', $history[3]['reason']);
        self::assertSame('admin', $history[3]['actor']);
    }

    public function testSnoozeNeedsFutureDateAndNewEvidenceBeforeResuming(): void
    {
        $project = $this->project('Sever');
        $first = $this->snapshot($project, '2026-11-30', 'down');
        $this->brief($project, '2026-11-30', $first, true);
        $this->tracker->sync();
        $item = $this->store->forProject($project)[0];
        $id = (int) $item['id'];
        $version = (int) $item['version'];
        self::assertSame('invalid', $this->store->decide($project, $id, $version, RecommendationDecision::Defer, '2026-11-30', null, 'admin'));
        self::assertSame('invalid', $this->store->decide($project, $id, $version, RecommendationDecision::Defer, '2026-12-34', null, 'admin'));
        self::assertSame('updated', $this->store->decide($project, $id, $version, RecommendationDecision::Defer, '2026-12-03', 'Po odstávce', 'admin'));

        $next = $this->snapshot($project, '2026-12-01', 'down');
        $this->brief($project, '2026-12-01', $next, true);
        $this->brief($project, '2026-12-03', $next, true);
        $this->tracker->sync();
        self::assertSame('deferred', $this->store->find($project, $id)['status']);
        self::assertSame('2026-12-03', $this->store->find($project, $id)['deferred_until']);

        $this->brief($project, '2026-12-04', $this->snapshot($project, '2026-12-04', 'down'), false);
        $this->tracker->sync();
        $row = $this->store->find($project, $id);
        self::assertSame('new', $row['status']);
        self::assertNull($row['deferred_until']);
        self::assertSame(1, (int) $row['episode']);
        self::assertSame('resumed', $this->store->history($project, $id)[0]['event_type']);
    }

    public function testLateOlderReportDoesNotCreateOrReopenTask(): void
    {
        $project = $this->project('Sever');
        $this->brief($project, '2026-12-02', $this->snapshot($project, '2026-12-02', 'up'), false);
        self::assertSame(1, $this->tracker->sync());
        $this->brief($project, '2026-12-01', $this->snapshot($project, '2026-12-01', 'down'), true);
        self::assertSame(1, $this->tracker->sync());
        self::assertSame([], $this->store->forProject($project));
    }

    public function testQueuedRecoveryIsProcessedBeforeALaterOutage(): void
    {
        $project = $this->project('Sever');
        $this->brief($project, '2026-11-30', $this->snapshot($project, '2026-11-30', 'down'), true);
        self::assertSame(1, $this->tracker->sync());
        $item = $this->store->forProject($project)[0];
        $id = (int) $item['id'];
        self::assertSame('updated', $this->store->decide($project, $id, (int) $item['version'], RecommendationDecision::Reject, null, null, 'admin'));

        $this->brief($project, '2026-12-01', $this->snapshot($project, '2026-12-01', 'up'), false);
        $recovery = ['project_id' => $project->id, 'local_date' => '2026-12-01'];
        $this->db->update('daily_brief_run', ['status' => 'queued'], $recovery);
        $this->brief($project, '2026-12-02', $this->snapshot($project, '2026-12-02', 'down'), false);
        self::assertSame(0, $this->tracker->sync());

        $this->db->update('daily_brief_run', ['status' => 'fallback'], $recovery);
        self::assertSame(2, $this->tracker->sync());
        self::assertSame('new', $this->store->find($project, $id)['status']);
        self::assertSame(['returned', 'cleared', 'rejected', 'created'], array_column($this->store->history($project, $id), 'event_type'));
    }

    public function testSameTimeCorrectionUpdatesEvidenceWithoutArmingRecurrence(): void
    {
        $project = $this->project('Sever');
        $original = $this->snapshot($project, '2026-11-30', 'down');
        $this->brief($project, '2026-11-30', $original, true);
        $this->tracker->sync();
        $item = $this->store->forProject($project)[0];
        $id = (int) $item['id'];
        self::assertSame('updated', $this->store->decide($project, $id, (int) $item['version'], RecommendationDecision::Reject, null, null, 'admin'));

        $corrected = $this->snapshot($project, '2026-11-30', 'up');
        $this->brief($project, '2026-12-01', $corrected, false);
        $this->tracker->sync();
        $row = $this->store->find($project, $id);
        self::assertSame('rejected', $row['status']);
        self::assertSame('cleared', $row['condition']);
        self::assertSame($corrected, (int) $row['snapshot_id']);

        $this->brief($project, '2026-12-02', $this->snapshot($project, '2026-12-02', 'down'), true);
        $this->tracker->sync();
        $row = $this->store->find($project, $id);
        self::assertSame('rejected', $row['status']);
        self::assertSame(1, (int) $row['episode']);
        $history = $this->store->history($project, $id);
        self::assertSame(['observed', 'revised', 'rejected', 'created'], array_column($history, 'event_type'));
        self::assertSame($original, (int) $history[2]['snapshot_id']);
    }

    public function testAddingHealthyMonitorPreservesTheDecisionForAnExistingOutage(): void
    {
        $project = $this->project('Sever');
        $this->brief($project, '2026-11-30', $this->snapshot($project, '2026-11-30', 'down'), true);
        $this->tracker->sync();
        $item = $this->store->forProject($project)[0];
        $id = (int) $item['id'];
        self::assertSame('updated', $this->store->decide($project, $id, (int) $item['version'], RecommendationDecision::Reject, null, null, 'admin'));

        $expanded = $this->snapshot($project, '2026-12-01', 'down', addHealthyMonitor: true);
        $this->brief($project, '2026-12-01', $expanded, true);
        $this->tracker->sync();
        self::assertCount(1, $this->store->forProject($project));
        $row = $this->store->find($project, $id);
        self::assertSame('rejected', $row['status']);
        self::assertSame($expanded, (int) $row['snapshot_id']);
        self::assertSame(['observed', 'rejected', 'created'], array_column($this->store->history($project, $id), 'event_type'));
    }

    public function testTwoConnectionsSerializeSynchronizationForTheSameProject(): void
    {
        $project = $this->project('Sever');
        $this->brief($project, '2026-11-30', $this->snapshot($project, '2026-11-30', 'down'), true);
        $other = DriverManager::getConnection($this->db->getParams());
        $other->beginTransaction();
        $other->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 3))', [$project->id]);
        $this->db->executeStatement("SET lock_timeout TO '100ms'");
        try {
            $this->tracker->sync();
            self::fail('The other project synchronization held the lock.');
        } catch (DriverException $failure) {
            self::assertSame('55P03', $failure->getSQLState());
        } finally {
            $other->rollBack();
            $this->db->executeStatement('RESET lock_timeout');
        }

        $winner = new RecommendationTracker($other, new RecommendationStore($other, $this->clock), $this->clock);
        self::assertSame(1, $winner->sync());
        self::assertSame(0, $this->tracker->sync());
        self::assertCount(1, $this->store->forProject($project));
        $item = $this->store->forProject($project)[0];
        self::assertSame(['created'], array_column($this->store->history($project, (int) $item['id']), 'event_type'));
    }

    public function testHttpDecisionsRequireLoginCorrectProjectTokenAndCurrentVersion(): void
    {
        $north = $this->project('Sever');
        $south = $this->project('Jih');
        $this->brief($north, '2026-11-30', $this->snapshot($north, '2026-11-30', 'down'), true);
        $this->tracker->sync();
        $id = (int) $this->store->forProject($north)[0]['id'];
        $path = sprintf('/projects/%s/recommendations/%d', $north->slug, $id);

        $this->browser->request('POST', $path.'/decision', ['decision' => 'accept', 'version' => 1]);
        self::assertResponseRedirects('/login');
        $this->browser->request('GET', $path);
        $this->browser->followRedirect();
        $this->browser->submitForm('Přihlásit se', ['_username' => 'admin', '_password' => 'local-test-password']);
        $page = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        $token = (string) $page->filter('input[name="_token"]')->first()->attr('value');

        $this->browser->request('GET', sprintf('/projects/%s/recommendations/%d', $south->slug, $id));
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('POST', sprintf('/projects/%s/recommendations/%d/decision', $south->slug, $id), ['_token' => $token, 'version' => 1, 'decision' => 'accept']);
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('POST', $path.'/decision', ['_token' => 'invalid', 'version' => 1, 'decision' => 'accept']);
        self::assertResponseStatusCodeSame(403);
        foreach ([
            ['decision' => 'defer', 'deferred_until' => "2026-12-01\0"],
            ['decision' => 'accept', 'reason' => "důvod\0"],
        ] as $invalidDecision) {
            $this->browser->request('POST', $path.'/decision', $invalidDecision + ['_token' => $token, 'version' => 1]);
            self::assertResponseRedirects($path, 303);
        }
        self::assertSame('new', $this->store->find($north, $id)['status']);

        $this->browser->request('GET', $path);
        $this->browser->submitForm('Přijmout', ['reason' => 'Prošetřím výpadek.']);
        self::assertResponseRedirects($path, 303);
        self::assertSame('accepted', $this->store->find($north, $id)['status']);

        $this->browser->request('POST', $path.'/decision', ['_token' => $token, 'version' => 1, 'decision' => 'reject']);
        self::assertResponseRedirects($path, 303);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('main', 'mezitím změnilo');

        $this->browser->submitForm('Označit za dokončené', ['reason' => 'Kontrola hotová.']);
        self::assertResponseRedirects($path, 303);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('main', 'Kontrola hotová.');
        $row = $this->store->find($north, $id);
        self::assertSame('done', $row['status']);
        self::assertSame('active', $row['condition']);
        self::assertSame(['done', 'accepted', 'created'], array_column($this->store->history($north, $id), 'event_type'));

        $this->browser->request('GET', '/projects/'.$north->slug.'/history');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[aria-labelledby="decision-history-title"]', 'Dokončeno');
        self::assertSelectorExists('[aria-labelledby="decision-history-title"] a[href="'.$path.'#recommendation-history-title"]');
        $this->browser->request('GET', '/projects/'.$south->slug.'/history');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[aria-labelledby="decision-history-title"]', 'Zatím žádné rozhodnutí.');
        self::assertSelectorNotExists('[aria-labelledby="decision-history-title"] a');
    }

    private function project(string $name): Project
    {
        $id = Uuid::v4()->toRfc4122();
        $project = new Project($id, 'recommendation-fixture-'.$id, $name, 'Europe/Prague', false);
        self::getContainer()->get(ProjectRepository::class)->add($project);
        $this->projects[] = $project;

        return $project;
    }

    private function snapshot(Project $project, string $date, string $status, bool $addHealthyMonitor = false): int
    {
        $monitors = [['id' => '11', 'name' => 'Fixture', 'status' => $status, 'checked_at' => $date.'T06:59:00Z']];
        if ($addHealthyMonitor) {
            $monitors[] = ['id' => '12', 'name' => 'Fixture B', 'status' => 'up', 'checked_at' => $date.'T06:59:00Z'];
        }

        return (int) $this->db->fetchOne(
            <<<'SQL'
                INSERT INTO operations_snapshot (project_id, generation, window_start, window_end, source_timezone,
                    imported_at, schema_version, digest, payload)
                VALUES (?, ?, ?::timestamptz - interval '6 days', ?, 'UTC', ?, 1, ?, ?) RETURNING id
                SQL,
            [
                $project->id, Uuid::v4()->toRfc4122(), $date.'T07:00:00Z', $date.'T07:00:00Z', $date.'T07:01:00Z',
                hash('sha256', json_encode($monitors, JSON_THROW_ON_ERROR)),
                json_encode([
                    'monitors' => $monitors,
                    'incidents' => [],
                ], JSON_THROW_ON_ERROR),
            ],
        );
    }

    private function brief(Project $project, string $date, ?int $snapshotId, bool $approved, ?string $text = null): void
    {
        $finding = [
            'ref' => 'operations:'.$snapshotId.':monitors_down',
            'kind' => 'monitors_down',
            'source' => 'operations',
            'snapshot_id' => $snapshotId,
            'period' => ['imported_at' => $date.'T07:01:00Z'],
            'values' => ['count' => 1, 'monitors' => 1],
        ];
        $input = ['report_date' => $date, 'project_timezone' => $project->timezone, 'findings' => $snapshotId === null ? [] : [$finding], 'gaps' => []];
        $presentation = new BriefPresentation();
        $result = $approved ? $presentation->validate(json_encode([
            'observations' => [],
            'hypotheses' => [],
            'recommendations' => [['ref' => $finding['ref'], 'template' => 'check_monitors']],
        ], JSON_THROW_ON_ERROR), $input) : $presentation->fallback($input);
        self::assertNotNull($result);
        if ($text !== null) {
            $result['recommendations'][0]['text'] = $text;
        }

        $this->db->insert('daily_brief_run', [
            'project_id' => $project->id, 'local_date' => $date, 'project_timezone' => $project->timezone,
            'cutoff_at' => $date.'T08:10:00+01:00', 'status' => $approved ? 'ai' : 'fallback',
            'reason' => $approved ? null : 'disabled', 'ops_snapshot_id' => $snapshotId, 'input_version' => 1,
            'input_digest' => hash('sha256', $date), 'model_input' => json_encode($input, JSON_THROW_ON_ERROR),
            'presentation' => json_encode($result, JSON_THROW_ON_ERROR), 'prompt_version' => '1',
        ]);
    }
}
