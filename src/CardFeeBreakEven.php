<?php

declare(strict_types=1);

/**
 * Shared card-fee break-even for domain and SSL price checks.
 *
 * break_even_usd = ceil_cents((cost + fixed) / (1 − percent/100))
 */

namespace Box\Mod\Enombalance;

final class CardFeeBreakEven
{
    public const DEFAULT_FIXED_USD = 0.36;

    public const DEFAULT_PERCENT = 3.95;

    public static function parseFixed(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_FIXED_USD;
        }
        if (!is_numeric($value)) {
            return null;
        }
        $n = (float) $value;
        if ($n < 0.0 || $n > 5.0) {
            return null;
        }

        return $n;
    }

    public static function parsePercent(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_PERCENT;
        }
        if (!is_numeric($value)) {
            return null;
        }
        $n = (float) $value;
        if ($n < 0.0 || $n > 15.0) {
            return null;
        }

        return $n;
    }

    /**
     * Rounds break-even up to the next cent (USD).
     */
    public static function breakEvenUsd(float $costUsd, float $fixedUsd, float $percent): float
    {
        $rate = $percent / 100.0;
        if ($rate >= 1.0) {
            throw new \InvalidArgumentException('percent must be below 100');
        }

        return ceil(((($costUsd + $fixedUsd) / (1.0 - $rate)) * 100.0)) / 100.0;
    }

    /**
     * Same formula as legacy SslPriceSync (fixed 0.36, rate 0.0395) with cent rounding.
     */
    public static function sslLegacyBreakEven(float $costUsd): float
    {
        $raw = ($costUsd + self::DEFAULT_FIXED_USD) / (1.0 - 0.0395);

        return ceil($raw * 100.0) / 100.0;
    }

    public static function belowReason(string $field, float $retailUsd, float $costUsd, float $fixedUsd, float $percent): ?string
    {
        $breakEven = self::breakEvenUsd($costUsd, $fixedUsd, $percent);
        if ($retailUsd >= $breakEven) {
            return null;
        }
        $fmt = static fn (float $n): string => number_format($n, 2, '.', '');

        return 'Below break-even: ' . $field . ' ' . $fmt($retailUsd) . ' < ' . $fmt($breakEven) . ' (cost ' . $fmt($costUsd) . ')';
    }

    /**
     * @return array{fixed: float, percent: float}
     */
    public static function defaults(): array
    {
        return ['fixed' => self::DEFAULT_FIXED_USD, 'percent' => self::DEFAULT_PERCENT];
    }
}