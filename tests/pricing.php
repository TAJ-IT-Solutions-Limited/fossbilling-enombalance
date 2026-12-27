<?php

declare(strict_types=1);

namespace FOSSBilling {
    interface InjectionAwareInterface
    {
        public function setDi(\Pimple\Container $di): void;

        public function getDi(): ?\Pimple\Container;
    }

    class Exception extends \Exception
    {
        public function __construct(string $message = '', ?array $variables = null, int $code = 0)
        {
            parent::__construct($variables ? strtr($message, $variables) : $message, $code);
        }
    }

    class InformationException extends Exception
    {
    }
}

namespace FOSSBilling\Interfaces {
    interface WidgetProviderInterface
    {
        public function getWidgets(): array;
    }
}

namespace FOSSBilling\Api {
    abstract class AbstractApi
    {
        protected ?\Pimple\Container $di = null;
        protected mixed $service = null;
        protected mixed $identity = null;

        public function setDi(\Pimple\Container $di): void
        {
            $this->di = $di;
        }

        public function getDi(): ?\Pimple\Container
        {
            return $this->di;
        }

        public function setService($service): void
        {
            $this->service = $service;
        }

        public function getService()
        {
            return $this->service;
        }

        public function setIdentity($identity): void
        {
            $this->identity = $identity;
        }

        public function getIdentity()
        {
            return $this->identity;
        }

        protected function checkPermissions(string $module, ?string $key = null, mixed $constraint = null): void
        {
            $this->getDi()['mod_service']('Staff')->checkPermissionsAndThrowException($module, $key, $constraint, $this->identity);
        }
    }
}

namespace Pimple {
    class Container implements \ArrayAccess
    {
        public array $values = [];

        public function offsetExists(mixed $offset): bool
        {
            return array_key_exists($offset, $this->values);
        }

        public function offsetGet(mixed $offset): mixed
        {
            return $this->values[$offset];
        }

        public function offsetSet(mixed $offset, mixed $value): void
        {
            $this->values[$offset] = $value;
        }

        public function offsetUnset(mixed $offset): void
        {
            unset($this->values[$offset]);
        }
    }
}

namespace {
foreach (['CardFeeBreakEven', 'PricingMarginCheck', 'FreeTlds', 'Service', 'EnomBalanceSource', 'BalanceCache', 'BalanceCard', 'RefreshLock', 'PriceRules', 'PriceSource', 'PriceDiff', 'PriceStore', 'ChangedSincePreview', 'PriceCatalog', 'Api/Admin', 'Api/Guest'] as $file) {
    require dirname(__DIR__) . '/src/' . $file . '.php';
}

use Box\Mod\Enombalance\PriceStore;
use Box\Mod\Enombalance\Service;

$failed = 0;

function check(bool $ok, string $message): void
{
    global $failed;
    if ($ok) {
        fwrite(STDOUT, "ok $message\n");

        return;
    }
    $failed++;
    fwrite(STDERR, "FAIL $message\n");
}

function throws(callable $fn, string $contains = '', int $code = -1): bool
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return ($contains === '' || str_contains($e->getMessage(), $contains)) && ($code < 0 || $e->getCode() === $code);
    }

    return false;
}

const ENOM = 7;
const AESERVER = 9;

final class PricingDb
{
    /** @var array<int, array<string, mixed>> */
    public array $tlds = [];
    public array $audit = [];
    public array $runs = [];
    public array $locks = [];
    public bool $schema = false;
    public int $schemaCalls = 0;
    public bool $transactions = true;
    public int $commits = 0;
    public int $rollbacks = 0;
    /** @var list<string> */
    public array $lockedSql = [];
    /** Runs just before a row lock is granted, like a concurrent admin edit that committed first. */
    public ?\Closure $beforeLock = null;
    public string $failAuditFor = '';
    /** @var array{0: array<int, array<string, mixed>>, 1: list<array<string, mixed>>} */
    private array $snapshot = [[], []];

    public function transaction(callable $callback): mixed
    {
        if (!$this->transactions) {
            throw new \RuntimeException('no transaction support');
        }
        $this->snapshot = [$this->tlds, $this->audit];
        try {
            $result = $callback();
        } catch (\Throwable $e) {
            [$this->tlds, $this->audit] = $this->snapshot;
            ++$this->rollbacks;

            throw $e;
        }
        ++$this->commits;

        return $result;
    }

