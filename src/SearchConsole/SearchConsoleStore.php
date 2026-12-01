<?php

declare(strict_types=1);

namespace App\SearchConsole;

use App\Project\Project;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/** @phpstan-import-type Payload from SearchConsoleImport */
final class SearchConsoleStore
{
    private const int SCHEMA_VERSION = 1;

    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @param array<string,string> $filters */
    public function configure(Project $project, string $property, string $credentialEnv, string $type, array $filters): void
    {
        $this->db->transactional(function () use ($project, $property, $credentialEnv, $type, $filters): void {
            $this->lockConfiguration($project->id);
            $this->db->executeStatement(
                <<<'SQL'
                    INSERT INTO search_console_connection AS old
                        (project_id, generation, property, credential_env, search_type, filters)
                    VALUES (?, ?, ?, ?, ?, ?)
                    ON CONFLICT (project_id) DO UPDATE SET
                        generation = EXCLUDED.generation,
                        property = EXCLUDED.property,
                        credential_env = EXCLUDED.credential_env,
                        search_type = EXCLUDED.search_type,
                        filters = EXCLUDED.filters
                    WHERE (old.property, old.credential_env, old.search_type, old.filters) IS DISTINCT FROM
                        (EXCLUDED.property, EXCLUDED.credential_env, EXCLUDED.search_type, EXCLUDED.filters)
                    SQL,
                [
                    $project->id, Uuid::v4()->toRfc4122(), $property, $credentialEnv, $type,
                    json_encode((object) $filters, JSON_THROW_ON_ERROR),
                ],
            );
        });
    }

