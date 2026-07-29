<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Prices are stored as decimals but arithmetic on them is done in integer
 * minor units (piastres, cents). Multiplying a float price by a quantity and
 * summing the results is how order totals end up a penny out.
 */
final class Money
{
    public static function toMinorUnits(string|float|int $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function toDecimalString(int $minorUnits): string
    {
        return number_format($minorUnits / 100, 2, '.', '');
    }

    /**
     * @param  array<int, array{unit_price: string|float|int, quantity: int}>  $lines
     */
    public static function sumLines(array $lines): int
    {
        return array_sum(array_map(
            fn (array $line) => self::toMinorUnits($line['unit_price']) * $line['quantity'],
            $lines,
        ));
    }
}
