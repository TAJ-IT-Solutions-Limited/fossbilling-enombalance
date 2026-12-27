<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/PriceRules.php';
require dirname(__DIR__) . '/src/PriceSource.php';
require dirname(__DIR__) . '/src/CardFeeBreakEven.php';
require dirname(__DIR__) . '/src/FreeTlds.php';

use Box\Mod\Enombalance\CardFeeBreakEven;
use Box\Mod\Enombalance\FreeTlds;

$failed = 0;

function check(bool $ok, string $label): void
{
    global $failed;
    if (!$ok) {
        $failed++;
    }
    fwrite($ok ? STDOUT : STDERR, ($ok ? 'ok ' : 'FAIL ') . $label . "\n");
}

$cost = 10.0;
$formula = ceil((($cost + 0.36) / (1 - 0.0395)) * 100) / 100;
$shared = CardFeeBreakEven::breakEvenUsd($cost, CardFeeBreakEven::DEFAULT_FIXED_USD, CardFeeBreakEven::DEFAULT_PERCENT);
check($formula === $shared, 'defaults equal (cost + 0.36) / (1 - 0.0395) rounded up to the cent');
foreach ([0.0, 0.01, 7.99, 8.88, 12.5, 49.99, 199.99] as $c) {
    $f = ceil((($c + 0.36) / (1 - 0.0395)) * 100) / 100;
    check(CardFeeBreakEven::breakEvenUsd($c, 0.36, 3.95) === $f, 'formula matches for cost ' . $c);
}
check($shared === 10.79, 'break-even rounds up to the cent (cost 10)');

check(CardFeeBreakEven::parseFixed('0.36') === 0.36, 'parse fixed default range');
check(CardFeeBreakEven::parseFixed('5') === 5.0, 'parse fixed max');
check(CardFeeBreakEven::parseFixed('5.01') === null, 'parse fixed rejects above 5');
check(CardFeeBreakEven::parsePercent('3.95') === 3.95, 'parse percent default');
check(CardFeeBreakEven::parsePercent('15') === 15.0, 'parse percent max');
check(CardFeeBreakEven::parsePercent('15.1') === null, 'parse percent rejects above 15');

$reason = CardFeeBreakEven::belowReason('renew', 8.5, 8.0, 0.36, 3.95);
check($reason === 'Below break-even: renew 8.50 < 8.71 (cost 8.00)', 'below reason text format');

$cap = 20.0;
$rows = [
    'cheap' => [
        'tld' => 'cheap',
        'retail' => ['register' => 5.0, 'renew' => 5.0, 'transfer' => 5.0],
        'cost' => ['register' => 8.0, 'renew' => 9.0, 'transfer' => 19.0],
        'enabled' => ['register' => true, 'renew' => true, 'transfer' => true],
        'min_years' => 1,
        'premium' => false,
    ],
    'over' => [
        'tld' => 'over',
        'retail' => ['register' => 5.0, 'renew' => 5.0, 'transfer' => 5.0],
        'cost' => ['register' => 20.01, 'renew' => 1.0, 'transfer' => 1.0],
        'enabled' => ['register' => true, 'renew' => true, 'transfer' => true],
        'min_years' => 1,
        'premium' => false,
    ],
];
$select = FreeTlds::select($rows, 20.0, []);
check($select['above_cap'] === 1 && !in_array('over', $select['tlds'], true), 'free TLD cap uses Enom cost above cap, not selling price or break-even');

if ($failed > 0) {
    fwrite(STDERR, "$failed failed\n");
    exit(1);
}
echo "break-even tests passed\n";