    public function lockConfiguration(string $projectId): void
    {
        $this->db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 2))', [$projectId]);
    }

    /** @return list<string> */
    public function connectedProjectIds(): array
    {
        return $this->db->fetchFirstColumn('SELECT project_id FROM search_console_connection ORDER BY project_id');
    }

    /** @return array{generation:string,property:string,credential_env:string,search_type:string,filters:string}|false */
    public function connection(string $projectId): array|false
    {
        return $this->db->fetchAssociative(
            'SELECT generation, property, credential_env, search_type, filters FROM search_console_connection WHERE project_id = ?',
            [$projectId],
        );
    }

    public function enqueue(string $projectId, string $end, ?string $scheduledDay, MessageBusInterface $bus): bool
    {
        return $this->db->transactional(function () use ($projectId, $end, $scheduledDay, $bus): bool {
            $configuration = $this->connection($projectId);
            if ($configuration === false || $this->isDeferred($projectId, $configuration['generation'])) {
                return false;
            }

            $id = $this->db->fetchOne(
                <<<'SQL'
                    INSERT INTO search_console_run (project_id, generation, requested_end, scheduled_day)
                    VALUES (?, ?, ?, ?)
                    ON CONFLICT (project_id, generation, scheduled_day) DO NOTHING
                    RETURNING id
                    SQL,
                [$projectId, $configuration['generation'], $end, $scheduledDay],
            );

            if ($id === false) {
                return false;
            }

            $bus->dispatch(new CollectSearchConsole($projectId, (int) $id));

            return true;
        });
    }

    public function tryLock(string $projectId): bool
    {
        return (bool) $this->db->fetchOne('SELECT pg_try_advisory_lock(hashtextextended(?, 2))', [$projectId]);
    }

    public function unlock(string $projectId): void
    {
        $this->db->executeQuery('SELECT pg_advisory_unlock(hashtextextended(?, 2))', [$projectId]);
    }

    /** @return array{generation:string,requested_end:string,scheduled_day:?string}|false */
    public function pending(CollectSearchConsole $message): array|false
    {
        return $this->db->fetchAssociative(
            'SELECT generation, requested_end, scheduled_day FROM search_console_run WHERE project_id = ? AND id = ? AND outcome = \'queued\'',
            [$message->projectId, $message->runId],
        );
    }

    public function start(CollectSearchConsole $message): void
    {
        $this->db->update('search_console_run', [
            'started_at' => $this->timestamp(),
        ], $this->queued($message));
    }

    public function fail(CollectSearchConsole $message, string $outcome, ?\DateTimeImmutable $retryAt = null): void
    {
        $this->db->update('search_console_run', [
            'outcome' => $outcome,
            'finished_at' => $this->timestamp(),
            'retry_at' => $retryAt?->format(DATE_ATOM),
        ], $this->queued($message));
    }

    public function isDeferred(string $projectId, string $generation): bool
    {
        $attempt = $this->lastAttempt($projectId, $generation);

        return isset($attempt['retry_at']) && new \DateTimeImmutable($attempt['retry_at']) > $this->clock->now();
    }

    /**
     * @param array{generation:string,property:string,credential_env:string,search_type:string,filters:string} $configuration
     * @param Payload $payload
     */
    public function save(
        CollectSearchConsole $message,
        array $configuration,
        SearchConsolePeriod $current,
        SearchConsolePeriod $previous,
        array $payload,
    ): void {
        $this->db->transactional(function () use ($message, $configuration, $current, $previous, $payload): void {
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $outcome = $payload['comparison'] === null ? 'incomplete' : 'success';
            $finished = $this->timestamp();
            $identity = [
                'project' => $message->projectId,
                'generation' => $configuration['generation'],
                'current_end' => $current->end,
                'version' => self::SCHEMA_VERSION,
                'digest' => hash('sha256', $json),
            ];
            $id = $this->db->fetchOne(
                <<<'SQL'
                    INSERT INTO search_console_snapshot (
                        project_id, generation, property, search_type, filters, source_timezone,
                        current_start, current_end, previous_start, previous_end, outcome,
                        imported_at, schema_version, digest, payload
                    ) VALUES (
                        :project, :generation, :property, :search_type, :filters, :source_timezone,
                        :current_start, :current_end, :previous_start, :previous_end, :outcome,
                        :imported_at, :version, :digest, :payload
                    )
                    ON CONFLICT (project_id, generation, current_end, schema_version, digest) DO NOTHING
                    RETURNING id
                    SQL,
                $identity + [
                    'property' => $configuration['property'],
                    'search_type' => $configuration['search_type'],
                    'filters' => $configuration['filters'],
                    'source_timezone' => SearchConsolePeriod::TIMEZONE,
                    'current_start' => $current->start,
                    'previous_start' => $previous->start,
                    'previous_end' => $previous->end,
                    'outcome' => $outcome,
                    'imported_at' => $finished,
                    'payload' => $json,
                ],
            );

            if ($id === false) {
                $id = $this->db->fetchOne(
                    <<<'SQL'
                        SELECT id FROM search_console_snapshot WHERE project_id = :project AND generation = :generation
                            AND current_end = :current_end AND schema_version = :version AND digest = :digest
                        SQL,
                    $identity,
                );
            }
            if ($id === false) {
                throw new \LogicException('Search Console evidence was not persisted.');
            }

            $this->db->update('search_console_run', [
                'outcome' => $outcome,
                'finished_at' => $finished,
                'snapshot_id' => (int) $id,
            ], $this->queued($message));
        });
    }

    /** @return array<string,mixed> */
    public function dashboard(Project $project): array
    {
        $configuration = $this->connection($project->id);
        if ($configuration === false) {
            return ['configured' => false, 'attempt' => null, 'comparison_attempt' => null, 'last_success_at' => null, 'snapshot' => null, 'history' => [], 'stale' => false];
        }

        $scope = [$project->id, $configuration['generation']];
        $attempt = $this->lastAttempt(...$scope);
        $row = $this->db->fetchAssociative(
            <<<'SQL'
                SELECT s.* FROM search_console_run r INNER JOIN search_console_snapshot s
                    ON s.project_id = r.project_id AND s.id = r.snapshot_id
                WHERE r.project_id = ? AND r.generation = ?
                ORDER BY (r.outcome = 'success') DESC, s.current_end DESC, r.id DESC
                LIMIT 1
                SQL,
            $scope,
        );
        $comparisonAttempt = $row === false
            ? false
            : $this->comparisonAttempt($project->id, $configuration['generation'], $row['current_end']);
        $lastSuccess = $this->db->fetchOne(
            <<<'SQL'
                SELECT finished_at FROM search_console_run
                WHERE project_id = ? AND generation = ? AND outcome = 'success'
                ORDER BY finished_at DESC LIMIT 1
                SQL,
            $scope,
        );
        $history = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT id, current_end, imported_at, outcome FROM search_console_snapshot
                WHERE project_id = ? ORDER BY id DESC LIMIT 15
                SQL,
            [$project->id],
        );

        return [
            'configured' => true,
            'attempt' => $attempt === false ? null : $attempt,
            'comparison_attempt' => $comparisonAttempt === false ? null : $comparisonAttempt,
            'last_success_at' => $lastSuccess === false ? null : $lastSuccess,
            'snapshot' => $row === false ? null : $this->decode($row),
            'history' => $history,
            'stale' => $row !== false && $row['current_end']
                < SearchConsolePeriod::sourceDate($this->clock->now())->modify('-5 days')->format('Y-m-d'),
        ];
    }

    /** @return array<string,mixed>|null */
    public function evidence(Project $project, int $id): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM search_console_snapshot WHERE project_id = ? AND id = ?',
            [$project->id, $id],
        );

        return $row === false ? null : $this->decode($row);
    }

    /** @return array{outcome:string,finished_at:string,retry_at:?string,requested_end:string,scheduled_day:?string}|false */
    private function lastAttempt(string $projectId, string $generation): array|false
    {
        return $this->db->fetchAssociative(
            <<<'SQL'
                SELECT outcome, finished_at, retry_at, requested_end, scheduled_day FROM search_console_run
                WHERE project_id = ? AND generation = ? AND outcome NOT IN ('queued', 'superseded')
                ORDER BY finished_at DESC, id DESC LIMIT 1
                SQL,
            [$projectId, $generation],
        );
    }

    /** @return array{outcome:string,period_end:string}|false */
    private function comparisonAttempt(string $projectId, string $generation, string $comparisonEnd): array|false
    {
        // The requested end is only a probe ceiling when a measured snapshot exists.
        return $this->db->fetchAssociative(
            <<<'SQL'
                SELECT r.outcome, COALESCE(s.current_end, r.requested_end) AS period_end
                FROM search_console_run r
                LEFT JOIN search_console_snapshot s ON s.project_id = r.project_id AND s.id = r.snapshot_id
                WHERE r.project_id = ? AND r.generation = ? AND r.outcome NOT IN ('queued', 'superseded')
                    AND COALESCE(s.current_end, r.requested_end) >= ?
                ORDER BY period_end DESC, r.finished_at DESC, r.id DESC LIMIT 1
                SQL,
            [$projectId, $generation, $comparisonEnd],
        );
    }

    /** @return array{project_id:string,id:int,outcome:string} */
    private function queued(CollectSearchConsole $message): array
    {
        return ['project_id' => $message->projectId, 'id' => $message->runId, 'outcome' => 'queued'];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function decode(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['filters'] = json_decode($row['filters'], true, flags: JSON_THROW_ON_ERROR);
        $row['payload'] = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);

        return $row;
    }

    private function timestamp(): string
    {
        return $this->clock->now()->format('Y-m-d\TH:i:s.uP');
    }
}
