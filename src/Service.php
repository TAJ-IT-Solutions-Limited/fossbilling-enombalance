<?php

declare(strict_types=1);

/**
 * Admin dashboard balance for the Enom registrar already configured in FOSSBilling.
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
            'manage' => [],
            'manage_settings' => [],
        ];
    }

    public function install(): bool
    {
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
        $event->getDi()['mod_service']('enombalance')->checkBalanceFromCron();
    }

    public function checkBalanceFromCron(): void
    {
        if (!isset($this->di['cache'])) {
            return;
        }
        $store = new BalanceCache($this->di['cache']);
        if ($store->locked('enombalance.cron') || !$store->lock('enombalance.cron', 3600)) {
            return;
        }
        $now = ($this->clock)();
        $store->remember('enombalance.card', BalanceCard::CACHE_SECONDS, fn (): array => $this->freshCard($now, $store));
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
        if (!$refresh) {
            [$cached] = $store->remember('enombalance.card', BalanceCard::CACHE_SECONDS, fn (): array => $this->freshCard($now, $store));

            return $cached;
        }
        $lock = RefreshLock::key($staffId);
        if ($store->locked($lock) || !$store->lock($lock, 60)) {
            $cached = $store->get('enombalance.card');

            return RefreshLock::inProgress(is_array($cached) ? $cached : null);
        }

        $card = $this->freshCard($now, $store);
        $store->put('enombalance.card', $card, BalanceCard::CACHE_SECONDS);

        return $card;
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
     * @return array<string, mixed>
     */
    private function freshCard(\DateTimeImmutable $now, BalanceCache $store): array
    {
        $card = BalanceCard::fromResult($this->readBalance(), $this->locale(), $now);
        $threshold = $this->threshold();
        $card = BalanceCard::applyThreshold($card, $threshold);
        $alertKey = 'enombalance.alert.' . $now->format('Y-m-d');
        if (BalanceCard::shouldAlert($threshold, $card, $store->locked($alertKey) ? $now->format('Y-m-d') : null, $now)) {
            // The day marker is stored before the email. If it cannot be stored, no email is sent,
            // so a broken cache cannot send the alert on every run.
            if ($store->lock($alertKey, 172800)) {
                $this->notifyLowBalance($card);
            } elseif (isset($this->di['logger'])) {
                $this->di['logger']->warning('Enom balance alert was not sent');
            }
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
}
