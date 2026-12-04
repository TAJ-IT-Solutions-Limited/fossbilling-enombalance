<?php

declare(strict_types=1);

// BalanceGuard on a real MySQL server: the read lock across connections, the daily alert
// record, two processes claiming the same day at once, and the update from 1.1.0.
// Needs ENOMBALANCE_TEST_MYSQL_DSN (an empty test database) and ENOMBALANCE_TEST_MYSQL_USER.

namespace FOSSBilling {
    interface InjectionAwareInterface
    {
        public function setDi(\Pimple\Container $di): void;

        public function getDi(): ?\Pimple\Container;
    }

    class Exception extends \Exception
    {
    }
}

namespace FOSSBilling\Interfaces {
    interface WidgetProviderInterface
    {
        public function getWidgets(): array;
    }
}

namespace Pimple {
    class Container implements \ArrayAccess
    {
        private array $values = [];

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
    use Box\Mod\Enombalance\BalanceGuard;
    use Box\Mod\Enombalance\Service;

    foreach (['BalanceGuard', 'BalanceCache', 'BalanceCard', 'RefreshLock', 'EnomBalanceSource', 'PriceStore', 'Service'] as $class) {
        require_once dirname(__DIR__) . '/src/' . $class . '.php';
    }

    /** The two Box_Database methods BalanceGuard uses, on PDO. RedBean exec returns the affected rows. */
    final class PdoDb
    {
        public function __construct(public ?PDO $pdo)
        {
        }

        public static function open(): self
        {
            $pdo = new PDO((string) getenv('ENOMBALANCE_TEST_MYSQL_DSN'), (string) getenv('ENOMBALANCE_TEST_MYSQL_USER'), (string) getenv('ENOMBALANCE_TEST_MYSQL_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

            return new self($pdo);
        }

        public function exec(string $sql, array $params = []): int
        {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);

            return $statement->rowCount();
        }

        public function getCell(string $sql, array $params = []): mixed
        {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);

            return $statement->fetchColumn();
        }
    }

    if (($argv[1] ?? '') === 'claim') {
        // A second process: wait at the barrier, then claim the day.
        $db = PdoDb::open();
        $until = microtime(true) + 30;
        while ((int) $db->getCell('SELECT IS_FREE_LOCK(:name)', [':name' => 'enombalance.test.barrier']) !== 1 && microtime(true) < $until) {
            usleep(500);
        }
        echo var_export((new BalanceGuard($db))->claimAlert($argv[2], '2026-12-04 09:00:00'), true);
        exit(0);
    }

    if (getenv('ENOMBALANCE_TEST_MYSQL_DSN') === false) {
        echo "skipped: ENOMBALANCE_TEST_MYSQL_DSN is not set\n";
        exit(0);
    }

    $failed = 0;
    function check(bool $ok, string $name): void
    {
        global $failed;
        echo ($ok ? 'ok ' : 'FAIL ') . $name . "\n";
        if (!$ok) {
            ++$failed;
        }
    }

    $a = PdoDb::open();
    $b = PdoDb::open();
    $tables = [BalanceGuard::ALERT_TABLE, Box\Mod\Enombalance\PriceStore::AUDIT_TABLE, Box\Mod\Enombalance\PriceStore::RUN_TABLE];
    foreach ($tables as $table) {
        $a->exec('DROP TABLE IF EXISTS `' . $table . '`');
    }

    // 1.1.0 as installed: the price tables exist, the alert table does not. FOSSBilling 0.8.9 never
    // calls Module::update() (the admin extension update throws), so the files arrive without it.
    (new Box\Mod\Enombalance\PriceStore($a))->ensureSchema();
    $guardA = new BalanceGuard($a);
    $guardB = new BalanceGuard($b);
    check($guardA->claimAlert('2026-12-01', '2026-12-01 08:00:00') === true, 'after the 1.1.1 files replace 1.1.0, the first claim creates the alert table and wins');
    check($guardB->claimAlert('2026-12-01', '2026-12-01 08:00:01') === false, 'a second claim of that day loses');
    $a->exec('DROP TABLE `' . BalanceGuard::ALERT_TABLE . '`');
    $di = new Pimple\Container();
    $di['db'] = $a;
    $service = new Service();
    $service->setDi($di);
    check($service->update(['version' => '1.1.1']) && $service->update(['version' => '1.1.1']), 'the update from 1.1.0 runs twice without error');
    check((int) $a->getCell("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'mod_enombalance_alert'") === 1, 'the update creates the alert table');

