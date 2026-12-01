<?php

declare(strict_types=1);

namespace App\SearchConsole;

use App\Google\GoogleReadApi;
use App\Google\GoogleReadFailure;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use stdClass;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** @phpstan-type SearchRow array{keys: list<string>, clicks: int, impressions: int, ctr: float, position: float} */
final class SearchConsoleClient
{
    private const string SITES_URL = 'https://www.googleapis.com/webmasters/v3/sites/';
    private const string READ_ONLY_SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';
    private const int ROW_LIMIT = 100;
    private const int DETAIL_LIMIT = 200;
    private readonly GoogleReadApi $google;

    public function __construct(HttpClientInterface $http, ?ClockInterface $clock = null)
    {
        $this->google = new GoogleReadApi($http, $clock);
    }

    public function authorize(string $credentialEnv, #[SensitiveParameter] ?string $managedCredential = null): string
    {
        try {
            return $this->google->authorize($credentialEnv, 'SEARCH_CONSOLE_', self::READ_ONLY_SCOPE, $managedCredential);
        } catch (GoogleReadFailure $failure) {
            throw new SearchConsoleFailure($failure->reason, $failure->retryAt);
        }
    }

    /**
     * @param array<string, string> $filters
     * @param list<string> $dimensions
     * @return array{rows: list<SearchRow>, limited: bool, aggregation: string}
     */
    public function query(
        string $property,
        #[SensitiveParameter] string $token,
        string $searchType,
        array $filters,
        array $dimensions,
        string $start,
        string $end,
    ): array {
        if (!self::isBearerToken($token) || !in_array($searchType, ['web', 'image', 'video', 'news'], true)
            || !in_array($dimensions, [[], ['date'], ['query'], ['page']], true)
            || !self::isCalendarDate($start) || !self::isCalendarDate($end) || $start > $end
        ) {
            throw new SearchConsoleFailure('configuration');
        }

        $dimension = $dimensions[0] ?? null;
        $aggregation = $dimension === 'page' ? 'byPage' : 'byProperty';
        $request = [
            'startDate' => $start,
            'endDate' => $end,
            'type' => $searchType,
            'dimensions' => $dimensions,
            'dataState' => 'final',
            'aggregationType' => $dimension === 'page' ? 'auto' : $aggregation,
            'rowLimit' => self::ROW_LIMIT,
        ];
        if ($filters !== []) {
            $request['dimensionFilterGroups'] = $this->filterGroups($filters);
        }

        // Search Console exposes top detail rows even when the application cap is not reached.
        $limit = in_array($dimension, ['query', 'page'], true) ? self::DETAIL_LIMIT : self::ROW_LIMIT;
        $url = self::SITES_URL.rawurlencode($property).'/searchAnalytics/query';
        $rows = [];
        $seen = [];
        $limited = false;
        for ($offset = 0; $offset < $limit; $offset += self::ROW_LIMIT) {
            try {
                $response = $this->post($url, [
                    'headers' => ['Accept' => 'application/json'],
                    'auth_bearer' => $token,
                    'json' => $request + ['startRow' => $offset],
                ]);
            } catch (SearchConsoleFailure $failure) {
                if ($offset > 0 && $failure->reason === 'unavailable') {
                    throw new SearchConsoleFailure('incomplete', $failure->retryAt);
                }

                throw $failure;
            }

            $batch = $this->rows($response, $aggregation);
            $pageKeys = [];
            foreach ($batch as $item) {
                $row = $this->row($item, $dimension, $start, $end);
                $key = $row['keys'][0] ?? '';
                if (isset($pageKeys[$key]) || (isset($seen[$key]) && $seen[$key] !== $row)) {
                    throw new SearchConsoleFailure('incomplete');
                }
                $pageKeys[$key] = true;
                if (isset($seen[$key])) {
                    // Google can move tied rows between pages. Keep only verified unique rows.
                    $limited = true;

                    continue;
                }
                $seen[$key] = $row;
                $rows[] = $row;
            }

            $limited = $limited || $offset + count($batch) >= $limit;
            if (count($batch) < self::ROW_LIMIT) {
                break;
            }
        }

        return ['rows' => $rows, 'limited' => $limited, 'aggregation' => $aggregation];
    }

    /**
     * @param array<array-key, mixed> $filters
     * @return list<array{groupType: 'and', filters: list<array{dimension: string, operator: 'equals', expression: string}>}>
     */
    private function filterGroups(array $filters): array
    {
        ksort($filters, SORT_STRING);
        $rules = [];
        foreach ($filters as $dimension => $value) {
            if (!is_string($value) || !is_string($dimension)) {
                throw new SearchConsoleFailure('configuration');
            }
            $valid = match ($dimension) {
                'country' => preg_match('/\A[a-z]{3}\z/i', $value) === 1,
                'device' => in_array(strtoupper($value), ['DESKTOP', 'MOBILE', 'TABLET'], true),
                default => false,
            };
            if (!$valid) {
                throw new SearchConsoleFailure('configuration');
            }

            $rules[] = ['dimension' => $dimension, 'operator' => 'equals', 'expression' => $value];
        }

        return [['groupType' => 'and', 'filters' => $rules]];
    }

    /** @return list<mixed> */
    private function rows(stdClass $response, string $aggregation): array
    {
        $metadata = $response->metadata ?? null;
        if (property_exists($response, 'error') || ($response->responseAggregationType ?? null) !== $aggregation
            || ($metadata !== null && !$metadata instanceof stdClass)
            || ($metadata->first_incomplete_date ?? '') !== '' || ($metadata->first_incomplete_hour ?? '') !== ''
        ) {
            throw new SearchConsoleFailure('incomplete');
        }

        // The API may omit an empty repeated field.
        $rows = property_exists($response, 'rows') ? $response->rows : [];
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::ROW_LIMIT) {
            throw new SearchConsoleFailure('incomplete');
        }

        return $rows;
    }

