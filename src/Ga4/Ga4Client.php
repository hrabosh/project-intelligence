<?php

declare(strict_types=1);

namespace App\Ga4;

use App\Google\GoogleReadApi;
use App\Google\GoogleReadFailure;
use SensitiveParameter;
use stdClass;

/**
 * @phpstan-type Report array{values:array<string,string>,quality:list<string>,metadata:?stdClass}
 * @phpstan-type Window array{sessions:?int,days:int,events:array<string,?string>,sessions_quality:list<string>,events_quality:list<string>,coverage_metadata:?stdClass,sessions_metadata:?stdClass,events_metadata:?stdClass}
 * @phpstan-type Payload array{current:Window,previous:Window}
 */
final class Ga4Client
{
    private const string SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';

    public function __construct(private readonly GoogleReadApi $google)
    {
    }

    /** @param list<string> $events
     *  @return Payload
     */
    public function collect(
        string $property,
        string $credentialEnv,
        string $timezone,
        array $events,
        Ga4Period $current,
        Ga4Period $previous,
        #[SensitiveParameter] ?string $managedCredential = null,
    ): array {
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $property)) {
            throw new GoogleReadFailure('configuration');
        }
        $token = $this->google->authorize($credentialEnv, 'GA4_', self::SCOPE, $managedCredential);
        $url = 'https://analyticsdata.googleapis.com/v1beta/properties/'.$property.':runReport';

        return [
            'current' => $this->window($url, $token, $timezone, $events, $current),
            'previous' => $this->window($url, $token, $timezone, $events, $previous),
        ];
    }

    /** @param list<string> $events
     *  @return Window
     */
    private function window(string $url, #[SensitiveParameter] string $token, string $timezone, array $events, Ga4Period $period): array
    {
        $coverage = $this->report($url, $token, $timezone, $period, 'date', 'sessions', Ga4Period::DAYS);
        $sessions = $this->report($url, $token, $timezone, $period, null, 'sessions', 1);
        $eventReport = $events === [] ? null : $this->report($url, $token, $timezone, $period, 'eventName', 'keyEvents', count($events), $events);
        $quality = [...$coverage['quality'], ...$sessions['quality']];
        $days = count($coverage['values']);
        if ($days !== Ga4Period::DAYS) {
            $quality[] = 'missing_days';
        }
        $total = null;
        if (isset($sessions['values'][''])) {
            $total = filter_var($sessions['values'][''], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($total === false) {
                throw new GoogleReadFailure('incomplete');
            }
        } else {
            $quality[] = 'missing_total';
        }

        $counts = [];
        $eventQuality = $eventReport['quality'] ?? [];
        foreach ($events as $event) {
            $count = $eventReport['values'][$event] ?? null;
            $counts[$event] = $count === '0' && ($quality !== [] || $eventQuality !== []) ? null : $count;
        }

        return [
            'sessions' => $total === 0 && $quality !== [] ? null : $total,
            'days' => $days,
            'events' => $counts,
            'sessions_quality' => array_values(array_unique($quality)),
            'events_quality' => $eventQuality,
            'coverage_metadata' => $coverage['metadata'],
            'sessions_metadata' => $sessions['metadata'],
            'events_metadata' => $eventReport['metadata'] ?? null,
        ];
    }

    /** @param list<string> $events
     *  @return Report
     */
    private function report(
        string $url,
        #[SensitiveParameter] string $token,
        string $timezone,
        Ga4Period $period,
        ?string $dimension,
        string $metric,
        int $limit,
        array $events = [],
    ): array {
        $request = [
            'dateRanges' => [['startDate' => $period->start, 'endDate' => $period->end]],
            'dimensions' => $dimension === null ? [] : [['name' => $dimension]],
            'metrics' => [['name' => $metric]],
            'limit' => (string) $limit,
            'keepEmptyRows' => true,
        ];
        if ($events !== []) {
            $request['dimensionFilter'] = ['filter' => [
                'fieldName' => 'eventName', 'inListFilter' => ['values' => $events, 'caseSensitive' => true],
            ]];
        }
        $response = $this->google->post($url, [
            'headers' => ['Accept' => 'application/json'],
            'auth_bearer' => $token,
            'json' => $request,
        ]);
        $metadata = $response->metadata ?? null;
        if (property_exists($response, 'error') || ($metadata !== null && !$metadata instanceof stdClass)) {
            throw new GoogleReadFailure('incomplete');
        }
        $quality = $this->quality($metadata, $timezone);
        $rows = $response->rows ?? [];
        $rowCount = $response->rowCount ?? 0;
        if (!is_array($rows) || !array_is_list($rows) || !is_int($rowCount) || $rowCount < 0 || count($rows) > $limit) {
            throw new GoogleReadFailure('incomplete');
        }
        if ($rowCount !== count($rows)) {
            $quality[] = 'truncated';
        }
        if ($rows !== []) {
            if ($dimension !== null) {
                $this->checkHeader($response->dimensionHeaders ?? null, $dimension);
            } elseif (($response->dimensionHeaders ?? []) !== []) {
                throw new GoogleReadFailure('incomplete');
            }
            $this->checkHeader($response->metricHeaders ?? null, $metric);
        }

        $values = [];
        foreach ($rows as $row) {
            if (!$row instanceof stdClass) {
                throw new GoogleReadFailure('incomplete');
            }
            if ($dimension === null && ($row->dimensionValues ?? []) !== []) {
                throw new GoogleReadFailure('incomplete');
            }
            $key = $dimension === null ? '' : $this->value($row->dimensionValues ?? null);
            $value = $this->value($row->metricValues ?? null);
            if (isset($values[$key]) || !preg_match('/\A(?:0|[1-9][0-9]{0,18})(?:\.[0-9]{1,16})?\z/', $value)) {
                throw new GoogleReadFailure('incomplete');
            }
            if ($dimension === 'date') {
                if (!preg_match('/\A([0-9]{4})([0-9]{2})([0-9]{2})\z/', $key, $parts)
                    || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
                    || $key < str_replace('-', '', $period->start) || $key > str_replace('-', '', $period->end)
                ) {
                    throw new GoogleReadFailure('incomplete');
                }
            } elseif ($dimension !== null && !in_array($key, $events, true)) {
                throw new GoogleReadFailure('incomplete');
            }
            $values[$key] = str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
        }

        return ['values' => $values, 'quality' => $quality, 'metadata' => $metadata === null ? null : self::canonicalObject($metadata)];
    }

    private static function canonicalObject(stdClass $object): stdClass
    {
        $fields = get_object_vars($object);
        ksort($fields, SORT_STRING);

        return (object) array_map(self::canonicalField(...), $fields);
    }

    private static function canonicalField(mixed $value): mixed
    {
        return match (true) {
            $value instanceof stdClass => self::canonicalObject($value),
            is_array($value) => array_map(self::canonicalField(...), $value),
            default => $value,
        };
    }

    /** @return list<string> */
    private function quality(?stdClass $metadata, string $timezone): array
    {
        if ($metadata === null || !isset($metadata->timeZone)) {
            return ['metadata_missing', ...$this->metadataFlags($metadata)];
        }
        if ($metadata->timeZone !== $timezone) {
            throw new GoogleReadFailure('configuration');
        }

        return $this->metadataFlags($metadata);
    }

    /** @return list<string> */
    private function metadataFlags(?stdClass $metadata): array
    {
        $flags = [];
        foreach (['subjectToThresholding' => 'thresholded', 'dataLossFromOtherRow' => 'other_row'] as $field => $flag) {
            if (($metadata->$field ?? false) !== false) {
                $flags[] = $flag;
            }
        }
        foreach ([
            'samplingMetadatas' => 'sampled',
            'dataTruncationReasons' => 'truncated',
            'emptyReason' => 'empty',
        ] as $field => $flag) {
            if (!in_array($metadata->$field ?? null, [null, [], ''], true)) {
                $flags[] = $flag;
            }
        }
        $restriction = $metadata->schemaRestrictionResponse ?? null;
        if ($restriction !== null && (!$restriction instanceof stdClass || ($restriction->activeMetricRestrictions ?? []) !== [])) {
            $flags[] = 'restricted';
        }

        return $flags;
    }

    private function checkHeader(mixed $header, string $name): void
    {
        if (!is_array($header) || !array_is_list($header) || count($header) !== 1
            || !$header[0] instanceof stdClass || ($header[0]->name ?? null) !== $name
        ) {
            throw new GoogleReadFailure('incomplete');
        }
    }

    private function value(mixed $items): string
    {
        if (!is_array($items) || !array_is_list($items) || count($items) !== 1
            || !$items[0] instanceof stdClass || !is_string($items[0]->value ?? null)
        ) {
            throw new GoogleReadFailure('incomplete');
        }

        return $items[0]->value;
    }
}
