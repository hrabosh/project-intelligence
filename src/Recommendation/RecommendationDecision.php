<?php

declare(strict_types=1);

namespace App\Recommendation;

enum RecommendationDecision: string
{
    case Accept = 'accept';
    case Defer = 'defer';
    case Reject = 'reject';
    case Done = 'done';

    public function statusAfter(string $status): ?string
    {
        return match ($this) {
            self::Accept => in_array($status, ['new', 'deferred'], true) ? 'accepted' : null,
            self::Defer => in_array($status, ['new', 'accepted', 'deferred'], true) ? 'deferred' : null,
            self::Reject => in_array($status, ['new', 'accepted', 'deferred'], true) ? 'rejected' : null,
            self::Done => $status === 'accepted' ? 'done' : null,
        };
    }
}
