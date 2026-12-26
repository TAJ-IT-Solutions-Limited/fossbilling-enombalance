<?php

declare(strict_types=1);

/**
 * Enom Tools: the admin dashboard balance and the retail price sync for the Enom
 * registrar already configured in FOSSBilling.
 *
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance;

use FOSSBilling\InjectionAwareInterface;
use FOSSBilling\Interfaces\WidgetProviderInterface;

class Service implements InjectionAwareInterface, WidgetProviderInterface
{
    /** The cached GetBalance reading. It holds no language, so each reader gets the card in their own. */
    public const READING_KEY = 'enombalance.reading';
    public const CRON_COOLDOWN = 'enombalance.cron';

    protected ?\Pimple\Container $di = null;

    private EnomBalanceSource $source;

    /** @var \Closure(): \DateTimeImmutable */
    private \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(?EnomBalanceSource $source = null, ?\Closure $clock = null)
    {
        $this->source = $source ?? new EnomBalanceSource();
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return [
            'manage' => [
                'type' => 'bool',
                'display_name' => __trans('View Enom balance and prices'),
                'description' => __trans('Allows the staff member to see the Enom balance card, refresh it, and preview, apply and audit Enom TLD prices.'),
            ],
            'manage_settings' => [],
        ];
    }

    public function install(): bool
    {
        $this->store()->ensureSchema();
        $this->guard()->ensureSchema();

        return true;
    }

    /**
     * Called by FOSSBilling\Module::update(). In 0.8.9 the admin extension update throws before it
     * gets there, so BalanceGuard::claimAlert() also creates the alert table on first use.
     *
     * @param array<string, mixed> $manifest
     */
    public function update(array $manifest = []): bool
    {
        return $this->install();
    }

    public function uninstall(): bool
    {
        return true;
    }

    public function getWidgets(): array
    {
        return [
            ['slot' => 'admin.theme.content.before', 'template' => 'mod_enombalance_balance', 'priority' => 5],
        ];
    }

    public static function onAfterAdminCronRun(\Box_Event $event): void
    {
        $service = $event->getDi()['mod_service']('enombalance');
        try {
            $service->checkBalanceFromCron();
        } finally {
            $service->pricingFromCron();
        }
    }

    public function checkBalanceFromCron(): void
    {
        if (!isset($this->di['cache'])) {
            return;
        }
        $store = new BalanceCache($this->di['cache']);
        if ($store->locked(self::CRON_COOLDOWN)) {
            return;
        }
        if ($this->sharedReading($store, ($this->clock)(), false) !== null) {
            $store->lock(self::CRON_COOLDOWN, 3600);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        $config = $this->di['mod_config']('enombalance') ?: [];
        $threshold = $config['low_balance_threshold'] ?? '';

        return [
            'low_balance_threshold' => is_numeric($threshold) ? (string) $threshold : '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function card(bool $refresh = false, ?int $staffId = null): array
    {
        $this->assertManage();
        $now = ($this->clock)();
        $store = new BalanceCache($this->di['cache']);
        $locale = $this->locale();
        $threshold = $this->threshold();
        $inProgress = function () use ($store, $locale, $threshold): array {
            $cached = $store->get(self::READING_KEY);

            return RefreshLock::inProgress(is_array($cached) ? BalanceCard::present($cached, $locale, $threshold) : null, $locale);
        };
        if ($refresh) {
            $cooldown = RefreshLock::key($staffId);
            if ($store->locked($cooldown) || !$store->lock($cooldown, 60)) {
                return $inProgress();
            }
        }
        $reading = $this->sharedReading($store, $now, $refresh);

        return $reading === null ? $inProgress() : BalanceCard::present($reading, $locale, $threshold);
    }

    /**
     * The cached reading, or a new one read by at most one worker at a time. After the lock is
     * taken the cache is read again, so a worker that waited behind another does not read Enom too.
     * A forced read accepts only a reading that finished at or after $now.
     *
     * @return array<string, mixed>|null null when another worker is reading or the lock cannot be taken
     */
    private function sharedReading(BalanceCache $store, \DateTimeImmutable $now, bool $force): ?array
    {
        $usable = static fn (mixed $cached): bool => is_array($cached)
            && (!$force || strtotime((string) ($cached['at'] ?? '')) >= $now->getTimestamp());
        $cached = $store->get(self::READING_KEY);
        if (!$force && $usable($cached)) {
            return $cached;
        }
        $guard = $this->guard();
        if (!$guard->acquire()) {
            return null;
        }
        try {
            $cached = $store->get(self::READING_KEY);
            if ($usable($cached)) {
                return $cached;
            }
            $reading = $this->freshReading($guard);
            $store->put(self::READING_KEY, $reading, BalanceCard::CACHE_SECONDS);

            return $reading;
        } finally {
            $guard->release();
        }
    }

    /**
     * @return array{auto_apply: bool, blocklist_extra: string, card_fee_fixed_usd: string, card_fee_percent: string}
     */
    public function pricingSettings(): array
    {
        $config = $this->di['mod_config']('enombalance') ?: [];
        $fees = $this->cardFeeSettings($config);

        return [
            'auto_apply' => !empty($config['pricing_auto_apply']),
            'blocklist_extra' => implode(' ', PriceRules::parseExtra((string) ($config['pricing_blocklist_extra'] ?? ''))),
            'card_fee_fixed_usd' => number_format($fees['fixed'], 2, '.', ''),
            'card_fee_percent' => number_format($fees['percent'], 2, '.', ''),
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @return array{fixed: float, percent: float}
     */
    public function cardFeeSettings(?array $config = null): array
    {
        $config ??= $this->di['mod_config']('enombalance') ?: [];
        $fixed = CardFeeBreakEven::parseFixed($config['card_fee_fixed_usd'] ?? null);
        $percent = CardFeeBreakEven::parsePercent($config['card_fee_percent'] ?? null);
        if ($fixed === null || $percent === null) {
            return CardFeeBreakEven::defaults();
        }

        return ['fixed' => $fixed, 'percent' => $percent];
    }

    /**
     * @return array{enabled: bool, cap: float, exclude: list<string>, exclude_text: string, product_ids: list<int>, product_ids_text: string}
     */
    public function freeTldSettings(): array
    {
        $config = $this->di['mod_config']('enombalance') ?: [];
        $cap = FreeTlds::parseCap($config['free_tlds_cap'] ?? null) ?? FreeTlds::DEFAULT_CAP;
        $exclude = PriceRules::parseExtra((string) ($config['free_tlds_exclude'] ?? ''));
        $ids = FreeTlds::parseProductIds((string) ($config['free_tlds_products'] ?? ''));
        if ($ids === null) {
            $ids = FreeTlds::DEFAULT_PRODUCT_IDS;
        }

        return [
            'enabled' => !empty($config['free_tlds_enabled']),
            'cap' => $cap,
            'exclude' => $exclude,
            'exclude_text' => implode(' ', $exclude),
            'product_ids' => $ids,
            'product_ids_text' => implode(', ', $ids),
        ];
    }

    /**
     * @return array{summary: array<string, mixed>, created_at: string}|null
     */
    public function latestFreeTldRun(): ?array
    {
        $this->assertPricingManage();
        try {
            return $this->store()->latest('free_tlds');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Reads Enom and the FOSSBilling TLD table. Writes nothing.
     *
     * @return array<string, mixed>
     */
    public function pricingPreview(): array
    {
        $this->assertPricingManage();

        return $this->runPreview();
    }

    /**
     * @return array<string, mixed>
     */
    public function pricingMarginCheck(): array
    {
        $this->assertPricingManage();

        return $this->runMarginCheck();
    }

    /**
     * Writes the rows of a fresh preview that are not blocked. A row that needs a manual
     * confirm is written only when its TLD is in $confirmed.
     *
     * @param list<string> $confirmed
     * @return array{applied: int, held: int, failed: list<string>, changed: list<string>}
     */
    public function pricingApply(string $fingerprint, array $confirmed, int $adminId): array
    {
        $this->assertPricingManage();
        $preview = $this->runPreview();
        if (empty($preview['ok'])) {
            throw new \FOSSBilling\InformationException((string) ($preview['error'] ?? 'Could not read Enom prices'));
        }
        if ($fingerprint === '' || !hash_equals((string) $preview['fingerprint'], $fingerprint)) {
            throw new \FOSSBilling\InformationException('Prices changed since the preview. Run the preview again.');
        }

        $result = $this->applyPreview($preview, $confirmed, 'manual', $adminId);
        $this->markFreeTldsAfterSync();
        $problems = [];
        if ($result['changed'] !== []) {
            $problems[] = 'Changed since the preview, run Preview again: .' . implode(', .', $result['changed']);
        }
        if ($result['failed'] !== []) {
            $problems[] = 'Could not write: .' . implode(', .', $result['failed']);
        }
        if ($problems !== []) {
            throw new \FOSSBilling\InformationException('Applied ' . $result['applied'] . '. ' . implode('. ', $problems) . '.');
        }

        return $result;
    }

    /**
     * Once a day. With auto_apply off the preview is only logged. With it on, rows that need
     * a manual confirm are still held.
     */
    public function pricingFromCron(): void
    {
        try {
            $store = $this->store();
            $store->ensureSchema();
            if ($this->ranToday($store)) {
                return;
            }
            if (!$store->lock('enombalance_pricing_cron')) {
                return;
            }
            try {
                if ($this->ranToday($store)) {
                    return;
                }
                $autoApply = $this->pricingSettings()['auto_apply'];
                $preview = $this->runPreview();
                $result = null;
                if (!empty($preview['ok']) && $autoApply) {
                    $result = $this->applyPreview($preview, [], 'cron', null);
                }
                if (!empty($preview['ok'])) {
                    $this->markFreeTldsAfterSync();
                }
                $margin = $this->runMarginCheck();
                $belowActive = !empty($margin['ok']) ? (int) ($margin['summary']['below'] ?? 0) : 0;
                if ($belowActive > 0) {
                    $this->notifyPricingMargin($belowActive);
                }
                $summary = !empty($preview['ok']) ? $preview['summary'] : ['error' => $preview['error'] ?? 'Could not read Enom prices'];
                $summary['below_margin_active'] = $belowActive;
                $store->run('cron', ['auto_apply' => $autoApply, 'summary' => $summary, 'result' => $result], $this->now());
                $this->log('info', 'Enom price sync from cron: ' . json_encode(['auto_apply' => $autoApply, 'summary' => $summary, 'result' => $result]));
            } finally {
                $store->unlock('enombalance_pricing_cron');
            }
        } catch (\Throwable $e) {
            $this->log('warning', 'Enom price sync from cron failed');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pricingAudit(): array
    {
        $this->assertPricingManage();
        try {
            return $this->store()->recentAudit(100);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Active, sellable TLDs for the storefront. Cached for ten minutes.
     *
     * @return list<array<string, mixed>>
     */
    public function catalog(): array
    {
        $build = function (): array {
            $extra = PriceRules::parseExtra((string) (($this->di['mod_config']('enombalance') ?: [])['pricing_blocklist_extra'] ?? ''));
            $rows = $this->di['db']->getAll(PriceCatalog::SQL);

            return PriceCatalog::rows(is_array($rows) ? array_values($rows) : [], $this->defaultCurrencyCode(), $extra);
        };
        if (!isset($this->di['cache'])) {
            return $build();
        }
        [$rows] = (new BalanceCache($this->di['cache']))->remember(PriceCatalog::CACHE_KEY, PriceCatalog::CACHE_SECONDS, $build);

        return $rows;
    }

    /**
     * Stored free TLDs for the public page. Does not read Enom. Cached for ten minutes.
     *
     * @return array{updated_at: ?string, tlds: list<string>, products: list<array<string, mixed>>}
     */
    public function freeTldsPublic(): array
    {
        $build = function (): array {
            $settings = $this->freeTldSettings();
            if (!$settings['enabled']) {
                return FreeTlds::publication(false, null, []);
            }
            $products = [];
            foreach ($settings['product_ids'] as $id) {
                try {
                    $row = $this->di['db']->getRow(
                        'SELECT id, title, type, status, active, hidden, is_addon, config FROM product WHERE id = :id',
                        [':id' => $id]
                    );
                } catch (\Throwable $e) {
                    $row = [];
                }
                if (is_array($row) && $row !== []) {
                    $products[] = $row;
                }
            }

            return FreeTlds::publication(true, $this->lastSuccessfulFreeTldAt(), $products);
        };
        if (!isset($this->di['cache'])) {
            return $build();
        }
        [$payload] = (new BalanceCache($this->di['cache']))->remember(FreeTlds::PUBLIC_CACHE_KEY, FreeTlds::PUBLIC_CACHE_SECONDS, $build);

        return is_array($payload) ? $payload : FreeTlds::publication(false, null, []);
    }

    public function forgetFreeTlds(): void
    {
        if (isset($this->di['cache'])) {
            (new BalanceCache($this->di['cache']))->forget(FreeTlds::PUBLIC_CACHE_KEY);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runPreview(): array
    {
        try {
            $registrar = $this->di['db']->findOne('TldRegistrar', 'registrar = ?', ['Enom']);
        } catch (\Throwable $e) {
            $registrar = null;
        }
        if (!is_object($registrar)) {
            return ['ok' => false, 'error' => 'The Enom registrar is not configured in FOSSBilling'];
        }
        try {
            $currency = $this->pricingCurrency();
        } catch (\FOSSBilling\InformationException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        try {
            $adapter = $this->di['mod_service']('servicedomain')->registrarGetRegistrarAdapter($registrar);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not load the Enom registrar'];
        }

        $billing = $this->billingTlds((int) $registrar->id);
        $extra = PriceRules::parseExtra($this->pricingSettings()['blocklist_extra']);
        $known = [];
        foreach ($billing as $tld) {
            if ($tld['enom']) {
                $known[PriceRules::normalize($tld['tld'])] = true;
            }
        }
        $needsCost = static fn (string $tld): bool => isset($known[$tld])
            || (!PriceRules::isAeFamily($tld) && PriceRules::blockReason($tld, null, $extra) === null);
        $read = (new PriceSource())->read($adapter, $needsCost);
        if (empty($read['ok'])) {
            return ['ok' => false, 'error' => (string) ($read['error'] ?? 'Could not read Enom prices')];
        }

        $fees = $this->cardFeeSettings();
        $diff = PriceDiff::build($read['rows'], $billing, $currency, $extra, (int) $registrar->id, $fees);

        return ['ok' => true, 'generated_at' => $this->now(), 'registrar_id' => (int) $registrar->id, 'cost_lookups' => $read['cost_lookups'] ?? 0] + $diff;
    }

    /**
     * @return array<string, mixed>
     */
    private function runMarginCheck(): array
    {
        try {
            $registrar = $this->di['db']->findOne('TldRegistrar', 'registrar = ?', ['Enom']);
        } catch (\Throwable $e) {
            $registrar = null;
        }
        if (!is_object($registrar)) {
            return ['ok' => false, 'error' => 'The Enom registrar is not configured in FOSSBilling'];
        }
        try {
            $currency = $this->pricingCurrency();
        } catch (\FOSSBilling\InformationException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        try {
            $adapter = $this->di['mod_service']('servicedomain')->registrarGetRegistrarAdapter($registrar);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not load the Enom registrar'];
        }

        $billing = $this->billingTlds((int) $registrar->id);
        $needsCost = static function (string $tld) use ($billing, $registrar): bool {
            foreach ($billing as $row) {
                if (!$row['active'] || !$row['enom']) {
                    continue;
                }
                if (PriceRules::normalize((string) $row['tld']) === $tld) {
                    return true;
                }
            }

            return false;
        };
        $read = (new PriceSource())->read($adapter, $needsCost);
        if (empty($read['ok'])) {
            return ['ok' => false, 'error' => (string) ($read['error'] ?? 'Could not read Enom prices')];
        }
        $built = PricingMarginCheck::build($billing, $read['rows'], $currency, $this->cardFeeSettings());

        return ['ok' => true, 'generated_at' => $this->now(), 'currency' => $currency, 'cost_lookups' => $read['cost_lookups'] ?? 0] + $built;
    }

    private function notifyPricingMargin(int $belowCount): void
    {
        try {
            $system = $this->di['mod_service']('system');
            $company = is_object($system) && method_exists($system, 'getParamValue')
                ? (string) $system->getParamValue('company_email')
                : '';
            $cron = $this->di['db']->findOne('Admin', 'system_name = ?', ['cron']);
            $cronEmail = is_object($cron) ? (string) ($cron->email ?? '') : '';
            $to = self::alertRecipient($company, $cronEmail);
            if ($to === null) {
                return;
            }
            $subject = 'Enom domain prices below break-even (' . $belowCount . ' active TLDs)';
            $body = "The daily Enom price sync found {$belowCount} active Enom TLD(s) selling below card-fee break-even.\r\n\r\n"
                . "Open Enom Tools → Price sync → Margin check in the admin area.\r\n";
            if ($this->di['mod_service']('email')->sendMail($to, $to, $subject, $body) === false) {
                $this->log('warning', 'Enom pricing margin alert was not sent');
            }
        } catch (\Throwable $e) {
            $this->log('warning', 'Enom pricing margin alert was not sent');
        }
    }

    /**
     * @param array<string, mixed> $preview
     * @param list<string> $confirmed
     * @return array{applied: int, held: int, failed: list<string>, changed: list<string>}
     */
    private function applyPreview(array $preview, array $confirmed, string $source, ?int $adminId): array
    {
        $store = $this->store();
        $store->ensureSchema();
        if (!$store->lock('enombalance_pricing_apply')) {
            throw new \FOSSBilling\InformationException('Another price sync is running. Try again in a minute.');
        }
        $wanted = [];
        foreach ($confirmed as $tld) {
            $wanted[PriceRules::normalize((string) $tld)] = true;
        }
        $result = ['applied' => 0, 'held' => 0, 'failed' => [], 'changed' => []];
        $attempted = false;
        try {
            foreach ($preview['rows'] as $row) {
                if ($row['status'] === PriceDiff::BLOCKED) {
                    continue;
                }
                if ($row['status'] === PriceDiff::CONFIRM && ($source !== 'manual' || !isset($wanted[$row['tld']]))) {
                    ++$result['held'];
                    continue;
                }
                $attempted = true;
                try {
                    $this->applyRow($row, (int) $preview['registrar_id'], $preview['currency'], $source, $adminId, $store);
                    ++$result['applied'];
                } catch (ChangedSincePreview $e) {
                    $result['changed'][] = $row['tld'];
                    $this->log('warning', 'Enom price sync skipped ' . $row['tld'] . ': changed since the preview');
                } catch (\Throwable $e) {
                    $result['failed'][] = $row['tld'];
                    $this->log('warning', 'Enom price sync could not write ' . $row['tld']);
                }
            }
        } finally {
            $store->unlock('enombalance_pricing_apply');
            if ($attempted) {
                $this->forgetCatalog();
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{code: string, rate: float} $currency
     */
    private function applyRow(array $row, int $registrarId, array $currency, string $source, ?int $adminId, PriceStore $store): void
    {
        $tld = (string) $row['tld'];
        if (PriceRules::isAeFamily($tld)) {
            throw new \RuntimeException('the .ae family is never written');
        }
        if ((int) ($row['registrar_id'] ?? 0) !== $registrarId) {
            throw new ChangedSincePreview();
        }
        foreach ($row['fields'] as $change) {
            if (!is_float($change['new']) || !is_finite($change['new']) || $change['new'] <= 0.0) {
                throw new \RuntimeException('a price of zero or below is never written');
            }
        }
        $db = $this->di['db'];
        if (!is_object($db) || !method_exists($db, 'transaction') || !method_exists($db, 'getRow')) {
            throw new \RuntimeException('the database has no transaction support');
        }
        // The price write and its audit rows commit together or not at all.
        $db->transaction(function () use ($row, $registrarId, $currency, $source, $adminId, $store, $tld, $db): void {
            $this->writeRow($row, $registrarId, $currency, $source, $adminId, $store, $tld, $db);
        });
    }

    /**
     * Runs inside the transaction. The row is locked with SELECT ... FOR UPDATE and compared
     * with the values the preview was built from, so an edit made after the preview is refused.
     *
     * @param array<string, mixed> $row
     * @param array{code: string, rate: float} $currency
     */
    private function writeRow(array $row, int $registrarId, array $currency, string $source, ?int $adminId, PriceStore $store, string $tld, object $db): void
    {
        $domain = $this->di['mod_service']('servicedomain');
        $now = $this->now();
        $audit = function (string $field, ?string $old, ?string $new) use ($store, $tld, $source, $adminId, $currency, $now): void {
            $store->audit('.' . $tld, $field, $old, $new, $source, $adminId, $currency['code'], $currency['rate'], $now);
        };

        if ($row['action'] === 'add') {
            $existing = $db->getRow('SELECT id FROM tld WHERE tld = :tld FOR UPDATE', [':tld' => '.' . $tld]);
            if (is_array($existing) && $existing !== []) {
                throw new ChangedSincePreview();
            }
            $data = [
                'tld' => '.' . $tld,
                'tld_registrar_id' => $registrarId,
                'allow_register' => true,
                'allow_transfer' => (bool) ($row['allow_transfer'] ?? false),
                'require_transfer_code' => true,
                'active' => true,
                'min_years' => (int) ($row['min_years'] ?? 1),
            ];
            foreach (PriceDiff::COLUMNS as $field => $column) {
                $data[$column] = $row['fields'][$field]['new'];
            }
            $domain->tldCreate($data);
            foreach (PriceDiff::COLUMNS as $field => $column) {
                $audit($column, null, self::money($row['fields'][$field]['new']));
            }

            return;
        }

        $locked = $db->getRow(
            'SELECT id, tld, tld_registrar_id, price_registration, price_renew, price_transfer, active FROM tld WHERE id = :id FOR UPDATE',
            [':id' => (int) $row['fb_id']]
        );
        if (!self::matchesPreview(is_array($locked) ? $locked : [], $row, $registrarId, $tld)) {
            throw new ChangedSincePreview();
        }
        $model = $db->load('Tld', (int) $row['fb_id']);
        if (!is_object($model)) {
            throw new ChangedSincePreview();
        }

        if ($row['action'] === 'disable') {
            $domain->tldUpdate($model, ['active' => 0]);
            $audit('active', '1', '0');

            return;
        }

        $data = [];
        foreach ($row['fields'] as $field => $change) {
            $data[PriceDiff::COLUMNS[$field]] = $change['new'];
        }
        $domain->tldUpdate($model, $data);
        foreach ($row['fields'] as $field => $change) {
            $audit(PriceDiff::COLUMNS[$field], self::money($change['old']), self::money($change['new']));
        }
    }

    /**
     * @param array<string, mixed> $locked
     * @param array<string, mixed> $row
     */
    private static function matchesPreview(array $locked, array $row, int $registrarId, string $tld): bool
    {
        if ($locked === [] || !isset($row['current']) || !is_array($row['current'])) {
            return false;
        }
        if ((int) ($locked['id'] ?? 0) !== (int) $row['fb_id']
            || (int) ($locked['tld_registrar_id'] ?? 0) !== $registrarId
            || PriceRules::normalize((string) ($locked['tld'] ?? '')) !== $tld
            || !empty($locked['active']) !== (bool) $row['current']['active']) {
            return false;
        }
        foreach (PriceDiff::COLUMNS as $field => $column) {
            if (self::money((float) ($locked[$column] ?? 0)) !== self::money((float) $row['current'][$field])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Enom prices are USD. FOSSBilling stores TLD prices in the default currency, so a
     * non-USD default is converted with the FOSSBilling USD rate, or the sync refuses.
     *
     * @return array{code: string, rate: float}
     */
    private function pricingCurrency(): array
    {
        // Currency\Service::getBaseCurrencyRate() reads a repository that only getCurrencyRepository() sets.
        $code = $this->defaultCurrencyCode();
        if ($code === 'USD') {
            return ['code' => 'USD', 'rate' => 1.0];
        }
        try {
            $rate = (float) $this->di['mod_service']('currency')->getBaseCurrencyRate('USD');
        } catch (\Throwable $e) {
            $rate = 0.0;
        }
        if (!is_finite($rate) || $rate <= 0.0) {
            throw new \FOSSBilling\InformationException('Enom prices are in USD and the default currency is ' . $code . '. Add USD with a current rate in FOSSBilling before the sync can run.');
        }

        return ['code' => $code, 'rate' => $rate];
    }

    private function defaultCurrencyCode(): string
    {
        try {
            $default = $this->di['mod_service']('currency')->getCurrencyRepository()->findDefault();
        } catch (\Throwable $e) {
            $default = null;
        }
        if (!is_object($default) || !method_exists($default, 'getCode') || trim((string) $default->getCode()) === '') {
            throw new \FOSSBilling\InformationException('FOSSBilling has no default currency');
        }

        return strtoupper(trim((string) $default->getCode()));
    }

    /**
     * @return list<array{id: int, tld: string, enom: bool, active: bool, price: array<string, float>}>
     */
    private function billingTlds(int $registrarId): array
    {
        $rows = $this->di['db']->getAll('SELECT id, tld, tld_registrar_id, price_registration, price_renew, price_transfer, active FROM tld ORDER BY id ASC');
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'tld' => (string) $row['tld'],
                'enom' => (int) $row['tld_registrar_id'] === $registrarId,
                'active' => !empty($row['active']),
                'price' => [
                    'register' => (float) $row['price_registration'],
                    'renew' => (float) $row['price_renew'],
                    'transfer' => (float) $row['price_transfer'],
                ],
            ];
        }

        return $out;
    }

    private function ranToday(PriceStore $store): bool
    {
        $last = $store->lastRun('cron');
        $time = $last !== null ? strtotime($last) : false;

        return $time !== false && $time > time() - 23 * 3600;
    }

    /**
     * Replaces free_tlds on the selected hosting products from Enom's one-year reseller cost.
     * A missing cost is never treated as free. The switch must be on.
     *
     * @return array<string, mixed>
     */
    public function recalculateFreeTlds(bool $manual): array
    {
        if ($manual) {
            $this->assertPricingManage();
        }
        $settings = $this->freeTldSettings();
        if (!$settings['enabled']) {
            if ($manual) {
                throw new \FOSSBilling\InformationException('Free TLD marking is off');
            }

            return ['ok' => true, 'skipped' => true];
        }
        $store = $this->store();
        $store->ensureSchema();
        if (!$store->lock('enombalance_free_tlds')) {
            if ($manual) {
                throw new \FOSSBilling\InformationException('Free TLD marking is already running. Try again in a minute.');
            }

            return ['ok' => false, 'error' => 'Free TLD marking is already running'];
        }
        try {
            $read = $this->readFreeTldPrices($settings['exclude']);
            if (empty($read['ok'])) {
                $summary = ['ok' => false, 'error' => (string) ($read['error'] ?? 'Could not read Enom prices'), 'added' => [], 'removed' => [], 'products' => []];
                $store->run('free_tlds', $summary, $this->now());
                if ($manual) {
                    throw new \FOSSBilling\InformationException($summary['error']);
                }

                return $summary;
            }
            $probe = $this->enomRequirements($read['rows'], $settings['cap'], $settings['exclude']);
            $selected = FreeTlds::select($read['rows'], $settings['cap'], $settings['exclude'], $probe['tlds']);
            $written = FreeTlds::writeProducts($this->di['db'], $settings['product_ids'], $selected['tlds']);
            $summary = [
                'ok' => !empty($written['ok']),
                'cap' => $settings['cap'],
                'eligible' => $selected['tlds'],
                'eligible_count' => count($selected['tlds']),
                'missing_cost' => $selected['missing_cost'],
                'above_cap' => $selected['above_cap'],
                'premium' => $selected['premium'],
                'excluded' => $selected['excluded'],
                'restricted' => $selected['restricted'],
                'restricted_tlds' => $selected['restricted_tlds'],
                'reputation' => $selected['reputation'],
                'reputation_tlds' => $selected['reputation_tlds'],
                'enom_requirements' => $probe['available'] ? 'GetExtAttributes' : 'adapter has no tldRequiresExtraAttributes',
                'added' => $written['added'],
                'removed' => $written['removed'],
                'products' => $written['products'],
            ];
            if (empty($written['ok'])) {
                $summary['error'] = (string) ($written['error'] ?? 'No free TLD list was written.');
            }
            $store->run('free_tlds', $summary, $this->now());
            $this->log('info', 'Free TLD marking: ' . json_encode([
                'eligible' => $summary['eligible_count'],
                'added' => $summary['added'],
                'removed' => $summary['removed'],
                'products' => array_map(static fn (array $product): int => (int) ($product['id'] ?? 0), $summary['products']),
            ], JSON_UNESCAPED_SLASHES));
            if ($manual && empty($written['ok'])) {
                throw new \FOSSBilling\InformationException($summary['error']);
            }

            return $summary;
        } finally {
            $store->unlock('enombalance_free_tlds');
            $this->forgetFreeTlds();
        }
    }

    private function markFreeTldsAfterSync(): void
    {
        try {
            $this->recalculateFreeTlds(false);
        } catch (\Throwable $e) {
            $this->log('warning', 'Free TLD marking after the price sync failed');
        }
    }

    /**
     * @param list<string> $exclude
     * @return array{ok: bool, rows?: array<string, array<string, mixed>>, error?: string}
     */
    private function readFreeTldPrices(array $exclude): array
    {
        try {
            $registrar = $this->di['db']->findOne('TldRegistrar', 'registrar = ?', ['Enom']);
        } catch (\Throwable $e) {
            $registrar = null;
        }
        if (!is_object($registrar)) {
            return ['ok' => false, 'error' => 'The Enom registrar is not configured in FOSSBilling'];
        }
        try {
            $adapter = $this->di['mod_service']('servicedomain')->registrarGetRegistrarAdapter($registrar);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not load the Enom registrar'];
        }
        $needsCost = static fn (string $tld): bool => FreeTlds::automatic($tld) === null && FreeTlds::policyBlock($tld, $exclude) === null;

        return (new PriceSource(200))->read($adapter, $needsCost);
    }

    /**
     * Once per run, and only for TLDs the built-in lists would still allow.
     * The public endpoint does not call this. The installed adapter has no
     * GetExtAttributes method, so the result is empty until it does.
     *
     * @param array<string, array<string, mixed>> $rows
     * @param list<string> $exclude
     * @return array{available: bool, tlds: list<string>}
     */
    private function enomRequirements(array $rows, float $cap, array $exclude): array
    {
        try {
            $registrar = $this->di['db']->findOne('TldRegistrar', 'registrar = ?', ['Enom']);
            $adapter = is_object($registrar)
                ? $this->di['mod_service']('servicedomain')->registrarGetRegistrarAdapter($registrar)
                : null;
        } catch (\Throwable $e) {
            $adapter = null;
        }
        if (!is_object($adapter) || !method_exists($adapter, 'tldRequiresExtraAttributes')) {
            return ['available' => false, 'tlds' => []];
        }
        $candidates = FreeTlds::select($rows, $cap, $exclude)['tlds'];
        $restricted = [];
        foreach ($candidates as $dotted) {
            $name = PriceRules::normalize($dotted);
            try {
                if ($adapter->tldRequiresExtraAttributes($name) === true) {
                    $restricted[] = $name;
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return ['available' => true, 'tlds' => $restricted];
    }

    private function lastSuccessfulFreeTldAt(): ?string
    {
        try {
            $rows = $this->di['db']->getAll(
                'SELECT summary, created_at FROM `' . PriceStore::RUN_TABLE . '` WHERE source = :source ORDER BY id DESC LIMIT 20',
                [':source' => 'free_tlds']
            );
        } catch (\Throwable $e) {
            return null;
        }
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $summary = json_decode((string) ($row['summary'] ?? ''), true);
            if (is_array($summary) && !empty($summary['ok']) && empty($summary['error'])) {
                $at = trim((string) ($row['created_at'] ?? ''));

                return $at !== '' ? $at : null;
            }
        }

        return null;
    }

    private function forgetCatalog(): void
    {
        if (isset($this->di['cache'])) {
            (new BalanceCache($this->di['cache']))->forget(PriceCatalog::CACHE_KEY);
        }
    }

    private function store(): PriceStore
    {
        return new PriceStore($this->di['db']);
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private static function money(?float $value): ?string
    {
        return $value === null ? null : number_format($value, 2, '.', '');
    }

    private function log(string $level, string $message): void
    {
        try {
            $logger = $this->di['logger'] ?? null;
            if (is_object($logger) && method_exists($logger, $level)) {
                $logger->{$level}($message);
            }
        } catch (\Throwable $e) {
            return;
        }
    }

    public static function alertRecipient(?string $companyEmail, ?string $cronEmail): ?string
    {
        $to = trim((string) $companyEmail);
        $cron = trim((string) $cronEmail);
        if ($to === '' || ($cron !== '' && strcasecmp($to, $cron) === 0)) {
            return null;
        }

        return $to;
    }

    private function assertPricingManage(): void
    {
        $staff = isset($this->di['mod_service']) ? $this->di['mod_service']('staff') : null;
        if (!is_object($staff) || !method_exists($staff, 'checkPermissionsAndThrowException')) {
            throw new \FOSSBilling\InformationException('You need the "enombalance.manage" permission to perform this action', null, 403);
        }
        $staff->checkPermissionsAndThrowException('enombalance', 'manage');
    }

    /**
     * FOSSBilling 0.8.9 Staff service: checkPermissionsAndThrowException() throws when the
     * logged-in admin lacks the permission. Without that service nothing is shown.
     */
    private function assertManage(): void
    {
        $staff = isset($this->di['mod_service']) ? $this->di['mod_service']('staff') : null;
        if (!is_object($staff) || !method_exists($staff, 'checkPermissionsAndThrowException')) {
            throw new \FOSSBilling\Exception('Enom balance permission check is not available');
        }
        $staff->checkPermissionsAndThrowException('enombalance', 'manage');
    }

    /**
     * @return array{ok: bool, amount: ?float, available: ?float, error: string, at: string}
     */
    private function freshReading(BalanceGuard $guard): array
    {
        $result = $this->readBalance();
        $now = ($this->clock)();
        $reading = BalanceCard::reading($result, $now);
        $threshold = $this->threshold();
        if ($threshold !== null && BalanceCard::shouldAlert($threshold, $reading, null, $now)) {
            // The day record is claimed before the email. If it cannot be written, no email is sent,
            // so a broken database cannot send the alert on every run.
            $day = $now->format('Y-m-d');
            $claim = $guard->claimAlert($day, $now->format('Y-m-d H:i:s'));
            if ($claim === true) {
                $sent = $this->notifyLowBalance($reading, $threshold);
                $guard->finishAlert($day, $sent, ($this->clock)()->format('Y-m-d H:i:s'));
            } elseif ($claim === null && isset($this->di['logger'])) {
                $this->di['logger']->warning('Enom balance alert was not sent');
            }
        }

        return $reading;
    }

    private function guard(): BalanceGuard
    {
        return new BalanceGuard($this->di['db']);
    }

    /**
     * @return array<string, mixed>
     */
    private function readBalance(): array
    {
        try {
            $registrar = $this->di['db']->findOne('TldRegistrar', 'registrar = ?', ['Enom']);
            if (!$registrar) {
                return ['ok' => false, 'error' => 'Could not read Enom balance'];
            }
            $adapter = $this->di['mod_service']('servicedomain')->registrarGetRegistrarAdapter($registrar);

            return $this->source->fetch($adapter);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not read Enom balance'];
        }
    }

    /**
     * The reader's language, read the way FOSSBilling 0.8.9 core modules read it.
     */
    private function locale(): string
    {
        try {
            if (class_exists(\FOSSBilling\i18n::class) && isset($this->di['request'])) {
                return (string) \FOSSBilling\i18n::getActiveLocale($this->di['request'], true, $this->di['cookie_queue'] ?? null);
            }
        } catch (\Throwable $e) {
            return 'en';
        }

        return 'en';
    }

    private function threshold(): ?float
    {
        return BalanceCard::threshold($this->getSettings()['low_balance_threshold']);
    }

    /**
     * @param array<string, mixed> $reading
     */
    private function notifyLowBalance(array $reading, float $threshold): bool
    {
        try {
            $system = $this->di['mod_service']('system');
            $company = is_object($system) && method_exists($system, 'getParamValue')
                ? (string) $system->getParamValue('company_email')
                : '';
            $cron = $this->di['db']->findOne('Admin', 'system_name = ?', ['cron']);
            $cronEmail = is_object($cron) ? (string) ($cron->email ?? '') : '';
            $to = self::alertRecipient($company, $cronEmail);
            if ($to !== null) {
                $text = BalanceCard::alertText($reading, $threshold);
                // FOSSBilling 0.8.9 sendMail() queues the email and returns false when it could not.
                if ($this->di['mod_service']('email')->sendMail($to, $to, $text['subject'], $text['body']) !== false) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
        }
        if (isset($this->di['logger'])) {
            $this->di['logger']->warning('Enom balance alert was not sent');
        }

        return false;
    }
}
