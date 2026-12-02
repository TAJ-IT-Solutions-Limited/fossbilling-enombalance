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
    protected ?\Pimple\Container $di = null;

    private EnomBalanceSource $source;

    public function __construct(?EnomBalanceSource $source = null)
    {
        $this->source = $source ?? new EnomBalanceSource();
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
            'manage' => [],
            'manage_settings' => [],
        ];
    }

    public function install(): bool
    {
        $this->store()->ensureSchema();

        return true;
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
        if ($store->locked('enombalance.cron')) {
            return;
        }
        $store->lock('enombalance.cron', 3600);
        $now = new \DateTimeImmutable('now');
        $store->remember('enombalance.card', BalanceCard::CACHE_SECONDS, fn (): array => $this->freshCard($now));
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
        $now = new \DateTimeImmutable('now');
        $store = new BalanceCache($this->di['cache']);
        if (!$refresh) {
            [$cached] = $store->remember('enombalance.card', BalanceCard::CACHE_SECONDS, fn (): array => $this->freshCard($now));

            return $cached;
        }
        $lock = RefreshLock::key($staffId);
        if ($store->locked($lock)) {
            $cached = $this->cacheGet('enombalance.card');

            return RefreshLock::inProgress(is_array($cached) ? $cached : null);
        }

        $card = $this->freshCard($now);
        $this->cacheSet('enombalance.card', $card, BalanceCard::CACHE_SECONDS);
        $this->cacheSet($lock, '1', 60);

        return $card;
    }

    /**
     * @return array{auto_apply: bool, blocklist_extra: string}
     */
    public function pricingSettings(): array
    {
        $config = $this->di['mod_config']('enombalance') ?: [];

        return [
            'auto_apply' => !empty($config['pricing_auto_apply']),
            'blocklist_extra' => implode(' ', PriceRules::parseExtra((string) ($config['pricing_blocklist_extra'] ?? ''))),
        ];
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
     * Writes the rows of a fresh preview that are not blocked. A row that needs a manual
     * confirm is written only when its TLD is in $confirmed.
     *
     * @param list<string> $confirmed
     * @return array{applied: int, held: int, failed: list<string>}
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

        return $this->applyPreview($preview, $confirmed, 'manual', $adminId);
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
                $summary = !empty($preview['ok']) ? $preview['summary'] : ['error' => $preview['error'] ?? 'Could not read Enom prices'];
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
        $cache = $this->di['cache'] ?? null;
        if (!is_object($cache) || !method_exists($cache, 'get')) {
            return $build();
        }
        try {
            return $cache->get(PriceCatalog::CACHE_KEY, static function ($item) use ($build): array {
                if (is_object($item) && method_exists($item, 'expiresAfter')) {
                    $item->expiresAfter(PriceCatalog::CACHE_SECONDS);
                }

                return $build();
            });
        } catch (\ArgumentCountError $e) {
            return $build();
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

        $diff = PriceDiff::build($read['rows'], $billing, $currency, $extra);

        return ['ok' => true, 'generated_at' => $this->now(), 'registrar_id' => (int) $registrar->id, 'cost_lookups' => $read['cost_lookups'] ?? 0] + $diff;
    }

    /**
     * @param array<string, mixed> $preview
     * @param list<string> $confirmed
     * @return array{applied: int, held: int, failed: list<string>}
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
        $result = ['applied' => 0, 'held' => 0, 'failed' => []];
        try {
            foreach ($preview['rows'] as $row) {
                if ($row['status'] === PriceDiff::BLOCKED) {
                    continue;
                }
                if ($row['status'] === PriceDiff::CONFIRM && ($source !== 'manual' || !isset($wanted[$row['tld']]))) {
                    ++$result['held'];
                    continue;
                }
                try {
                    $this->applyRow($row, (int) $preview['registrar_id'], $preview['currency'], $source, $adminId, $store);
                    ++$result['applied'];
                } catch (\Throwable $e) {
                    $result['failed'][] = $row['tld'];
                    $this->log('warning', 'Enom price sync could not write ' . $row['tld']);
                }
            }
        } finally {
            $store->unlock('enombalance_pricing_apply');
        }
        if ($result['applied'] > 0) {
            $this->forgetCatalog();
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
        $domain = $this->di['mod_service']('servicedomain');
        $now = $this->now();
        $audit = function (string $field, ?string $old, ?string $new) use ($store, $tld, $source, $adminId, $currency, $now): void {
            $store->audit('.' . $tld, $field, $old, $new, $source, $adminId, $currency['code'], $currency['rate'], $now);
        };

        if ($row['action'] === 'add') {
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

        $model = $this->di['db']->load('Tld', (int) $row['fb_id']);
        if (!is_object($model) || (int) $model->tld_registrar_id !== $registrarId || PriceRules::normalize((string) $model->tld) !== $tld) {
            throw new \RuntimeException('the TLD row changed since the preview');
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

    private function forgetCatalog(): void
    {
        try {
            $cache = $this->di['cache'] ?? null;
            if (is_object($cache) && method_exists($cache, 'delete')) {
                $cache->delete(PriceCatalog::CACHE_KEY);
            }
        } catch (\Throwable $e) {
            return;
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

    private function assertManage(): void
    {
        if (!isset($this->di['mod_service'])) {
            return;
        }
        $staff = $this->di['mod_service']('staff');
        if (is_object($staff) && method_exists($staff, 'checkPermissions')) {
            $staff->checkPermissions('enombalance', 'manage');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function freshCard(\DateTimeImmutable $now): array
    {
        $card = BalanceCard::fromResult($this->readBalance(), $this->locale(), $now);
        $threshold = $this->threshold();
        $card = BalanceCard::applyThreshold($card, $threshold);
        $alertKey = 'enombalance.alert.' . $now->format('Y-m-d');
        if (BalanceCard::shouldAlert($threshold, $card, $this->cacheGet($alertKey) ? $now->format('Y-m-d') : null, $now)) {
            $this->notifyLowBalance($card);
            $this->cacheSet($alertKey, '1', 172800);
        }

        return $card;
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

    private function locale(): string
    {
        try {
            $locale = $this->di['locale'] ?? null;
            if (is_object($locale) && method_exists($locale, 'getLocale')) {
                return (string) $locale->getLocale();
            }
        } catch (\Throwable $e) {
            return 'en';
        }

        return 'en';
    }

    private function threshold(): ?float
    {
        $raw = $this->getSettings()['low_balance_threshold'];
        if ($raw === '' || !is_numeric($raw)) {
            return null;
        }

        return (float) $raw;
    }

    /**
     * @param array<string, mixed> $card
     */
    private function notifyLowBalance(array $card): void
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
                $this->di['logger']->warning('Enom balance alert was not sent');

                return;
            }
            $subject = (string) ($card['low_label'] ?? 'Low balance');
            $body = (string) ($card['title'] ?? $subject);
            $this->di['mod_service']('email')->sendMail($to, $to, $subject, $body);
        } catch (\Throwable $e) {
            if (isset($this->di['logger'])) {
                $this->di['logger']->warning('Enom balance alert was not sent');
            }
        }
    }

    private function cacheGet(string $key): mixed
    {
        try {
            $cache = $this->di['cache'] ?? null;
            if (!is_object($cache) || !method_exists($cache, 'get')) {
                return null;
            }

            return $cache->get($key);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function cacheSet(string $key, mixed $value, int $ttl): void
    {
        try {
            $cache = $this->di['cache'] ?? null;
            if (!is_object($cache) || !method_exists($cache, 'set')) {
                return;
            }
            $cache->set($key, $value, $ttl);
        } catch (\Throwable $e) {
            return;
        }
    }
}
