<?php

declare(strict_types=1);

namespace App\ProductMetrics;

use stdClass;

/**
 * @phpstan-type Metric array{metric:string,unit:string,value:?int,dimensions:array{platform?:string}}
 */
final readonly class IntakePayload
{
    public const int MAX_BYTES = 32768;
    public const int MAX_VERSION = 2147483647;
    public const int EXACT_INTEGER_LIMIT = 9007199254740991;
    public const string NAME = '[a-z][a-z0-9_]{0,47}';
    public const string UNIT = '(?:count|minor_[A-Z]{3})';
    public const array PLATFORMS = ['web', 'ios', 'android'];

    /** @param list<Metric> $metrics */
    private function __construct(
        public string $dataset,
        public int $definitionVersion,
        public int $revision,
        public string $start,
        public string $end,
        public string $timezone,
        public string $completeness,
        public array $metrics,
    ) {
    }

    public static function parse(string $json): self
    {
        try {
            $data = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new IntakeFailure(400, 'invalid_json');
        }

        if (!$data instanceof stdClass || !self::hasFields($data, ['dataset', 'definition_version', 'revision', 'period', 'completeness', 'metrics'])
            || !is_string($data->dataset) || !preg_match('/\A'.self::NAME.'\z/', $data->dataset)
            || !self::isVersion($data->definition_version) || !self::isVersion($data->revision)
            || !in_array($data->completeness, ['complete', 'partial'], true)
            || !$data->period instanceof stdClass || !self::hasFields($data->period, ['start', 'end', 'timezone'])
            || !is_array($data->metrics) || !array_is_list($data->metrics) || $data->metrics === [] || count($data->metrics) > 40
        ) {
            throw new IntakeFailure(422, 'invalid_payload');
        }
        $start = self::date($data->period->start);
        $end = self::date($data->period->end);
        $timezone = $data->period->timezone;
        if ($start->modify('+1 day') != $end || !is_string($timezone) || !self::isTimezone($timezone)) {
            throw new IntakeFailure(422, 'invalid_period');
        }

        $sourceZone = new \DateTimeZone($timezone);
        foreach ([$start, $end] as $day) {
            $label = $day->format('Y-m-d');
            $localDate = new \DateTimeImmutable($label.' 12:00:00', $sourceZone);
            if ($localDate->format('Y-m-d') !== $label) {
                throw new IntakeFailure(422, 'invalid_period');
            }
        }

        $metrics = [];
        foreach ($data->metrics as $entry) {
            $metric = self::metric($entry, $data->completeness === 'complete');
            $key = $metric['metric'].':'.($metric['dimensions']['platform'] ?? '');
            if (isset($metrics[$key])) {
                throw new IntakeFailure(422, 'duplicate_metric');
            }

            $metrics[$key] = $metric;
        }
        ksort($metrics, SORT_STRING);

        return new self($data->dataset, $data->definition_version, $data->revision, $start->format('Y-m-d'),
            $end->format('Y-m-d'), $timezone, $data->completeness, array_values($metrics));
    }

    public function digest(): string
    {
        return hash('sha256', json_encode([
            1, $this->dataset, $this->definitionVersion, $this->revision, $this->start, $this->end,
            $this->timezone, $this->completeness, $this->metrics,
        ], JSON_THROW_ON_ERROR));
    }

    public static function isTimezone(string $value): bool
    {
        return in_array($value, \DateTimeZone::listIdentifiers(), true)
            || (str_starts_with($value, 'Etc/')
                && in_array($value, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true));
    }

    public static function isVersion(mixed $value): bool
    {
        return is_int($value) && $value > 0 && $value <= self::MAX_VERSION;
    }

    private static function date(mixed $value): \DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)
            || $value < '0001-01-01'
        ) {
            throw new IntakeFailure(422, 'invalid_period');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new IntakeFailure(422, 'invalid_period');
        }

        return $date;
    }

    /** @return Metric */
    private static function metric(mixed $entry, bool $complete): array
    {
        if (!$entry instanceof stdClass
            || !self::hasFields($entry, ['metric', 'unit', 'value'], ['dimensions'])
            || !is_string($entry->metric) || !preg_match('/\A'.self::NAME.'\z/', $entry->metric)
            || !is_string($entry->unit) || !preg_match('/\A'.self::UNIT.'\z/', $entry->unit)
        ) {
            throw new IntakeFailure(422, 'invalid_metric');
        }
        $value = $entry->value;
        if ($value === null ? $complete
            : (!is_int($value) || $value > self::EXACT_INTEGER_LIMIT || $value < -self::EXACT_INTEGER_LIMIT
                || ($entry->unit === 'count' && $value < 0))
        ) {
            throw new IntakeFailure(422, 'invalid_value');
        }

        $dimension = [];
        if (property_exists($entry, 'dimensions')) {
            if (!$entry->dimensions instanceof stdClass || !self::hasFields($entry->dimensions, [], ['platform'])) {
                throw new IntakeFailure(422, 'invalid_dimension');
            }
            if (property_exists($entry->dimensions, 'platform')) {
                if (!in_array($entry->dimensions->platform, self::PLATFORMS, true)) {
                    throw new IntakeFailure(422, 'invalid_dimension');
                }
                $dimension = ['platform' => $entry->dimensions->platform];
            }
        }

        return ['metric' => $entry->metric, 'unit' => $entry->unit, 'value' => $value, 'dimensions' => $dimension];
    }

    /** @param list<string> $required
     *  @param list<string> $optional
     */
    private static function hasFields(stdClass $value, array $required, array $optional = []): bool
    {
        $keys = array_keys(get_object_vars($value));

        return array_diff($required, $keys) === [] && array_diff($keys, $required, $optional) === [];
    }
}
