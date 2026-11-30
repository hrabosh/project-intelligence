<?php

declare(strict_types=1);

namespace App\SearchConsole;

/**
 * @phpstan-type Metrics array{clicks:int,impressions:int,ctr:float,position:float}
 * @phpstan-type Detail array{key:string,clicks:int,impressions:int,ctr:float,position:float}
 * @phpstan-type Change array{key:string,previous_clicks:?int,current_clicks:?int,delta:?int}
 * @phpstan-type Delta array{clicks:int,clicks_percent:?float,impressions:int,impressions_percent:?float,ctr_pp:?float,position:?float}
 */
final class SearchConsoleComparison
{
    /**
     * @param Metrics $current
     * @param Metrics $previous
     * @return Delta
     */
    public static function totals(array $current, array $previous): array
    {
        $clicks = $current['clicks'] - $previous['clicks'];
        $impressions = $current['impressions'] - $previous['impressions'];
        $ratesComparable = $current['impressions'] > 0 && $previous['impressions'] > 0;

        return [
            'clicks' => $clicks,
            'clicks_percent' => $previous['clicks'] === 0 ? null : $clicks * 100.0 / $previous['clicks'],
            'impressions' => $impressions,
            'impressions_percent' => $previous['impressions'] === 0 ? null : $impressions * 100.0 / $previous['impressions'],
            'ctr_pp' => $ratesComparable ? ($current['ctr'] - $previous['ctr']) * 100.0 : null,
            'position' => $ratesComparable ? $current['position'] - $previous['position'] : null,
        ];
    }

    /**
     * @param list<Detail> $current
     * @param list<Detail> $previous
     * @return list<Change>
     */
    public static function details(array $current, array $previous): array
    {
        $currentClicks = array_column($current, 'clicks', 'key');
        $previousClicks = array_column($previous, 'clicks', 'key');
        $items = [];
        foreach ($currentClicks + $previousClicks as $key => $_) {
            $now = $currentClicks[$key] ?? null;
            $before = $previousClicks[$key] ?? null;
            $items[] = [
                'key' => (string) $key,
                'previous_clicks' => $before,
                'current_clicks' => $now,
                'delta' => $before === null || $now === null ? null : $now - $before,
            ];
        }

        usort($items, static function (array $a, array $b): int {
            // Compare visible changes first, then choose the largest observed counts.
            $aWeight = $a['delta'] === null ? -1 : abs($a['delta']);
            $bWeight = $b['delta'] === null ? -1 : abs($b['delta']);

            return ($bWeight <=> $aWeight)
                ?: (max($b['current_clicks'] ?? 0, $b['previous_clicks'] ?? 0)
                    <=> max($a['current_clicks'] ?? 0, $a['previous_clicks'] ?? 0))
                ?: strcmp($a['key'], $b['key']);
        });

        return array_slice($items, 0, 10);
    }
}
