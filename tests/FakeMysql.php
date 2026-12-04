<?php

declare(strict_types=1);

namespace Box\Mod\Enombalance\Tests;

/**
 * One MySQL server shared by several PHP workers, each with its own connection.
 * GET_LOCK is per server and re-entrant for the connection that holds it, as in MySQL 8.
 * The alert table keys on the day, so INSERT IGNORE of an existing day affects 0 rows.
 */
final class FakeMysqlServer
{
    /** @var array<string, int> lock name => connection id */
    public array $locks = [];

    /** @var array<string, array{status: string, attempts: int, updated_at: string}>|null null while the table does not exist */
    public ?array $alerts = null;

    public bool $down = false;

    /** Every statement on the alert table fails, including CREATE TABLE, as with a missing grant. */
    public bool $alertDenied = false;

    /** @var list<array{0: string, 1: ?int, 2: \Closure(): void}> one-shot barriers run before a matching statement */
    private array $before = [];

    private int $connections = 0;

    public function connect(): FakeMysqlConnection
    {
        return new FakeMysqlConnection($this, ++$this->connections);
    }

    /**
     * Runs $then once, just before connection $connection (or any) sends a statement containing $sql.
     */
    public function before(string $sql, ?int $connection, \Closure $then): void
    {
        $this->before[] = [$sql, $connection, $then];
    }

    public function arrive(string $sql, int $connection): void
    {
        foreach ($this->before as $i => [$match, $who, $then]) {
            if (str_contains($sql, $match) && ($who === null || $who === $connection)) {
                unset($this->before[$i]);
                $then();

                return;
            }
        }
    }
}

final class FakeMysqlConnection
{
    public function __construct(private readonly FakeMysqlServer $server, public readonly int $id)
    {
    }

    public function findOne(string $model, string $where, array $params): object
    {
        return $model === 'Admin' ? (object) ['email' => 'cron@example.com'] : (object) ['id' => 1, 'registrar' => 'Enom'];
    }

    public function getCell(string $sql, array $params = []): mixed
    {
        $this->server->arrive($sql, $this->id);
        $this->up();
        $name = (string) ($params[':name'] ?? '');
        if (str_starts_with($sql, 'SELECT GET_LOCK(')) {
            $holder = $this->server->locks[$name] ?? null;
            if ($holder !== null && $holder !== $this->id) {
                return 0;
            }
            $this->server->locks[$name] = $this->id;

            return 1;
        }
        if (str_starts_with($sql, 'SELECT RELEASE_LOCK(')) {
            if (($this->server->locks[$name] ?? null) !== $this->id) {
                return 0;
            }
            unset($this->server->locks[$name]);

            return 1;
        }

        throw new \LogicException('Unexpected query: ' . $sql);
    }

    public function exec(string $sql, array $params = []): int
    {
        $this->server->arrive($sql, $this->id);
        $this->up();
        if ($this->server->alertDenied && str_contains($sql, '`mod_enombalance_alert`')) {
            throw new \RuntimeException('SQLSTATE[42000]: Syntax error or access violation: 1142 command denied');
        }
        if (str_starts_with(trim($sql), 'CREATE TABLE IF NOT EXISTS')) {
            if (str_contains($sql, '`mod_enombalance_alert`')) {
                $this->server->alerts ??= [];
            }

            return 0;
        }
        if (!str_contains($sql, '`mod_enombalance_alert`')) {
            throw new \LogicException('Unexpected statement: ' . $sql);
        }
        if ($this->server->alerts === null) {
            throw new \RuntimeException("SQLSTATE[42S02]: Table 'mod_enombalance_alert' doesn't exist");
        }
        $day = (string) $params[':day'];
        $row = $this->server->alerts[$day] ?? null;
        if (str_starts_with($sql, 'INSERT IGNORE INTO')) {
            if ($row !== null) {
                return 0;
            }
            $this->server->alerts[$day] = ['status' => 'pending', 'attempts' => 1, 'updated_at' => (string) $params[':now']];

            return 1;
        }
        if (preg_match("/SET status = 'pending', attempts = attempts \\+ 1, updated_at = :now WHERE day = :day AND status = 'failed' AND attempts < (\\d+)$/", $sql, $m) === 1) {
            if ($row === null || $row['status'] !== 'failed' || $row['attempts'] >= (int) $m[1]) {
                return 0;
            }
            $this->server->alerts[$day] = ['status' => 'pending', 'attempts' => $row['attempts'] + 1, 'updated_at' => (string) $params[':now']];

            return 1;
        }
        if (str_contains($sql, "SET status = :status, updated_at = :now WHERE day = :day AND status = 'pending'")) {
            if ($row === null || $row['status'] !== 'pending') {
                return 0;
            }
            $this->server->alerts[$day] = ['status' => (string) $params[':status'], 'attempts' => $row['attempts'], 'updated_at' => (string) $params[':now']];

            return 1;
        }

        throw new \LogicException('Unexpected statement: ' . $sql);
    }

    private function up(): void
    {
        if ($this->server->down) {
            throw new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused');
        }
    }
}
