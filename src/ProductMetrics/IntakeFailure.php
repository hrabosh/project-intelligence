<?php

declare(strict_types=1);

namespace App\ProductMetrics;

final class IntakeFailure extends \RuntimeException
{
    public function __construct(public readonly int $status, string $reason)
    {
        parent::__construct($reason);
    }
}
