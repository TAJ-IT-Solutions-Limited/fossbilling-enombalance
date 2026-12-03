<?php

declare(strict_types=1);

/**
 * TLDs the price sync never adds or enables.
 *
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance;

final class PriceRules
{
    public const MAX_COST_USD = 200.0;

    public const CHANGE_LIMIT = 0.30;

    /** @var array<string, list<string>> */
    public const BLOCKLIST = [
        'adult' => ['xxx', 'adult', 'porn', 'sex', 'sexy'],
        'gambling' => ['bet', 'casino', 'poker', 'bingo'],
        'regulated' => [
            'law', 'lawyer', 'attorney', 'abogado', 'esq', 'doctor', 'dentist', 'med', 'healthcare',
            'hospital', 'physio', 'surgery', 'loans', 'mortgage', 'credit', 'creditcard', 'insure',
            'insurance', 'bank', 'finance', 'financial', 'investments',
        ],
        'political or religious' => ['vote', 'voting', 'voto', 'democrat', 'republican', 'bible', 'church', 'faith'],
        'other' => [
            'gay', 'lgbt', 'sucks', 'dating', 'singles', 'date', 'webcam', 'hot', 'rehab', 'diet',
            'gripe', 'wtf', 'fail', 'exposed',
        ],
        'residency or verification' => [
            'us', 'ca', 'eu', 'au', 'com.au', 'net.au', 'org.au', 'cn', 'com.cn', 'net.cn', 'org.cn',
            'jp', 'it', 'fr', 'sg', 'com.sg', 'nz', 'co.nz', 'net.nz', 'org.nz', 'be', 'at', 'nl', 'de',
            'es', 'com.es', 'nom.es', 'org.es',
        ],
    ];

    public static function normalize(string $tld): string
    {
        return strtolower(trim(trim($tld), '.'));
    }

    /**
     * The .ae family is registered through AEServer. The sync never touches it.
     */
    public static function isAeFamily(string $tld): bool
    {
        $tld = self::normalize($tld);

        return $tld === 'ae' || str_ends_with($tld, '.ae');
    }

    /**
     * The settings list can only add names. It cannot remove a hard-coded one.
     *
     * @return list<string>
     */
    public static function parseExtra(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower($raw)) ?: [] as $item) {
            $item = self::normalize($item);
            if ($item !== '' && preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*$/', $item) === 1) {
                $out[$item] = true;
            }
        }
        $names = array_keys($out);
        sort($names);

        return $names;
    }

    /**
     * @param list<string> $extra
     */
    public static function blockReason(string $tld, ?float $maxCostUsd = null, array $extra = []): ?string
    {
        $tld = self::normalize($tld);
        foreach (explode('.', $tld) as $label) {
            if (str_starts_with($label, 'xn--')) {
                return 'IDN (xn--) is not sold for now';
            }
        }
        if (str_contains($tld, '.') && str_ends_with($tld, '.pro')) {
            return 'On the blocklist: regulated (professional .pro SLD)';
        }
        foreach (self::BLOCKLIST as $category => $names) {
            if (in_array($tld, $names, true)) {
                return 'On the blocklist: ' . $category;
            }
        }
        if (in_array($tld, $extra, true)) {
            return 'On the blocklist: settings';
        }
        if ($maxCostUsd !== null && $maxCostUsd > self::MAX_COST_USD) {
            return 'Cost above ' . number_format(self::MAX_COST_USD, 0) . ' USD';
        }

        return null;
    }
}
