<?php

declare(strict_types=1);

namespace Box\Mod\Enombalance;

use PHPUnit\Framework\TestCase;

final class PricingTest extends TestCase
{
    private const USD = ['code' => 'USD', 'rate' => 1.0];

    /**
     * @param array<string, float|null> $retail
     * @param array<string, float|null> $cost
     * @return array<string, mixed>
     */
    private static function offer(string $tld, array $retail, array $cost, bool $register = true, bool $transfer = true): array
    {
        return [
            'tld' => $tld,
            'retail' => $retail + ['register' => null, 'renew' => null, 'transfer' => null],
            'cost' => $cost + ['register' => null, 'renew' => null, 'transfer' => null],
            'enabled' => ['register' => $register, 'renew' => true, 'transfer' => $transfer],
            'min_years' => 1,
        ];
    }

    /**
     * @return array{id: int, tld: string, enom: bool, active: bool, price: array<string, float>}
     */
    private static function billing(int $id, string $tld, float $register, float $renew, float $transfer, bool $enom = true, bool $active = true): array
    {
        return ['id' => $id, 'tld' => $tld, 'enom' => $enom, 'active' => $active, 'price' => ['register' => $register, 'renew' => $renew, 'transfer' => $transfer]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function rowFor(array $diff, string $tld): array
    {
        foreach ($diff['rows'] as $row) {
            if ($row['tld'] === $tld) {
                return $row;
            }
        }
        self::fail('no preview row for ' . $tld);
    }

    private static function hasRow(array $diff, string $tld): bool
    {
        foreach ($diff['rows'] as $row) {
            if ($row['tld'] === $tld) {
                return true;
            }
        }

        return false;
    }

    public function testEveryHardCodedCategoryIsBlocked(): void
    {
        foreach (['xxx', 'casino', 'law', 'creditcard', 'vote', 'church', 'gay', 'wtf', 'us', 'com.au', 'nom.es', 'de'] as $tld) {
            self::assertNotNull(PriceRules::blockReason($tld), $tld);
        }
        self::assertNull(PriceRules::blockReason('com'));
        self::assertNull(PriceRules::blockReason('shop'));
    }

    public function testProfessionalProSecondLevelNamesAreBlockedButProIsNot(): void
    {
        foreach (['law.pro', 'med.pro', 'cpa.pro', 'eng.pro'] as $tld) {
            self::assertStringContainsString('.pro', (string) PriceRules::blockReason($tld), $tld);
        }
        self::assertNull(PriceRules::blockReason('pro'));
    }

    public function testIdnIsBlocked(): void
    {
        self::assertSame('IDN (xn--) is not sold for now', PriceRules::blockReason('xn--p1ai'));
        self::assertSame('IDN (xn--) is not sold for now', PriceRules::blockReason('.XN--80ASEHDB'));
        self::assertSame('IDN (xn--) is not sold for now', PriceRules::blockReason('com.xn--fiqs8s'));
    }

    public function testACostAbove200UsdIsBlocked(): void
    {
        self::assertSame('Cost above 200 USD', PriceRules::blockReason('rich', 200.01));
        self::assertNull(PriceRules::blockReason('rich', 200.0));
    }

    public function testTheSettingsListOnlyAddsToTheHardCodedList(): void
    {
        $extra = PriceRules::parseExtra("Shop, .Store;xyz  bad!name\n");
        self::assertSame(['shop', 'store', 'xyz'], $extra);
        self::assertSame('On the blocklist: settings', PriceRules::blockReason('shop', null, $extra));
        self::assertSame('On the blocklist: gambling', PriceRules::blockReason('casino', null, $extra));
        self::assertSame('On the blocklist: gambling', PriceRules::blockReason('casino', null, []));
    }

    public function testTheAeFamilyIsRecognised(): void
    {
        foreach (['ae', '.ae', 'co.ae', 'NET.AE'] as $tld) {
            self::assertTrue(PriceRules::isAeFamily($tld), $tld);
        }
        foreach (['aero', 'mae', 'com'] as $tld) {
            self::assertFalse(PriceRules::isAeFamily($tld), $tld);
        }
    }

    public function testRenewIsComparedSeparatelyFromRegister(): void
    {
        $diff = PriceDiff::build(
            ['net' => self::offer('net', ['register' => 10.0, 'renew' => 11.5, 'transfer' => 10.0], ['register' => 9.0, 'renew' => 9.0, 'transfer' => 9.0])],
            [self::billing(2, '.net', 10.0, 10.0, 10.0)],
            self::USD
        );
        $row = self::rowFor($diff, 'net');
        self::assertSame('update', $row['action']);
        self::assertSame(PriceDiff::READY, $row['status']);
        self::assertSame(['renew' => ['old' => 10.0, 'new' => 11.5]], $row['fields']);
    }

    public function testAnUnchangedTldIsCountedAndNotListed(): void
    {
        $diff = PriceDiff::build(
            ['com' => self::offer('com', ['register' => 12.0, 'renew' => 18.0, 'transfer' => 22.0], ['register' => 8.95, 'renew' => 8.95, 'transfer' => 8.95])],
            [self::billing(1, '.com', 12.0, 18.0, 22.0)],
            self::USD
        );
        self::assertSame([], $diff['rows']);
        self::assertSame(1, $diff['summary']['unchanged']);
    }

    public function testAChangeAbove30PercentNeedsAConfirm(): void
    {
        $diff = PriceDiff::build(
            ['com' => self::offer('com', ['register' => 13.0, 'renew' => 14.0, 'transfer' => 13.01], ['register' => 8.0, 'renew' => 8.0, 'transfer' => 8.0])],
            [self::billing(1, '.com', 10.0, 10.0, 10.0)],
            self::USD
        );
        $row = self::rowFor($diff, 'com');
        self::assertSame(PriceDiff::CONFIRM, $row['status']);
        self::assertSame(['Renew changes by more than 30%', 'Transfer changes by more than 30%'], $row['reasons']);
    }

    public function testAChangeOfExactly30PercentIsReady(): void
    {
        $diff = PriceDiff::build(
            ['com' => self::offer('com', ['register' => 13.0, 'renew' => 7.0, 'transfer' => 10.0], ['register' => 5.0, 'renew' => 5.0, 'transfer' => 5.0])],
            [self::billing(1, '.com', 10.0, 10.0, 10.0)],
            self::USD
        );
        self::assertSame(PriceDiff::READY, self::rowFor($diff, 'com')['status']);
    }

    public function testAZeroPriceInFossbillingNeedsAConfirm(): void
    {
        $diff = PriceDiff::build(
            ['com' => self::offer('com', ['register' => 12.0, 'renew' => 12.0, 'transfer' => 12.0], ['register' => 8.0, 'renew' => 8.0, 'transfer' => 8.0])],
            [self::billing(1, '.com', 0.0, 12.0, 12.0)],
            self::USD
        );
        $row = self::rowFor($diff, 'com');
        self::assertSame(PriceDiff::CONFIRM, $row['status']);
        self::assertSame(['Register price in FOSSBilling is 0'], $row['reasons']);
    }

    public function testAFirstTimeAddIsNotBlockedByThe30PercentRule(): void
    {
        $diff = PriceDiff::build(
            ['shop' => self::offer('shop', ['register' => 30.0, 'renew' => 35.0, 'transfer' => 30.0], ['register' => 20.0, 'renew' => 20.0, 'transfer' => 20.0], true, false)],
            [],
            self::USD
        );
        $row = self::rowFor($diff, 'shop');
        self::assertSame('add', $row['action']);
        self::assertSame(PriceDiff::READY, $row['status']);
        self::assertNull($row['fields']['register']['old']);
        self::assertSame(35.0, $row['fields']['renew']['new']);
        self::assertFalse($row['allow_transfer']);
    }

    public function testATldEnomDoesNotOfferForRegistrationIsNotAdded(): void
    {
        $diff = PriceDiff::build(
            ['shop' => self::offer('shop', ['register' => 30.0, 'renew' => 30.0, 'transfer' => 30.0], ['register' => 20.0, 'renew' => 20.0, 'transfer' => 20.0], false)],
            [],
            self::USD
        );
        self::assertSame([], $diff['rows']);
    }

    public function testAnEmptyOrZeroRetailPriceIsSkippedAndNeverReplacedByCost(): void
    {
        $diff = PriceDiff::build(
            [
                'zero' => self::offer('zero', ['register' => 12.0, 'renew' => 0.0, 'transfer' => 12.0], ['register' => 8.0, 'renew' => 8.0, 'transfer' => 8.0]),
                'net' => self::offer('net', ['register' => 12.0, 'renew' => 12.0, 'transfer' => null], ['register' => 8.0, 'renew' => 8.0, 'transfer' => 8.0]),
            ],
            [self::billing(2, '.net', 10.0, 10.0, 10.0)],
            self::USD
        );
        $zero = self::rowFor($diff, 'zero');
        self::assertSame(['skip', PriceDiff::BLOCKED], [$zero['action'], $zero['status']]);
        self::assertSame(['Enom retail renew price is empty or zero'], $zero['reasons']);
        self::assertSame([], $zero['fields']);
        $net = self::rowFor($diff, 'net');
        self::assertSame(['skip', PriceDiff::BLOCKED], [$net['action'], $net['status']]);
        self::assertSame(['Enom retail transfer price is empty or zero'], $net['reasons']);
    }

    public function testRetailBelowBreakEvenIsBlockedForUpdateAndAdd(): void
    {
        $diff = PriceDiff::build(
            [
                'org' => self::offer('org', ['register' => 12.0, 'renew' => 8.5, 'transfer' => 12.0], ['register' => 8.0, 'renew' => 8.0, 'transfer' => 8.0]),
                'shop' => self::offer('shop', ['register' => 30.0, 'renew' => 30.0, 'transfer' => 19.0], ['register' => 20.0, 'renew' => 20.0, 'transfer' => 20.0]),
            ],
            [self::billing(3, '.org', 10.0, 10.0, 10.0)],
            self::USD
        );
        $org = self::rowFor($diff, 'org');
        self::assertSame(PriceDiff::BLOCKED, $org['status']);
        self::assertSame(['Below break-even: renew 8.50 < 8.71 (cost 8.00)'], $org['reasons']);
        $shop = self::rowFor($diff, 'shop');
        self::assertSame(PriceDiff::BLOCKED, $shop['status']);
        self::assertSame(['Below break-even: transfer 19.00 < 21.20 (cost 20.00)'], $shop['reasons']);
    }

    public function testAnUnknownCostIsBlocked(): void
    {
        $diff = PriceDiff::build(
            ['com' => self::offer('com', ['register' => 12.0, 'renew' => 12.0, 'transfer' => 12.0], ['register' => 8.0, 'renew' => 8.0])],
            [self::billing(1, '.com', 11.0, 11.0, 11.0)],
            self::USD
        );
        $row = self::rowFor($diff, 'com');
        self::assertSame(PriceDiff::BLOCKED, $row['status']);
        self::assertSame(['Enom transfer cost is unknown'], $row['reasons']);
    }

    public function testATldEnomNoLongerOffersIsProposedForDisableWithAConfirm(): void
    {
        $diff = PriceDiff::build(
            ['com' => self::offer('com', ['register' => 12.0, 'renew' => 12.0, 'transfer' => 12.0], ['register' => 8.0, 'renew' => 8.0, 'transfer' => 8.0], false)],
            [self::billing(1, '.com', 12.0, 12.0, 12.0), self::billing(7, '.old', 9.0, 9.0, 9.0), self::billing(8, '.gone', 9.0, 9.0, 9.0, true, false)],
            self::USD
        );
        foreach (['com' => 1, 'old' => 7] as $tld => $id) {
            $row = self::rowFor($diff, $tld);
            self::assertSame(['disable', PriceDiff::CONFIRM, $id], [$row['action'], $row['status'], $row['fb_id']]);
        }
        self::assertFalse(self::hasRow($diff, 'gone'));
    }

    public function testAnActiveTldThatIsLaterBlocklistedIsReportedAndNotDisabled(): void
    {
        $extra = PriceRules::parseExtra('shop');
        $diff = PriceDiff::build(
            [
                'casino' => self::offer('casino', ['register' => 99.0, 'renew' => 99.0, 'transfer' => 99.0], ['register' => 50.0, 'renew' => 50.0, 'transfer' => 50.0]),
                'shop' => self::offer('shop', ['register' => 30.0, 'renew' => 30.0, 'transfer' => 30.0], ['register' => 20.0, 'renew' => 20.0, 'transfer' => 20.0]),
            ],
            [self::billing(6, '.casino', 99.0, 99.0, 99.0), self::billing(9, '.shop', 25.0, 25.0, 25.0)],
            self::USD,
            $extra
        );
        foreach (['casino', 'shop'] as $tld) {
            $row = self::rowFor($diff, $tld);
            self::assertSame(['report', PriceDiff::BLOCKED], [$row['action'], $row['status']], $tld);
            self::assertStringContainsString('review it manually', $row['reasons'][0]);
            self::assertSame([], $row['fields']);
        }
    }

    public function testBlocklistedNewTldsAreNeverAdded(): void
    {
        $cost = ['register' => 5.0, 'renew' => 5.0, 'transfer' => 5.0];
        $retail = ['register' => 10.0, 'renew' => 10.0, 'transfer' => 10.0];
        $diff = PriceDiff::build(
            [
                'xxx' => self::offer('xxx', $retail, $cost),
                'law.pro' => self::offer('law.pro', $retail, $cost),
                'xn--p1ai' => self::offer('xn--p1ai', $retail, $cost),
                'rich' => self::offer('rich', ['register' => 300.0, 'renew' => 300.0, 'transfer' => 300.0], ['register' => 250.0, 'renew' => 250.0, 'transfer' => 250.0]),
            ],
            [],
            self::USD
        );
        foreach (['xxx', 'law.pro', 'xn--p1ai', 'rich'] as $tld) {
            $row = self::rowFor($diff, $tld);
            self::assertSame(['add', PriceDiff::BLOCKED], [$row['action'], $row['status']], $tld);
        }
        self::assertSame(0, $diff['summary']['ready']);
    }

    public function testTheAeFamilyIsNeverTouched(): void
    {
        $offer = ['register' => 50.0, 'renew' => 50.0, 'transfer' => 50.0];
        $cost = ['register' => 20.0, 'renew' => 20.0, 'transfer' => 20.0];
        $diff = PriceDiff::build(
            ['ae' => self::offer('ae', $offer, $cost), 'co.ae' => self::offer('co.ae', $offer, $cost), 'net.ae' => self::offer('net.ae', $offer, $cost)],
            [self::billing(3, '.ae', 30.0, 30.0, 30.0, false), self::billing(4, '.co.ae', 30.0, 30.0, 30.0, true)],
            self::USD
        );
        foreach ($diff['rows'] as $row) {
            self::assertSame(['skip', PriceDiff::BLOCKED], [$row['action'], $row['status']], $row['tld']);
            self::assertSame([], $row['fields'], $row['tld']);
            self::assertArrayNotHasKey('fb_id', $row, $row['tld']);
        }
        self::assertSame('The .ae family is managed by AEServer', self::rowFor($diff, 'net.ae')['reasons'][0]);
    }

    public function testATldOnAnotherRegistrarIsSkipped(): void
    {
        $diff = PriceDiff::build(
            ['io' => self::offer('io', ['register' => 50.0, 'renew' => 50.0, 'transfer' => 50.0], ['register' => 40.0, 'renew' => 40.0, 'transfer' => 40.0])],
            [self::billing(5, '.io', 45.0, 45.0, 45.0, false), self::billing(6, '.dev', 15.0, 15.0, 15.0, false)],
            self::USD
        );
        self::assertSame(['FOSSBilling sells this TLD through another registrar'], self::rowFor($diff, 'io')['reasons']);
        self::assertFalse(self::hasRow($diff, 'dev'));
    }

    public function testANonUsdDefaultIsConvertedWithTheRateAndCostIsComparedInUsd(): void
    {
        $aed = ['code' => 'AED', 'rate' => 3.6725];
        $diff = PriceDiff::build(
            ['com' => self::offer('com', ['register' => 12.0, 'renew' => 18.0, 'transfer' => 22.0], ['register' => 8.95, 'renew' => 8.95, 'transfer' => 8.95])],
            [self::billing(1, '.com', 44.0, 66.0, 80.0)],
            $aed
        );
        $row = self::rowFor($diff, 'com');
        self::assertSame(PriceDiff::READY, $row['status']);
        self::assertSame(['old' => 44.0, 'new' => 44.07], $row['fields']['register']);
        self::assertSame(['old' => 66.0, 'new' => 66.11], $row['fields']['renew']);
        self::assertSame(['old' => 80.0, 'new' => 80.8], $row['fields']['transfer']);
        self::assertSame($aed, $diff['currency']);
    }

    public function testTheFingerprintFollowsThePrices(): void
    {
        $build = static fn (float $renew): array => PriceDiff::build(
            ['com' => self::offer('com', ['register' => 12.0, 'renew' => $renew, 'transfer' => 12.0], ['register' => 8.0, 'renew' => 8.0, 'transfer' => 8.0])],
            [self::billing(1, '.com', 11.0, 11.0, 11.0)],
            self::USD
        );
        self::assertSame($build(12.0)['fingerprint'], $build(12.0)['fingerprint']);
        self::assertNotSame($build(12.0)['fingerprint'], $build(12.5)['fingerprint']);
    }

    public function testTheFingerprintCoversTheWholeWritePlan(): void
    {
        $offers = static fn (int $minYears = 1, bool $transfer = true): array => [
            'com' => self::offer('com', ['register' => 12.0, 'renew' => 12.0, 'transfer' => 12.0], ['register' => 8.0, 'renew' => 8.0, 'transfer' => 8.0]),
            'shop' => ['min_years' => $minYears] + self::offer('shop', ['register' => 30.0, 'renew' => 30.0, 'transfer' => 30.0], ['register' => 20.0, 'renew' => 20.0, 'transfer' => 20.0], true, $transfer),
        ];
        $billing = static fn (int $id = 1, float $transfer = 11.0, bool $active = true): array => [self::billing($id, '.com', 11.0, 11.0, $transfer, true, $active)];
        $print = static fn (array $enom, array $tlds, int $registrar = 7): string => PriceDiff::build($enom, $tlds, self::USD, [], $registrar)['fingerprint'];

        $base = $print($offers(), $billing());
        self::assertSame($base, $print($offers(), $billing()));
        $variants = [
            'min years of an add' => $print($offers(2), $billing()),
            'transfer allowed on an add' => $print($offers(1, false), $billing()),
            'FOSSBilling row id' => $print($offers(), $billing(9)),
            'target registrar id' => $print($offers(), $billing(), 8),
            'an old price' => $print($offers(), $billing(1, 11.5)),
        ];
        foreach ($variants as $what => $fingerprint) {
            self::assertNotSame($base, $fingerprint, $what);
        }
        self::assertCount(count($variants), array_unique($variants));

        $diff = PriceDiff::build($offers(), $billing(), self::USD, [], 7);
        $com = self::rowFor($diff, 'com');
        self::assertSame(1, $com['fb_id']);
        self::assertSame(7, $com['registrar_id']);
        self::assertSame(['register' => 11.0, 'renew' => 11.0, 'transfer' => 11.0, 'active' => true], $com['current']);
        $shop = self::rowFor($diff, 'shop');
        self::assertNull($shop['fb_id']);
        self::assertSame(7, $shop['registrar_id']);
        self::assertSame(1, $shop['min_years']);
        self::assertTrue($shop['allow_transfer']);
    }

    public function testThePreviewShowsTheTermsOfAnAdd(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__) . '/src/templates/admin/mod_enombalance_pricing.html.twig');
        self::assertStringContainsString('row.min_years', $template);
        self::assertStringContainsString('row.allow_transfer', $template);
    }

