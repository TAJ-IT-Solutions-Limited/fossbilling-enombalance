<?php

declare(strict_types=1);

/**
 * Audit log and run log for the price sync.
 *
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance;

final class PriceStore
{
    public const AUDIT_TABLE = 'mod_enombalance_price_audit';
    public const RUN_TABLE = 'mod_enombalance_price_run';

    public function __construct(private readonly object $db)
    {
    }

    public function ensureSchema(): void
    {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS `' . self::AUDIT_TABLE . '` (
                `id` bigint(20) NOT NULL AUTO_INCREMENT,
                `tld` varchar(64) NOT NULL,
                `field` varchar(32) NOT NULL,
                `old_value` varchar(32) DEFAULT NULL,
                `new_value` varchar(32) DEFAULT NULL,
                `source` varchar(16) NOT NULL,
                `admin_id` bigint(20) DEFAULT NULL,
                `currency` varchar(3) DEFAULT NULL,
                `rate` decimal(18,8) DEFAULT NULL,
                `created_at` datetime NOT NULL,
                PRIMARY KEY (`id`),
                KEY `created_at_idx` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS `' . self::RUN_TABLE . '` (
                `id` bigint(20) NOT NULL AUTO_INCREMENT,
                `source` varchar(16) NOT NULL,
                `summary` text,
                `created_at` datetime NOT NULL,
                PRIMARY KEY (`id`),
                KEY `source_created_idx` (`source`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    public function audit(string $tld, string $field, ?string $old, ?string $new, string $source, ?int $adminId, string $currency, float $rate, string $now): void
    {
        $this->db->exec(
            'INSERT INTO `' . self::AUDIT_TABLE . '` (tld, field, old_value, new_value, source, admin_id, currency, rate, created_at) VALUES (:tld, :field, :old, :new, :source, :admin, :currency, :rate, :created)',
            [
                ':tld' => $tld,
                ':field' => $field,
                ':old' => $old,
                ':new' => $new,
                ':source' => $source,
                ':admin' => $adminId,
                ':currency' => $currency,
                ':rate' => number_format($rate, 8, '.', ''),
                ':created' => $now,
            ]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentAudit(int $limit = 100): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->db->getAll(
            'SELECT tld, field, old_value, new_value, source, admin_id, currency, rate, created_at FROM `' . self::AUDIT_TABLE . '` ORDER BY id DESC LIMIT ' . $limit
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @param array<string, mixed> $summary
     */
    public function run(string $source, array $summary, string $now): void
    {
        $this->db->exec(
            'INSERT INTO `' . self::RUN_TABLE . '` (source, summary, created_at) VALUES (:source, :summary, :created)',
            [':source' => $source, ':summary' => json_encode($summary, JSON_UNESCAPED_SLASHES), ':created' => $now]
        );
    }

    /**
     * @return array{summary: array<string, mixed>, created_at: string}|null
     */
    public function latest(string $source): ?array
    {
        $row = $this->db->getRow(
            'SELECT summary, created_at FROM `' . self::RUN_TABLE . '` WHERE source = :source ORDER BY id DESC LIMIT 1',
            [':source' => $source]
        );
        if (!is_array($row) || !isset($row['created_at'])) {
            return null;
        }
        $summary = json_decode((string) ($row['summary'] ?? ''), true);

        return [
            'summary' => is_array($summary) ? $summary : [],
            'created_at' => (string) $row['created_at'],
        ];
    }

    public function lastRun(string $source): ?string
    {
        $value = $this->db->getCell(
            'SELECT created_at FROM `' . self::RUN_TABLE . '` WHERE source = :source ORDER BY id DESC LIMIT 1',
            [':source' => $source]
        );

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function lock(string $name): bool
    {
        return (int) $this->db->getCell('SELECT GET_LOCK(:name, 0)', [':name' => $name]) === 1;
    }

    public function unlock(string $name): void
    {
        $this->db->getCell('SELECT RELEASE_LOCK(:name)', [':name' => $name]);
    }
}
