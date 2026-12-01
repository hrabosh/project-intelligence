<?php

declare(strict_types=1);

namespace App\Ga4;

use App\Project\Project;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/** @phpstan-import-type Payload from Ga4Client */
final class Ga4Store
{
    private const int SCHEMA_VERSION = 1;

    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @param list<string> $events */
    public function configure(Project $project, string $property, string $credentialEnv, string $timezone, array $events): void
    {
        $this->db->transactional(function () use ($project, $property, $credentialEnv, $timezone, $events): void {
            $this->lockConfiguration($project->id);
            $this->db->executeStatement(
                <<<'SQL'
                    INSERT INTO ga4_connection AS old
                        (project_id, generation, property, credential_env, source_timezone, events)
                    VALUES (?, ?, ?, ?, ?, ?)
                    ON CONFLICT (project_id) DO UPDATE SET
                        generation = EXCLUDED.generation,
                        property = EXCLUDED.property,
                        credential_env = EXCLUDED.credential_env,
                        source_timezone = EXCLUDED.source_timezone,
                        events = EXCLUDED.events
                    WHERE (old.property, old.credential_env, old.source_timezone, old.events) IS DISTINCT FROM
                        (EXCLUDED.property, EXCLUDED.credential_env, EXCLUDED.source_timezone, EXCLUDED.events)
                    SQL,
                [
                    $project->id, Uuid::v4()->toRfc4122(), $property, $credentialEnv, $timezone,
                    json_encode($events, JSON_THROW_ON_ERROR),
                ],
            );
        });
    }