    public function getRow(string $sql, array $params = []): array
    {
        if (!str_contains($sql, 'FOR UPDATE')) {
            throw new \RuntimeException('an apply read without a row lock');
        }
        $this->lockedSql[] = $sql;
        if ($this->beforeLock !== null) {
            ($this->beforeLock)($this, $params);
            // The other edit committed in its own transaction, so a rollback here keeps it.
            $this->snapshot[0] = $this->tlds;
        }
        foreach ($this->tlds as $row) {
            if ((isset($params[':id']) && (int) $row['id'] === (int) $params[':id']) || (isset($params[':tld']) && $row['tld'] === $params[':tld'])) {
                return $row;
            }
        }

        return [];
    }

    public function findOne(string $model, string $where, array $params): ?object
    {
        return $model === 'TldRegistrar' ? (object) ['id' => ENOM, 'registrar' => 'Enom'] : null;
    }

    public function load(string $model, int $id): ?object
    {
        return isset($this->tlds[$id]) ? (object) $this->tlds[$id] : null;
    }

    public function getAll(string $sql, array $params = []): array
    {
        if (str_contains($sql, PriceStore::AUDIT_TABLE)) {
            if (!$this->schema) {
                throw new \RuntimeException('no table');
            }

            return array_slice(array_reverse($this->audit), 0, 100);
        }
        if (str_contains($sql, 'FROM tld')) {
            $rows = array_values($this->tlds);
            if (str_contains($sql, 'allow_register')) {
                $rows = array_values(array_filter($rows, static fn (array $row): bool => !empty($row['active']) && !empty($row['allow_register'])));
            }

            return $rows;
        }

        throw new \RuntimeException('unexpected query');
    }

    public function getCell(string $sql, array $params = []): mixed
    {
        if (str_contains($sql, 'GET_LOCK')) {
            if (!empty($this->locks[$params[':name']])) {
                return 0;
            }
            $this->locks[$params[':name']] = true;

            return 1;
        }
        if (str_contains($sql, 'RELEASE_LOCK')) {
            unset($this->locks[$params[':name']]);

            return 1;
        }
        foreach (array_reverse($this->runs) as $run) {
            if ($run[':source'] === $params[':source']) {
                return $run[':created'];
            }
        }

        return null;
    }

    public function exec(string $sql, array $params = []): void
    {
        if (str_starts_with($sql, 'CREATE TABLE')) {
            $this->schema = true;
            ++$this->schemaCalls;

            return;
        }
        if (str_contains($sql, PriceStore::AUDIT_TABLE)) {
            if ($this->failAuditFor !== '' && $params[':tld'] === $this->failAuditFor && count(array_filter($this->audit, static fn (array $a): bool => $a[':tld'] === $params[':tld'])) >= 1) {
                throw new \RuntimeException('audit insert failed');
            }
            $this->audit[] = $params;

            return;
        }
        if (str_contains($sql, PriceStore::RUN_TABLE)) {
            $this->runs[] = $params;

            return;
        }

        throw new \RuntimeException('unexpected statement');
    }
}

final class PricingDomain
{
    public array $created = [];
    public array $updated = [];

    public function __construct(private PricingDb $db, private object $adapter)
    {
    }

    public function registrarGetRegistrarAdapter(object $registrar): object
    {
        return $this->adapter;
    }

    public function tldCreate(array $data): int
    {
        $id = max(array_keys($this->db->tlds) ?: [0]) + 1;
        $this->db->tlds[$id] = ['id' => $id, 'updated_at' => '2026-12-03 10:00:00'] + $data;
        $this->created[] = $data;

        return $id;
    }

    public function tldUpdate(object $model, array $data): bool
    {
        $this->db->tlds[(int) $model->id] = $data + $this->db->tlds[(int) $model->id];
        $this->updated[] = [$model->tld, $data];

        return true;
    }
}

final class PricingAdapter
{
    public int $reads = 0;

    public function __construct(public array $rows)
    {
    }

    public function getRetailPricing(): array
    {
        ++$this->reads;

        return $this->rows;
    }

    public function getProductCost(string $tld, int $type): ?string
    {
        return null;
    }
}

final class PricingCacheItem
{
    public mixed $value = null;
    public ?int $ttl = null;

    public function __construct(public string $key, private bool $hit)
    {
    }

    public function isHit(): bool
    {
        return $this->hit;
    }

    public function get(): mixed
    {
        return $this->value;
    }

    public function set(mixed $value): static
    {
        $this->value = $value;

        return $this;
    }

    public function expiresAfter(int $seconds): static
    {
        $this->ttl = $seconds;

        return $this;
    }
}

/**
 * The PSR-6 calls FOSSBilling's Symfony pool answers. tests/BalanceCacheTest.php runs the real adapters.
 */
final class PricingCache
{
    public array $items = [];
    public int $builds = 0;
    public ?int $ttl = null;

