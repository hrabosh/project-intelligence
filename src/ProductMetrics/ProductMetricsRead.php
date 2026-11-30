<?php

declare(strict_types=1);

namespace App\ProductMetrics;

use App\Project\Project;
use Doctrine\DBAL\Connection;

/** @phpstan-type BriefSource array{dataset:string,snapshot_id:?int,state:string} */
final class ProductMetricsRead
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function dashboard(Project $project): array
    {
        $rows = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT d.dataset, active.definition_version AS configured_version,
                    s.id, s.period_start, s.period_end, hist.source_timezone, s.definition_version, s.revision,
                    s.completeness, s.metrics, hist.definitions, s.imported_at, r.received_at,
                    s.period_end < (CURRENT_TIMESTAMP AT TIME ZONE active.source_timezone)::date AS stale
                FROM product_metrics_dataset d
                JOIN LATERAL (
                    SELECT definition_version, source_timezone FROM product_metrics_definition
                    WHERE project_id = d.project_id AND dataset = d.dataset
                    ORDER BY definition_version DESC LIMIT 1
                ) active ON true
                LEFT JOIN LATERAL (
                    SELECT * FROM product_metrics_snapshot
                    WHERE project_id = d.project_id AND dataset = d.dataset
                    ORDER BY (definition_version = active.definition_version) DESC, period_start DESC, revision DESC LIMIT 1
                ) s ON true
                LEFT JOIN product_metrics_definition hist
                    ON (hist.project_id, hist.dataset, hist.definition_version) = (s.project_id, s.dataset, s.definition_version)
                LEFT JOIN LATERAL (
                    SELECT MAX(received_at) AS received_at FROM product_metrics_receipt
                    WHERE project_id = d.project_id AND dataset = d.dataset
                ) r ON true
                WHERE d.project_id = ? ORDER BY d.dataset
                SQL,
            [$project->id],
        );

        return array_map($this->decode(...), $rows);
    }

    /** @return array<string,mixed>|null */
    public function evidence(Project $project, int $id): ?array
    {
        $row = $this->db->fetchAssociative(
            <<<'SQL'
                SELECT id, dataset, period_start, period_end, d.source_timezone, definition_version, revision, completeness,
                    metrics, d.definitions, imported_at
                FROM product_metrics_snapshot s JOIN product_metrics_definition d USING (project_id, dataset, definition_version)
                WHERE s.project_id = ? AND s.id = ?
                SQL,
            [$project->id, $id],
        );

        return $row === false ? null : $this->decode($row);
    }

    /** @return list<BriefSource> */
    public function atCutoff(string $projectId, \DateTimeImmutable $cutoff): array
    {
        $rows = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT d.dataset, s.id,
                    CASE
                        WHEN s.id IS NULL THEN 'missing'
                        WHEN s.period_end < (CAST(:cutoff AS timestamptz) AT TIME ZONE active.source_timezone)::date THEN 'stale'
                        ELSE s.completeness
                    END AS state
                FROM product_metrics_dataset d
                JOIN LATERAL (
                    SELECT definition_version, source_timezone FROM product_metrics_definition
                    WHERE project_id = d.project_id AND dataset = d.dataset AND activated_at <= :cutoff
                    ORDER BY definition_version DESC LIMIT 1
                ) active ON true
                LEFT JOIN LATERAL (
                    SELECT id, period_end, completeness FROM product_metrics_snapshot
                    WHERE project_id = d.project_id AND dataset = d.dataset AND imported_at <= :cutoff
                        AND definition_version = active.definition_version
                        AND period_end <= (CAST(:cutoff AS timestamptz) AT TIME ZONE active.source_timezone)::date
                    ORDER BY period_start DESC, revision DESC LIMIT 1
                ) s ON true
                WHERE d.project_id = :project ORDER BY d.dataset
                SQL,
            ['project' => $projectId, 'cutoff' => $cutoff->format('Y-m-d\TH:i:s.uP')],
        );

        return array_map(static fn (array $row): array => [
            'dataset' => $row['dataset'],
            'snapshot_id' => $row['id'] === null ? null : (int) $row['id'],
            'state' => $row['state'],
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    public function forBrief(Project $project, int $briefId): array
    {
        $rows = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT brief.dataset, brief.state, s.id, s.period_start, s.period_end, d.source_timezone,
                    s.definition_version, s.revision, s.completeness, s.metrics, d.definitions, s.imported_at
                FROM daily_brief_product_metrics brief LEFT JOIN product_metrics_snapshot s
                    ON s.project_id = brief.project_id AND s.dataset = brief.dataset AND s.id = brief.snapshot_id
                LEFT JOIN product_metrics_definition d
                    ON (d.project_id, d.dataset, d.definition_version) = (s.project_id, s.dataset, s.definition_version)
                WHERE brief.project_id = ? AND brief.brief_id = ? ORDER BY brief.dataset
                SQL,
            [$project->id, $briefId],
        );

        return array_map($this->decode(...), $rows);
    }

    /** @param array<string,mixed> $row
     *  @return array<string,mixed>
     */
    private function decode(array $row): array
    {
        if ($row['id'] !== null) {
            $row['id'] = (int) $row['id'];
            $row['metrics'] = json_decode($row['metrics'], true, flags: JSON_THROW_ON_ERROR);
            $row['definitions'] = json_decode($row['definitions'], true, flags: JSON_THROW_ON_ERROR);
        }

        return $row;
    }
}
