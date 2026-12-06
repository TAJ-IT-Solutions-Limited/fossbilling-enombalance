<?php

declare(strict_types=1);

/**
 * The guest free-TLD payload is cached, and a run drops that cache.
 *
 * php tests/free-tlds-public.php
 */

namespace FOSSBilling {
    if (!interface_exists(InjectionAwareInterface::class)) {
        interface InjectionAwareInterface
        {
            public function setDi(\Pimple\Container $di): void;

            public function getDi(): ?\Pimple\Container;
        }
    }

    if (!class_exists(InformationException::class)) {
        class InformationException extends \Exception
        {
            public function __construct(string $message = '', ?array $variables = null, int $code = 0)
            {
                parent::__construct($message, $code);
            }
        }
    }
}

namespace FOSSBilling\Interfaces {
    if (!interface_exists(WidgetProviderInterface::class)) {
        interface WidgetProviderInterface
        {
            public function getWidgets(): array;
        }
    }
}

namespace Pimple {
    if (!class_exists(Container::class)) {
        class Container implements \ArrayAccess
        {
            public array $values = [];

            public function offsetExists(mixed $offset): bool
            {
                return isset($this->values[$offset]);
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
}

namespace {
    require dirname(__DIR__) . '/src/PriceRules.php';
    require dirname(__DIR__) . '/src/PriceSource.php';
    require dirname(__DIR__) . '/src/FreeTlds.php';
    require dirname(__DIR__) . '/src/PriceStore.php';
    require dirname(__DIR__) . '/src/BalanceCache.php';
    require dirname(__DIR__) . '/src/EnomBalanceSource.php';
    require dirname(__DIR__) . '/src/Service.php';

    use Box\Mod\Enombalance\FreeTlds;
    use Box\Mod\Enombalance\Service;

    $failed = 0;

    function check(bool $ok, string $label): void
    {
        global $failed;
        if (!$ok) {
            $failed++;
        }
        fwrite($ok ? STDOUT : STDERR, ($ok ? 'ok ' : 'FAIL ') . $label . "\n");
    }

    final class PublicItem
    {
        public function __construct(public bool $hit = false, public mixed $value = null)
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

        public function set(mixed $value): void
        {
            $this->value = $value;
        }

        public function expiresAfter(int $ttl): void
        {
        }
    }

    final class PublicPool
    {
        /** @var array<string, PublicItem> */
        public array $items = [];

        public function getItem(string $key): PublicItem
        {
            return $this->items[$key] ??= new PublicItem();
        }

        public function save(PublicItem $item): bool
        {
            $item->hit = true;

            return true;
        }

        public function deleteItem(string $key): void
        {
            unset($this->items[$key]);
        }
    }

    final class PublicDb
    {
        /** @var array<int, array<string, mixed>> */
        public array $products = [];

        /** @var list<array{summary: string, created_at: string}> */
        public array $runs = [];

        public function getRow(string $sql, array $params = []): array
        {
            if (!str_contains($sql, 'FROM product')) {
                throw new RuntimeException('unexpected read');
            }

            return $this->products[(int) ($params[':id'] ?? 0)] ?? [];
        }

        public function getAll(string $sql, array $params = []): array
        {
            if (!str_contains($sql, 'mod_enombalance_price_run')) {
                throw new RuntimeException('unexpected query');
            }
            $rows = $this->runs;
            usort($rows, static fn (array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));

            return $rows;
        }

        public function exec(string $sql, array $params = []): void
        {
            if (str_starts_with($sql, 'CREATE TABLE')) {
                return;
            }
            if (str_contains($sql, 'INSERT') && str_contains($sql, 'mod_enombalance_price_run')) {
                $this->runs[] = ['summary' => (string) $params[':summary'], 'created_at' => (string) $params[':created']];

                return;
            }
            throw new RuntimeException('unexpected statement');
        }

        public function getCell(string $sql, array $params = []): mixed
        {
            if (str_contains($sql, 'GET_LOCK')) {
                return 1;
            }
            if (str_contains($sql, 'RELEASE_LOCK')) {
                return 1;
            }

            return null;
        }

        public function findOne(string $model, string $where, array $params): mixed
        {
            return null;
        }
    }

    $config = [
        'free_tlds_enabled' => '1',
        'free_tlds_cap' => '20.00',
        'free_tlds_products' => '2, 3, 4',
        'free_tlds_exclude' => '',
    ];
    $db = new PublicDb();
    $db->runs[] = ['summary' => json_encode(['ok' => false, 'error' => 'later failure'], JSON_THROW_ON_ERROR), 'created_at' => '2026-12-06 18:00:00'];
    $db->runs[] = ['summary' => json_encode(['ok' => true, 'eligible_count' => 3], JSON_THROW_ON_ERROR), 'created_at' => '2026-12-06 16:00:00'];
    $db->products[2] = [
        'id' => 2,
        'title' => 'Silver',
        'type' => 'hosting',
        'status' => 'enabled',
        'active' => 1,
        'hidden' => 0,
        'is_addon' => 0,
        'config' => json_encode(['free_tlds' => ['.com', '.net'], 'free_transfer' => '1', 'free_domain_periods' => ['1Y']], JSON_THROW_ON_ERROR),
    ];
    $pool = new PublicPool();
    $di = new Pimple\Container();
    $di['mod_config'] = static fn (string $module): array => $config;
    $di['db'] = $db;
    $di['cache'] = $pool;
    $service = new Service();
    $service->setDi($di);

    $first = $service->freeTldsPublic();
    $db->products[2]['title'] = 'Renamed';
    $cached = $service->freeTldsPublic();
    check($first['products'][0]['title'] === 'Silver' && $cached['products'][0]['title'] === 'Silver', 'a second call uses the cache');
    check($first['updated_at'] === FreeTlds::utc('2026-12-06 16:00:00'), 'updated_at is the last successful run, not a later failure');
    check(isset($pool->items[FreeTlds::PUBLIC_CACHE_KEY]), 'the public payload is stored in the FOSSBilling cache');

    $service->recalculateFreeTlds(false);
    check(!isset($pool->items[FreeTlds::PUBLIC_CACHE_KEY]), 'a run drops the public cache');
    $fresh = $service->freeTldsPublic();
    check($fresh['products'][0]['title'] === 'Renamed', 'the next call reads the products again');
    $failedRun = json_decode($db->runs[count($db->runs) - 1]['summary'], true);
    check(is_array($failedRun) && empty($failedRun['ok']), 'a run with no Enom registrar is recorded and does not invent TLDs');

    if ($failed > 0) {
        fwrite(STDERR, "$failed failed\n");
        exit(1);
    }
    echo "all passed\n";
}