    public function lockConfiguration(string $projectId): void
    {
        $this->db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 4))', [$projectId]);
    }

    /** @return list<string> */
    public function connectedProjectIds(): array
    {
        return $this->db->fetchFirstColumn('SELECT project_id FROM ga4_connection ORDER BY project_id');
    }

    /** @return array{generation:string,property:string,credential_env:string,source_timezone:string,events:string}|false */
    public function connection(string $projectId): array|false
    {
        return $this->db->fetchAssociative(
            'SELECT generation, property, credential_env, source_timezone, events FROM ga4_connection WHERE project_id = ?',
            [$projectId],
        );
    }

    public function enqueue(string $projectId, ?string $end, MessageBusInterface $bus): bool
    {
        return $this->db->transactional(function () use ($projectId, $end, $bus): bool {
            $configuration = $this->connection($projectId);
            if ($configuration === false || $this->isDeferred($projectId, $configuration['generation'])) {
                return false;
            }

            $now = $this->clock->now();
            $eligible = Ga4Period::eligibleEnd($now, $configuration['source_timezone']);
            $scheduledDay = $end === null ? $now->setTimezone(new \DateTimeZone($configuration['source_timezone']))->format('Y-m-d') : null;
            if ($end !== null && $end > $eligible) {
                throw new \InvalidArgumentException('Konec období GA4 musí být nejpozději '.$eligible.'.');
            }

            $id = $this->db->fetchOne(
                <<<'SQL'
                    INSERT INTO ga4_run (project_id, generation, requested_end, scheduled_day)
                    VALUES (?, ?, ?, ?)
                    ON CONFLICT (project_id, generation, scheduled_day) DO NOTHING
                    RETURNING id
                    SQL,
                [$projectId, $configuration['generation'], $end ?? $eligible, $scheduledDay],
            );

            if ($id === false) {
                return false;
            }

            $bus->dispatch(new CollectGa4($projectId, (int) $id));

            return true;
        });
    }

    public function tryLock(string $projectId): bool
    {
        return (bool) $this->db->fetchOne('SELECT pg_try_advisory_lock(hashtextextended(?, 4))', [$projectId]);
    }

    public function unlock(string $projectId): void
    {
        $this->db->executeQuery('SELECT pg_advisory_unlock(hashtextextended(?, 4))', [$projectId]);
    }

    /** @return array{generation:string,requested_end:string,scheduled_day:?string}|false */
    public function pending(CollectGa4 $message): array|false
    {
        return $this->db->fetchAssociative(
            'SELECT generation, requested_end, scheduled_day FROM ga4_run WHERE project_id = ? AND id = ? AND outcome = \'queued\'',
            [$message->projectId, $message->runId],
        );
    }

    public function start(CollectGa4 $message): void
    {
        $this->db->update('ga4_run', [
            'started_at' => $this->timestamp(),
        ], $this->queued($message));
    }

    public function fail(CollectGa4 $message, string $outcome, ?\DateTimeImmutable $retryAt = null): void
    {
        $this->db->update('ga4_run', [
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
     * @param array{generation:string,property:string,credential_env:string,source_timezone:string,events:string} $configuration
     * @param Payload $payload
     */
    public function save(
        CollectGa4 $message,
        array $configuration,
        Ga4Period $current,
        Ga4Period $previous,
        array $payload,
    ): void {
        $this->db->transactional(function () use ($message, $configuration, $current, $previous, $payload): void {
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $limited = false;
            foreach ($payload as $window) {
                $limited = $limited || $window['sessions_quality'] !== [] || $window['events_quality'] !== []
                    || in_array(null, $window['events'], true);
            }
            $outcome = $limited ? 'limited' : 'success';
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
                    INSERT INTO ga4_snapshot (
                        project_id, generation, property, events, source_timezone,
                        current_start, current_end, previous_start, previous_end, outcome,
                        imported_at, schema_version, digest, payload
                    ) VALUES (
                        :project, :generation, :property, :events, :source_timezone,
                        :current_start, :current_end, :previous_start, :previous_end, :outcome,
                        :imported_at, :version, :digest, :payload
                    )
                    ON CONFLICT (project_id, generation, current_end, schema_version, digest) DO NOTHING
                    RETURNING id
                    SQL,
                $identity + [
                    'property' => $configuration['property'],
                    'events' => $configuration['events'],
                    'source_timezone' => $configuration['source_timezone'],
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
                        SELECT id FROM ga4_snapshot WHERE project_id = :project AND generation = :generation
                            AND current_end = :current_end AND schema_version = :version AND digest = :digest
                        SQL,
                    $identity,
                );
            }
            if ($id === false) {
                throw new \LogicException('GA4 evidence was not persisted.');
            }

            $this->db->update('ga4_run', [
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
            return ['configured' => false];
        }

        $scope = [$project->id, $configuration['generation']];
        $attempt = $this->lastAttempt(...$scope);
        $row = $this->db->fetchAssociative(
            <<<'SQL'
                SELECT s.* FROM ga4_run r INNER JOIN ga4_snapshot s
                    ON s.project_id = r.project_id AND s.id = r.snapshot_id
                WHERE r.project_id = ? AND r.generation = ?
                ORDER BY s.current_end DESC, r.finished_at DESC, r.id DESC
                LIMIT 1
                SQL,
            $scope,
        );
        $lastSuccess = $this->db->fetchOne(
            <<<'SQL'
                SELECT finished_at FROM ga4_run
                WHERE project_id = ? AND generation = ? AND outcome IN ('success', 'limited')
                ORDER BY finished_at DESC LIMIT 1
                SQL,
            $scope,
        );
        return [
            'configured' => true,
            'attempt' => $attempt === false ? null : $attempt,
            'last_success_at' => $lastSuccess === false ? null : $lastSuccess,
            'snapshot' => $row === false ? null : $this->decode($row),
            'stale' => $row !== false && $row['current_end']
                < Ga4Period::eligibleEnd($this->clock->now(), $configuration['source_timezone']),
        ];
    }

    /** @return array<string,mixed>|null */
    public function evidence(Project $project, int $id): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM ga4_snapshot WHERE project_id = ? AND id = ?',
            [$project->id, $id],
        );

        return $row === false ? null : $this->decode($row);
    }

    /** @return array{outcome:string,finished_at:string,retry_at:?string,requested_end:string,scheduled_day:?string}|false */
    private function lastAttempt(string $projectId, string $generation): array|false
    {
        return $this->db->fetchAssociative(
            <<<'SQL'
                SELECT outcome, finished_at, retry_at, requested_end, scheduled_day FROM ga4_run
                WHERE project_id = ? AND generation = ? AND outcome NOT IN ('queued', 'superseded')
                ORDER BY finished_at DESC, id DESC LIMIT 1
                SQL,
            [$projectId, $generation],
        );
    }

    /** @return array{project_id:string,id:int,outcome:string} */
    private function queued(CollectGa4 $message): array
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
        $row['events'] = json_decode($row['events'], true, flags: JSON_THROW_ON_ERROR);
        $row['payload'] = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);

        return $row;
    }

    private function timestamp(): string
    {
        return $this->clock->now()->format('Y-m-d\TH:i:s.uP');
    }
}
