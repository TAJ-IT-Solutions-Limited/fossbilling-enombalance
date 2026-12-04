<?php

declare(strict_types=1);

namespace Box\Mod\Enombalance;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The low decision compares numbers before any formatting. Enom sends amounts as text,
 * often with thousands separators.
 */
final class ThresholdTest extends TestCase
{
    /**
     * @return list<array{0: string, 1: float, 2: bool}>
     */
    public static function amounts(): array
    {
        $cases = [];
        foreach (['999.99' => 999.99, '1,000.00' => 1000.0, '1,500.00' => 1500.0, '10,000.00' => 10000.0, '1500' => 1500.0] as $text => $amount) {
            foreach ([$amount + 0.01, $amount, $amount - 0.01] as $threshold) {
                $cases["$text vs " . number_format($threshold, 2, '.', '')] = [(string) $text, round($threshold, 2), $amount < round($threshold, 2)];
            }
        }

        return $cases;
    }

    #[DataProvider('amounts')]
    public function testLowWhenTheAmountIsBelowTheThreshold(string $balance, float $threshold, bool $low): void
    {
        $now = new \DateTimeImmutable('2026-12-04 09:15:00');
        $reading = BalanceCard::reading(['ok' => true, 'balance' => $balance], $now);
        $card = BalanceCard::present($reading, 'en', $threshold);

        self::assertTrue($reading['ok']);
        self::assertSame($low, $card['low']);
        self::assertSame($low ? 'low' : 'ok', $card['state']);
        self::assertSame($low, BalanceCard::shouldAlert($threshold, $reading, null, $now));
    }

    public function testThresholdMustBeAFiniteNumberAboveZero(): void
    {
        foreach (['', '0', '-5', 'abc', '1e999', 'INF', 'NAN', '1e3', null, [], INF, NAN] as $raw) {
            self::assertNull(BalanceCard::threshold($raw), var_export($raw, true));
        }
        self::assertSame(1500.0, BalanceCard::threshold('1,500.00'));
        self::assertSame(2000.0, BalanceCard::threshold('2000'));
        self::assertSame(0.5, BalanceCard::threshold(0.5));
    }

    public function testNonFiniteOrMalformedBalanceIsAnErrorAndNeverLow(): void
    {
        $now = new \DateTimeImmutable('2026-12-04 09:15:00');
        foreach (['1e999', 'INF', '1,50,000', '1.500,00', '$', ''] as $balance) {
            $reading = BalanceCard::reading(['ok' => true, 'balance' => $balance], $now);
            self::assertFalse($reading['ok'], $balance);
            self::assertFalse(BalanceCard::shouldAlert(10.0, $reading, null, $now), $balance);
            self::assertSame('error', BalanceCard::present($reading, 'en', 10.0)['state'], $balance);
        }
    }

    public function testTheAlertNamesTheAmountAndThresholdInBothLanguages(): void
    {
        $reading = BalanceCard::reading(['ok' => true, 'balance' => '1,500.00'], new \DateTimeImmutable('2026-12-04 09:15:00'));
        $text = BalanceCard::alertText($reading, 2000.0);

        self::assertStringContainsString('Low Enom balance', $text['subject']);
        self::assertStringContainsString('رصيد Enom منخفض', $text['subject']);
        self::assertStringContainsString('$1,500.00, below the threshold of $2,000.00', $text['body']);
        self::assertStringContainsString('أقل من الحد $2,000.00', $text['body']);
    }
}
