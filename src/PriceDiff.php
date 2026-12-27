<?php

declare(strict_types=1);

/**
 * Compares Enom retail prices with the FOSSBilling TLD table. No I/O.
 *
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance;

final class PriceDiff
{
    public const READY = 'ready';
    public const CONFIRM = 'confirm';
    public const BLOCKED = 'blocked';

    /** FOSSBilling column per price field. */
    public const COLUMNS = ['register' => 'price_registration', 'renew' => 'price_renew', 'transfer' => 'price_transfer'];

    /**
     * @param array<string, array<string, mixed>> $enom rows from PriceSource, keyed by TLD
     * @param list<array{id: int, tld: string, enom: bool, active: bool, price: array<string, float>}> $billing
     * @param array{code: string, rate: float} $currency rate converts one USD into the default currency
     * @param list<string> $extraBlocklist
     * @param int $registrarId the Enom TldRegistrar id the rows are written to
     * @return array{rows: list<array<string, mixed>>, summary: array<string, int>, fingerprint: string, currency: array{code: string, rate: float}}
     */
    /**
     * @param array{fixed: float, percent: float} $cardFee
     */
    public static function build(array $enom, array $billing, array $currency, array $extraBlocklist = [], int $registrarId = 0, array $cardFee = []): array
    {
        if ($cardFee === []) {
            $cardFee = CardFeeBreakEven::defaults();
        }
        $rows = [];
        $unchanged = 0;
        $byTld = [];
        foreach ($billing as $tld) {
            $byTld[PriceRules::normalize($tld['tld'])] = $tld;
        }

        foreach ($byTld as $name => $current) {
            if (PriceRules::isAeFamily($name) || !$current['enom']) {
                continue;
            }
            $row = self::existing($name, $current, $enom[$name] ?? null, $currency, $extraBlocklist, $cardFee);
            if ($row === null) {
                ++$unchanged;
                continue;
            }
            $rows[] = $row;
        }

        foreach ($enom as $name => $offer) {
            if (PriceRules::isAeFamily($name)) {
                $rows[] = self::row($name, 'skip', self::BLOCKED, ['The .ae family is managed by AEServer']);
                continue;
            }
            if (isset($byTld[$name])) {
                if (!$byTld[$name]['enom']) {
                    $rows[] = self::row($name, 'skip', self::BLOCKED, ['FOSSBilling sells this TLD through another registrar']);
                }
                continue;
            }
            if (!$offer['enabled']['register']) {
                continue;
            }
            $rows[] = self::added($name, $offer, $currency, $extraBlocklist, $cardFee);
        }

        usort($rows, static fn (array $a, array $b): int => [$a['tld']] <=> [$b['tld']]);
        foreach ($rows as &$row) {
            $row['registrar_id'] = $registrarId;
        }
        unset($row);
        $summary = ['add' => 0, 'update' => 0, 'disable' => 0, 'skip' => 0, 'report' => 0, 'ready' => 0, 'confirm' => 0, 'blocked' => 0, 'unchanged' => $unchanged];
        foreach ($rows as $row) {
            ++$summary[$row['action']];
            ++$summary[$row['status']];
        }

        return [
            'rows' => $rows,
            'summary' => $summary,
            'fingerprint' => self::fingerprint($rows, $currency),
            'currency' => ['code' => $currency['code'], 'rate' => $currency['rate']],
        ];
    }

    /**
     * @param array{id: int, tld: string, enom: bool, active: bool, price: array<string, float>} $current
     * @param array<string, mixed>|null $offer
     * @param array{code: string, rate: float} $currency
     * @param list<string> $extra
     * @return array<string, mixed>|null
     */
    /**
     * @param array{fixed: float, percent: float} $cardFee
     */
    private static function existing(string $name, array $current, ?array $offer, array $currency, array $extra, array $cardFee): ?array
    {
        if ($offer === null || !$offer['enabled']['register']) {
            if (!$current['active']) {
                return null;
            }
            $row = self::row($name, 'disable', self::CONFIRM, ['Enom no longer offers registration for this TLD']);
            $row = self::target($row, $current);

            return $row;
        }

        $empty = self::emptyRetail($offer);
        if ($empty !== null) {
            $row = self::row($name, 'skip', self::BLOCKED, [$empty]);
            $row = self::target($row, $current);

            return $row;
        }

        $fields = [];
        foreach (PriceSource::FIELDS as $field) {
            $old = round((float) $current['price'][$field], 2);
            $new = self::finite(self::convert((float) $offer['retail'][$field], $currency));
            if ($old !== $new) {
                $fields[$field] = ['old' => $old, 'new' => $new];
            }
        }

        $block = PriceRules::blockReason($name, self::maxCost($offer), $extra);
        if ($block !== null && $current['active']) {
            $row = self::row($name, 'report', self::BLOCKED, [$block . '. Active in FOSSBilling; review it manually']);
            $row = self::target($row, $current);

            return $row;
        }
        if ($fields === []) {
            return null;
        }

        $reasons = array_merge(self::safety($offer, $cardFee), self::unusable($offer, $currency));
        if ($block !== null) {
            $reasons[] = $block;
        }
        $status = $reasons === [] ? self::READY : self::BLOCKED;
        if ($status === self::READY) {
            foreach ($fields as $field => $change) {
                if ($change['old'] <= 0.0) {
                    $reasons[] = ucfirst($field) . ' price in FOSSBilling is 0';
                } elseif (abs($change['new'] - $change['old']) / $change['old'] > PriceRules::CHANGE_LIMIT) {
                    $reasons[] = ucfirst($field) . ' changes by more than 30%';
                }
            }
            if ($reasons !== []) {
                $status = self::CONFIRM;
            }
        }

        $row = self::row($name, 'update', $status, $reasons);
        $row = self::target($row, $current);
        $row['fields'] = $fields;
        $row['retail_usd'] = $offer['retail'];
        $row['cost_usd'] = $offer['cost'];

        return $row;
    }

    /**
     * @param array<string, mixed> $offer
     * @param array{code: string, rate: float} $currency
     * @param list<string> $extra
     * @return array<string, mixed>
     */
    /**
     * @param array{fixed: float, percent: float} $cardFee
     */
    private static function added(string $name, array $offer, array $currency, array $extra, array $cardFee): array
    {
        $empty = self::emptyRetail($offer);
        if ($empty !== null) {
            return self::row($name, 'skip', self::BLOCKED, [$empty]);
        }
        $reasons = array_merge(self::safety($offer, $cardFee), self::unusable($offer, $currency));
        $block = PriceRules::blockReason($name, self::maxCost($offer), $extra);
        if ($block !== null) {
            $reasons[] = $block;
        }
        $fields = [];
        foreach (PriceSource::FIELDS as $field) {
            $fields[$field] = ['old' => null, 'new' => self::finite(self::convert((float) $offer['retail'][$field], $currency))];
        }
        $row = self::row($name, 'add', $reasons === [] ? self::READY : self::BLOCKED, $reasons);
        $row['fb_id'] = null;
        $row['current'] = null;
        $row['fields'] = $fields;
        $row['retail_usd'] = $offer['retail'];
        $row['cost_usd'] = $offer['cost'];
        $row['allow_transfer'] = (bool) $offer['enabled']['transfer'];
        $row['min_years'] = (int) $offer['min_years'];

        return $row;
    }

    /**
     * @param array<string, mixed> $offer
     */
    private static function emptyRetail(array $offer): ?string
    {
        foreach (PriceSource::FIELDS as $field) {
            $price = $offer['retail'][$field];
            if ($price === null || $price <= 0.0) {
                return 'Enom retail ' . $field . ' price is empty or zero';
            }
        }

        return null;
    }

    /**
     * Compared in USD, before any currency conversion.
     *
     * @param array<string, mixed> $offer
     * @return list<string>
     */
    /**
     * @param array<string, mixed> $offer
     * @param array{fixed: float, percent: float} $cardFee
     * @return list<string>
     */
    private static function safety(array $offer, array $cardFee): array
    {
        $reasons = [];
        foreach (PriceSource::FIELDS as $field) {
            $cost = $offer['cost'][$field];
            $retail = (float) $offer['retail'][$field];
            if ($cost === null) {
                $reasons[] = 'Enom ' . $field . ' cost is unknown';
                continue;
            }
            $below = CardFeeBreakEven::belowReason($field, $retail, (float) $cost, $cardFee['fixed'], $cardFee['percent']);
            if ($below !== null) {
                $reasons[] = $below;
            }
        }

        return $reasons;
    }

    /**
     * @param array<string, mixed> $offer
     */
    private static function maxCost(array $offer): ?float
    {
        $known = array_filter($offer['cost'], static fn (?float $cost): bool => $cost !== null);

        return $known === [] ? null : max($known);
    }

    /**
     * A converted price that rounds to zero or below, or overflows, is never written.
     *
     * @param array<string, mixed> $offer
     * @param array{code: string, rate: float} $currency
     * @return list<string>
     */
    private static function unusable(array $offer, array $currency): array
    {
        $reasons = [];
        foreach (PriceSource::FIELDS as $field) {
            $price = self::convert((float) $offer['retail'][$field], $currency);
            if (!is_finite($price) || $price <= 0.0) {
                $reasons[] = ucfirst($field) . ' price after conversion is zero or not a number';
            }
        }

        return $reasons;
    }

    private static function finite(float $price): ?float
    {
        return is_finite($price) ? $price : null;
    }

    /**
     * The FOSSBilling row and the values the preview was built from. Apply compares them
     * with the locked row.
     *
     * @param array<string, mixed> $row
     * @param array{id: int, tld: string, enom: bool, active: bool, price: array<string, float>} $current
     * @return array<string, mixed>
     */
    private static function target(array $row, array $current): array
    {
        $row['fb_id'] = $current['id'];
        $row['current'] = [
            'register' => round((float) $current['price']['register'], 2),
            'renew' => round((float) $current['price']['renew'], 2),
            'transfer' => round((float) $current['price']['transfer'], 2),
            'active' => (bool) $current['active'],
        ];

        return $row;
    }

    /**
     * @param array{code: string, rate: float} $currency
     */
    public static function convert(float $usd, array $currency): float
    {
        return round($usd * $currency['rate'], 2);
    }

    /**
     * @param list<string> $reasons
     * @return array<string, mixed>
     */
    private static function row(string $tld, string $action, string $status, array $reasons): array
    {
        return ['tld' => $tld, 'action' => $action, 'status' => $status, 'reasons' => $reasons, 'fields' => []];
    }

    /**
     * Covers the whole write plan: every row with its target, the values it was built from,
     * the new values and the terms of an add. Keys are in a fixed order.
     *
     * @param list<array<string, mixed>> $rows
     * @param array{code: string, rate: float} $currency
     */
    public static function fingerprint(array $rows, array $currency): string
    {
        $money = static fn (mixed $value): ?string => is_float($value) || is_int($value) ? number_format((float) $value, 2, '.', '') : null;
        $plan = [];
        foreach ($rows as $row) {
            $fields = [];
            foreach (PriceSource::FIELDS as $field) {
                if (isset($row['fields'][$field])) {
                    $fields[$field] = [$money($row['fields'][$field]['old']), $money($row['fields'][$field]['new'])];
                }
            }
            $current = null;
            if (isset($row['current']) && is_array($row['current'])) {
                $current = [$money($row['current']['register']), $money($row['current']['renew']), $money($row['current']['transfer']), (bool) $row['current']['active']];
            }
            $plan[] = [
                (string) $row['tld'],
                (string) $row['action'],
                (string) $row['status'],
                isset($row['fb_id']) ? (int) $row['fb_id'] : null,
                (int) ($row['registrar_id'] ?? 0),
                $current,
                $fields,
                isset($row['min_years']) ? (int) $row['min_years'] : null,
                isset($row['allow_transfer']) ? (bool) $row['allow_transfer'] : null,
            ];
        }

        return hash('sha256', json_encode([(string) $currency['code'], number_format((float) $currency['rate'], 8, '.', ''), $plan], JSON_THROW_ON_ERROR));
    }
}
