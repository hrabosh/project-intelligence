<?php

declare(strict_types=1);

namespace App\Operations;

final class MonitorCheck
{
    public static function verifiedAt(
        string $status,
        ?string $checkedAt,
        \DateTimeImmutable $earliest,
        \DateTimeImmutable $latest,
    ): ?\DateTimeImmutable {
        if ($checkedAt === null || !in_array($status, ['up', 'down'], true)) {
            return null;
        }

        $time = new \DateTimeImmutable($checkedAt);

        return $time >= $earliest && $time <= $latest ? $time : null;
    }
}