    check($guardA->acquire(), 'worker A takes the read lock');
    check(!$guardB->acquire(), 'worker B cannot take it while A holds it');
    check($guardA->acquire(), 'A taking it again is allowed');
    $guardA->release();
    $guardA->release();
    check($guardB->acquire(), 'B takes it after A releases it');
    $guardB->release();
    check($guardA->acquire(), 'A takes it again');
    $a->pdo = null;
    gc_collect_cycles();
    usleep(200000);
    check($guardB->acquire(), 'a worker that dies holding the lock does not block the next one');
    $guardB->release();
    $a = PdoDb::open();
    $guardA = new BalanceGuard($a);

    check($guardA->claimAlert('2026-12-02', '2026-12-02 08:00:00') === true, 'the first claim of a day wins');
    check($guardB->claimAlert('2026-12-02', '2026-12-02 08:00:01') === false, 'a second claim of the same day loses');
    $guardA->finishAlert('2026-12-02', false, '2026-12-02 08:00:02');
    check($guardB->claimAlert('2026-12-02', '2026-12-02 09:00:00') === true, 'a failed send can be claimed again');
    check($guardA->claimAlert('2026-12-02', '2026-12-02 09:00:01') === false, 'only by one worker');
    $guardB->finishAlert('2026-12-02', false, '2026-12-02 09:00:02');
    check($guardA->claimAlert('2026-12-02', '2026-12-02 10:00:00') === true, 'a third attempt is allowed');
    $guardA->finishAlert('2026-12-02', false, '2026-12-02 10:00:01');
    check($guardB->claimAlert('2026-12-02', '2026-12-02 11:00:00') === false, 'no fourth attempt');
    check($a->getCell("SELECT CONCAT(status, ':', attempts) FROM mod_enombalance_alert WHERE day = '2026-12-02'") === 'failed:3', 'the record shows three failed attempts');

    check($guardA->claimAlert('2026-12-03', '2026-12-03 08:00:00') === true, 'a new day is claimed');
    $guardA->finishAlert('2026-12-03', true, '2026-12-03 08:00:01');
    check($guardB->claimAlert('2026-12-03', '2026-12-03 09:00:00') === false, 'a sent day is never claimed again');
    check($guardA->claimAlert('2026-12-05', '2026-12-05 08:00:00') === true, 'a claim that never finishes stays pending');
    check($guardB->claimAlert('2026-12-05', '2026-12-05 09:00:00') === false, 'a pending day is never claimed again');

    // Two processes released together claim the same day, with the table in place and then without it.
    foreach (['' => '2026-12-04', ' with no alert table yet' => '2026-12-06'] as $label => $day) {
        if ($label !== '') {
            $a->exec('DROP TABLE `' . BalanceGuard::ALERT_TABLE . '`');
        }
        $a->getCell('SELECT GET_LOCK(:name, 0)', [':name' => 'enombalance.test.barrier']);
        $workers = [];
        $pipes = [];
        foreach ([1, 2] as $n) {
            $workers[$n] = proc_open([PHP_BINARY, __FILE__, 'claim', $day], [1 => ['pipe', 'w']], $pipes[$n]);
        }
        usleep(500000);
        $a->getCell('SELECT RELEASE_LOCK(:name)', [':name' => 'enombalance.test.barrier']);
        $results = [];
        foreach ($workers as $n => $process) {
            $results[] = trim((string) stream_get_contents($pipes[$n][1]));
            proc_close($process);
        }
        sort($results);
        check($results === ['false', 'true'], 'two processes claiming the same day at once' . $label . ': exactly one wins (' . implode(', ', $results) . ')');
    }

    foreach ($tables as $table) {
        $a->exec('DROP TABLE IF EXISTS `' . $table . '`');
    }
    echo $failed === 0 ? "all passed\n" : "$failed failed\n";
    exit($failed === 0 ? 0 : 1);
}
