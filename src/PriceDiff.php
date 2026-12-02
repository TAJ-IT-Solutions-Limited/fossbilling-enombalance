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
     * @return array{rows: list<array<string, mixed>>, summary: array<string, int>, fingerprint: string, currency: array{code: string, rate: float}}
     */
    public static function build(array $enom, array $billing, array $currency, array $extraBlocklist = []): array
    {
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
            $row = self::existing($name, $current, $enom[$name] ?? null, $currency, $extraBlocklist);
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
            $rows[] = self::added($name, $offer, $currency, $extraBlocklist);
        }

        usort($rows, static fn (array $a, array $b): int => [$a['tld']] <=> [$b['tld']]);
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
    private static function existing(string $name, array $current, ?array $offer, array $currency, array $extra): ?array
    {
        if ($offer === null || !$offer['enabled']['register']) {
            if (!$current['active']) {
                return null;
            }
            $row = self::row($name, 'disable', self::CONFIRM, ['Enom no longer offers registration for this TLD']);
            $row['fb_id'] = $current['id'];

            return $row;
        }

        $empty = self::emptyRetail($offer);
        if ($empty !== null) {
            $row = self::row($name, 'skip', self::BLOCKED, [$empty]);
            $row['fb_id'] = $current['id'];

            return $row;
        }

        $fields = [];
        foreach (PriceSource::FIELDS as $field) {
            $old = round((float) $current['price'][$field], 2);
            $new = self::convert((float) $offer['retail'][$field], $currency);
            if ($old !== $new) {
                $fields[$field] = ['old' => $old, 'new' => $new];
            }
        }

        $block = PriceRules::blockReason($name, self::maxCost($offer), $extra);
        if ($block !== null && $current['active']) {
            $row = self::row($name, 'report', self::BLOCKED, [$block . '. Active in FOSSBilling; review it manually']);
            $row['fb_id'] = $current['id'];

            return $row;
        }
        if ($fields === []) {
            return null;
        }

        $reasons = self::safety($offer);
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
        $row['fb_id'] = $current['id'];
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
    private static function added(string $name, array $offer, array $currency, array $extra): array
    {
        $empty = self::emptyRetail($offer);
        if ($empty !== null) {
            return self::row($name, 'skip', self::BLOCKED, [$empty]);
        }
        $reasons = self::safety($offer);
        $block = PriceRules::blockReason($name, self::maxCost($offer), $extra);
        if ($block !== null) {
            $reasons[] = $block;
        }
        $fields = [];
        foreach (PriceSource::FIELDS as $field) {
            $fields[$field] = ['old' => null, 'new' => self::convert((float) $offer['retail'][$field], $currency)];
        }
        $row = self::row($name, 'add', $reasons === [] ? self::READY : self::BLOCKED, $reasons);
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
    private static function safety(array $offer): array
    {
        $reasons = [];
        foreach (PriceSource::FIELDS as $field) {
            $cost = $offer['cost'][$field];
            $retail = (float) $offer['retail'][$field];
            if ($cost === null) {
                $reasons[] = 'Enom ' . $field . ' cost is unknown';
            } elseif ($retail < $cost) {
                $reasons[] = 'Retail ' . $field . ' is below cost (' . number_format($retail, 2, '.', '') . ' < ' . number_format($cost, 2, '.', '') . ' USD)';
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
     * @param list<array<string, mixed>> $rows
     * @param array{code: string, rate: float} $currency
     */
    public static function fingerprint(array $rows, array $currency): string
    {
        $parts = [$currency['code'], number_format($currency['rate'], 8, '.', '')];
        foreach ($rows as $row) {
            $fields = [];
            foreach ($row['fields'] as $field => $change) {
                $fields[] = $field . '=' . ($change['old'] === null ? '-' : number_format($change['old'], 2, '.', '')) . '>' . number_format($change['new'], 2, '.', '');
            }
            $parts[] = $row['tld'] . '|' . $row['action'] . '|' . $row['status'] . '|' . implode(',', $fields);
        }

        return hash('sha256', implode("\n", $parts));
    }
}