    public function testAConvertedPriceOfZeroIsBlockedAtTheRoundingBoundary(): void
    {
        $offer = ['shop' => self::offer('shop', ['register' => 0.01, 'renew' => 0.01, 'transfer' => 0.01], ['register' => 0.001, 'renew' => 0.001, 'transfer' => 0.001])];
        $below = PriceDiff::build($offer, [], ['code' => 'XTS', 'rate' => 0.4]);
        $row = self::rowFor($below, 'shop');
        self::assertSame(PriceDiff::BLOCKED, $row['status']);
        self::assertContains('Register price after conversion is zero or not a number', $row['reasons']);

        $at = PriceDiff::build($offer, [], ['code' => 'XTS', 'rate' => 0.5]);
        self::assertSame(0.01, self::rowFor($at, 'shop')['fields']['register']['new']);
        self::assertNotContains('Register price after conversion is zero or not a number', self::rowFor($at, 'shop')['reasons']);

        $update = PriceDiff::build(
            ['com' => self::offer('com', ['register' => 0.01, 'renew' => 12.0, 'transfer' => 12.0], ['register' => 0.001, 'renew' => 8.0, 'transfer' => 8.0])],
            [self::billing(1, '.com', 11.0, 11.0, 11.0)],
            ['code' => 'XTS', 'rate' => 0.4]
        );
        self::assertSame(PriceDiff::BLOCKED, self::rowFor($update, 'com')['status']);
    }

