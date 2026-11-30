<?php

declare(strict_types=1);

namespace App\Operations;

use DateTimeImmutable;
use DateTimeZone;
use DateMalformedStringException;
use JsonException;
use Psr\Clock\ClockInterface;
use stdClass;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @phpstan-type Monitor array{id: string, name: string, status: string, checked_at: ?string}
 * @phpstan-type Incident array{id: string, monitor_id: string, status: string, started_at: string, resolved_at: ?string}
 */
final class BetterStackClient
{
    private const string BASE_URL = 'https://incidents.betterstack.com';
    private const int MAX_PAGES = 20;
    private const int MAX_ATTEMPTS = 2;
    private const float COLLECTION_DURATION = 60.0;
    private const float REQUEST_DURATION = 10.0;
    private const float IDLE_TIMEOUT = 5.0;
    private const string TIMESTAMP_FORMAT = 'Y-m-d\TH:i:s.u\Z';
    private const array MONITOR_STATUSES = ['up', 'down', 'validating', 'paused', 'pending', 'maintenance'];
    private const array INCIDENT_STATUSES = ['Started', 'Acknowledged', 'Validating', 'Resolved'];

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    /**
     * @param non-empty-list<string> $monitorIds Decimal monitor IDs from the project assignment.
     * @return array{monitors: list<Monitor>, incidents: list<Incident>}
     */
    public function fetch(array $monitorIds, #[\SensitiveParameter] string $token, DateTimeImmutable $from, DateTimeImmutable $asOf): array
    {
        if ($token === '' || preg_match('/[^\x21-\x7e]/', $token) === 1) {
            throw new CollectionFailure('configuration');
        }

        $deadline = hrtime(true) / 1e9 + self::COLLECTION_DURATION;
        $utc = new DateTimeZone('UTC');
        $from = $from->setTimezone($utc);
        $asOf = $asOf->setTimezone($utc);
        $monitorIds = array_unique($monitorIds);
        sort($monitorIds, SORT_STRING);

        $monitors = [];
        $incidents = [];
        foreach ($monitorIds as $monitorId) {
            try {
                $response = $this->get('/api/v2/monitors/'.rawurlencode($monitorId), $token, $deadline);
                $monitors[] = $this->monitor($response->data ?? null, $monitorId);
                foreach ($this->incidents($monitorId, $token, $from, $asOf, $deadline) as $incident) {
                    $id = $incident['id'];
                    if (isset($incidents[$id]) && $incidents[$id] !== $incident) {
                        throw new CollectionFailure('incomplete');
                    }
                    $incidents[$id] = $incident;
                }
            } catch (CollectionFailure $failure) {
                if ($monitors !== [] && $failure->reason === 'unavailable') {
                    throw new CollectionFailure('incomplete', $failure->retryAt);
                }

                throw $failure;
            }
        }

        ksort($incidents, SORT_STRING);

        return ['monitors' => $monitors, 'incidents' => array_values($incidents)];
    }

    /** @return iterable<Incident> */
    private function incidents(
        string $monitorId,
        #[\SensitiveParameter] string $token,
        DateTimeImmutable $from,
        DateTimeImmutable $asOf,
        float $deadline,
    ): iterable {
        $query = [
            'monitor_id' => $monitorId,
            // The API date filter does not specify a timezone or upper-bound inclusivity.
            'from' => $from->modify('-1 day')->format('Y-m-d'),
            'sort' => '-started_at',
            'per_page' => 50,
        ];
        $windowStart = $from->format(self::TIMESTAMP_FORMAT);
        $windowEnd = $asOf->format(self::TIMESTAMP_FORMAT);

        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $response = $this->get('/api/v5/incidents', $token, $deadline, $query + ['page' => $page]);
            $data = $response->data ?? null;
            $pagination = $response->pagination ?? null;
            if (!is_array($data) || !$pagination instanceof stdClass || !property_exists($pagination, 'next')) {
                throw new CollectionFailure('incomplete');
            }

            foreach ($data as $item) {
                $incident = $this->incident($item, $monitorId);
                if ($incident['started_at'] >= $windowStart && $incident['started_at'] <= $windowEnd) {
                    yield $incident;
                }
            }

            // Use only the continuation signal. Keep the original scope and destination.
            $next = $pagination->next;
            if ($next === null) {
                return;
            }
            if (!is_string($next) || trim($next) === '') {
                throw new CollectionFailure('incomplete');
            }
        }

        throw new CollectionFailure('incomplete');
    }

