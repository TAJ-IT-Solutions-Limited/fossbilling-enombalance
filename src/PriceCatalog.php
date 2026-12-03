<?php

declare(strict_types=1);

/**
 * Public TLD catalog for the storefront. Prices only: no cost, no registrar.
 *
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance;

final class PriceCatalog
{
    public const CACHE_KEY = 'enombalance_catalog';

    public const CACHE_SECONDS = 600;

    public const SQL = 'SELECT tld, price_registration, price_renew, price_transfer, allow_transfer, updated_at FROM tld WHERE active = 1 AND allow_register = 1 ORDER BY tld ASC';

    /**
     * @param list<array<string, mixed>> $tlds rows of {@see self::SQL}
     * @param list<string> $extraBlocklist
     * @return list<array{tld: string, register: string, renew: string, transfer: string|null, currency: string, updated_at: string|null}>
     */
    public static function rows(array $tlds, string $currency, array $extraBlocklist = []): array
    {
        $out = [];
        foreach ($tlds as $tld) {
            $name = PriceRules::normalize((string) ($tld['tld'] ?? ''));
            if ($name === '' || PriceRules::blockReason($name, null, $extraBlocklist) !== null) {
                continue;
            }
            $register = PriceSource::price($tld['price_registration'] ?? null);
            $renew = PriceSource::price($tld['price_renew'] ?? null);
            if ($register === null || $register <= 0.0 || $renew === null || $renew <= 0.0) {
                continue;
            }
            $transfer = PriceSource::price($tld['price_transfer'] ?? null);
            $transferable = !empty($tld['allow_transfer']) && $transfer !== null && $transfer > 0.0;
            $out[] = [
                'tld' => '.' . $name,
                'register' => self::money($register),
                'renew' => self::money($renew),
                'transfer' => $transferable ? self::money((float) $transfer) : null,
                'currency' => $currency,
                'updated_at' => self::time($tld['updated_at'] ?? null),
            ];
        }

        return $out;
    }

    private static function money(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    private static function time(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->format(\DateTimeInterface::ATOM);
        } catch (\Exception $e) {
            return null;
        }
    }
}
