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

        public function testApi(): array
        {
            ++$this->reads;

            return ['ok' => true, 'command' => 'GetBalance', 'balance' => '50.00'];
        }
    }

    final class Mailbox
    {
        /** @var list<string> */
        public array $sent = [];

        public function sendMail(string $to, string $from, string $subject, string $body): void
        {
            $this->sent[] = $to;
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
        private static function service(CacheItemPoolInterface $cache, ?TestClock $clock = null, string $threshold = '70', ?object $staff = null): array
        {
            $staff ??= new StaffPermissions();
            $adapter = new CountingAdapter();
            $mail = new Mailbox();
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
            $di['db'] = new class {
                public function findOne(string $model, string $where, array $params): object
                {
                    return $model === 'Admin' ? (object) ['email' => 'cron@example.com'] : (object) ['id' => 1, 'registrar' => 'Enom'];
                }
            };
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
            [$service, $adapter, $mail] = self::service($pool);

            for ($run = 0; $run < 12; ++$run) {
                $pool->deleteItem(Service::READING_KEY);
                $service->checkBalanceFromCron();
            }
            [$second, $secondAdapter, $secondMail] = self::service(new FilesystemAdapter('sf_cache', 86400, $this->dir));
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

            $service->card(true, 9);
            self::assertSame(2, $adapter->reads);

            $clock->advance('+61 seconds');
            $service->card(true, 4);
            self::assertSame(3, $adapter->reads);
            $service->card();
            self::assertSame(3, $adapter->reads);
        }

        public function testNoEmailIsSentWhenTheDayMarkerCannotBeStored(): void
        {
            $pool = new class extends ArrayAdapter {
                public function save(CacheItemInterface $item): bool
                {
                    return false;
                }
            };
            [$service, $adapter, $mail, $log] = self::service($pool);

            for ($run = 0; $run < 12; ++$run) {
                $service->card();
                $service->checkBalanceFromCron();
            }

            self::assertSame([], $mail->sent);
            self::assertSame(12, $adapter->reads);
            self::assertContains('Enom balance alert was not sent', $log->lines);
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