    public function getItem(string $key): PricingCacheItem
    {
        $item = new PricingCacheItem($key, array_key_exists($key, $this->items));
        $item->value = $this->items[$key] ?? null;

        return $item;
    }

    public function save(PricingCacheItem $item): bool
    {
        ++$this->builds;
        $this->ttl = $item->ttl;
        $this->items[$item->key] = $item->value;

        return true;
    }

    public function deleteItem(string $key): bool
    {
        unset($this->items[$key]);

        return true;
    }
}

final class PricingStaff
{
    public bool $allow = true;
    public int $checks = 0;

    public function checkPermissionsAndThrowException(string $module, ?string $key = null, mixed $constraint = null, mixed $member = null): void
    {
        ++$this->checks;
        if (!$this->allow || $module !== 'enombalance' || !in_array($key, ['manage', 'manage_settings'], true)) {
            throw new \FOSSBilling\InformationException('You need the "enombalance.' . $key . '" permission to perform this action', null, 403);
        }
    }
}

function tldRow(int $id, string $tld, int $registrar, string $register, string $renew, string $transfer, bool $active = true): array
{
    return [
        'id' => $id, 'tld' => $tld, 'tld_registrar_id' => $registrar,
        'price_registration' => $register, 'price_renew' => $renew, 'price_transfer' => $transfer,
        'active' => $active ? 1 : 0, 'allow_register' => 1, 'allow_transfer' => 1, 'updated_at' => '2026-12-01 09:00:00',
    ];
}

function enomRow(string $tld, string $register, string $renew, string $transfer, string $cost, bool $enabled = true): array
{
    return [
        'tld' => $tld, 'register' => $register, 'register_enabled' => $enabled ? 'True' : 'False',
        'renew' => $renew, 'renew_enabled' => 'True', 'transfer' => $transfer, 'transfer_enabled' => 'True',
        'cost_register' => $cost, 'cost_renew' => $cost, 'cost_transfer' => $cost,
    ];
}

/**
 * @return array{0: Service, 1: PricingDb, 2: PricingDomain, 3: PricingAdapter, 4: \Pimple\Container}
 */
function pricingService(array $config = [], string $currency = 'USD', ?float $usdRate = null): array
{
    $db = new PricingDb();
    $db->tlds = [
        1 => tldRow(1, '.com', ENOM, '10.00', '10.00', '10.00'),
        2 => tldRow(2, '.net', ENOM, '49.00', '10.00', '10.00'),
        3 => tldRow(3, '.ae', AESERVER, '30.00', '30.00', '30.00'),
        4 => tldRow(4, '.co.ae', ENOM, '30.00', '30.00', '30.00'),
        5 => tldRow(5, '.org', ENOM, '10.00', '10.00', '10.00'),
        6 => tldRow(6, '.casino', ENOM, '99.00', '99.00', '99.00'),
        7 => tldRow(7, '.old', ENOM, '9.00', '9.00', '9.00'),
    ];
    $adapter = new PricingAdapter([
        enomRow('com', '12.00', '18.00', '22.00', '8.95'),
        enomRow('net', '50.00', '10.21', '10.21', '9.00'),
        enomRow('ae', '50.00', '50.00', '50.00', '20.00'),
        enomRow('co.ae', '50.00', '50.00', '50.00', '20.00'),
        enomRow('org', '5.00', '5.00', '5.00', '8.00'),
        enomRow('casino', '99.00', '99.00', '99.00', '50.00'),
        enomRow('shop', '30.00', '30.00', '30.00', '20.00'),
        enomRow('xxx', '90.00', '90.00', '90.00', '60.00'),
        enomRow('zero', '0.00', '10.00', '10.00', '5.00'),
    ]);
    $domain = new PricingDomain($db, $adapter);
    $staff = new PricingStaff();
    $di = new \Pimple\Container();
    $di['db'] = $db;
    $di['cache'] = new PricingCache();
    $di['logger'] = new class {
        public array $lines = [];

        public function info(string $message): void
        {
            $this->lines[] = $message;
        }

        public function warning(string $message): void
        {
            $this->lines[] = $message;
        }
    };
    $di['mod_config'] = static fn (string $module): array => $config;
    $currencyService = new class($currency, $usdRate) {
        public function __construct(private string $code, private ?float $rate)
        {
        }

        public function getCurrencyRepository(): object
        {
            $code = $this->code;

            return new class($code) {
                public function __construct(private string $code)
                {
                }

                public function findDefault(): object
                {
                    $code = $this->code;

                    return new class($code) {
                        public function __construct(private string $code)
                        {
                        }

                        public function getCode(): string
                        {
                            return $this->code;
                        }
                    };
                }
            };
        }

        public function getBaseCurrencyRate(string $code): float
        {
            if ($this->rate === null) {
                throw new \RuntimeException('Currency not found');
            }

            return $this->rate;
        }
    };
    $di['mod_service'] = static fn (string $name): object => match (strtolower($name)) {
        'servicedomain' => $domain,
        'currency' => $currencyService,
        'staff' => $staff,
        default => new class {
        },
    };
    $service = new Service();
    $service->setDi($di);

    return [$service, $db, $domain, $adapter, $di];
}

