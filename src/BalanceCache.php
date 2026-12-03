<?php

declare(strict_types=1);

/**
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance;

/**
 * $di['cache'] in FOSSBilling 0.8.9 is a Symfony PSR-6 pool (filesystem, Redis or Memcached).
 * It has no PSR-16 get($key) or set(), so only getItem(), save() and deleteItem() are used.
 */
final class BalanceCache
{
    public function __construct(private readonly object $cache)
    {
    }

    /**
     * @param callable(): array<string, mixed> $load
     * @return array{0: array<string, mixed>, 1: bool}
     */
    public function remember(string $key, int $ttl, callable $load): array
    {
        $cached = $this->get($key);
        if (is_array($cached)) {
            return [$cached, true];
        }
        $fresh = $load();
        $this->put($key, $fresh, $ttl);

        return [$fresh, false];
    }

    public function get(string $key): mixed
    {
        try {
            $item = $this->cache->getItem($key);

            return $item->isHit() ? $item->get() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @return bool false when the value was not stored
     */
    public function put(string $key, mixed $value, int $ttl): bool
    {
        try {
            $item = $this->cache->getItem($key);
            $item->set($value);
            $item->expiresAfter($ttl);

            return $this->cache->save($item) === true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function locked(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * @return bool false when the lock was not stored
     */
    public function lock(string $key, int $ttl): bool
    {
        return $this->put($key, '1', $ttl);
    }

    public function forget(string $key): void
    {
        try {
            $this->cache->deleteItem($key);
        } catch (\Throwable $e) {
            return;
        }
    }
}
