<?php

declare(strict_types=1);

namespace App\Operations;

use App\Project\Project;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

final class OperationsStore
{
    private const int SCHEMA_VERSION = 1;
    private const int RULES_VERSION = 1;

    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @param non-empty-list<string> $monitorIds */
    public function configure(Project $project, array $monitorIds, string $tokenEnv): void
    {
        $this->db->transactional(function () use ($project, $monitorIds, $tokenEnv): void {
            $this->lockConfiguration($project->id);
            $this->db->executeStatement(
                <<<'SQL'
                    INSERT INTO better_stack_connection AS current
                        (project_id, generation, monitor_ids, token_env, configured_at)
                    VALUES (:project, :generation, :ids, :token, :configured)
                    ON CONFLICT (project_id) DO UPDATE SET
                        generation = EXCLUDED.generation, monitor_ids = EXCLUDED.monitor_ids,
                        token_env = EXCLUDED.token_env, configured_at = EXCLUDED.configured_at
                    WHERE (current.monitor_ids, current.token_env) IS DISTINCT FROM
                        (EXCLUDED.monitor_ids, EXCLUDED.token_env)
                    SQL,
                [
                    'project' => $project->id,
                    'generation' => Uuid::v4()->toRfc4122(),
                    'ids' => json_encode($monitorIds, JSON_THROW_ON_ERROR),
                    'token' => $tokenEnv,
                    'configured' => self::timestamp($this->clock->now()),
                ],
            );
        });
    }

    /** @return list<array{id: string, slug: string, name: string, timezone: string, is_demo: mixed}> */
    public function connectedProjects(): array
    {
        // This query enumerates projects for scheduling, with one project ID per job.
        return $this->db->fetchAllAssociative(
            'SELECT p.id, p.slug, p.name, p.timezone, p.is_demo FROM project p'
            .' INNER JOIN better_stack_connection c ON c.project_id = p.id ORDER BY p.id',
        );
    }

    /** @return array{generation: string, monitor_ids: string, token_env: string, configured_at: string}|false */
    public function configuration(string $projectId): array|false
    {
        return $this->db->fetchAssociative(
            'SELECT generation, monitor_ids, token_env, configured_at FROM better_stack_connection WHERE project_id = ?',
            [$projectId],
        );
    }

    public function enqueue(Project $project, \DateTimeImmutable $slot, MessageBusInterface $bus): bool
    {
        return $this->db->transactional(function () use ($project, $slot, $bus): bool {
            $configuration = $this->configuration($project->id);
            if ($configuration === false) {
                return false;
            }

            $attempt = $this->lastAttempt($project->id, $configuration['generation']);
            if (isset($attempt['retry_at']) && new \DateTimeImmutable($attempt['retry_at']) > $this->clock->now()) {
                return false;
            }

            $id = $this->db->fetchOne(
                <<<'SQL'
                    INSERT INTO operations_run (project_id, generation, scheduled_at)
                    VALUES (?, ?, ?)
                    ON CONFLICT (project_id, generation, scheduled_at) DO NOTHING
                    RETURNING id
                    SQL,
                [$project->id, $configuration['generation'], self::timestamp($slot)],
            );

            if ($id === false) {
                return false;
            }

            $bus->dispatch(new CollectOperations($project->id, (int) $id));

            return true;
        });
    }

