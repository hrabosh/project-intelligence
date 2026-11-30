<?php

declare(strict_types=1);

namespace App\Brief;

use App\SearchConsole\SearchConsolePeriod;
use Doctrine\DBAL\Connection;

/**
 * @phpstan-type Finding array{ref:string,kind:string,source:string,snapshot_id:int,period:array<string,string>,values:array<string,int>}
 * @phpstan-type BriefInput array{report_date:string,project_timezone:string,findings:list<Finding>,gaps:list<string>}
 */
final class BriefEvidence
{
    public const int INPUT_VERSION = 1;

    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array{input:BriefInput,ops_id:?int,search_id:?int} */
    public function load(string $projectId, string $date, string $timezone, \DateTimeImmutable $cutoff, ?string $searchGeneration): array
    {
        $findings = [];
        $gaps = [];
        $operations = $this->operations($projectId, $date, $cutoff);
        $search = $searchGeneration === null ? false : $this->search($projectId, $searchGeneration, $cutoff);
        $opsId = $operations === false ? null : (int) $operations['id'];
        $searchId = $search === false ? null : (int) $search['id'];

        if ($operations === false) {
            $gaps[] = 'operations_missing';
        } else {
            $payload = json_decode($operations['payload'], true, flags: JSON_THROW_ON_ERROR);
            /** @var list<array{status:string}> $monitors */
            $monitors = $payload['monitors'];
            $period = [
                'start' => (new \DateTimeImmutable($operations['window_start']))->format(DATE_ATOM),
                'end' => (new \DateTimeImmutable($operations['window_end']))->format(DATE_ATOM),
                'timezone' => 'UTC',
            ];
            $monitorTime = ['imported_at' => (new \DateTimeImmutable($operations['imported_at']))->format(DATE_ATOM)];
            $findings[] = $this->finding('operations', (int) $operations['id'], 'monitors_down', $monitorTime, [
                'count' => count(array_filter($monitors, static fn (array $monitor): bool => $monitor['status'] === 'down')),
                'monitors' => count($monitors),
            ]);
            $findings[] = $this->finding('operations', (int) $operations['id'], 'confirmed_incidents', $period, [
                'count' => count($payload['incidents']),
            ]);
        }

        $minimumRecentEnd = SearchConsolePeriod::sourceDate($cutoff)->modify('-5 days')->format('Y-m-d');
        if ($search === false) {
            $gaps[] = 'search_missing';
        } elseif ($search['current_end'] < $minimumRecentEnd) {
            $gaps[] = 'search_stale';
        } elseif ($this->newerSearchFailure($projectId, $search['generation'], $search['current_end'], $search['finished_at'], $cutoff)) {
            $gaps[] = 'search_incomplete';
        } else {
            $payload = json_decode($search['payload'], true, flags: JSON_THROW_ON_ERROR);
            $period = [
                'start' => $search['current_start'],
                'end' => $search['current_end'],
                'previous_start' => $search['previous_start'],
                'previous_end' => $search['previous_end'],
                'timezone' => SearchConsolePeriod::TIMEZONE,
            ];
            foreach (['clicks', 'impressions'] as $metric) {
                $findings[] = $this->finding('search_console', (int) $search['id'], $metric, $period, [
                    'previous' => $payload['previous']['total'][$metric],
                    'current' => $payload['current']['total'][$metric],
                ]);
            }
        }

        return [
            'input' => ['report_date' => $date, 'project_timezone' => $timezone, 'findings' => $findings, 'gaps' => $gaps],
            'ops_id' => $opsId,
            'search_id' => $searchId,
        ];
    }

    /** @return array<string,mixed>|false */
    private function operations(string $projectId, string $date, \DateTimeImmutable $cutoff): array|false
    {
        return $this->db->fetchAssociative(
            <<<'SQL'
                SELECT s.id, s.payload, s.window_start, s.window_end, s.imported_at FROM (
                    SELECT project_id, outcome, snapshot_id FROM operations_brief
                    WHERE project_id = ? AND local_date = ? AND (revision = 1 OR generated_at <= ?)
                    ORDER BY revision DESC LIMIT 1
                ) b INNER JOIN operations_snapshot s ON s.project_id = b.project_id AND s.id = b.snapshot_id
                WHERE b.outcome = 'complete' AND s.window_end <= ? AND s.imported_at <= ? AND s.schema_version = 1
                SQL,
            [$projectId, $date, $cutoff->format(DATE_ATOM), $cutoff->format(DATE_ATOM), $cutoff->format(DATE_ATOM)],
        );
    }

    /** @return array<string,mixed>|false */
    private function search(string $projectId, string $generation, \DateTimeImmutable $cutoff): array|false
    {
        return $this->db->fetchAssociative(
            <<<'SQL'
                SELECT s.*, r.finished_at FROM search_console_run r
                INNER JOIN search_console_snapshot s ON s.project_id = r.project_id AND s.id = r.snapshot_id
                WHERE r.project_id = ? AND r.generation = ? AND r.finished_at <= ? AND s.current_end <= ?
                    AND r.outcome = 'success' AND s.schema_version = 1
                ORDER BY s.current_end DESC, r.id DESC LIMIT 1
                SQL,
            [$projectId, $generation, $cutoff->format(DATE_ATOM), SearchConsolePeriod::sourceDate($cutoff)->modify('-1 day')->format('Y-m-d')],
        );
    }

    private function newerSearchFailure(
        string $projectId,
        string $generation,
        string $end,
        string $finished,
        \DateTimeImmutable $cutoff,
    ): bool {
        $outcome = $this->db->fetchOne(
            <<<'SQL'
                SELECT outcome FROM search_console_run
                WHERE project_id = ? AND generation = ? AND requested_end >= ? AND finished_at > ? AND finished_at <= ?
                    AND outcome NOT IN ('queued', 'superseded')
                ORDER BY finished_at DESC, id DESC LIMIT 1
                SQL,
            [$projectId, $generation, $end, $finished, $cutoff->format(DATE_ATOM)],
        );

        return $outcome !== false && $outcome !== 'success';
    }

    /**
     * @param array<string,string> $period
     * @param array<string,int> $values
     * @return Finding
     */
    private function finding(string $source, int $snapshot, string $kind, array $period, array $values): array
    {
        return [
            'ref' => sprintf('%s:%d:%s', $source, $snapshot, $kind),
            'kind' => $kind,
            'source' => $source,
            'snapshot_id' => $snapshot,
            'period' => $period,
            'values' => $values,
        ];
    }
}