    /** @param array<string, string|int> $query */
    private function get(string $path, #[\SensitiveParameter] string $token, float $deadline, array $query = []): stdClass
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; ++$attempt) {
            $remaining = $deadline - hrtime(true) / 1e9;
            if ($remaining <= 0) {
                break;
            }

            try {
                $response = $this->http->request('GET', self::BASE_URL.$path, [
                    'auth_bearer' => $token,
                    'headers' => ['Accept' => 'application/json'],
                    'query' => $query,
                    'max_redirects' => 0,
                    'timeout' => min(self::IDLE_TIMEOUT, $remaining),
                    'max_duration' => min(self::REQUEST_DURATION, $remaining),
                    'extra' => ['trace_content' => false],
                ]);
                $status = $response->getStatusCode();
                if ($status === 200) {
                    $payload = json_decode($response->getContent(false), false, 32, JSON_THROW_ON_ERROR);
                    if (!$payload instanceof stdClass) {
                        throw new CollectionFailure('incomplete');
                    }

                    return $payload;
                }

                $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? null;
                $response->cancel();
                if ($status === 429) {
                    throw new CollectionFailure('rate_limited', $this->retryAt($retryAfter));
                }
                if ($status === 408 || $status >= 500) {
                    $retryAt = $this->retryAt($retryAfter);
                    if ($retryAt !== null && $retryAt > ($this->clock?->now() ?? new DateTimeImmutable())) {
                        throw new CollectionFailure('unavailable', $retryAt);
                    }

                    continue;
                }

                throw new CollectionFailure($status >= 400 ? 'configuration' : 'incomplete');
            } catch (TransportExceptionInterface) {
                continue;
            } catch (JsonException) {
                throw new CollectionFailure('incomplete');
            }
        }

        throw new CollectionFailure('unavailable');
    }

    private function retryAt(?string $retryAfter): ?DateTimeImmutable
    {
        if ($retryAfter === null) {
            return null;
        }

        $retryAfter = trim($retryAfter);
        $now = ($this->clock?->now() ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'));
        if (preg_match('/\A[0-9]{1,9}\z/', $retryAfter) === 1) {
            return $now->setTimestamp($now->getTimestamp() + (int) $retryAfter);
        }

        $format = 'D, d M Y H:i:s \G\M\T';
        $date = DateTimeImmutable::createFromFormat('!'.$format, $retryAfter, $now->getTimezone());

        return $date !== false && $date->format($format) === $retryAfter ? $date : null;
    }

    /** @return Monitor */
    private function monitor(mixed $item, string $monitorId): array
    {
        $attributes = $this->attributes($item, 'monitor');
        if (($item->id ?? null) !== $monitorId) {
            throw new CollectionFailure('incomplete');
        }

        $name = $attributes->pronounceable_name ?? null;
        $status = $attributes->status ?? null;
        if (!is_string($name) || trim($name) === '' || !in_array($status, self::MONITOR_STATUSES, true)) {
            throw new CollectionFailure('incomplete');
        }

        return [
            'id' => $monitorId,
            'name' => $name,
            'status' => $status,
            'checked_at' => $this->nullableTimestamp($attributes, 'last_checked_at'),
        ];
    }

    /** @return Incident */
    private function incident(mixed $item, string $monitorId): array
    {
        $attributes = $this->attributes($item, 'incident');
        $id = $item->id ?? null;
        $status = $attributes->status ?? null;
        $monitor = $item->relationships->monitor->data ?? null;
        if (!is_string($id) || preg_match('/\A[0-9]+\z/', $id) !== 1 || !in_array($status, self::INCIDENT_STATUSES, true)
            || !$monitor instanceof stdClass || ($monitor->type ?? null) !== 'monitor' || ($monitor->id ?? null) !== $monitorId
        ) {
            throw new CollectionFailure('incomplete');
        }
        $startedAt = $this->timestamp($attributes->started_at ?? null);
        $resolvedAt = $this->nullableTimestamp($attributes, 'resolved_at');
        if (($status === 'Resolved') !== ($resolvedAt !== null) || ($resolvedAt !== null && $resolvedAt < $startedAt)) {
            throw new CollectionFailure('incomplete');
        }

        return [
            'id' => $id,
            'monitor_id' => $monitorId,
            'status' => strtolower($status),
            'started_at' => $startedAt,
            'resolved_at' => $resolvedAt,
        ];
    }

    /** @phpstan-assert stdClass $item */
    private function attributes(mixed $item, string $type): stdClass
    {
        if (!$item instanceof stdClass || ($item->type ?? null) !== $type || !($item->attributes ?? null) instanceof stdClass) {
            throw new CollectionFailure('incomplete');
        }

        return $item->attributes;
    }

    private function nullableTimestamp(stdClass $item, string $field): ?string
    {
        if (!property_exists($item, $field)) {
            throw new CollectionFailure('incomplete');
        }

        return $item->$field === null ? null : $this->timestamp($item->$field);
    }

    private function timestamp(mixed $value): string
    {
        if (!is_string($value)
            || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $value) !== 1
        ) {
            throw new CollectionFailure('incomplete');
        }

        try {
            $date = new DateTimeImmutable($value);
        } catch (DateMalformedStringException) {
            throw new CollectionFailure('incomplete');
        }
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw new CollectionFailure('incomplete');
        }

        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::TIMESTAMP_FORMAT);
    }
}