/**
 * @return array<string, mixed>
 */
function previewRow(array $preview, string $tld): array
{
    foreach ($preview['rows'] as $row) {
        if ($row['tld'] === $tld) {
            return $row;
        }
    }

    return [];
}

// Preview
[$svc, $db, $domain, $adapter] = pricingService();
$tldsBefore = $db->tlds;
$preview = $svc->pricingPreview();
check($preview['ok'] === true, 'the preview reads Enom');
check($db->tlds === $tldsBefore && $domain->created === [] && $domain->updated === [], 'the preview writes no TLD');
check($db->audit === [] && $db->runs === [] && $db->schemaCalls === 0, 'the preview writes no audit, run or table');
check(previewRow($preview, 'com')['status'] === 'confirm', 'a change above 30% needs a confirm');
check(previewRow($preview, 'net')['status'] === 'ready', 'a change within 30% is ready');
check(previewRow($preview, 'org')['status'] === 'blocked', 'retail below break-even is blocked');
check(previewRow($preview, 'casino')['action'] === 'report', 'an active blocklisted TLD is reported');
check(previewRow($preview, 'old')['action'] === 'disable' && previewRow($preview, 'old')['status'] === 'confirm', 'a TLD Enom dropped is proposed for disable with a confirm');
check(previewRow($preview, 'shop')['action'] === 'add' && previewRow($preview, 'shop')['status'] === 'ready', 'a new Enom TLD is a ready add');
check(previewRow($preview, 'xxx')['status'] === 'blocked', 'a blocklisted new TLD is blocked');
check(previewRow($preview, 'zero')['action'] === 'skip', 'an empty retail price is skipped');
check(previewRow($preview, 'ae')['action'] === 'skip' && previewRow($preview, 'co.ae')['action'] === 'skip', 'the .ae family is skipped');

// Apply
check(throws(static fn () => $svc->pricingApply('stale', [], 42), 'Prices changed since the preview'), 'a stale fingerprint is refused');
check($domain->created === [] && $domain->updated === [] && $db->audit === [], 'a refused apply writes nothing');

$result = $svc->pricingApply($preview['fingerprint'], [], 42);
check($result['applied'] === 2 && $result['held'] === 2, 'apply writes ready rows and holds confirm rows');
check($db->tlds[2]['price_registration'] === 50.0 && $db->tlds[2]['price_renew'] === 10.21 && $db->tlds[2]['price_transfer'] === 10.21, 'the update writes each price column');
check($db->tlds[1]['price_renew'] === '10.00' && $db->tlds[7]['active'] === 1, 'unconfirmed rows are not written');
check($db->tlds[5]['price_registration'] === '10.00' && $db->tlds[6]['price_registration'] === '99.00', 'blocked and reported rows are not written');
check($db->tlds[3] === $tldsBefore[3] && $db->tlds[4] === $tldsBefore[4], 'the .ae family is not written');
$shop = $domain->created[0] ?? [];
check(($shop['tld'] ?? '') === '.shop' && ($shop['tld_registrar_id'] ?? 0) === ENOM && ($shop['price_renew'] ?? 0) === 30.0, 'a new TLD is created on the Enom registrar');
$fields = array_map(static fn (array $a): string => $a[':tld'] . ' ' . $a[':field'] . ' ' . ($a[':old'] ?? 'null') . ' ' . $a[':new'], $db->audit);
check(in_array('.net price_registration 49.00 50.00', $fields, true) && in_array('.shop price_transfer null 30.00', $fields, true), 'the audit has one row per price with old and new');
check(count($db->audit) === 6, 'unchanged columns are not audited');
check(array_unique(array_column($db->audit, ':source')) === ['manual'] && array_unique(array_column($db->audit, ':admin')) === [42], 'the audit records the source and admin id');
check($db->audit[0][':currency'] === 'USD' && $db->audit[0][':created'] !== '', 'the audit records currency and time');
check($db->locks === [], 'the apply lock is released');

