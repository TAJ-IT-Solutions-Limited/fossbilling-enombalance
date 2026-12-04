<?php

declare(strict_types=1);

/**
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance;

/**
 * Cross-worker exclusion in the FOSSBilling database. The PSR-6 cache has no atomic
 * add, so a get-then-save marker lets two PHP workers both read Enom or both send
 * the day's alert. MySQL GET_LOCK and a primary key on the alert day do not.
 */
final class BalanceGuard
{
    public const LOCK = 'enombalance.read';
    public const ALERT_TABLE = 'mod_enombalance_alert';
    public const MAX_ATTEMPTS = 3;

    public function __construct(private readonly object $db)
    {
    }

    public function ensureSchema(): void
    {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS `' . self::ALERT_TABLE . '` (
                `day` date NOT NULL,
                `status` varchar(8) NOT NULL,
                `attempts` int(11) NOT NULL DEFAULT 1,
                `updated_at` datetime NOT NULL,
                PRIMARY KEY (`day`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    /**
     * @return bool false when another worker holds the lock or the lock cannot be taken
     */
    public function acquire(): bool
    {
        try {
            return (int) $this->db->getCell('SELECT GET_LOCK(:name, 0)', [':name' => self::LOCK]) === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function release(): void
    {
        try {
            $this->db->getCell('SELECT RELEASE_LOCK(:name)', [':name' => self::LOCK]);
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * Claims the day's alert for this worker: a new day, or a failed send with attempts left.
     * A pending row is never reclaimed, because its send may have gone out.
     *
     * FOSSBilling 0.8.9 never calls Module::update(), so 1.1.1 copied over 1.1.0 has no alert
     * table. A failed claim creates it once and claims again. The callers, the admin card and
     * the admin cron, run outside a database transaction, so the CREATE commits nothing else.
     *
     * @return bool|null true when claimed, false when the day is already handled, null when the record cannot be written
     */
    public function claimAlert(string $day, string $now): ?bool
    {
        try {
            return $this->claim($day, $now);
        } catch (\Throwable $e) {
        }
        try {
            $this->ensureSchema();

            return $this->claim($day, $now);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function claim(string $day, string $now): bool
    {
        $inserted = $this->db->exec(
            'INSERT IGNORE INTO `' . self::ALERT_TABLE . "` (day, status, attempts, updated_at) VALUES (:day, 'pending', 1, :now)",
            [':day' => $day, ':now' => $now]
        );
        if ((int) $inserted === 1) {
            return true;
        }

        return (int) $this->db->exec(
            'UPDATE `' . self::ALERT_TABLE . "` SET status = 'pending', attempts = attempts + 1, updated_at = :now WHERE day = :day AND status = 'failed' AND attempts < " . self::MAX_ATTEMPTS,
            [':day' => $day, ':now' => $now]
        ) === 1;
    }

    public function finishAlert(string $day, bool $sent, string $now): void
    {
        try {
            $this->db->exec(
                'UPDATE `' . self::ALERT_TABLE . "` SET status = :status, updated_at = :now WHERE day = :day AND status = 'pending'",
                [':status' => $sent ? 'sent' : 'failed', ':day' => $day, ':now' => $now]
            );
        } catch (\Throwable $e) {
            return;
        }
    }
}
