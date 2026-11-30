<?php

declare(strict_types=1);

namespace App\Operations;

use DateTimeImmutable;
use RuntimeException;

final class CollectionFailure extends RuntimeException
{
    /** @param 'configuration'|'incomplete'|'unavailable'|'rate_limited' $reason */
    public function __construct(
        public readonly string $reason,
        public readonly ?DateTimeImmutable $retryAt = null,
    ) {
        parent::__construct($reason);
    }
}