    public function testANonFiniteConvertedPriceIsBlocked(): void
    {
        $diff = PriceDiff::build(
            ['shop' => self::offer('shop', ['register' => 1e10, 'renew' => 30.0, 'transfer' => 30.0], ['register' => 1.0, 'renew' => 20.0, 'transfer' => 20.0])],
            [],
            ['code' => 'XTS', 'rate' => 1e300]
        );
        $row = self::rowFor($diff, 'shop');
        self::assertSame(PriceDiff::BLOCKED, $row['status']);
        self::assertContains('Register price after conversion is zero or not a number', $row['reasons']);
        self::assertIsString(json_encode($diff['rows'], JSON_THROW_ON_ERROR));
    }

    public function testTheSourceNormalisesTheAdapterRowsAndLooksUpMissingCosts(): void
    {
        $adapter = new class {
            /** @var list<array{0: string, 1: int}> */
            public array $lookups = [];

            public function getRetailPricing(): array
            {
                return [
                    ['tld' => 'COM', 'register' => '12.00', 'register_enabled' => 'true', 'renew' => '18.00', 'renew_enabled' => 'True', 'transfer' => '22.00', 'transfer_enabled' => 'false', 'cost_register' => '8.95', 'cost_renew' => '8.95', 'cost_transfer' => '8.95'],
                    ['tld' => 'net', 'register' => '', 'register_enabled' => 'true', 'renew' => 'n/a', 'transfer' => '-1'],
                    ['tld' => 'xxx', 'register' => '50', 'register_enabled' => 'true', 'renew' => '50', 'transfer' => '50'],
                ];
            }

            public function getProductCost(string $tld, int $type): ?string
            {
                $this->lookups[] = [$tld, $type];

                return $type === 19 ? null : '9.00';
            }
        };
        $read = (new PriceSource())->read($adapter, static fn (string $tld): bool => $tld !== 'xxx');
        self::assertTrue($read['ok']);
        $com = $read['rows']['com'];
        self::assertSame(['register' => 12.0, 'renew' => 18.0, 'transfer' => 22.0], $com['retail']);
        self::assertSame(['register' => true, 'renew' => true, 'transfer' => false], $com['enabled']);
        $net = $read['rows']['net'];
        self::assertSame(['register' => null, 'renew' => null, 'transfer' => null], $net['retail']);
        self::assertSame(['register' => 9.0, 'renew' => 9.0, 'transfer' => null], $net['cost']);
        self::assertSame([['net', 10], ['net', 16], ['net', 19]], $adapter->lookups);
        self::assertSame(1, $read['cost_lookups']);
    }

