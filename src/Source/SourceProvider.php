<?php

declare(strict_types=1);

namespace App\Source;

enum SourceProvider: string
{
    case BetterStack = 'better-stack';
    case SearchConsole = 'search-console';
    case Ga4 = 'ga4';

    public function label(): string
    {
        return match ($this) {
            self::BetterStack => 'Better Stack',
            self::SearchConsole => 'Search Console',
            self::Ga4 => 'Google Analytics 4',
        };
    }
}
