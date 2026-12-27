<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/CardFeeBreakEven.php';
require dirname(__DIR__) . '/src/PriceRules.php';
require dirname(__DIR__) . '/src/PriceSource.php';
require dirname(__DIR__) . '/src/PricingMarginCheck.php';

use Box\Mod\Enombalance\PricingMarginCheck;

$failed = 0;

function check(bool $ok, string $label): void
{
    global $failed;
    if (!$ok) {
        $failed++;
    }
    fwrite($ok ? STDOUT : STDERR, ($ok ? 'ok ' : 'FAIL ') . $label . "\n");
}

$currency = ['code' => 'USD', 'rate' => 1.0];
$fees = ['fixed' => 0.36, 'percent' => 3.95];
$billing = [
    ['id' => 1, 'tld' => 'com', 'enom' => true, 'active' => true, 'price' => ['register' => 12.0, 'renew' => 12.0, 'transfer' => 12.0]],
    ['id' => 2, 'tld' => 'org', 'enom' => true, 'active' => true, 'price' => ['register' => 8.5, 'renew' => 12.0, 'transfer' => 12.0]],
    ['id' => 3, 'tld' => 'ae', 'enom' => true, 'active' => true, 'price' => ['register' => 50.0, 'renew' => 50.0, 'transfer' => 50.0]],
    ['id' => 4, 'tld' => 'net', 'enom' => true, 'active' => false, 'price' => ['register' => 1.0, 'renew' => 1.0, 'transfer' => 1.0]],
];
$enom = [
    'com' => ['cost' => ['register' => 8.0, 'renew' => 8.0, 'transfer' => 8.0]],
    'org' => ['cost' => ['register' => 8.0, 'renew' => 8.0, 'transfer' => 8.0]],
    'net' => ['cost' => ['register' => 9.0, 'renew' => 9.0, 'transfer' => null]],
];

$built = PricingMarginCheck::build($billing, $enom, $currency, $fees);
check($built['summary']['ok'] === 1 && $built['summary']['below'] === 1, 'margin summary counts ok and below');
check($built['rows'][0]['tld'] === 'org' && $built['rows'][0]['status'] === 'below', 'below rows sort first');
check($built['rows'][0]['fields']['register']['status'] === 'below', 'org register below break-even');
check(!in_array('ae', array_column($built['rows'], 'tld'), true), '.ae family excluded from margin rows');
check(count($built['rows']) === 2, 'inactive net excluded; com and org only');

$nominal = PricingMarginCheck::build(
    [['id' => 5, 'tld' => 'biz', 'enom' => true, 'active' => true, 'price' => ['register' => 5.0, 'renew' => 5.0, 'transfer' => 5.0]]],
    [],
    $currency,
    $fees
);
check($nominal['summary']['no_cost'] === 1, 'missing Enom cost is no_cost');

$mixed = PricingMarginCheck::build(
    [['id' => 6, 'tld' => 'info', 'enom' => true, 'active' => true, 'price' => ['register' => 5.0, 'renew' => 20.0, 'transfer' => 20.0]]],
    ['info' => ['cost' => ['register' => 8.0, 'renew' => 8.0, 'transfer' => null]]],
    $currency,
    $fees
);
check($mixed['rows'][0]['status'] === 'below' && $mixed['summary']['below'] === 1 && $mixed['summary']['no_cost'] === 0, 'below wins over no_cost on the same row');
check($mixed['rows'][0]['fields']['transfer']['status'] === 'no_cost', 'transfer field still shows no_cost');

$aed = PricingMarginCheck::build(
    [['id' => 7, 'tld' => 'co', 'enom' => true, 'active' => true, 'price' => ['register' => 36.73, 'renew' => 36.73, 'transfer' => 36.73]]],
    ['co' => ['cost' => ['register' => 9.0, 'renew' => 9.0, 'transfer' => 9.0]]],
    ['code' => 'AED', 'rate' => 3.6725],
    $fees
);
check($aed['rows'][0]['status'] === 'ok' && $aed['rows'][0]['fields']['register']['sell_usd'] === 10.0, 'non-USD selling price converted with the rate');
$norate = PricingMarginCheck::build(
    [['id' => 8, 'tld' => 'co', 'enom' => true, 'active' => true, 'price' => ['register' => 99.0, 'renew' => 99.0, 'transfer' => 99.0]]],
    ['co' => ['cost' => ['register' => 9.0, 'renew' => 9.0, 'transfer' => 9.0]]],
    ['code' => 'AED', 'rate' => 0.0],
    $fees
);
check($norate['rows'][0]['status'] === 'no_cost', 'non-USD without a usable rate is never ok');

if ($failed > 0) {
    fwrite(STDERR, "$failed failed\n");
    exit(1);
}
echo "margin-check tests passed\n";