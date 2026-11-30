<?php

declare(strict_types=1);

namespace App\SearchConsole;

use DateTimeImmutable;
use RuntimeException;

final class SearchConsoleFailure extends RuntimeException
{
    /** @param 'configuration'|'incomplete'|'unavailable'|'rate_limited' $reason */
    public function __construct(
        public readonly string $reason,
        public readonly ?DateTimeImmutable $retryAt = null,
    ) {
        parent::__construct($reason);
    }
}
