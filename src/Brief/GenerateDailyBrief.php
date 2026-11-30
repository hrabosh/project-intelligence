<?php

declare(strict_types=1);

namespace App\Brief;

final readonly class GenerateDailyBrief
{
    public function __construct(public string $projectId, public int $runId)
    {
    }
}