$preview = $svc->pricingPreview();
$result = $svc->pricingApply($preview['fingerprint'], ['.COM', 'old'], 42);
check($result['applied'] === 2 && $db->tlds[1]['price_renew'] === 18.0, 'a confirmed row is written');
check($db->tlds[7]['active'] === 0, 'a confirmed disable sets active to 0');
check(in_array('.old active 1 0', array_map(static fn (array $a): string => $a[':tld'] . ' ' . $a[':field'] . ' ' . $a[':old'] . ' ' . $a[':new'], $db->audit), true), 'a disable is audited');

$audit = $svc->pricingAudit();
check(count($audit) === count($db->audit) && $audit[0] === end($db->audit), 'the audit shows newest first');
for ($i = 0; $i < 150; ++$i) {
    $db->audit[] = $db->audit[0];
}
check(count($svc->pricingAudit()) === 100, 'the audit shows the last 100');

[$svcRace, $dbRace] = pricingService();
$previewRace = $svcRace->pricingPreview();
$dbRace->tlds[2]['tld_registrar_id'] = AESERVER;
check(throws(static fn () => $svcRace->pricingApply($previewRace['fingerprint'], [], 1), 'Prices changed since the preview'), 'a TLD moved to another registrar after the preview refuses the apply');
check($dbRace->tlds[2]['price_registration'] === '49.00' && $dbRace->audit === [], 'the moved TLD is not written');

// A concurrent admin edit after the apply's own preview
[$svcEdit, $dbEdit, $domainEdit, , $diEdit] = pricingService();
$previewEdit = $svcEdit->pricingPreview();
$dbEdit->beforeLock = static function (PricingDb $db, array $params): void {
    if ((int) ($params[':id'] ?? 0) === 2) {
        $db->tlds[2]['price_renew'] = '7.00';
    }
};
$editError = '';
try {
    $svcEdit->pricingApply($previewEdit['fingerprint'], [], 1);
} catch (\FOSSBilling\InformationException $e) {
    $editError = $e->getMessage();
}
check(str_contains($editError, 'Changed since the preview, run Preview again: .net'), 'a row edited after the preview is refused with a message');
check($dbEdit->tlds[2]['price_registration'] === '49.00' && $dbEdit->tlds[2]['price_renew'] === '7.00', 'the concurrent edit is kept');
check(!in_array('.net', array_column($dbEdit->audit, ':tld'), true), 'the refused row is not audited');
check(($dbEdit->tlds[8]['tld'] ?? '') === '.shop' && str_contains($editError, 'Applied 1'), 'the other rows are still written');
check($dbEdit->lockedSql !== [] && count(array_filter($dbEdit->lockedSql, static fn (string $sql): bool => str_contains($sql, 'FOR UPDATE'))) === count($dbEdit->lockedSql), 'every apply read locks the row');

[$svcAdd, $dbAdd] = pricingService();
$previewAdd = $svcAdd->pricingPreview();
$dbAdd->beforeLock = static function (PricingDb $db, array $params): void {
    if (($params[':tld'] ?? '') === '.shop' && !isset($db->tlds[20])) {
        $db->tlds[20] = tldRow(20, '.shop', ENOM, '25.00', '25.00', '25.00');
    }
};
check(throws(static fn () => $svcAdd->pricingApply($previewAdd['fingerprint'], [], 1), 'Changed since the preview, run Preview again: .shop'), 'an add whose TLD appeared after the preview is refused');
check($dbAdd->tlds[20]['price_registration'] === '25.00' && count(array_filter($dbAdd->tlds, static fn (array $row): bool => $row['tld'] === '.shop')) === 1, 'the TLD added meanwhile is not duplicated or overwritten');

// The price and its audit rows commit together
[$svcAtomic, $dbAtomic, , , $diAtomic] = pricingService();
$previewAtomic = $svcAtomic->pricingPreview();
$diAtomic['cache']->items[\Box\Mod\Enombalance\PriceCatalog::CACHE_KEY] = ['stale'];
$dbAtomic->failAuditFor = '.net';
check(throws(static fn () => $svcAtomic->pricingApply($previewAtomic['fingerprint'], [], 1), 'Could not write: .net'), 'a failed audit row reports the TLD');
check($dbAtomic->tlds[2]['price_registration'] === '49.00' && $dbAtomic->tlds[2]['price_renew'] === '10.00', 'a failed audit rolls the price back');
check(!in_array('.net', array_column($dbAtomic->audit, ':tld'), true) && $dbAtomic->rollbacks === 1, 'a failed audit leaves no partial audit');
check(!isset($diAtomic['cache']->items[\Box\Mod\Enombalance\PriceCatalog::CACHE_KEY]), 'the catalog cache is cleared after a real write even when another row fails');

