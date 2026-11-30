<?php

declare(strict_types=1);

namespace App\Ga4;

final readonly class CollectGa4
{
    public function __construct(
        public string $projectId,
        public int $runId,
    ) {
    }
}
