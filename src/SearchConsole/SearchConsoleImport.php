<?php

declare(strict_types=1);

namespace App\SearchConsole;

/**
 * @phpstan-import-type Metrics from SearchConsoleComparison
 * @phpstan-import-type Detail from SearchConsoleComparison
 * @phpstan-import-type Change from SearchConsoleComparison
 * @phpstan-import-type Delta from SearchConsoleComparison
 * @phpstan-type PeriodData array{coverage:list<string>,total:?Metrics,pages:list<Detail>,queries:list<Detail>,pages_limited:bool,queries_limited:bool}
 * @phpstan-type Payload array{current:PeriodData,previous:PeriodData,comparison:?Delta,changes:array{pages:list<Change>,queries:list<Change>}}
 */
final class SearchConsoleImport
{
    public function __construct(private readonly SearchConsoleClient $client)
    {
    }

    /**
     * @param array<string, string> $filters
     * @return array{current:SearchConsolePeriod,previous:SearchConsolePeriod,payload:Payload}
     */
    public function fetch(
        string $property,
        string $credentialEnv,
        string $searchType,
        array $filters,
        string $requestedEnd,
        bool $exactEnd,
        #[\SensitiveParameter] ?string $managedCredential = null,
    ): array {
        $token = $this->client->authorize($credentialEnv, $managedCredential);
        $requested = SearchConsolePeriod::parse($requestedEnd);
        $probeStart = $requested->modify($exactEnd ? '-13 days' : '-34 days')->format('Y-m-d');

        $query = fn (array $dimensions, string $start, string $end): array => $this->client
            ->query($property, $token, $searchType, $filters, $dimensions, $start, $end);
        // Date availability for a search type is independent of the configured segment.
        $probe = $this->client->query($property, $token, $searchType, $exactEnd ? $filters : [], ['date'], $probeStart, $requestedEnd);
        $dates = self::confirmedDates($probe, $probeStart, $requestedEnd);
        $comparisonEnd = $exactEnd || $dates === [] ? $requested : SearchConsolePeriod::parse($dates[array_key_last($dates)]);
        $current = SearchConsolePeriod::ending($comparisonEnd);
        $previous = SearchConsolePeriod::ending($comparisonEnd->modify('-7 days'));
        if (!$exactEnd && $filters !== [] && $dates !== []) {
            $dates = self::confirmedDates($query(['date'], $previous->start, $current->end), $previous->start, $current->end);
        }
        $currentData = $this->periodData($query, $current, $dates);
        $previousData = $this->periodData($query, $previous, $dates);
        $currentTotal = $currentData['total'];
        $previousTotal = $previousData['total'];
        $comparison = $currentTotal === null || $previousTotal === null
            ? null
            : SearchConsoleComparison::totals($currentTotal, $previousTotal);

        return [
            'current' => $current,
            'previous' => $previous,
            'payload' => [
                'current' => $currentData,
                'previous' => $previousData,
                'comparison' => $comparison,
                'changes' => [
                    'pages' => SearchConsoleComparison::details($currentData['pages'], $previousData['pages']),
                    'queries' => SearchConsoleComparison::details($currentData['queries'], $previousData['queries']),
                ],
            ],
        ];
    }

    /**
     * @param array{rows:list<array{keys:list<string>,clicks:int,impressions:int,ctr:float,position:float}>,limited:bool,aggregation:string} $probe
     * @return list<string>
     */
    private static function confirmedDates(array $probe, string $start, string $end): array
    {
        if ($probe['limited']) {
            throw new SearchConsoleFailure('incomplete');
        }

        $dates = [];
        foreach ($probe['rows'] as $row) {
            $date = $row['keys'][0];
            if ($date < $start || $date > $end) {
                throw new SearchConsoleFailure('incomplete');
            }
            $dates[] = $date;
        }
        sort($dates, SORT_STRING);

        return $dates;
    }

    /**
     * @param callable(list<string>, string, string): array{rows:list<array{keys:list<string>,clicks:int,impressions:int,ctr:float,position:float}>,limited:bool,aggregation:string} $query
     * @param list<string> $dates
     * @return PeriodData
     */
    private function periodData(callable $query, SearchConsolePeriod $period, array $dates): array
    {
        $coverage = array_values(array_intersect($period->days(), $dates));
        $data = [
            'coverage' => $coverage,
            'total' => null,
            'pages' => [],
            'queries' => [],
            'pages_limited' => false,
            'queries_limited' => false,
        ];

        if (count($coverage) !== 7) {
            return $data;
        }

        $total = $query([], $period->start, $period->end);
        if ($total['rows'] === [] || $total['limited']) {
            return $data;
        }

        $metrics = $total['rows'][0];
        unset($metrics['keys']);
        $data['total'] = $metrics;

        foreach (['pages' => 'page', 'queries' => 'query'] as $collection => $dimension) {
            $response = $query([$dimension], $period->start, $period->end);
            $data[$collection] = self::normalizeDetails($response['rows']);
            $data[$collection.'_limited'] = $response['limited'];
        }

        return $data;
    }

    /**
     * @param list<array{keys:list<string>,clicks:int,impressions:int,ctr:float,position:float}> $rows
     * @return list<Detail>
     */
    private static function normalizeDetails(array $rows): array
    {
        $details = [];
        foreach ($rows as $row) {
            $key = $row['keys'][0];
            unset($row['keys']);
            $details[] = ['key' => $key] + $row;
        }
        usort($details, static fn (array $a, array $b): int => ($b['clicks'] <=> $a['clicks']) ?: strcmp($a['key'], $b['key']));

        return $details;
    }
}
