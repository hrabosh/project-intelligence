<?php

declare(strict_types=1);

namespace App\SearchConsole;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use stdClass;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** @phpstan-type SearchRow array{keys: list<string>, clicks: int, impressions: int, ctr: float, position: float} */
final class SearchConsoleClient
{
    private const string TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const string SITES_URL = 'https://www.googleapis.com/webmasters/v3/sites/';
    private const string READ_ONLY_SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';
    private const int ROW_LIMIT = 100;
    private const int DETAIL_LIMIT = 200;
    private const int MAX_ATTEMPTS = 2;
    private const array QUOTA_REASONS = [
        'concurrentLimitExceeded', 'dailyLimitExceeded', 'quotaExceeded',
        'rateLimitExceeded', 'servingLimitExceeded', 'userRateLimitExceeded', 'variableTermLimitExceeded',
        'QUOTA_EXCEEDED', 'RATE_LIMIT_EXCEEDED',
    ];

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    public function authorize(string $credentialEnv): string
    {
        if (preg_match('/\ASEARCH_CONSOLE_[A-Z0-9_]+\z/', $credentialEnv) !== 1) {
            throw new SearchConsoleFailure('configuration');
        }

        $raw = getenv($credentialEnv);
        $credentials = $raw === false ? null : json_decode($raw, false, 8);
        if (!$credentials instanceof stdClass) {
            throw new SearchConsoleFailure('configuration');
        }

        $body = ['grant_type' => 'refresh_token'];
        foreach (['client_id', 'client_secret', 'refresh_token'] as $field) {
            $value = $credentials->$field ?? null;
            if (!is_string($value) || trim($value) === '') {
                throw new SearchConsoleFailure('configuration');
            }
            $body[$field] = $value;
        }

        $response = $this->post(self::TOKEN_URL, [
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
            'body' => http_build_query($body, '', '&'),
        ]);
        $scope = $response->scope ?? null;
        if (!is_string($scope) || trim($scope) !== self::READ_ONLY_SCOPE) {
            throw new SearchConsoleFailure('configuration');
        }

        $token = $response->access_token ?? null;
        $tokenType = $response->token_type ?? null;
        if (!is_string($token) || !self::isBearerToken($token) || !is_string($tokenType) || strcasecmp($tokenType, 'Bearer') !== 0) {
            throw new SearchConsoleFailure('incomplete');
        }

        return $token;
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
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; ++$attempt) {
            try {
                $response = $this->http->request('POST', $url, $options + [
                    'max_redirects' => 0,
                    'timeout' => 5.0,
                    'max_duration' => 10.0,
                    'extra' => ['trace_content' => false],
                ]);
                $status = $response->getStatusCode();
                if ($status === 200) {
                    $payload = json_decode($response->getContent(false), false, 32, JSON_THROW_ON_ERROR);
                    if (!$payload instanceof stdClass) {
                        throw new SearchConsoleFailure('incomplete');
                    }

                    return $payload;
                }

                $now = ($this->clock?->now() ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'));
                $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? null;
                $quotaExceeded = $status === 403 && self::isQuotaExceeded($response->getContent(false));
                $response->cancel();
                if ($status === 429 || $quotaExceeded) {
                    throw new SearchConsoleFailure('rate_limited', $this->retryAt($retryAfter, $now));
                }
                if ($status === 408 || $status >= 500) {
                    $retryAt = $this->retryAt($retryAfter, $now);
                    if ($retryAt !== null && $retryAt > $now) {
                        throw new SearchConsoleFailure('unavailable', $retryAt);
                    }

                    continue;
                }

                throw new SearchConsoleFailure($status >= 400 ? 'configuration' : 'incomplete');
            } catch (TransportExceptionInterface) {
                continue;
            } catch (JsonException) {
                throw new SearchConsoleFailure('incomplete');
            }
        }

        throw new SearchConsoleFailure('unavailable');
    }

    private static function isQuotaExceeded(#[SensitiveParameter] string $body): bool
    {
        $payload = json_decode($body, false, 16);
        if (!$payload instanceof stdClass || !($payload->error ?? null) instanceof stdClass) {
            return false;
        }

        $error = $payload->error;
        if (($error->status ?? null) === 'RESOURCE_EXHAUSTED') {
            return true;
        }

        foreach ([$error->errors ?? [], $error->details ?? []] as $items) {
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if ($item instanceof stdClass && in_array($item->reason ?? null, self::QUOTA_REASONS, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function retryAt(?string $retryAfter, DateTimeImmutable $now): ?DateTimeImmutable
    {
        if ($retryAfter === null || str_contains($retryAfter, "\0")) {
            return null;
        }

        $retryAfter = trim($retryAfter);
        if (preg_match('/\A[0-9]{1,9}\z/', $retryAfter) === 1) {
            return $now->setTimestamp($now->getTimestamp() + (int) $retryAfter);
        }

        $format = 'D, d M Y H:i:s \G\M\T';
        $date = DateTimeImmutable::createFromFormat('!'.$format, $retryAfter, $now->getTimezone());

        return $date !== false && $date->format($format) === $retryAfter ? $date : null;
    }

    private static function isBearerToken(#[SensitiveParameter] string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9._~+\/-]+=*\z/', $value) === 1;
    }

    private static function isCalendarDate(string $date): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
