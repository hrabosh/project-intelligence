<?php

declare(strict_types=1);

namespace App\Ga4;

final readonly class Ga4Period
{
    public const int DAYS = 7;
    private const int PROCESSING_DAYS = 7;

    private function __construct(public string $start, public string $end)
    {
    }

    /** @return array{self,self} Current and previous adjacent windows in the property's calendar. */
    public static function pair(string $end): array
    {
        $day = self::parse($end);
        $currentStart = $day->modify('-6 days');

        return [
            new self($currentStart->format('Y-m-d'), $end),
            new self($day->modify('-13 days')->format('Y-m-d'), $day->modify('-7 days')->format('Y-m-d')),
        ];
    }

    public static function eligibleEnd(\DateTimeImmutable $now, string $timezone): string
    {
        // Google can receive data up to seven days late. Exclude the current local day too.
        return $now->setTimezone(new \DateTimeZone($timezone))->modify('-'.(self::PROCESSING_DAYS + 1).' days')->format('Y-m-d');
    }

    public static function isTimezone(string $timezone): bool
    {
        return in_array($timezone, \DateTimeZone::listIdentifiers(), true)
            || (str_starts_with($timezone, 'Etc/')
                && in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true));
    }

    public static function parse(string $date): \DateTimeImmutable
    {
        if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date)) {
            throw new \InvalidArgumentException('Očekává se datum RRRR-MM-DD.');
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException('Neplatné datum.');
        }

        return $day;
    }
}
