<?php

declare(strict_types=1);

namespace App\Core\Attribution;

use InvalidArgumentException;

final class MoneyMinorUnits
{
    public static function fromDecimal(int|string $amount): int
    {
        $amount = trim((string) $amount);

        if (! preg_match('/^([+-]?)(\d+)(?:\.(\d{1,2}))?$/', $amount, $matches)) {
            throw new InvalidArgumentException('Money must be a decimal string with at most two fractional digits.');
        }

        $whole = (int) $matches[2];
        $fraction = (int) str_pad($matches[3] ?? '', 2, '0');
        $minor = ($whole * 100) + $fraction;

        return ($matches[1] ?? '') === '-' ? -$minor : $minor;
    }

    public static function toDecimal(int $minorUnits): string
    {
        $sign = $minorUnits < 0 ? '-' : '';
        $absolute = abs($minorUnits);

        return $sign.intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
