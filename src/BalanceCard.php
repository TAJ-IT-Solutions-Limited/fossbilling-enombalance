<?php

declare(strict_types=1);

/**
 * One GetBalance result: the raw reading that is cached, and the dashboard card made from it
 * in the reader's language.
 *
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance;

final class BalanceCard
{
    public const CACHE_SECONDS = 900;

    /**
     * Every card has these keys, so the widget renders under strict_variables.
     */
    public const KEYS = ['state', 'locale', 'dir', 'title', 'balance', 'amount', 'available_label', 'detail', 'low', 'low_label', 'updated_at', 'refresh_in_progress', 'refresh_message'];

    /**
     * The language-neutral reading. This is what the cache holds.
     *
     * @param array<string, mixed> $result
     * @return array{ok: bool, amount: ?float, available: ?float, error: string, at: string}
     */
    public static function reading(array $result, \DateTimeImmutable $at): array
    {
        $amount = self::number($result['balance'] ?? null);
        $ok = !empty($result['ok']) && $amount !== null;

        return [
            'ok' => $ok,
            'amount' => $ok ? $amount : null,
            'available' => $ok ? self::number($result['available_balance'] ?? null) : null,
            'error' => $ok ? '' : self::redactedError($result),
            'at' => $at->format(\DATE_ATOM),
        ];
    }

    /**
     * A threshold is a finite number above zero. Anything else means no threshold.
     */
    public static function threshold(mixed $raw): ?float
    {
        $value = self::number($raw);

        return $value !== null && $value > 0.0 ? $value : null;
    }

    /**
     * @param array<string, mixed> $reading
     */
    public static function isLow(array $reading, ?float $threshold): bool
    {
        $threshold = self::threshold($threshold);
        $amount = $reading['amount'] ?? null;

        return $threshold !== null && !empty($reading['ok']) && is_float($amount) && is_finite($amount) && $amount < $threshold;
    }

    /**
     * @param array<string, mixed> $reading
     */
    public static function shouldAlert(?float $threshold, array $reading, ?string $lastAlertDay, \DateTimeImmutable $now): bool
    {
        return self::isLow($reading, $threshold) && $lastAlertDay !== $now->format('Y-m-d');
    }

    /**
     * @param array<string, mixed> $reading
     * @return array<string, mixed>
     */
    public static function present(array $reading, string $locale, ?float $threshold): array
    {
        $arabic = str_starts_with(strtolower($locale), 'ar');
        $updated = self::time($reading['at'] ?? '');
        $card = array_fill_keys(self::KEYS, null);
        $card['locale'] = $arabic ? 'ar' : 'en';
        $card['dir'] = $arabic ? 'rtl' : 'ltr';
        $card['low'] = false;
        $card['low_label'] = $arabic ? 'الرصيد منخفض' : 'Low balance';
        $card['updated_at'] = $updated;
        $card['refresh_in_progress'] = false;

        if (empty($reading['ok']) || !is_float($reading['amount'] ?? null)) {
            $card['state'] = 'error';
            $card['title'] = $arabic ? 'تعذر قراءة رصيد Enom' : 'Could not read Enom balance';
            $detail = (string) ($reading['error'] ?? '');
            $card['detail'] = $detail === '' ? null : $detail;

            return $card;
        }

        $balance = self::money($reading['amount']);
        $card['balance'] = $balance;
        $card['amount'] = $reading['amount'];
        $card['title'] = $arabic
            ? 'رصيد Enom: ' . $balance . ' (تم التحديث ' . $updated . ')'
            : 'Enom balance: ' . $balance . ' (updated ' . $updated . ')';
        if (is_float($reading['available'] ?? null)) {
            $available = self::money($reading['available']);
            $card['available_label'] = $arabic ? 'المتاح للشراء: ' . $available : 'Available for purchases: ' . $available;
        }
        $card['low'] = self::isLow($reading, $threshold);
        $card['state'] = $card['low'] ? 'low' : 'ok';

        return $card;
    }

    /**
     * The alert email does not follow the language of whoever triggered the read.
     *
     * @param array<string, mixed> $reading
     * @return array{subject: string, body: string}
     */
    public static function alertText(array $reading, float $threshold): array
    {
        $balance = self::money((float) ($reading['amount'] ?? 0.0));
        $limit = self::money($threshold);

        return [
            'subject' => 'Low Enom balance — رصيد Enom منخفض',
            'body' => 'Enom balance: ' . $balance . ', below the threshold of ' . $limit . ".\n"
                . 'رصيد Enom: ' . $balance . '، أقل من الحد ' . $limit . '.',
        ];
    }

    /**
     * Enom sends amounts as text, with or without thousands separators ("1,500.00").
     */
    public static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $number = (float) $value;
        } elseif (is_string($value)) {
            $text = trim($value);
            $text = str_starts_with($text, '$') ? substr($text, 1) : $text;
            if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $text) === 1) {
                $text = str_replace(',', '', $text);
            }
            if (preg_match('/^-?\d+(\.\d+)?$/', $text) !== 1) {
                return null;
            }
            $number = (float) $text;
        } else {
            return null;
        }

        return is_finite($number) ? $number : null;
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function redactedError(array $result): string
    {
        $text = trim((string) ($result['error'] ?? ''));
        if ($text === '') {
            return '';
        }
        $text = preg_replace('/(uid|pw|password|token)=[^&\s]+/i', '$1=[redacted]', $text) ?? $text;

        return mb_substr($text, 0, 180);
    }

    private static function money(float $value): string
    {
        return '$' . number_format($value, 2, '.', ',');
    }

    private static function time(mixed $at): string
    {
        try {
            return is_string($at) && $at !== '' ? (new \DateTimeImmutable($at))->format('H:i') : '';
        } catch (\Throwable $e) {
            return '';
        }
    }
}
