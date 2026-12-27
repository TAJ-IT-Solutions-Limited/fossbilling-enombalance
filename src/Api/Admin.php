<?php

declare(strict_types=1);

/**
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance\Api;

class Admin extends \FOSSBilling\Api\AbstractApi
{
    /**
     * Dashboard card. Cached for 15 minutes. Does not take a token.
     *
     * @return array<string, mixed>
     */
    public function card(): array
    {
        $this->checkPermissions('enombalance', 'manage');

        return $this->getService()->card(false);
    }

    /**
     * One fresh GetBalance for this staff member per minute.
     *
     * @return array<string, mixed>
     */
    public function refresh(): array
    {
        $this->checkPermissions('enombalance', 'manage');

        return $this->getService()->card(true, (int) $this->getIdentity()->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        $this->checkPermissions('enombalance', 'manage');

        return $this->getService()->getSettings();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update_settings($data): bool
    {
        $this->checkPermissions('enombalance', 'manage');
        $this->checkPermissions('enombalance', 'manage_settings');
        $threshold = trim((string) ($data['low_balance_threshold'] ?? ''));
        if ($threshold !== '' && $threshold !== '0' && \Box\Mod\Enombalance\BalanceCard::threshold($threshold) === null) {
            throw new \FOSSBilling\InformationException('Threshold must be a number above zero, such as 500 or 1,500.00');
        }
        $this->saveConfig(['low_balance_threshold' => $threshold]);

        return true;
    }

    /**
     * @return array{auto_apply: bool, blocklist_extra: string}
     */
    public function pricing_settings(): array
    {
        $this->checkPermissions('enombalance', 'manage');

        return $this->getService()->pricingSettings();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function pricing_update_settings($data): bool
    {
        $this->checkPermissions('enombalance', 'manage');
        $this->checkPermissions('enombalance', 'manage_settings');
        $this->requireCsrf();
        $extra = \Box\Mod\Enombalance\PriceRules::parseExtra((string) ($data['blocklist_extra'] ?? ''));
        $fixed = \Box\Mod\Enombalance\CardFeeBreakEven::parseFixed($data['card_fee_fixed_usd'] ?? null);
        $percent = \Box\Mod\Enombalance\CardFeeBreakEven::parsePercent($data['card_fee_percent'] ?? null);
        if ($fixed === null) {
            throw new \FOSSBilling\InformationException('Card fee fixed amount must be from 0 to 5 USD');
        }
        if ($percent === null) {
            throw new \FOSSBilling\InformationException('Card fee percent must be from 0 to 15');
        }
        $this->saveConfig([
            'pricing_auto_apply' => !empty($data['auto_apply']) ? '1' : '0',
            'pricing_blocklist_extra' => implode(' ', $extra),
            'card_fee_fixed_usd' => number_format($fixed, 2, '.', ''),
            'card_fee_percent' => number_format($percent, 2, '.', ''),
        ]);

        return true;
    }

    /**
     * Read-only: active Enom TLD selling prices vs cost and break-even.
     *
     * @return array<string, mixed>
     */
    public function pricing_margin_check(): array
    {
        $this->checkPermissions('enombalance', 'manage');

        return $this->getService()->pricingMarginCheck();
    }

    /**
     * @return array{enabled: bool, cap: float, exclude: list<string>, exclude_text: string, product_ids: list<int>, product_ids_text: string}
     */
    public function free_tlds_settings($data = []): array
    {
        $this->checkPermissions('enombalance', 'manage');

        return $this->getService()->freeTldSettings();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function free_tlds_update_settings($data): bool
    {
        $this->checkPermissions('enombalance', 'manage');
        $this->checkPermissions('enombalance', 'manage_settings');
        $this->requireCsrf();
        $cap = \Box\Mod\Enombalance\FreeTlds::parseCap($data['cap'] ?? '20.00');
        if ($cap === null) {
            throw new \FOSSBilling\InformationException('The cap must be a USD amount from 0.01 to 200.00');
        }
        $enabled = !empty($data['enabled']);
        $rawIds = trim((string) ($data['product_ids'] ?? ''));
        if ($enabled && $rawIds === '') {
            throw new \FOSSBilling\InformationException('Enter at least one hosting product ID before enabling free TLDs.');
        }
        $ids = $rawIds === '' ? [] : \Box\Mod\Enombalance\FreeTlds::parseProductIds($rawIds);
        if ($ids === null) {
            throw new \FOSSBilling\InformationException('Enter up to 20 hosting product IDs as positive whole numbers.');
        }
        $exclude = \Box\Mod\Enombalance\PriceRules::parseExtra((string) ($data['exclude'] ?? ''));
        $settings = [
            'free_tlds_enabled' => $enabled ? '1' : '0',
            'free_tlds_cap' => number_format($cap, 2, '.', ''),
            'free_tlds_exclude' => implode(' ', $exclude),
        ];
        if (isset($data['product_ids'])) {
            $settings['free_tlds_products'] = implode(', ', $ids);
        }
        $this->saveConfig($settings);
        $this->getService()->forgetFreeTlds();

        return true;
    }

    /**
     * Reads Enom cost and replaces free_tlds on the selected hosting products.
     *
     * @return array<string, mixed>
     */
    public function free_tlds_recalculate($data = []): array
    {
        $this->checkPermissions('enombalance', 'manage');
        $this->requireCsrf();

        return $this->getService()->recalculateFreeTlds(true);
    }

    /**
     * Read-only on FOSSBilling. Reads Enom prices only.
     *
     * @return array<string, mixed>
     */
    public function pricing_preview(): array
    {
        $this->checkPermissions('enombalance', 'manage');

        return $this->getService()->pricingPreview();
    }

    /**
     * Writes the rows of the preview that are not blocked.
     *
     * @param array<string, mixed> $data fingerprint from the preview, confirm = TLDs confirmed by hand
     * @return array{applied: int, held: int, failed: list<string>}
     */
    public function pricing_apply($data): array
    {
        $this->checkPermissions('enombalance', 'manage');
        $this->requireCsrf();
        $confirm = $data['confirm'] ?? [];
        if (is_string($confirm)) {
            $confirm = explode(',', $confirm);
        }
        $confirm = is_array($confirm) ? array_values(array_filter(array_map('strval', $confirm), static fn (string $tld): bool => trim($tld) !== '')) : [];

        return $this->getService()->pricingApply(
            trim((string) ($data['fingerprint'] ?? '')),
            $confirm,
            (int) $this->getIdentity()->id
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pricing_audit(): array
    {
        $this->checkPermissions('enombalance', 'manage');

        return $this->getService()->pricingAudit();
    }

    /**
     * The core checks the token for browser sessions, but removes it from $data and skips the
     * check when CSRF prevention is off. Price writes always require it.
     */
    private function requireCsrf(): void
    {
        $di = $this->getDi();
        $request = $di['request'] ?? null;
        $token = null;
        if (is_object($request)) {
            $token = $request->request->get('CSRFToken') ?? $request->headers->get('X-CSRF-TOKEN');
            if (!is_string($token)) {
                $json = json_decode((string) $request->getContent(), true);
                $token = is_array($json) ? ($json['CSRFToken'] ?? null) : null;
            }
        }
        $session = $di['session'] ?? null;
        $expected = is_object($session) ? $session->get('csrf_token') : null;
        if (!is_string($token) || !is_string($expected) || $expected === '' || !hash_equals($expected, $token)) {
            throw new \FOSSBilling\InformationException('CSRF token invalid', null, 403);
        }
    }

    /**
     * Extension::setConfig replaces the whole config, so the other module settings are kept here.
     *
     * @param array<string, string> $values
     */
    private function saveConfig(array $values): void
    {
        $current = $this->getDi()['mod_config']('enombalance') ?: [];
        unset($current['ext']);
        $this->getDi()['mod_service']('extension')->setConfig(array_merge($current, $values, ['ext' => 'mod_enombalance']));
    }
}
