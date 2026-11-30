<?php

declare(strict_types=1);

namespace App\Operations;

final readonly class CollectOperations
{
    public function __construct(
        public string $projectId,
        public int $runId,
    ) {
    }
}
