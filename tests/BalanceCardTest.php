<?php

declare(strict_types=1);

namespace Box\Mod\Enombalance;

use PHPUnit\Framework\TestCase;

final class BalanceCardTest extends TestCase
{
    private static function card(array $result, string $locale = 'en', ?float $threshold = null): array
    {
        return BalanceCard::present(BalanceCard::reading($result, new \DateTimeImmutable('2026-11-08 09:15:00')), $locale, $threshold);
    }

    public function testOkCardUsesTheBalanceAndDoesNotRepeatTheCall(): void
    {
        $card = self::card([
            'ok' => true,
            'command' => 'GetBalance',
            'balance' => '42.5',
        ]);

        self::assertSame('ok', $card['state']);
        self::assertSame('Enom balance: $42.50 (updated 09:15)', $card['title']);
        self::assertNull($card['available_label']);
        self::assertNull($card['detail']);
    }

    public function testAvailableBalanceGetsItsOwnLineInArabic(): void
    {
        $card = self::card([
            'ok' => true,
            'balance' => '10',
            'available_balance' => '8.25',
        ], 'ar');

        self::assertSame('ar', $card['locale']);
        self::assertSame('rtl', $card['dir']);
        self::assertSame('المتاح للشراء: $8.25', $card['available_label']);
        self::assertStringContainsString('رصيد Enom', $card['title']);
    }

    public function testMissingResultIsAnErrorWithoutAToken(): void
    {
        $card = self::card([
            'ok' => false,
            'error' => 'uid=secret&pw=secret response had no ErrCount',
        ]);

        self::assertSame('error', $card['state']);
        self::assertSame('Could not read Enom balance', $card['title']);
        self::assertStringNotContainsString('secret', $card['detail']);
        self::assertStringContainsString('[redacted]', $card['detail']);
        self::assertNull($card['available_label']);
    }

    public function testMissingBalanceIsAnErrorAndDoesNotAlert(): void
    {
        $now = new \DateTimeImmutable('2026-11-08 09:15:00');
        $cases = [
            ['ok' => true, 'command' => 'GetBalance'],
            ['ok' => true, 'balance' => null],
            ['ok' => true, 'balance' => ''],
            ['ok' => true, 'balance' => 'n/a'],
        ];
        foreach ($cases as $result) {
            $reading = BalanceCard::reading($result, $now);
            $card = BalanceCard::present($reading, 'en', 10.0);
            self::assertSame('error', $card['state']);
            self::assertSame('Could not read Enom balance', $card['title']);
            self::assertFalse(BalanceCard::shouldAlert(10.0, $reading, null, $now));
        }

        $zero = self::card(['ok' => true, 'balance' => '0']);
        self::assertSame('ok', $zero['state']);
        self::assertSame('Enom balance: $0.00 (updated 09:15)', $zero['title']);
    }

    public function testThresholdMarksLowAndAlertsOncePerDay(): void
    {
        $now = new \DateTimeImmutable('2026-11-08 09:15:00');
        $reading = BalanceCard::reading(['ok' => true, 'balance' => '3'], $now);

        self::assertSame('low', BalanceCard::present($reading, 'en', 10.0)['state']);
        self::assertTrue(BalanceCard::shouldAlert(10.0, $reading, null, $now));
        self::assertFalse(BalanceCard::shouldAlert(10.0, $reading, '2026-11-08', $now));
        self::assertFalse(BalanceCard::shouldAlert(null, $reading, null, $now));
    }

    public function testTheCachedReadingHoldsNoLanguage(): void
    {
        $reading = BalanceCard::reading(['ok' => true, 'balance' => '1,500.00', 'available_balance' => '1,200.00', 'reseller' => 'x'], new \DateTimeImmutable('2026-11-08 09:15:00'));

        self::assertSame(['ok', 'amount', 'available', 'error', 'at'], array_keys($reading));
        self::assertSame(1500.0, $reading['amount']);
        self::assertSame(1200.0, $reading['available']);
        self::assertStringNotContainsString('Enom balance', json_encode($reading, JSON_UNESCAPED_UNICODE));
    }

    public function testCacheMissLoadsOnceAndTheNextReadHits(): void
    {
        $store = new BalanceCache(new \Symfony\Component\Cache\Adapter\ArrayAdapter());
        $loads = 0;
        [$first, $hit] = $store->remember('enombalance.card', BalanceCard::CACHE_SECONDS, function () use (&$loads): array {
            $loads++;

            return ['state' => 'ok'];
        });
        [$second, $again] = $store->remember('enombalance.card', BalanceCard::CACHE_SECONDS, function () use (&$loads): array {
            $loads++;

            return ['state' => 'fresh'];
        });

        self::assertFalse($hit);
        self::assertTrue($again);
        self::assertSame($first, $second);
        self::assertSame(1, $loads);
        self::assertSame(900, BalanceCard::CACHE_SECONDS);
    }

    public function testSourceCallsTestApiAndNothingElse(): void
    {
        $adapter = new class {
            public array $commands = [];

            public function testApi(): array
            {
                $this->commands[] = 'GetBalance';

                return ['ok' => true, 'command' => 'GetBalance', 'balance' => '1', 'uid' => 'nope', 'pw' => 'nope'];
            }

            public function purchase(): array
            {
                $this->commands[] = 'Purchase';

                return [];
            }
        };
        $result = (new EnomBalanceSource())->fetch($adapter);

        self::assertSame(['GetBalance'], $adapter->commands);
        self::assertArrayNotHasKey('uid', $result);
        self::assertArrayNotHasKey('pw', $result);
        $source = file_get_contents(dirname(__DIR__) . '/src/EnomBalanceSource.php');
        self::assertIsString($source);
        self::assertStringNotContainsString('Purchase', $source);
        self::assertStringNotContainsString('_makeRequest', $source);
    }

    public function testCardSettingsAndRefreshRequireManage(): void
    {
        $api = file_get_contents(dirname(__DIR__) . '/src/Api/Admin.php');
        $service = file_get_contents(dirname(__DIR__) . '/src/Service.php');
        self::assertIsString($api);
        self::assertIsString($service);
        $methods = preg_split('/\n    (?:public|private) function /', $api) ?: [];
        array_shift($methods);
        foreach ($methods as $method) {
            $name = strtok($method, '(');
            if (in_array($name, ['requireCsrf', 'saveConfig'], true)) {
                continue;
            }
            self::assertStringContainsString("checkPermissions('enombalance', 'manage')", $method, (string) $name);
        }
        self::assertSame(9, substr_count($api, "checkPermissions('enombalance', 'manage')"));
        self::assertMatchesRegularExpression("/function card\(\): array\s*\{\s*\\\$this->checkPermissions\('enombalance', 'manage'\);/", $api);
        self::assertStringContainsString("checkPermissionsAndThrowException('enombalance', 'manage')", $service);
        self::assertStringNotContainsString("method_exists(\$staff, 'checkPermissions')", $service);
        self::assertSame(2, substr_count($api, '$this->requireCsrf();'));
        self::assertStringContainsString("'manage' => []", $service);
        self::assertStringContainsString("'manage_settings' => []", $service);
    }
}