[$svcNoTx, $dbNoTx, $domainNoTx] = pricingService();
$previewNoTx = $svcNoTx->pricingPreview();
$dbNoTx->transactions = false;
check(throws(static fn () => $svcNoTx->pricingApply($previewNoTx['fingerprint'], [], 1), 'Could not write'), 'without a transaction nothing is written');
check($domainNoTx->created === [] && $domainNoTx->updated === [] && $dbNoTx->audit === [], 'without a transaction no price or audit is written');

[$svcLocked, $dbLocked] = pricingService();
$previewLocked = $svcLocked->pricingPreview();
$dbLocked->locks['enombalance_pricing_apply'] = true;
check(throws(static fn () => $svcLocked->pricingApply($previewLocked['fingerprint'], [], 1), 'Another price sync is running'), 'a second apply waits for the lock');

// Permission
[$svcDenied, , $domainDenied, $adapterDenied, $diDenied] = pricingService();
$diDenied['mod_service']('staff')->allow = false;
check(throws(static fn () => $svcDenied->pricingPreview(), 'enombalance.manage', 403), 'the preview needs the manage permission');
check(throws(static fn () => $svcDenied->pricingApply('x', [], 1), 'enombalance.manage', 403), 'apply needs the manage permission');
check($adapterDenied->reads === 0 && $domainDenied->updated === [], 'a denied call reads and writes nothing');
$diDenied['mod_service'] = static fn (string $name): object => new class {
};
check(throws(static fn () => $svcDenied->pricingPreview(), 'enombalance.manage', 403), 'a missing staff service denies');

// Currency
[$svcAed, , , ,] = pricingService([], 'AED', 3.6725);
$previewAed = $svcAed->pricingPreview();
check($previewAed['currency'] === ['code' => 'AED', 'rate' => 3.6725], 'the preview shows the currency and rate');
check(previewRow($previewAed, 'net')['fields']['register']['new'] === 183.63, 'a non-USD default converts with the FOSSBilling rate');
[$svcNoRate, $dbNoRate, $domainNoRate, $adapterNoRate] = pricingService([], 'AED', null);
$previewNoRate = $svcNoRate->pricingPreview();
check($previewNoRate['ok'] === false && str_contains($previewNoRate['error'], 'Add USD with a current rate'), 'a missing USD rate refuses the sync');
check($adapterNoRate->reads === 0, 'a refused currency does not read Enom');
check(throws(static fn () => $svcNoRate->pricingApply('x', [], 1), 'Add USD'), 'a refused currency refuses apply');
check($domainNoRate->updated === [] && $domainNoRate->created === [], 'a refused currency writes nothing');

// Settings blocklist adds only
[$svcExtra] = pricingService(['pricing_blocklist_extra' => 'shop, net']);
$previewExtra = $svcExtra->pricingPreview();
check(previewRow($previewExtra, 'shop')['status'] === 'blocked' && previewRow($previewExtra, 'net')['action'] === 'report', 'the settings blocklist adds TLDs');
check(previewRow($previewExtra, 'casino')['action'] === 'report', 'the settings blocklist cannot remove the hard list');

// Cron
[$svcCron, $dbCron, $domainCron, $adapterCron] = pricingService();
$svcCron->pricingFromCron();
check($adapterCron->reads === 1 && count($dbCron->runs) === 1, 'cron builds and logs a preview');
check($domainCron->created === [] && $domainCron->updated === [] && $dbCron->audit === [], 'cron with auto_apply off writes no price');
$summary = json_decode($dbCron->runs[0][':summary'], true);
check($summary['auto_apply'] === false && $summary['result'] === null && $summary['summary']['confirm'] === 2, 'the run log has the summary');
$svcCron->pricingFromCron();
check($adapterCron->reads === 1 && count($dbCron->runs) === 1, 'a second cron the same day does nothing');
check($dbCron->locks === [], 'the cron lock is released');

[$svcAuto, $dbAuto, $domainAuto] = pricingService(['pricing_auto_apply' => '1']);
$svcAuto->pricingFromCron();
check($dbAuto->tlds[2]['price_registration'] === 50.0 && count($domainAuto->created) === 1, 'cron with auto_apply on writes ready rows');
check($dbAuto->tlds[1]['price_renew'] === '10.00' && $dbAuto->tlds[7]['active'] === 1, 'cron never writes a row that needs a confirm');
check(array_unique(array_column($dbAuto->audit, ':source')) === ['cron'] && array_unique(array_column($dbAuto->audit, ':admin')) === [null], 'cron writes are audited as cron');

