<?php

declare(strict_types=1);

namespace App\Brief;

final readonly class ModelResult
{
    /** @param 'success'|'timeout'|'unavailable'|'invalid_output'|'configuration' $status */
    public function __construct(
        public string $status,
        public ?string $json = null,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
        public ?int $latencyMs = null,
        public bool $requestSent = true,
    ) {
    }
}
