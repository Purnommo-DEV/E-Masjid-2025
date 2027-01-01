<?php

namespace App\Domain\FinancialV2;

use Closure;
use DomainException;

final class DistributionPeriodWriteGuard
{
    private static int $depth = 0;

    public static function withinEdit(Closure $edit): mixed
    {
        self::$depth++;

        try {
            return $edit();
        } finally {
            self::$depth--;
        }
    }

    public static function assertEdit(): void
    {
        if (self::$depth === 0) {
            throw new DomainException('Periode penyaluran hanya dapat diubah melalui layanan yang diaudit.');
        }
    }
}