    public function testTheSourceCapsCostLookups(): void
    {
        $adapter = new class {
            public int $calls = 0;

            public function getRetailPricing(): array
            {
                $rows = [];
                foreach (['a', 'b', 'c'] as $tld) {
                    $rows[] = ['tld' => $tld, 'register' => '10', 'renew' => '10', 'transfer' => '10', 'register_enabled' => 'true'];
                }

                return $rows;
            }

            public function getProductCost(string $tld, int $type): ?string
            {
                ++$this->calls;

                return '5';
            }
        };
        $read = (new PriceSource(2))->read($adapter);
        self::assertSame(6, $adapter->calls);
        self::assertSame(['register' => null, 'renew' => null, 'transfer' => null], $read['rows']['c']['cost']);
    }

    public function testTheSourceRefusesAnOldAdapterOrAFailedRead(): void
    {
        $old = new class {
            public function testApi(): array
            {
                return ['ok' => true];
            }
        };
        self::assertSame(['ok' => false, 'error' => 'The Enom registrar adapter 1.0.5 or later is required'], (new PriceSource())->read($old));

        $failing = new class {
            public function getRetailPricing(): array
            {
                throw new \RuntimeException('uid=fixture-user pw=fixture-pass');
            }

            public function getProductCost(string $tld, int $type): ?string
            {
                return null;
            }
        };
        self::assertSame(['ok' => false, 'error' => 'Could not read Enom prices'], (new PriceSource())->read($failing));
    }

