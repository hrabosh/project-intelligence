<?php

declare(strict_types=1);

namespace App\Recommendation;

use App\Project\Project;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;

/**
 * @phpstan-type Signal array{topic:string,subject:string,title:string,subject_label:string,priority:int,active:bool,observed_at:string,source:string,snapshot_id:int,template:string}
 */
final class RecommendationStore
{
    private const string VIEW_FIELDS = <<<'SQL'
        id, topic, subject, title, subject_label, priority, status, condition_state AS condition, episode, version,
        deferred_until, last_observed_at,
        CASE WHEN ops_snapshot_id IS NOT NULL THEN 'operations' ELSE 'search_console' END AS evidence_source,
        COALESCE(ops_snapshot_id, search_snapshot_id) AS snapshot_id
        SQL;

    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @return list<array<string,mixed>> */
    public function forProject(Project $project): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT '.self::VIEW_FIELDS.' FROM recommendation WHERE project_id = ?'
            ." ORDER BY (condition_state = 'active') DESC, (status IN ('new','accepted')) DESC, priority, updated_at DESC, id DESC",
            [$project->id],
        );
    }

    /** @return array<string,mixed>|null */
    public function find(Project $project, int $id): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT '.self::VIEW_FIELDS.' FROM recommendation WHERE project_id = ? AND id = ?',
            [$project->id, $id],
        );

        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function history(Project $project, int $id): array
    {
        return $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT event_type, status, condition_state AS condition, episode, recorded_at, actor, reason, deferred_until,
                    CASE WHEN ops_snapshot_id IS NOT NULL THEN 'operations' ELSE 'search_console' END AS evidence_source,
                    COALESCE(ops_snapshot_id, search_snapshot_id) AS snapshot_id
                FROM recommendation_event WHERE project_id = ? AND recommendation_id = ?
                ORDER BY id DESC
                SQL,
            [$project->id, $id],
        );
    }

    /** @return list<array<string,mixed>> */
    public function recentDecisions(Project $project): array
    {
        return $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT e.recommendation_id, e.status, e.recorded_at, r.title
                FROM recommendation_event e
                JOIN recommendation r ON r.project_id = e.project_id AND r.id = e.recommendation_id
                WHERE e.project_id = ? AND e.event_type IN ('accepted', 'deferred', 'rejected', 'done')
                ORDER BY e.recorded_at DESC, e.id DESC LIMIT 15
                SQL,
            [$project->id],
        );
    }

    /** @return 'updated'|'missing'|'stale'|'invalid'|'unchanged' */
    public function decide(
        Project $project,
        int $id,
        int $version,
        RecommendationDecision $decision,
        ?string $until,
        ?string $reason,
        string $actor,
    ): string {
        if (($decision === RecommendationDecision::Defer) !== ($until !== null)
            || ($until !== null && !$this->isFutureProjectDate($project, $until))
        ) {
            return 'invalid';
        }

        return $this->db->transactional(function () use ($project, $id, $version, $decision, $until, $reason, $actor): string {
            $row = $this->db->fetchAssociative(
                'SELECT * FROM recommendation WHERE project_id = ? AND id = ? FOR UPDATE',
                [$project->id, $id],
            );
            if ($row === false) {
                return 'missing';
            }
            if ((int) $row['version'] !== $version) {
                return 'stale';
            }

            $status = $decision->statusAfter($row['status']);
            if ($status === null) {
                return 'invalid';
            }
            if ($status === $row['status'] && $until === $row['deferred_until'] && $reason === null) {
                return 'unchanged';
            }
            $now = $this->timestamp();
            $updates = [
                'status' => $status,
                'deferred_until' => $until,
                'updated_at' => $now,
                'version' => $version + 1,
            ];
            $this->db->update('recommendation', $updates, ['project_id' => $project->id, 'id' => $id]);
            $this->record($project->id, $id, $status, $updates + $row, $now, actor: $actor, reason: $reason);

            return 'updated';
        });
    }

    /**
     * Caller owns the per-project synchronization transaction.
     *
     * @param Signal $signal
     */
    public function apply(string $projectId, int $briefId, string $localDate, array $signal, bool $approved): void
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM recommendation WHERE project_id = ? AND topic = ? AND subject = ? FOR UPDATE',
            [$projectId, $signal['topic'], $signal['subject']],
        );
        $now = $this->timestamp();
        if ($row === false) {
            if ($signal['active'] && $approved) {
                $this->create($projectId, $briefId, $signal, $now);
            }

            return;
        }

        $order = new \DateTimeImmutable($signal['observed_at']) <=> new \DateTimeImmutable($row['last_observed_at']);
        $sameEvidence = $signal['snapshot_id'] === (int) ($row['ops_snapshot_id'] ?? $row['search_snapshot_id']);
        if ($order < 0 || ($order === 0 && $sameEvidence)) {
            return;
        }

        $condition = $signal['active'] ? 'active' : 'cleared';
        $status = $row['status'];
        $until = $row['deferred_until'];
        $episode = (int) $row['episode'];
        $recoveryObserved = (bool) $row['recovery_observed'];
        $event = 'observed';
        if ($order === 0) {
            $event = 'revised';
            // A correction may change the evidence at an instant, without creating a new occurrence.
            $recoveryObserved = $recoveryObserved && !$signal['active'];
        } elseif (!$signal['active']) {
            $event = $row['condition_state'] === 'active' ? 'cleared' : 'observed';
            $recoveryObserved = true;
        } else {
            if ($recoveryObserved) {
                ++$episode;
                $event = 'returned';
                if ($status !== 'deferred' || $until <= $localDate) {
                    $status = 'new';
                    $until = null;
                }
            } elseif ($status === 'deferred' && $until <= $localDate) {
                $status = 'new';
                $until = null;
                $event = 'resumed';
            }
            $recoveryObserved = false;
        }

        $updates = $this->evidenceColumns($signal) + [
            'status' => $status,
            'condition_state' => $condition,
            'episode' => $episode,
            'recovery_observed' => $recoveryObserved,
            'deferred_until' => $until,
            'last_observed_at' => $signal['observed_at'],
            'updated_at' => $now,
            'version' => (int) $row['version'] + 1,
        ];
        $id = (int) $row['id'];
        $this->db->update(
            'recommendation',
            $updates,
            ['project_id' => $projectId, 'id' => $id],
            ['recovery_observed' => ParameterType::BOOLEAN],
        );
        $this->record($projectId, $id, $event, $updates, $now, $briefId);
    }

    /** @param Signal $signal */
    private function create(string $projectId, int $briefId, array $signal, string $now): void
    {
        $state = $this->evidenceColumns($signal) + [
            'status' => 'new', 'condition_state' => 'active', 'episode' => 1, 'deferred_until' => null,
        ];
        $id = (int) $this->db->fetchOne(
            <<<'SQL'
                INSERT INTO recommendation (
                    project_id, topic, subject, title, subject_label, priority, status, condition_state,
                    episode, version, last_observed_at, updated_at, ops_snapshot_id, search_snapshot_id
                ) VALUES (?, ?, ?, ?, ?, ?, 'new', 'active', 1, 1, ?, ?, ?, ?)
                RETURNING id
                SQL,
            [
                $projectId, $signal['topic'], $signal['subject'], $signal['title'], $signal['subject_label'], $signal['priority'],
                $signal['observed_at'], $now, $state['ops_snapshot_id'], $state['search_snapshot_id'],
            ],
        );
        $this->record($projectId, $id, 'created', $state, $now, $briefId);
    }

    /** @param array<string,mixed> $state */
    private function record(
        string $projectId,
        int $id,
        string $event,
        array $state,
        string $now,
        ?int $briefId = null,
        ?string $actor = null,
        ?string $reason = null,
    ): void {
        $this->db->insert('recommendation_event', [
            'project_id' => $projectId, 'recommendation_id' => $id, 'brief_id' => $briefId,
            'event_type' => $event, 'status' => $state['status'], 'condition_state' => $state['condition_state'],
            'episode' => $state['episode'], 'recorded_at' => $now, 'actor' => $actor, 'reason' => $reason,
            'deferred_until' => $state['deferred_until'],
            'ops_snapshot_id' => $state['ops_snapshot_id'], 'search_snapshot_id' => $state['search_snapshot_id'],
        ]);
    }

    /**
     * @param Signal $signal
     * @return array{ops_snapshot_id:?int,search_snapshot_id:?int}
     */
    private function evidenceColumns(array $signal): array
    {
        return [
            'ops_snapshot_id' => $signal['source'] === 'operations' ? $signal['snapshot_id'] : null,
            'search_snapshot_id' => $signal['source'] === 'search_console' ? $signal['snapshot_id'] : null,
        ];
    }

    private function isFutureProjectDate(Project $project, string $value): bool
    {
        if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)) {
            return false;
        }
        $timezone = new \DateTimeZone($project->timezone);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);

        return $date !== false && $date->format('Y-m-d') === $value
            && $value > $this->clock->now()->setTimezone($timezone)->format('Y-m-d');
    }

    private function timestamp(): string
    {
        return $this->clock->now()->format('Y-m-d\TH:i:s.uP');
    }
}