[$svcBusy, $dbBusy, , $adapterBusy] = pricingService();
$dbBusy->locks['enombalance_pricing_cron'] = true;
$svcBusy->pricingFromCron();
check($adapterBusy->reads === 0, 'cron skips while another cron holds the lock');

[$svcFail, $dbFail, , $adapterFail, $diFail] = pricingService();
$adapterFail->rows = [];
$svcFail->pricingFromCron();
$failSummary = json_decode($dbFail->runs[0][':summary'] ?? '{}', true);
check(($failSummary['summary']['error'] ?? '') === 'Could not read Enom prices', 'a failed cron read is logged without detail');

// Admin API
[$svcApi, $dbApi, $domainApi, , $diApi] = pricingService();
$saved = [];
$diApi['mod_service'] = (static function (\Closure $inner) use (&$saved): \Closure {
    return static function (string $name) use ($inner, &$saved): object {
        if (strtolower($name) === 'extension') {
            return new class($saved) {
                public function __construct(private array &$saved)
                {
                }

                public function setConfig(array $config): bool
                {
                    $this->saved = $config;

                    return true;
                }
            };
        }

        return $inner($name);
    };
})($diApi['mod_service']);
$diApi['mod_config'] = static fn (string $module): array => ['low_balance_threshold' => '25'];
$diApi['session'] = new class {
    public function get(string $key): ?string
    {
        return $key === 'csrf_token' ? 'session-token' : null;
    }
};
$request = static function (array $post, array $headers = [], string $body = ''): object {
    return new class($post, $headers, $body) {
        public object $request;
        public object $headers;

        public function __construct(array $post, array $headers, private string $body)
        {
            $this->request = new class($post) {
                public function __construct(private array $v)
                {
                }

                public function get(string $k): mixed
                {
                    return $this->v[$k] ?? null;
                }
            };
            $this->headers = new class($headers) {
                public function __construct(private array $v)
                {
                }

                public function get(string $k): mixed
                {
                    return $this->v[$k] ?? null;
                }
            };
        }

        public function getContent(): string
        {
            return $this->body;
        }
    };
};
$api = new \Box\Mod\Enombalance\Api\Admin();
$api->setDi($diApi);
$api->setService($svcApi);
$api->setIdentity((object) ['id' => 42]);
$fingerprint = $api->pricing_preview()['fingerprint'];

$diApi['request'] = $request([]);
check(throws(static fn () => $api->pricing_apply(['fingerprint' => $fingerprint]), 'CSRF token invalid', 403), 'apply without a CSRF token is refused');
$diApi['request'] = $request(['CSRFToken' => 'wrong']);
check(throws(static fn () => $api->pricing_apply(['fingerprint' => $fingerprint]), 'CSRF token invalid', 403), 'apply with a wrong CSRF token is refused');
check($domainApi->updated === [] && $domainApi->created === [], 'a refused CSRF writes nothing');
$diApi['request'] = $request(['CSRFToken' => 'session-token']);
$result = $api->pricing_apply(['fingerprint' => $fingerprint, 'confirm' => 'com']);
check($result['applied'] === 3 && $result['held'] === 1, 'apply with the session CSRF token writes');
check(array_unique(array_column($dbApi->audit, ':admin')) === [42], 'the API passes the admin id');
$diApi['request'] = $request([], ['X-CSRF-TOKEN' => 'session-token']);
check($api->pricing_update_settings(['auto_apply' => '1', 'blocklist_extra' => 'Shop bad!x']) === true, 'settings save with the CSRF header');
check($saved === ['low_balance_threshold' => '25', 'pricing_auto_apply' => '1', 'pricing_blocklist_extra' => 'shop', 'card_fee_fixed_usd' => '0.36', 'card_fee_percent' => '3.95', 'ext' => 'mod_enombalance'], 'pricing settings keep the balance threshold and default card fees');
check(throws(static fn () => $api->pricing_update_settings(['card_fee_fixed_usd' => '5.01']), 'Card fee fixed amount must be from 0 to 5 USD'), 'fixed card fee above 5 is refused');
check(throws(static fn () => $api->pricing_update_settings(['card_fee_percent' => '-1']), 'Card fee percent must be from 0 to 15'), 'negative card fee percent is refused');
check(throws(static fn () => $api->pricing_update_settings(['card_fee_percent' => 'abc']), 'Card fee percent must be from 0 to 15'), 'non-numeric card fee percent is refused');

