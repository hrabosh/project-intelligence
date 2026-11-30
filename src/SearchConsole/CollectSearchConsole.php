<?php

declare(strict_types=1);

namespace App\SearchConsole;

final readonly class CollectSearchConsole
{
    public function __construct(
        public string $projectId,
        public int $runId,
    ) {
    }
}
