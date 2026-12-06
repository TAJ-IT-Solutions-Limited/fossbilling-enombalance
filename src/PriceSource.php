<?php

declare(strict_types=1);

/**
 * Reads retail and cost from the Enom registrar adapter already configured in FOSSBilling.
 * Read-only: PE_GetRetailPricing, and PE_GetProductPrice when a cost is missing.
 *
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance;

final class PriceSource
{
    public const FIELDS = ['register', 'renew', 'transfer'];

    /** PE_GetProductPrice product type per field. */
    private const PRODUCT_TYPES = ['register' => 10, 'renew' => 16, 'transfer' => 19];

    public function __construct(private readonly int $maxCostLookups = 20)
    {
    }

    /**
     * @param null|callable(string): bool $needsCost decides which TLDs may spend a cost lookup
     * @return array{ok: bool, rows?: array<string, array<string, mixed>>, error?: string, cost_lookups?: int}
     */
    public function read(object $adapter, ?callable $needsCost = null): array
    {
        if (!method_exists($adapter, 'getRetailPricing') || !method_exists($adapter, 'getProductCost')) {
            return ['ok' => false, 'error' => 'The Enom registrar adapter 1.0.5 or later is required'];
        }
        try {
            $raw = $adapter->getRetailPricing();
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not read Enom prices'];
        }
        if (!is_array($raw) || $raw === []) {
            return ['ok' => false, 'error' => 'Could not read Enom prices'];
        }

        $rows = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $row = self::normalizeRow($item);
            if ($row !== null) {
                $rows[$row['tld']] = $row;
            }
        }
        if ($rows === []) {
            return ['ok' => false, 'error' => 'Could not read Enom prices'];
        }

        $lookups = 0;
        foreach ($rows as $tld => $row) {
            $missing = array_keys(array_filter($row['cost'], static fn (?float $cost): bool => $cost === null));
            if ($missing === [] || ($needsCost !== null && !$needsCost($tld))) {
                continue;
            }
            if ($lookups >= $this->maxCostLookups) {
                break;
            }
            ++$lookups;
            foreach ($missing as $field) {
                try {
                    $rows[$tld]['cost'][$field] = self::price($adapter->getProductCost($tld, self::PRODUCT_TYPES[$field]));
                } catch (\Throwable $e) {
                    $rows[$tld]['cost'][$field] = null;
                }
            }
        }

        return ['ok' => true, 'rows' => $rows, 'cost_lookups' => $lookups];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>|null
     */
    public static function normalizeRow(array $item): ?array
    {
        $tld = PriceRules::normalize((string) ($item['tld'] ?? ''));
        if ($tld === '') {
            return null;
        }
        $row = ['tld' => $tld, 'retail' => [], 'cost' => [], 'enabled' => []];
        foreach (self::FIELDS as $field) {
            $row['retail'][$field] = self::price($item[$field] ?? null);
            $row['cost'][$field] = self::price($item['cost_' . $field] ?? null);
            $row['enabled'][$field] = self::flag($item[$field . '_enabled'] ?? null);
        }
        $min = filter_var($item['min_years'] ?? null, FILTER_VALIDATE_INT);
        $row['min_years'] = is_int($min) && $min >= 1 && $min <= 10 ? $min : 1;
        $row['premium'] = self::flag($item['premium'] ?? $item['ispremium'] ?? $item['is_premium'] ?? false);

        return $row;
    }

    public static function price(mixed $value): ?float
    {
        if (is_string($value)) {
            $value = trim($value);
        }
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        $number = (float) $value;

        return is_finite($number) && $number >= 0 ? $number : null;
    }

    private static function flag(mixed $value): bool
    {
        if ($value === true || $value === 1) {
            return true;
        }

        return is_string($value) && filter_var(trim($value), FILTER_VALIDATE_BOOLEAN);
    }
}
