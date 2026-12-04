<?php

declare(strict_types=1);

namespace Box\Mod\Enombalance;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

/**
 * The widget template rendered with strict_variables on, as in the FOSSBilling 0.8.9 sample config,
 * for every card the service can return.
 */
final class CardShapeTest extends TestCase
{
    private static function render(array $card): string
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__) . '/src/templates/admin/widgets'), ['strict_variables' => true, 'autoescape' => 'html', 'cache' => false]);
        $twig->addFilter(new TwigFilter('url', static fn (string $path): string => '/admin/' . $path));
        $admin = new class ($card) {
            public function __construct(private array $card)
            {
            }

            public function enombalance_card(): array
            {
                return $this->card;
            }
        };

        return $twig->render('mod_enombalance_balance.html.twig', ['admin' => $admin]);
    }

    private static function at(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-04 09:15:00');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: ?float, 2: list<string>, 3: list<string>}>
     */
    public static function cards(): array
    {
        return [
            'ok' => [['ok' => true, 'balance' => '42.5'], null, ['alert-info', 'Enom balance: $42.50 (updated 09:15)'], ['badge', 'Available']],
            'ok with available balance' => [['ok' => true, 'balance' => '1,500.00', 'available_balance' => '1,200.00'], 1000.0, ['alert-info', '$1,500.00', 'Available for purchases: $1,200.00'], ['badge']],
            'low' => [['ok' => true, 'balance' => '1,500.00'], 2000.0, ['alert-danger', 'Low balance'], []],
            'error with detail' => [['ok' => false, 'error' => 'uid=secret&pw=secret timeout'], 10.0, ['alert-warning', 'Could not read Enom balance', 'uid=[redacted]'], ['secret', 'badge']],
            'error without detail' => [['ok' => true], 10.0, ['alert-warning', 'Could not read Enom balance'], ['badge']],
        ];
    }

    #[DataProvider('cards')]
    public function testEveryCardRendersUnderStrictVariables(array $result, ?float $threshold, array $present, array $absent): void
    {
        $card = BalanceCard::present(BalanceCard::reading($result, self::at()), 'en', $threshold);
        self::assertSame(BalanceCard::KEYS, array_keys($card), 'every card has the same keys');

        $html = self::render($card);
        foreach ($present as $text) {
            self::assertStringContainsString($text, $html);
        }
        foreach ($absent as $text) {
            self::assertStringNotContainsString($text, $html);
        }
    }

    public function testRefreshInProgressRendersWithAndWithoutACachedCard(): void
    {
        $cached = BalanceCard::present(BalanceCard::reading(['ok' => true, 'balance' => '10'], self::at()), 'ar', null);
        foreach ([RefreshLock::inProgress($cached, 'ar'), RefreshLock::inProgress(null, 'ar')] as $card) {
            self::assertSame(BalanceCard::KEYS, array_keys($card));
            self::assertTrue($card['refresh_in_progress']);
            self::assertSame('جارٍ التحديث', $card['refresh_message']);
            self::assertStringContainsString('dir="rtl"', self::render($card));
        }
    }

    public function testArabicCardIsRightToLeft(): void
    {
        $html = self::render(BalanceCard::present(BalanceCard::reading(['ok' => true, 'balance' => '3', 'available_balance' => '2'], self::at()), 'ar_SA', 10.0));
        self::assertStringContainsString('lang="ar" dir="rtl"', $html);
        self::assertStringContainsString('الرصيد منخفض', $html);
        self::assertStringContainsString('المتاح للشراء: $2.00', $html);
    }
}
