<?php

declare(strict_types=1);

namespace App\Brief;

final readonly class BriefSettings
{
    public function __construct(
        public bool $enabled,
        public int $dailyBudgetMicros,
        public int $maxConcurrent,
    ) {
    }
}
