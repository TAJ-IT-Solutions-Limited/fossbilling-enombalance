<?php

declare(strict_types=1);

namespace FOSSBilling {
    if (!class_exists(Exception::class)) {
        class Exception extends \Exception
        {
        }
    }

    if (!class_exists(i18n::class)) {
        /** FOSSBilling 0.8.9 reads the locale cookie of the request; the test request carries it as ->locale. */
        class i18n
        {
            public static function getActiveLocale(object $request, bool $autoDetect = true, ?object $cookies = null): string
            {
                return (string) ($request->locale ?? 'en_US');
            }
        }
    }

    if (!interface_exists(InjectionAwareInterface::class)) {
        interface InjectionAwareInterface
        {
            public function setDi(\Pimple\Container $di): void;

            public function getDi(): ?\Pimple\Container;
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
}

namespace Box\Mod\Enombalance {
    require_once __DIR__ . '/FakeMysql.php';

    use Box\Mod\Enombalance\Tests\FakeMysqlServer;
    use PHPUnit\Framework\TestCase;
    use Psr\Cache\CacheItemInterface;
    use Psr\Cache\CacheItemPoolInterface;
    use Psr\Clock\ClockInterface;
    use Symfony\Component\Cache\Adapter\ArrayAdapter;
    use Symfony\Component\Cache\Adapter\FilesystemAdapter;

    final class TestClock implements ClockInterface
    {
        public function __construct(public \DateTimeImmutable $now)
        {
        }

        public function now(): \DateTimeImmutable
        {
            return $this->now;
        }

        public function advance(string $modifier): void
        {
            $this->now = $this->now->modify($modifier);
        }
    }

    final class CountingAdapter
    {
        public int $reads = 0;

        /** Runs once while Enom is being read, as a second PHP worker would. */
        public ?\Closure $during = null;

        public function testApi(): array
        {
            ++$this->reads;
            if ($this->during !== null) {
                $during = $this->during;
                $this->during = null;
                $during();
            }

            return ['ok' => true, 'command' => 'GetBalance', 'balance' => '50.00'];
        }
    }

    final class Mailbox
    {
        /** @var list<string> */
        public array $sent = [];

        public int $attempts = 0;

        public bool $fail = false;

        public function sendMail(string $to, string $from, string $subject, string $body): bool
        {
            ++$this->attempts;
            if ($this->fail) {
                return false;
            }
            $this->sent[] = $to;

            return true;
        }
    }

    final class StaffPermissions
    {
        /** @var list<array{0: string, 1: string}> */
        public array $checks = [];

        public function __construct(private bool $allow = true)
        {
        }

        public function checkPermissionsAndThrowException(string $module, string $key, ?string $constraint = null, mixed $member = null): void
        {
            $this->checks[] = [$module, $key];
            if (!$this->allow) {
                throw new \RuntimeException('You do not have permission to perform this action');
            }
        }
    }

    /**
     * Runs the module service against the real Symfony cache adapters that FOSSBilling 0.8.9 uses.
     */
    final class BalanceCacheTest extends TestCase
    {
        private ?string $dir = null;

        protected function tearDown(): void
        {
            if ($this->dir !== null && is_dir($this->dir)) {
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($files as $file) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                rmdir($this->dir);
            }
        }

        /**
         * @return array{0: Service, 1: CountingAdapter, 2: Mailbox, 3: list<string>}
         */
        private static function service(CacheItemPoolInterface $cache, ?TestClock $clock = null, string $threshold = '70', ?object $staff = null, ?FakeMysqlServer $mysql = null, ?CountingAdapter $adapter = null, ?Mailbox $mail = null): array
        {
            $staff ??= new StaffPermissions();
            $adapter ??= new CountingAdapter();
            $mail ??= new Mailbox();
            if ($mysql === null) {
                $mysql = new FakeMysqlServer();
                $mysql->alerts = [];
            }
            $log = new class {
                /** @var list<string> */
                public array $lines = [];

                public function warning(string $message): void
                {
                    $this->lines[] = $message;
                }
            };
            $di = new \Pimple\Container();
            $di['cache'] = $cache;
            $di['logger'] = $log;
            $di['db'] = $mysql->connect();
            $di['mod_config'] = static fn (): array => ['low_balance_threshold' => $threshold];
            $di['mod_service'] = static fn (string $name): object => match ($name) {
                'system' => new class {
                    public function getParamValue(string $key): string
                    {
                        return 'accounts@example.com';
                    }
                },
                'email' => $mail,
                'staff' => $staff,
                'servicedomain' => new class($adapter) {
                    public function __construct(private CountingAdapter $adapter)
                    {
                    }

                    public function registrarGetRegistrarAdapter(object $registrar): CountingAdapter
                    {
                        return $this->adapter;
                    }
                },
                default => new class {
                },
            };
            $service = new Service(null, $clock !== null ? static fn (): \DateTimeImmutable => $clock->now() : null);
            $service->setDi($di);

            return [$service, $adapter, $mail, $log];
        }

        public function testEachReaderGetsTheCardInTheirOwnLanguageFromOneSharedRead(): void
        {
            $clock = new TestClock(new \DateTimeImmutable('2026-12-03 08:00:00'));
            [$service, $adapter] = self::service(new ArrayAdapter(0, true, 0, 0, $clock), $clock);
            $di = $service->getDi();

            $di['request'] = (object) ['locale' => 'ar_SA'];
            $arabic = $service->card();
            $di['request'] = (object) ['locale' => 'en_US'];
            $english = $service->card();
            $di['request'] = (object) ['locale' => 'ar_SA'];
            $again = $service->card();

            self::assertSame(1, $adapter->reads);
            self::assertSame(['ar', 'rtl'], [$arabic['locale'], $arabic['dir']]);
            self::assertStringContainsString('رصيد Enom', $arabic['title']);
            self::assertSame(['en', 'ltr'], [$english['locale'], $english['dir']]);
            self::assertStringStartsWith('Enom balance: $50.00', $english['title']);
            self::assertSame($arabic, $again);
        }

        public function testTheAlertEmailDoesNotFollowTheReaderLanguage(): void
        {
            $mail = new class {
                /** @var list<array{0: string, 1: string}> */
                public array $sent = [];

                public function sendMail(string $to, string $from, string $subject, string $body): void
                {
                    $this->sent[] = [$subject, $body];
                }
            };
            $texts = [];
            foreach (['ar_SA', 'en_US'] as $locale) {
                [$service] = self::service(new ArrayAdapter(), null, '70');
                $di = $service->getDi();
                $di['request'] = (object) ['locale' => $locale];
                $services = $di['mod_service'];
                $di['mod_service'] = static fn (string $name): object => $name === 'email' ? $mail : $services($name);
                $service->card();
                $texts[] = end($mail->sent);
            }

            self::assertCount(2, $mail->sent);
            self::assertSame($texts[0], $texts[1]);
            self::assertStringContainsString('Low Enom balance', $texts[0][0]);
            self::assertStringContainsString('رصيد Enom منخفض', $texts[0][0]);
        }

        public function testTwelveCronRunsInAnHourBelowTheThresholdSendOneEmailAndReadOnce(): void
        {
            $clock = new TestClock(new \DateTimeImmutable('2026-12-03 08:00:00'));
            [$service, $adapter, $mail] = self::service(new ArrayAdapter(0, true, 0, 0, $clock), $clock);

            for ($run = 0; $run < 12; ++$run) {
                $service->checkBalanceFromCron();
                $clock->advance('+5 minutes');
            }

            self::assertSame(1, $adapter->reads);
            self::assertSame(['accounts@example.com'], $mail->sent);
        }

        public function testTheCronChecksAgainAfterAnHourAndAlertsOncePerCalendarDay(): void
        {
            $clock = new TestClock(new \DateTimeImmutable('2026-12-03 08:00:00'));
            [$service, $adapter, $mail] = self::service(new ArrayAdapter(0, true, 0, 0, $clock), $clock);

            for ($run = 0; $run < 12 * 28; ++$run) {
                $service->checkBalanceFromCron();
                $clock->advance('+5 minutes');
            }

            self::assertSame(28, $adapter->reads);
            self::assertCount(2, $mail->sent);
            self::assertSame('2026-12-04 12:00', $clock->now()->format('Y-m-d H:i'));
        }

        public function testTwelveCronRunsOnTheFilesystemCacheSendOneEmailAndReadOnce(): void
        {
            $this->dir = sys_get_temp_dir() . '/enombalance-cache-' . bin2hex(random_bytes(4));
            $pool = new FilesystemAdapter('sf_cache', 86400, $this->dir);
            $mysql = new FakeMysqlServer();
            $mysql->alerts = [];
            [$service, $adapter, $mail] = self::service($pool, null, '70', null, $mysql);

            for ($run = 0; $run < 12; ++$run) {
                $pool->deleteItem(Service::READING_KEY);
                $service->checkBalanceFromCron();
            }
            [$second, $secondAdapter, $secondMail] = self::service(new FilesystemAdapter('sf_cache', 86400, $this->dir), null, '70', null, $mysql);
            $second->checkBalanceFromCron();

            self::assertSame(1, $adapter->reads);
            self::assertCount(1, $mail->sent);
            self::assertSame(0, $secondAdapter->reads);
            self::assertSame([], $secondMail->sent);
        }

        public function testTheDashboardCardIsCachedFor15Minutes(): void
        {
            $clock = new TestClock(new \DateTimeImmutable('2026-12-03 08:00:00'));
            [$service, $adapter, $mail] = self::service(new ArrayAdapter(0, true, 0, 0, $clock), $clock);

            for ($load = 0; $load < 12; ++$load) {
                $card = $service->card();
                $clock->advance('+1 minute');
            }
            self::assertSame(1, $adapter->reads);
            self::assertSame('low', $card['state']);

            $clock->advance('+4 minutes');
            $service->card();
            self::assertSame(2, $adapter->reads);
            self::assertCount(1, $mail->sent);
        }

        public function testRefreshIsOncePerMinutePerStaffMember(): void
        {
            $clock = new TestClock(new \DateTimeImmutable('2026-12-03 08:00:00'));
            [$service, $adapter] = self::service(new ArrayAdapter(0, true, 0, 0, $clock), $clock);

            $first = $service->card(true, 4);
            $second = $service->card(true, 4);
            self::assertSame(1, $adapter->reads);
            self::assertFalse($first['refresh_in_progress']);
            self::assertTrue($second['refresh_in_progress']);
            self::assertSame('low', $second['state']);

            // Staff 9 at the same instant gets the reading that just finished.
            self::assertFalse($service->card(true, 9)['refresh_in_progress']);
            self::assertSame(1, $adapter->reads);

            $clock->advance('+1 second');
            $service->card(true, 7);
            self::assertSame(2, $adapter->reads);

            $clock->advance('+61 seconds');
            $service->card(true, 4);
            self::assertSame(3, $adapter->reads);
            $service->card();
            self::assertSame(3, $adapter->reads);
        }

        public function testNoEmailIsSentWhenTheCacheCannotStoreAnything(): void
        {
            $pool = new class extends ArrayAdapter {
                public function save(CacheItemInterface $item): bool
                {
                    return false;
                }
            };
            [$service, $adapter, $mail] = self::service($pool);

            for ($run = 0; $run < 12; ++$run) {
                $service->card();
                $service->checkBalanceFromCron();
                self::assertTrue($service->card(true, 4)['refresh_in_progress']);
            }

            self::assertSame(['accounts@example.com'], $mail->sent);
            self::assertSame(24, $adapter->reads);
        }

        public function testNoEmailIsSentWhenTheDayRecordCannotBeWritten(): void
        {
            $mysql = new FakeMysqlServer();
            $mysql->alertDenied = true;
            [$service, $adapter, $mail, $log] = self::service(new ArrayAdapter(), null, '70', null, $mysql);

            $card = $service->card();

            self::assertSame('low', $card['state']);
            self::assertSame(1, $adapter->reads);
            self::assertSame(0, $mail->attempts);
            self::assertContains('Enom balance alert was not sent', $log->lines);
        }

        /**
         * FOSSBilling 0.8.9 never calls Module::update(), so 1.1.1 copied over 1.1.0 has no alert table.
         */
        public function testTheFirstAlertAfterAnUpgradeCreatesTheDayRecordAndSendsOnce(): void
        {
            $clock = new TestClock(new \DateTimeImmutable('2026-12-03 08:00:00'));
            $mysql = new FakeMysqlServer();
            [$service, $adapter, $mail, $log] = self::service(new ArrayAdapter(), $clock, '70', null, $mysql);
            self::assertNull($mysql->alerts);

            $service->card();
            $clock->advance('+2 minutes');
            $service->card(true, 4);

            self::assertSame(2, $adapter->reads);
            self::assertSame(['accounts@example.com'], $mail->sent);
            self::assertSame('sent', $mysql->alerts['2026-12-03']['status'] ?? null);
            self::assertNotContains('Enom balance alert was not sent', $log->lines);
        }

        public function testNothingReadsEnomWhenTheDatabaseLockCannotBeTaken(): void
        {
            $clock = new TestClock(new \DateTimeImmutable('2026-12-03 08:00:00'));
            $cache = new ArrayAdapter(0, true, 0, 0, $clock);
            $mysql = new FakeMysqlServer();
            $mysql->alerts = [];
            $mysql->down = true;
            [$service, $adapter, $mail] = self::service($cache, $clock, '70', null, $mysql);

            $card = $service->card();
            $refresh = $service->card(true, 4);
            $service->checkBalanceFromCron();

            self::assertSame(0, $adapter->reads);
            self::assertSame(0, $mail->attempts);
            self::assertTrue($card['refresh_in_progress']);
            self::assertSame('error', $card['state']);
            self::assertTrue($refresh['refresh_in_progress']);
            self::assertFalse($cache->getItem(Service::CRON_COOLDOWN)->isHit(), 'the cron tries again on its next run');

            $mysql->down = false;
            $service->checkBalanceFromCron();
            self::assertSame(1, $adapter->reads);
            self::assertSame([], $mysql->locks);
        }

        public function testACronRunWhileADashboardLoadReadsEnomDoesNotReadOrAlertAgain(): void
        {
            [$a, $b, $adapter, $mail, $mysql] = $this->twoWorkers();
            $adapter->during = static fn () => $b->checkBalanceFromCron();

            $a->card();

            self::assertSame(1, $adapter->reads);
            self::assertCount(1, $mail->sent);
            self::assertSame([], $mysql->locks);
        }

        public function testADashboardLoadWhileTheCronReadsEnomShowsRefreshInProgress(): void
        {
            [$a, $b, $adapter, $mail] = $this->twoWorkers();
            $seen = null;
            $adapter->during = static function () use ($b, &$seen): void {
                $seen = $b->card();
            };

            $a->checkBalanceFromCron();

            self::assertSame(1, $adapter->reads);
            self::assertCount(1, $mail->sent);
            self::assertTrue($seen['refresh_in_progress']);
            self::assertSame('low', $b->card()['state']);
            self::assertSame(1, $adapter->reads);
        }

        public function testTwoStaffRefreshingAtOnceReadEnomOnce(): void
        {
            [$a, $b, $adapter, $mail] = $this->twoWorkers();
            $seen = null;
            $adapter->during = static function () use ($b, &$seen): void {
                $seen = $b->card(true, 9);
            };

            $first = $a->card(true, 4);

            self::assertSame(1, $adapter->reads);
            self::assertCount(1, $mail->sent);
            self::assertFalse($first['refresh_in_progress']);
            self::assertTrue($seen['refresh_in_progress']);
        }

        public function testAWorkerThatTakesTheLockAfterAnotherFinishedUsesThatReading(): void
        {
            foreach ([false, true] as $refresh) {
                [$a, $b, $adapter, $mail, $mysql] = $this->twoWorkers();
                // B has found the cache empty. Before B's GET_LOCK, A reads Enom and releases the lock.
                $mysql->before('GET_LOCK', 2, static fn () => $a->card($refresh, 4));

                $card = $b->card($refresh, 9);

                self::assertSame(1, $adapter->reads, $refresh ? 'refresh' : 'dashboard');
                self::assertCount(1, $mail->sent);
                self::assertFalse($card['refresh_in_progress']);
                self::assertSame('low', $card['state']);
            }
        }

        public function testAnotherWorkerAlreadySentTodaysAlert(): void
        {
            [$a, $b, $adapter, $mail, $mysql] = $this->twoWorkers();
            $mysql->alerts['2026-12-03'] = ['status' => 'sent', 'attempts' => 1, 'updated_at' => '2026-12-03 07:00:00'];

            $a->card();

            self::assertSame(1, $adapter->reads);
            self::assertSame(0, $mail->attempts);
        }

        public function testAFailedAlertIsRetriedOnLaterReadingsUpToThreeTimes(): void
        {
            $clock = new TestClock(new \DateTimeImmutable('2026-12-03 08:00:00'));
            $mysql = new FakeMysqlServer();
            $mysql->alerts = [];
            $mail = new Mailbox();
            $mail->fail = true;
            [$service, $adapter, , $log] = self::service(new ArrayAdapter(0, true, 0, 0, $clock), $clock, '70', null, $mysql, null, $mail);

            for ($run = 0; $run < 5; ++$run) {
                $service->checkBalanceFromCron();
                $clock->advance('+61 minutes');
            }

            self::assertSame(5, $adapter->reads);
            self::assertSame(3, $mail->attempts);
            self::assertSame(['status' => 'failed', 'attempts' => 3], array_slice($mysql->alerts['2026-12-03'], 0, 2));
            self::assertContains('Enom balance alert was not sent', $log->lines);

            $mail->fail = false;
            $clock->advance('+1 day');
            $service->checkBalanceFromCron();
            self::assertSame(['accounts@example.com'], $mail->sent);
            self::assertSame('sent', $mysql->alerts['2026-12-04']['status']);
        }

        public function testAPendingAlertIsNeverSentAgain(): void
        {
            [$a, , $adapter, $mail, $mysql] = $this->twoWorkers();
            // A worker that claimed the day and stopped before recording the result.
            $mysql->alerts['2026-12-03'] = ['status' => 'pending', 'attempts' => 1, 'updated_at' => '2026-12-03 07:00:00'];

            $a->card(true, 4);

            self::assertSame(1, $adapter->reads);
            self::assertSame(0, $mail->attempts);
            self::assertSame('pending', $mysql->alerts['2026-12-03']['status']);
        }

        public function testUpdatingFrom110CreatesTheAlertTable(): void
        {
            $mysql = new FakeMysqlServer();
            [$service, , $mail] = self::service(new ArrayAdapter(), null, '70', null, $mysql);
            self::assertNull($mysql->alerts);

            self::assertTrue($service->update(['version' => '1.1.1']));
            self::assertTrue($service->update(['version' => '1.1.1']));
            $service->card();

            self::assertCount(1, $mail->sent);
            self::assertSame('sent', $mysql->alerts[(new \DateTimeImmutable())->format('Y-m-d')]['status']);
        }

        /**
         * Two PHP workers: their own connection to one database, one shared cache, Enom and mailbox.
         *
         * @return array{0: Service, 1: Service, 2: CountingAdapter, 3: Mailbox, 4: FakeMysqlServer}
         */
        private function twoWorkers(): array
        {
            $clock = new TestClock(new \DateTimeImmutable('2026-12-03 08:00:00'));
            $cache = new ArrayAdapter(0, true, 0, 0, $clock);
            $mysql = new FakeMysqlServer();
            $mysql->alerts = [];
            $adapter = new CountingAdapter();
            $mail = new Mailbox();
            [$a] = self::service($cache, $clock, '70', null, $mysql, $adapter, $mail);
            [$b] = self::service($cache, $clock, '70', null, $mysql, $adapter, $mail);

            return [$a, $b, $adapter, $mail, $mysql];
        }

        public function testTheCardAsksTheStaffServiceForManage(): void
        {
            $staff = new StaffPermissions();
            [$service] = self::service(new ArrayAdapter(), null, '70', $staff);
            $service->card();
            $service->card(true, 4);
            self::assertSame([['enombalance', 'manage'], ['enombalance', 'manage']], $staff->checks);
        }

        public function testAStaffMemberWithoutManageGetsNoCardAndNoRead(): void
        {
            $staff = new StaffPermissions(false);
            [$service, $adapter] = self::service(new ArrayAdapter(), null, '70', $staff);
            try {
                $service->card();
                self::fail('the card was shown without the manage permission');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('permission', $e->getMessage());
            }
            self::assertSame(0, $adapter->reads);
        }

        public function testTheCardFailsClosedWithoutTheStaffPermissionCheck(): void
        {
            foreach ([new class {
            }, new class {
                public function checkPermissions(string $module, string $key): void
                {
                }
            }] as $staff) {
                [$service, $adapter] = self::service(new ArrayAdapter(), null, '70', $staff);
                try {
                    $service->card();
                    self::fail('the card was shown without a permission check');
                } catch (\FOSSBilling\Exception $e) {
                    self::assertSame('Enom balance permission check is not available', $e->getMessage());
                }
                self::assertSame(0, $adapter->reads);
            }
        }

        public function testCacheCallsUseThePsr6ApiOnly(): void
        {
            $source = (string) file_get_contents(dirname(__DIR__) . '/src/BalanceCache.php');
            self::assertStringContainsString('->getItem(', $source);
            self::assertStringContainsString('->save(', $source);
            self::assertStringNotContainsString('->set($key', $source);
            $service = (string) file_get_contents(dirname(__DIR__) . '/src/Service.php');
            self::assertStringNotContainsString("this->di['cache']->get(", $service);
            self::assertStringNotContainsString('->set(', $service);
        }
    }
}
