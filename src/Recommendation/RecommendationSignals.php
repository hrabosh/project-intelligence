<?php

declare(strict_types=1);

namespace App\Recommendation;

use App\Operations\BetterStackClient;
use App\SearchConsole\SearchConsoleImport;
use App\SearchConsole\SearchConsolePeriod;

/**
 * @phpstan-import-type Monitor from BetterStackClient
 * @phpstan-import-type Incident from BetterStackClient
 * @phpstan-import-type Payload from SearchConsoleImport as SearchPayload
 * @phpstan-type OperationsPayload array{monitors:list<Monitor>,incidents:list<Incident>}
 * @phpstan-type OperationsSnapshot array{id:int|numeric-string,payload:string|OperationsPayload,window_end:string,imported_at:string}
 * @phpstan-type SearchSnapshot array{id:int|numeric-string,payload:string|SearchPayload,property:string,search_type:string,filters:string|array<string,string>,current_end:string}
 * @phpstan-type Signal array{topic:string,subject:string,title:string,subject_label:string,priority:int,active:bool,observed_at:string,source:string,snapshot_id:int,template:string}
 */
final class RecommendationSignals
{
    /**
     * Each input is a complete, project-scoped snapshot from the brief's allowed findings, or null when unavailable.
     * DBAL can return JSON fields as strings. Source labels are for display only.
     *
     * @param OperationsSnapshot|null $operations
     * @param SearchSnapshot|null $search
     * @return list<Signal>
     */
    public static function read(?array $operations, ?array $search): array
    {
        return [
            ...($operations === null ? [] : self::operations($operations)),
            ...($search === null ? [] : self::search($search)),
        ];
    }

    /**
     * @param OperationsSnapshot $snapshot
     * @return list<Signal>
     */
    private static function operations(array $snapshot): array
    {
        /** @var OperationsPayload $payload */
        $payload = is_string($snapshot['payload']) ? json_decode($snapshot['payload'], true, flags: JSON_THROW_ON_ERROR) : $snapshot['payload'];
        $monitors = $payload['monitors'];
        if ($monitors === []) {
            return [];
        }

        usort($monitors, static fn (array $left, array $right): int => strcmp($left['id'], $right['id']));
        $scope = [
            'source' => 'operations',
            'snapshot_id' => (int) $snapshot['id'],
            'priority' => 1,
        ];
        $importedAt = new \DateTimeImmutable($snapshot['imported_at']);
        $freshSince = $importedAt->modify('-15 minutes');
        $signals = [];
        foreach ($monitors as $monitor) {
            if ($monitor['checked_at'] === null || !in_array($monitor['status'], ['up', 'down'], true)) {
                continue;
            }
            $checkedAt = new \DateTimeImmutable($monitor['checked_at']);
            if ($checkedAt < $freshSince || $checkedAt > $importedAt) {
                continue;
            }
            $signals[] = $scope + [
                'topic' => 'monitor_availability',
                'subject' => hash('sha256', $monitor['id']),
                'subject_label' => 'Better Stack · ID monitoru '.$monitor['id'],
                'title' => 'Ověřte dostupnost monitorované služby',
                'observed_at' => self::timestamp($checkedAt),
                'active' => $monitor['status'] === 'down',
                'template' => 'check_monitors',
            ];
        }

        $monitorIds = array_column($monitors, 'id');
        $signals[] = $scope + [
            'topic' => 'repeated_incidents',
            'subject' => hash('sha256', json_encode($monitorIds, JSON_THROW_ON_ERROR)),
            'subject_label' => 'Better Stack · ID monitorů '.implode(', ', $monitorIds),
            'title' => 'Prověřte opakované incidenty',
            'observed_at' => self::timestamp(new \DateTimeImmutable($snapshot['window_end'])),
            'active' => count($payload['incidents']) > 1,
            'template' => 'review_incidents',
        ];

        return $signals;
    }

    /**
     * @param SearchSnapshot $snapshot
     * @return list<Signal>
     */
    private static function search(array $snapshot): array
    {
        /** @var SearchPayload $payload */
        $payload = is_string($snapshot['payload']) ? json_decode($snapshot['payload'], true, flags: JSON_THROW_ON_ERROR) : $snapshot['payload'];
        $current = $payload['current']['total'];
        $previous = $payload['previous']['total'];
        if ($current === null || $previous === null) {
            return [];
        }

        /** @var array<string,string> $filters */
        $filters = is_string($snapshot['filters']) ? json_decode($snapshot['filters'], true, flags: JSON_THROW_ON_ERROR) : $snapshot['filters'];
        ksort($filters, SORT_STRING);
        $property = $snapshot['property'];
        $searchType = $snapshot['search_type'];
        $scope = [
            'subject' => hash('sha256', json_encode([$property, $searchType, (object) $filters], JSON_THROW_ON_ERROR)),
            'subject_label' => self::searchLabel($property, $searchType, $filters),
            'source' => 'search_console',
            'snapshot_id' => (int) $snapshot['id'],
            'observed_at' => self::timestamp(SearchConsolePeriod::parse($snapshot['current_end'])),
        ];
        $signals = [];
        foreach (['clicks' => 'kliknutí', 'impressions' => 'impresí'] as $metric => $label) {
            $direction = $current[$metric] <=> $previous[$metric];
            $signals[] = $scope + [
                'topic' => $metric.'_decline',
                'title' => 'Prověřte pokles '.$label,
                'priority' => 2,
                'active' => $direction < 0,
                'template' => 'review_'.$metric,
            ];
            $signals[] = $scope + [
                'topic' => $metric.'_increase',
                'title' => 'Prověřte nárůst '.$label,
                'priority' => 3,
                'active' => $direction > 0,
                'template' => 'review_'.$metric,
            ];
        }

        return $signals;
    }

    /** @param array<string,string> $filters */
    private static function searchLabel(string $property, string $searchType, array $filters): string
    {
        $type = match ($searchType) {
            'image' => 'obrázky',
            'video' => 'videa',
            'news' => 'zprávy',
            default => $searchType,
        };
        $parts = ['Search Console', $property, $type];
        foreach ($filters as $filter => $value) {
            $label = match ($filter) {
                'country' => 'země',
                'device' => 'zařízení',
                default => $filter,
            };
            $parts[] = $label.' '.$value;
        }

        return implode(' · ', $parts);
    }

    private static function timestamp(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