    public function tryLock(string $projectId): bool
    {
        return (bool) $this->db->fetchOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0))', [$projectId]);
    }

    public function unlock(string $projectId): void
    {
        $this->db->executeQuery('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$projectId]);
    }

    /** @return array{generation: string, scheduled_at: string, started_at: ?string, window_start: ?string, window_end: ?string}|false */
    public function pendingRun(CollectOperations $message): array|false
    {
        return $this->db->fetchAssociative(
            <<<'SQL'
                SELECT generation, scheduled_at, started_at, window_start, window_end
                FROM operations_run WHERE project_id = ? AND id = ? AND outcome = 'queued'
                SQL,
            [$message->projectId, $message->runId],
        );
    }

    public function markStarted(
        CollectOperations $message,
        \DateTimeImmutable $at,
        \DateTimeImmutable $from,
        \DateTimeImmutable $through,
    ): void {
        $this->db->update('operations_run', [
            'started_at' => self::timestamp($at),
            'window_start' => self::timestamp($from),
            'window_end' => self::timestamp($through),
        ], ['project_id' => $message->projectId, 'id' => $message->runId, 'outcome' => 'queued']);
    }

    public function stopRun(
        CollectOperations $message,
        string $outcome,
        ?\DateTimeImmutable $retryAt = null,
    ): void {
        $this->db->update('operations_run', [
            'outcome' => $outcome,
            'finished_at' => self::timestamp($this->clock->now()),
            'retry_at' => $retryAt === null ? null : self::timestamp($retryAt),
        ], ['project_id' => $message->projectId, 'id' => $message->runId, 'outcome' => 'queued']);
    }

    /** @param array{monitors: list<array{id:string,name:string,status:string,checked_at:?string}>, incidents: list<array{id:string,monitor_id:string,status:string,started_at:string,resolved_at:?string}>} $payload */
    public function saveSuccess(
        CollectOperations $message,
        string $generation,
        \DateTimeImmutable $from,
        \DateTimeImmutable $through,
        array $payload,
    ): void {
        $this->db->transactional(function () use ($message, $generation, $from, $through, $payload): void {
            // The encoding is deterministic for normalized lists sorted by the provider.
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            $identity = [
                'project' => $message->projectId,
                'generation' => $generation,
                'from' => self::timestamp($from),
                'through' => self::timestamp($through),
                'version' => self::SCHEMA_VERSION,
                'digest' => hash('sha256', $json),
            ];
            $finished = self::timestamp($this->clock->now());
            $id = $this->db->fetchOne(
                <<<'SQL'
                    INSERT INTO operations_snapshot
                        (project_id, generation, window_start, window_end, schema_version, digest, source_timezone, imported_at, payload)
                    VALUES (:project, :generation, :from, :through, :version, :digest, 'UTC', :imported, :payload)
                    ON CONFLICT (project_id, generation, window_start, window_end, schema_version, digest) DO NOTHING
                    RETURNING id
                    SQL,
                $identity + ['imported' => $finished, 'payload' => $json],
            );
            if ($id === false) {
                $id = $this->db->fetchOne(
                    <<<'SQL'
                        SELECT id FROM operations_snapshot
                        WHERE project_id = :project AND generation = :generation AND window_start = :from
                            AND window_end = :through AND schema_version = :version AND digest = :digest
                        SQL,
                    $identity,
                );
            }
            if ($id === false) {
                throw new \LogicException('The evidence snapshot was not persisted.');
            }
            $this->db->update('operations_run', [
                'outcome' => 'success',
                'finished_at' => $finished,
                'snapshot_id' => (int) $id,
            ], ['project_id' => $message->projectId, 'id' => $message->runId, 'outcome' => 'queued']);
        });
    }

    /** @return array{outcome:string,scheduled_at:string,finished_at:string,retry_at:?string}|false */
    public function lastAttempt(string $projectId, string $generation, ?\DateTimeImmutable $cutoff = null): array|false
    {
        $sql = <<<'SQL'
            SELECT outcome, scheduled_at, finished_at, retry_at FROM operations_run
            WHERE project_id = ? AND generation = ? AND outcome NOT IN ('queued', 'superseded')
            SQL;
        $parameters = [$projectId, $generation];
        if ($cutoff !== null) {
            $sql .= ' AND finished_at <= ?';
            $parameters[] = self::timestamp($cutoff);
        }

        return $this->db->fetchAssociative($sql.' ORDER BY scheduled_at DESC LIMIT 1', $parameters);
    }

    /** @return array<string, mixed>|null */
    public function latestSuccess(string $projectId, string $generation, \DateTimeImmutable $cutoff): ?array
    {
        $row = $this->db->fetchAssociative(
            <<<'SQL'
                SELECT s.*, r.finished_at AS last_success_at, r.scheduled_at
                FROM operations_run r INNER JOIN operations_snapshot s
                    ON s.project_id = r.project_id AND s.id = r.snapshot_id
                WHERE r.project_id = ? AND r.generation = ? AND r.outcome = 'success' AND r.finished_at <= ?
                ORDER BY r.scheduled_at DESC LIMIT 1
                SQL,
            [$projectId, $generation, self::timestamp($cutoff)],
        );

        return $row === false ? null : $this->decodeSnapshot($row);
    }

    /** @return array<string, mixed>|null */
    public function evidence(Project $project, int $snapshotId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM operations_snapshot WHERE project_id = ? AND id = ?',
            [$project->id, $snapshotId],
            [ParameterType::STRING, ParameterType::INTEGER],
        );

        return $row === false ? null : $this->decodeSnapshot($row);
    }

    /** @return array<string, mixed> */
    public function dashboard(Project $project): array
    {
        $now = $this->clock->now();
        $configuration = $this->configuration($project->id);
        $attempt = $configuration === false ? false : $this->lastAttempt($project->id, $configuration['generation']);
        $snapshot = $configuration === false ? null : $this->latestSuccess($project->id, $configuration['generation'], $now);
        $lastSuccess = $snapshot['last_success_at'] ?? null;
        $briefs = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT local_date, timezone, revision, outcome, snapshot_id, observations
                FROM operations_brief WHERE project_id = ? ORDER BY local_date DESC, revision DESC LIMIT 15
                SQL,
            [$project->id],
        );
        foreach ($briefs as &$brief) {
            $brief['observations'] = json_decode($brief['observations'], true, flags: JSON_THROW_ON_ERROR);
            $brief['revision'] = (int) $brief['revision'];
            $brief['snapshot_id'] = $brief['snapshot_id'] === null ? null : (int) $brief['snapshot_id'];
        }
        unset($brief);

        $freshSince = $now->modify('-15 minutes');
        $stale = $snapshot !== null && new \DateTimeImmutable($snapshot['window_end']) < $freshSince;
        $availability = $snapshot !== null && !$stale && ($attempt['outcome'] ?? null) === 'success'
            ? self::monitorAvailability($snapshot, $freshSince)
            : null;

        return [
            'configured' => $configuration !== false,
            'attempt' => $attempt === false ? null : $attempt,
            'monitor_availability' => $availability,
            'snapshot' => $snapshot,
            'last_success_at' => $lastSuccess,
            'briefs' => $briefs,
            'stale' => $stale,
        ];
    }

    /**
     * @param array<string,mixed> $snapshot
     * @return array{up:int,total:int}|null
     */
    private static function monitorAvailability(array $snapshot, \DateTimeImmutable $freshSince): ?array
    {
        $importedAt = new \DateTimeImmutable($snapshot['imported_at']);
        $monitors = $snapshot['payload']['monitors'];
        $up = 0;
        foreach ($monitors as $monitor) {
            if (MonitorCheck::verifiedAt($monitor['status'], $monitor['checked_at'] ?? null, $freshSince, $importedAt) === null) {
                return null;
            }
            $up += (int) ($monitor['status'] === 'up');
        }

        return $monitors === [] ? null : ['up' => $up, 'total' => count($monitors)];
    }

    /**
     * @param callable(): ?array{outcome:string, snapshot_id:?int, observations:list<string>} $generate
     */
    public function saveBrief(Project $project, string $localDate, bool $revise, callable $generate): bool
    {
        return $this->db->transactional(function () use ($project, $localDate, $revise, $generate): bool {
            // Brief revisions serialize together without waiting for HTTP collection.
            $this->db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 1))', [$project->id]);
            $previous = $this->db->fetchAssociative(
                'SELECT revision, outcome, snapshot_id, observations FROM operations_brief'
                .' WHERE project_id = ? AND local_date = ? ORDER BY revision DESC LIMIT 1',
                [$project->id, $localDate],
            );

            if (($previous !== false && !$revise) || ($previous === false && $revise)) {
                return false;
            }

            $brief = $generate();
            if ($brief === null) {
                return false;
            }

            if ($previous !== false
                && $previous['outcome'] === $brief['outcome']
                && ($previous['snapshot_id'] === null ? null : (int) $previous['snapshot_id']) === $brief['snapshot_id']
                && json_decode($previous['observations'], true, flags: JSON_THROW_ON_ERROR) === $brief['observations']
            ) {
                return false;
            }

            $this->db->insert('operations_brief', [
                'project_id' => $project->id,
                'local_date' => $localDate,
                'timezone' => $project->timezone,
                'revision' => (int) ($previous['revision'] ?? 0) + 1,
                'generated_at' => self::timestamp($this->clock->now()),
                'rules_version' => self::RULES_VERSION,
                'outcome' => $brief['outcome'],
                'snapshot_id' => $brief['snapshot_id'],
                'observations' => json_encode($brief['observations'], JSON_THROW_ON_ERROR),
            ]);

            return true;
        });
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeSnapshot(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['payload'] = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);

        return $row;
    }

    public function lockConfiguration(string $projectId): void
    {
        $this->db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$projectId]);
    }

    private static function timestamp(\DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d\TH:i:s.uP');
    }
}
