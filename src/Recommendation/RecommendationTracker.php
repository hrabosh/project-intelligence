<?php

declare(strict_types=1);

namespace App\Recommendation;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

final class RecommendationTracker
{
    private const array FINDINGS = [
        'check_monitors' => 'monitors_down',
        'review_incidents' => 'confirmed_incidents',
        'review_clicks' => 'clicks',
        'review_impressions' => 'impressions',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly RecommendationStore $store,
        private readonly ClockInterface $clock,
    ) {
    }

    public function sync(): int
    {
        $pending = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT b.project_id, b.id FROM daily_brief_run b
                WHERE b.status IN ('ai', 'fallback') AND b.recommendations_synced_at IS NULL
                    AND NOT EXISTS (SELECT 1 FROM daily_brief_run earlier WHERE earlier.project_id = b.project_id
                        AND earlier.local_date < b.local_date AND earlier.status IN ('queued', 'running'))
                ORDER BY b.local_date, b.id LIMIT 100
                SQL,
        );
        $processed = 0;
        foreach ($pending as $brief) {
            $processed += (int) $this->syncBrief($brief['project_id'], (int) $brief['id']);
        }

        return $processed;
    }

    private function syncBrief(string $projectId, int $id): bool
    {
        return $this->db->transactional(function () use ($projectId, $id): bool {
            $this->db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 3))', [$projectId]);
            $brief = $this->db->fetchAssociative(
                <<<'SQL'
                    SELECT local_date, status, model_input, presentation, ops_snapshot_id, search_snapshot_id
                    FROM daily_brief_run WHERE project_id = ? AND id = ?
                        AND status IN ('ai', 'fallback') AND recommendations_synced_at IS NULL
                    SQL,
                [$projectId, $id],
            );
            if ($brief === false) {
                return false;
            }

            $earlierPending = $this->db->fetchOne(
                'SELECT 1 FROM daily_brief_run WHERE project_id = ? AND local_date < ? AND recommendations_synced_at IS NULL LIMIT 1',
                [$projectId, $brief['local_date']],
            );
            if ($earlierPending !== false) {
                return false;
            }

            $newerSynced = $this->db->fetchOne(
                'SELECT 1 FROM daily_brief_run WHERE project_id = ? AND local_date > ? AND recommendations_synced_at IS NOT NULL LIMIT 1',
                [$projectId, $brief['local_date']],
            );
            if ($newerSynced === false) {
                $this->applyBrief($projectId, $id, $brief);
            }

            $this->db->update('daily_brief_run', [
                'recommendations_synced_at' => $this->clock->now()->format('Y-m-d\TH:i:s.uP'),
            ], ['project_id' => $projectId, 'id' => $id]);

            return true;
        });
    }

    /** @param array<string,mixed> $brief */
    private function applyBrief(string $projectId, int $id, array $brief): void
    {
        $input = json_decode($brief['model_input'], true, flags: JSON_THROW_ON_ERROR);
        $presentation = json_decode($brief['presentation'], true, flags: JSON_THROW_ON_ERROR);
        $sources = array_column($input['findings'], 'source', 'kind');
        $operations = in_array('operations', $sources, true) && $brief['ops_snapshot_id'] !== null
            ? $this->db->fetchAssociative('SELECT * FROM operations_snapshot WHERE project_id = ? AND id = ?', [$projectId, $brief['ops_snapshot_id']])
            : false;
        $search = in_array('search_console', $sources, true) && $brief['search_snapshot_id'] !== null
            ? $this->db->fetchAssociative('SELECT * FROM search_console_snapshot WHERE project_id = ? AND id = ?', [$projectId, $brief['search_snapshot_id']])
            : false;
        $approved = $brief['status'] === 'ai' ? array_column($presentation['recommendations'], null, 'template') : [];

        $monitorCandidateUsed = false;
        foreach (RecommendationSignals::read($operations === false ? null : $operations, $search === false ? null : $search) as $signal) {
            $finding = self::FINDINGS[$signal['template']];
            if (($sources[$finding] ?? null) !== $signal['source']) {
                continue;
            }

            $selection = $approved[$signal['template']] ?? null;
            $acceptedByValidator = $selection !== null
                && $selection['source'] === $signal['source']
                && $selection['snapshot_id'] === $signal['snapshot_id'];
            if ($acceptedByValidator && $signal['template'] === 'check_monitors' && $signal['active']) {
                $acceptedByValidator = !$monitorCandidateUsed;
                $monitorCandidateUsed = true;
            }
            $this->store->apply($projectId, $id, $brief['local_date'], $signal, $acceptedByValidator);
        }
    }
}