    public function testTheCatalogHasOnlyPublicFields(): void
    {
        $rows = PriceCatalog::rows([
            ['tld' => '.com', 'price_registration' => '44.07', 'price_renew' => '66.11', 'price_transfer' => '80.80', 'allow_transfer' => '1', 'updated_at' => '2026-12-03 10:00:00', 'tld_registrar_id' => '7', 'cost' => '8.95'],
            ['tld' => '.ae', 'price_registration' => '99.00', 'price_renew' => '99.00', 'price_transfer' => '0.00', 'allow_transfer' => '0', 'updated_at' => null],
            ['tld' => '.casino', 'price_registration' => '99.00', 'price_renew' => '99.00', 'price_transfer' => '99.00', 'allow_transfer' => '1', 'updated_at' => null],
            ['tld' => '.shop', 'price_registration' => '30.00', 'price_renew' => '30.00', 'price_transfer' => '30.00', 'allow_transfer' => '1', 'updated_at' => null],
            ['tld' => '.free', 'price_registration' => '0.00', 'price_renew' => '10.00', 'price_transfer' => '10.00', 'allow_transfer' => '1', 'updated_at' => null],
        ], 'AED', ['shop']);

        self::assertCount(2, $rows);
        self::assertSame(['tld', 'register', 'renew', 'transfer', 'currency', 'updated_at'], array_keys($rows[0]));
        self::assertSame('.com', $rows[0]['tld']);
        self::assertSame('44.07', $rows[0]['register']);
        self::assertSame('80.80', $rows[0]['transfer']);
        self::assertSame('AED', $rows[0]['currency']);
        self::assertNotNull($rows[0]['updated_at']);
        self::assertSame('.ae', $rows[1]['tld']);
        self::assertNull($rows[1]['transfer']);
        $json = (string) json_encode($rows);
        foreach (['cost', 'registrar', '8.95', 'casino', 'shop', 'free'] as $hidden) {
            self::assertStringNotContainsString($hidden, $json);
        }
    }
}