$defaults = $api->free_tlds_settings();
check(!$defaults['enabled'] && $defaults['product_ids'] === [] && $defaults['product_ids_text'] === '', 'a fresh install has no selected hosting products');
$before = $saved;
foreach ([[], ['product_ids' => ''], ['product_ids' => '   ']] as $input) {
    check(throws(static fn () => $api->free_tlds_update_settings(['enabled' => '1'] + $input), 'Enter at least one hosting product ID'), 'enabling free TLDs requires explicit hosting product IDs');
}
check(throws(static fn () => $api->free_tlds_update_settings(['enabled' => '1', 'product_ids' => '7, bad']), 'positive whole numbers'), 'invalid product IDs are refused');
check($saved === $before, 'refused product selections leave the configuration untouched');
check($api->free_tlds_update_settings(['product_ids' => '']) && $saved['free_tlds_enabled'] === '0' && $saved['free_tlds_products'] === '', 'an empty selection can be saved while off');
check($api->free_tlds_update_settings(['enabled' => '1', 'product_ids' => '17, 42']) && $saved['free_tlds_enabled'] === '1' && $saved['free_tlds_products'] === '17, 42', 'explicit product IDs enable free TLDs');

$diApi['mod_config'] = static fn (string $module): array => ['free_tlds_products' => '17,42', 'free_tlds_enabled' => '1'];
$existing = $api->free_tlds_settings();
check($existing['enabled'] && $existing['product_ids'] === [17, 42], 'an existing install reads its saved IDs');
check($api->pricing_update_settings([]) && $saved['free_tlds_products'] === '17,42', 'saving price settings preserves the original free_tlds_products value');
check($api->free_tlds_update_settings(['enabled' => '0']) && $saved['free_tlds_products'] === '17,42', 'disabling without submitting IDs preserves the original selection');
foreach (['', '7, bad'] as $invalid) {
    $diApi['mod_config'] = static fn (string $module): array => ['free_tlds_enabled' => '1', 'free_tlds_products' => $invalid];
    check(!$api->free_tlds_settings()['enabled'] && !empty($svcApi->recalculateFreeTlds(false)['skipped']), 'an old enabled flag without valid IDs cannot trigger recalculation');
}

$diApi['request'] = $request([], [], (string) json_encode(['CSRFToken' => 'nope']));
check(throws(static fn () => $api->pricing_update_settings(['auto_apply' => '1']), 'CSRF token invalid', 403), 'settings without a valid CSRF token are refused');
$diApi['mod_service']('staff')->allow = false;
$diApi['request'] = $request(['CSRFToken' => 'session-token']);
check(throws(static fn () => $api->pricing_apply(['fingerprint' => $fingerprint]), 'enombalance.manage', 403), 'apply through the API needs the manage permission');

// Guest catalog
[$svcCat, $dbCat, , , $diCat] = pricingService();
$dbCat->tlds[8] = tldRow(8, '.dev', AESERVER, '15.00', '15.00', '15.00');
$dbCat->tlds[9] = tldRow(9, '.hidden', ENOM, '15.00', '15.00', '15.00', false);
$dbCat->tlds[10] = ['allow_transfer' => 0] + tldRow(10, '.notransfer', ENOM, '15.00', '15.00', '0.00');
$guest = new \Box\Mod\Enombalance\Api\Guest();
$guest->setDi($diCat);
$guest->setService($svcCat);
$catalog = $guest->catalog();
$tlds = array_column($catalog, 'tld');
check($tlds === ['.com', '.net', '.ae', '.co.ae', '.org', '.old', '.dev', '.notransfer'], 'the catalog lists active sellable TLDs from every registrar');
check(!in_array('.casino', $tlds, true) && !in_array('.hidden', $tlds, true), 'the catalog hides blocklisted and inactive TLDs');
check(array_keys($catalog[0]) === ['tld', 'register', 'renew', 'transfer', 'currency', 'updated_at'], 'the catalog has the public fields only');
check($catalog[0]['register'] === '10.00' && $catalog[0]['currency'] === 'USD', 'the catalog shows the FOSSBilling price');
check($catalog[7]['transfer'] === null, 'a TLD without transfer shows null');
$json = (string) json_encode($catalog);
check(!str_contains($json, 'registrar') && !str_contains($json, 'cost') && !str_contains($json, '"id"'), 'the catalog has no cost, registrar or id');
$dbCat->tlds[1]['price_registration'] = '11.00';
check($guest->catalog() === $catalog && $diCat['cache']->builds === 1 && $diCat['cache']->ttl === 600, 'the catalog is cached for ten minutes');
$svcCat->pricingApply($svcCat->pricingPreview()['fingerprint'], [], 1);
check($guest->catalog()[0]['register'] === '11.00', 'an apply clears the catalog cache');

if ($failed > 0) {
    exit(1);
}
fwrite(STDOUT, "all passed\n");
}
