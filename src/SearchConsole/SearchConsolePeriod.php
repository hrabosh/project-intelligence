<?php

declare(strict_types=1);

namespace App\SearchConsole;

final readonly class SearchConsolePeriod
{
    public const string TIMEZONE = 'America/Los_Angeles';

    private function __construct(public string $start, public string $end)
    {
    }

    public static function sourceDate(\DateTimeImmutable $instant): \DateTimeImmutable
    {
        return $instant->setTimezone(new \DateTimeZone(self::TIMEZONE))->setTime(0, 0);
    }

    public static function parse(string $date): \DateTimeImmutable
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone(self::TIMEZONE));
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException('Zadejte datum ve formátu RRRR-MM-DD.');
        }

        return $parsed;
    }

    public static function ending(\DateTimeImmutable $end): self
    {
        return new self($end->modify('-6 days')->format('Y-m-d'), $end->format('Y-m-d'));
    }

    /** @return list<string> */
    public function days(): array
    {
        $day = self::parse($this->start);
        $days = [];
        for ($i = 0; $i < 7; ++$i) {
            $days[] = $day->modify(sprintf('+%d days', $i))->format('Y-m-d');
        }

        return $days;
    }
}