    /** @return SearchRow */
    private function row(mixed $item, ?string $dimension, string $start, string $end): array
    {
        if (!$item instanceof stdClass) {
            throw new SearchConsoleFailure('incomplete');
        }

        $keys = property_exists($item, 'keys') ? $item->keys : [];
        if ($dimension === null) {
            if ($keys !== []) {
                throw new SearchConsoleFailure('incomplete');
            }
        } else {
            if (!is_array($keys) || !array_is_list($keys) || count($keys) !== 1 || !is_string($keys[0]) || trim($keys[0]) === '') {
                throw new SearchConsoleFailure('incomplete');
            }
            if ($dimension === 'date' && (!self::isCalendarDate($keys[0]) || $keys[0] < $start || $keys[0] > $end)) {
                throw new SearchConsoleFailure('incomplete');
            }
            $keys = [$keys[0]];
        }

        $clicks = $this->count($item->clicks ?? null);
        $impressions = $this->count($item->impressions ?? null);
        $ctr = $item->ctr ?? null;
        $position = $item->position ?? null;
        if ($clicks > $impressions || (!is_int($ctr) && !is_float($ctr)) || !is_finite($ctr) || $ctr < 0 || $ctr > 1
            || (!is_int($position) && !is_float($position)) || !is_finite($position) || $position < ($impressions === 0 ? 0 : 1)
        ) {
            throw new SearchConsoleFailure('incomplete');
        }

        return ['keys' => $keys, 'clicks' => $clicks, 'impressions' => $impressions, 'ctr' => (float) $ctr, 'position' => (float) $position];
    }

    private function count(mixed $value): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_float($value) && $value >= 0 && $value < (float) PHP_INT_MAX && floor($value) === $value) {
            return (int) $value;
        }

        throw new SearchConsoleFailure('incomplete');
    }

    /** @param array<string, mixed> $options */
    private function post(string $url, #[SensitiveParameter] array $options): stdClass
    {
        try {
            return $this->google->post($url, $options);
        } catch (GoogleReadFailure $failure) {
            throw new SearchConsoleFailure($failure->reason, $failure->retryAt);
        }
    }

    private static function isBearerToken(#[SensitiveParameter] string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9._~+\/-]+=*\z/', $value) === 1;
    }

    public static function isProperty(string $property): bool
    {
        if (strlen($property) > 2048 || preg_match('/[\x00-\x20\x7f]/', $property)) {
            return false;
        }

        if (str_starts_with($property, 'sc-domain:')) {
            return filter_var(substr($property, 10), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
        }

        $url = parse_url($property);

        return $url !== false
            && isset($url['host'], $url['scheme'])
            && in_array($url['scheme'], ['http', 'https'], true)
            && !isset($url['user']) && !isset($url['pass']) && !isset($url['query']) && !isset($url['fragment']);
    }
    private static function isCalendarDate(string $date): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
