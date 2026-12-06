<?php

declare(strict_types=1);

/**
 * Which TLDs are free with hosting, from Enom's one-year reseller cost in USD.
 * The FOSSBilling selling price is not used.
 *
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance;

final class FreeTlds
{
    public const PUBLIC_CACHE_KEY = 'enombalance_free_tlds';

    public const PUBLIC_CACHE_SECONDS = 600;

    public const DEFAULT_CAP = 20.0;

    /** @var list<int> */
    public const DEFAULT_PRODUCT_IDS = [2, 3, 4];

    /**
     * @param array<string, array<string, mixed>> $rows PriceSource rows, keyed by TLD
     * @param list<string> $exclude admin exclusion list, already normalised
     * @return array{tlds: list<string>, missing_cost: int, above_cap: int, premium: int, excluded: int, not_offered: int, min_years: int}
     */
    public static function select(array $rows, float $cap, array $exclude): array
    {
        $capCents = self::cents($cap);
        $tlds = [];
        $counts = ['missing_cost' => 0, 'above_cap' => 0, 'premium' => 0, 'excluded' => 0, 'not_offered' => 0, 'min_years' => 0];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = PriceRules::normalize((string) ($row['tld'] ?? ''));
            if ($name === '') {
                continue;
            }
            if (!empty($row['premium'])) {
                ++$counts['premium'];
                continue;
            }
            if (self::policyBlock($name, $exclude) !== null) {
                ++$counts['excluded'];
                continue;
            }
            if ((int) ($row['min_years'] ?? 1) !== 1) {
                ++$counts['min_years'];
                continue;
            }
            if (empty($row['enabled']['register'])) {
                ++$counts['not_offered'];
                continue;
            }
            $above = false;
            $missing = false;
            foreach (PriceSource::FIELDS as $field) {
                $cost = $row['cost'][$field] ?? null;
                if (!is_float($cost) && !is_int($cost)) {
                    $missing = true;
                    break;
                }
                $cents = self::cents((float) $cost);
                if ($cents <= 0) {
                    $missing = true;
                    break;
                }
                if ($cents > $capCents) {
                    $above = true;
                }
            }
            if ($missing) {
                ++$counts['missing_cost'];
                continue;
            }
            if ($above) {
                ++$counts['above_cap'];
                continue;
            }
            $tlds[] = '.' . $name;
        }
        $tlds = array_values(array_unique($tlds));
        sort($tlds);

        return ['tlds' => $tlds] + $counts;
    }

    /**
     * Sensitive names, IDN, professional .pro and the .ae family. Country-code TLDs
     * on the price-sync residency list are allowed here when their cost is under the cap.
     *
     * @param list<string> $exclude
     */
    public static function policyBlock(string $tld, array $exclude): ?string
    {
        $tld = PriceRules::normalize($tld);
        if ($tld === '') {
            return 'empty';
        }
        if (PriceRules::isAeFamily($tld)) {
            return 'The .ae family is registered through AEServer';
        }
        foreach (explode('.', $tld) as $label) {
            if (str_starts_with($label, 'xn--')) {
                return 'IDN (xn--) is not sold for now';
            }
        }
        if (str_contains($tld, '.') && str_ends_with($tld, '.pro')) {
            return 'On the blocklist: regulated (professional .pro SLD)';
        }
        foreach (PriceRules::BLOCKLIST as $category => $names) {
            if ($category === 'residency or verification') {
                continue;
            }
            if (in_array($tld, $names, true)) {
                return 'On the blocklist: ' . $category;
            }
        }
        if (in_array($tld, $exclude, true)) {
            return 'On the admin exclusion list';
        }

        return null;
    }

    public static function parseCap(mixed $raw): ?float
    {
        if (is_string($raw)) {
            $raw = trim($raw);
        }
        if ($raw === null || $raw === '' || !is_numeric($raw)) {
            return null;
        }
        $value = round((float) $raw, 2);
        if (!is_finite($value) || $value < 0.01 || $value > PriceRules::MAX_COST_USD) {
            return null;
        }

        return $value;
    }

    /**
     * @return list<int>|null null when a token is not a product id
     */
    public static function parseProductIds(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        $ids = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $part) {
            if (preg_match('/^[1-9][0-9]{0,8}$/', $part) !== 1) {
                return null;
            }
            $ids[(int) $part] = (int) $part;
        }
        $ids = array_values($ids);
        if ($ids === [] || count($ids) > 20) {
            return null;
        }

        return $ids;
    }

    /**
     * Public payload. Cost, cap, prices, exclusion lists and Enom are not included.
     * An off switch or a run that never succeeded is an empty list, not an error.
     *
     * @param list<array<string, mixed>> $products
     * @return array{updated_at: ?string, tlds: list<string>, products: list<array{id: int, title: string, free_tlds: list<string>, free_transfer: bool, period: string}>}
     */
    public static function publication(bool $enabled, ?string $ranAt, array $products): array
    {
        $empty = ['updated_at' => null, 'tlds' => [], 'products' => []];
        if (!$enabled) {
            return $empty;
        }
        $updated = self::utc($ranAt);
        if ($updated === null) {
            return $empty;
        }
        $union = [];
        $listed = [];
        foreach ($products as $product) {
            if (!is_array($product) || !self::isPublicProduct($product)) {
                continue;
            }
            $config = self::decodeConfig($product['config'] ?? null);
            if ($config === null) {
                continue;
            }
            $tlds = self::normalizeList($config['free_tlds'] ?? []);
            foreach ($tlds as $tld) {
                $union[$tld] = true;
            }
            $listed[] = [
                'id' => (int) $product['id'],
                'title' => (string) ($product['title'] ?? ''),
                'free_tlds' => $tlds,
                'free_transfer' => self::flagOn($config['free_transfer'] ?? false),
                'period' => self::period($config['free_domain_periods'] ?? null),
            ];
        }
        $names = array_keys($union);
        sort($names);

        return ['updated_at' => $updated, 'tlds' => $names, 'products' => $listed];
    }

    public static function utc(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        try {
            $parsed = new \DateTimeImmutable($value);

            return $parsed->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $product
     */
    private static function isPublicProduct(array $product): bool
    {
        if (strtolower(trim((string) ($product['type'] ?? ''))) !== 'hosting') {
            return false;
        }
        if (strtolower(trim((string) ($product['status'] ?? ''))) !== 'enabled') {
            return false;
        }
        if (empty($product['active'])) {
            return false;
        }
        if (!empty($product['hidden'])) {
            return false;
        }
        if (!empty($product['is_addon'])) {
            return false;
        }

        return true;
    }

    private static function period(mixed $raw): string
    {
        if (is_array($raw) && in_array('1Y', $raw, true)) {
            return '1Y';
        }
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_string($item) && trim($item) !== '') {
                    return trim($item);
                }
            }
        }

        return '1Y';
    }

    /**
     * @param list<int> $ids
     * @param list<string> $tlds dotted, sorted
     * @return array{ok: true, added: list<string>, removed: list<string>, products: list<array{id: int, title: string, updated: bool}>}|array{ok: false, error: string, added: list<string>, removed: list<string>, products: list<array<string, mixed>>}
     */
    public static function writeProducts(object $db, array $ids, array $tlds): array
    {
        if (!method_exists($db, 'transaction') || !method_exists($db, 'getRow') || !method_exists($db, 'exec')) {
            return self::refusal('The database has no transaction support. No free TLD list was written.');
        }
        try {
            $written = $db->transaction(function () use ($db, $ids, $tlds): array {
                $loaded = [];
                foreach ($ids as $id) {
                    $id = (int) $id;
                    $row = $db->getRow(
                        'SELECT id, title, type, config FROM product WHERE id = :id FOR UPDATE',
                        [':id' => $id]
                    );
                    if (!is_array($row) || $row === [] || (int) ($row['id'] ?? 0) !== $id) {
                        throw new \RuntimeException('Product ' . $id . ' was not found. No free TLD list was written.');
                    }
                    $title = trim((string) ($row['title'] ?? ''));
                    if (strtolower(trim((string) ($row['type'] ?? ''))) !== 'hosting') {
                        $name = $title !== '' ? ' (' . $title . ')' : '';
                        throw new \RuntimeException('Product ' . $id . $name . ' is not a hosting product. No free TLD list was written.');
                    }
                    $config = self::decodeConfig($row['config'] ?? null);
                    if ($config === null) {
                        throw new \RuntimeException('Product ' . $id . ' has a config that is not a JSON object. No free TLD list was written.');
                    }
                    $loaded[] = ['id' => $id, 'title' => $title, 'config' => $config];
                }

                $added = [];
                $removed = [];
                $products = [];
                foreach ($loaded as $item) {
                    $old = self::normalizeList($item['config']['free_tlds'] ?? []);
                    foreach (array_diff($tlds, $old) as $tld) {
                        $added[$tld] = true;
                    }
                    foreach (array_diff($old, $tlds) as $tld) {
                        $removed[$tld] = true;
                    }
                    $changed = $old !== $tlds || !self::flagsOn($item['config']);
                    if ($changed) {
                        $next = $item['config'];
                        $next['free_tlds'] = $tlds;
                        $next['free_domain'] = 1;
                        $next['free_transfer'] = 1;
                        $next['free_domain_periods'] = ['1Y'];
                        $encoded = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        if ($encoded === false) {
                            throw new \RuntimeException('Product ' . $item['id'] . ' config could not be encoded. No free TLD list was written.');
                        }
                        $db->exec(
                            'UPDATE product SET config = :config WHERE id = :id AND type = :type',
                            [':config' => $encoded, ':id' => $item['id'], ':type' => 'hosting']
                        );
                    }
                    $products[] = ['id' => $item['id'], 'title' => $item['title'], 'updated' => $changed];
                }
                $addedNames = array_keys($added);
                $removedNames = array_keys($removed);
                sort($addedNames);
                sort($removedNames);

                return ['ok' => true, 'added' => $addedNames, 'removed' => $removedNames, 'products' => $products];
            });
        } catch (\RuntimeException $e) {
            return self::refusal($e->getMessage());
        }

        return is_array($written) ? $written : self::refusal('Free TLD marking did not finish. No free TLD list was written.');
    }

    /**
     * @param mixed $raw
     * @return array<string, mixed>|null
     */
    public static function decodeConfig(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (!is_string($raw)) {
            return null;
        }
        try {
            $probe = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_object($probe) || !is_array($decoded)) {
            return null;
        }

        return $decoded;
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    public static function normalizeList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            $name = PriceRules::normalize((string) $item);
            if ($name !== '') {
                $out['.' . $name] = true;
            }
        }
        $names = array_keys($out);
        sort($names);

        return $names;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function flagsOn(array $config): bool
    {
        $domain = $config['free_domain'] ?? false;
        $transfer = $config['free_transfer'] ?? false;
        $periods = $config['free_domain_periods'] ?? null;

        return self::flagOn($domain) && self::flagOn($transfer) && $periods === ['1Y'];
    }

    private static function flagOn(mixed $value): bool
    {
        return $value === 1 || $value === '1' || $value === true;
    }

    private static function cents(float $value): int
    {
        return (int) round($value * 100);
    }

    /**
     * @return array{ok: false, error: string, added: list<string>, removed: list<string>, products: list<empty>}
     */
    private static function refusal(string $error): array
    {
        return ['ok' => false, 'error' => $error, 'added' => [], 'removed' => [], 'products' => []];
    }
}
