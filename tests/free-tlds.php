<?php

declare(strict_types=1);

/**
 * Free-with-hosting TLDs are chosen from Enom's one-year reseller cost, not the selling price.
 *
 * php tests/free-tlds.php
 */

require dirname(__DIR__) . '/src/PriceRules.php';
require dirname(__DIR__) . '/src/PriceSource.php';
require dirname(__DIR__) . '/src/FreeTlds.php';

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

function offer(string $tld, ?float $register, ?float $renew, ?float $transfer, float $retail = 99.0, array $extra = []): array
{
    return array_merge([
        'tld' => $tld,
        'retail' => ['register' => $retail, 'renew' => $retail, 'transfer' => $retail],
        'cost' => ['register' => $register, 'renew' => $renew, 'transfer' => $transfer],
        'enabled' => ['register' => true, 'renew' => true, 'transfer' => true],
        'min_years' => 1,
        'premium' => false,
    ], $extra);
}

$cap = FreeTlds::select([
    'cheap' => offer('cheap', 8.0, 9.0, 20.0, 80.0),
    'retail-cheap' => offer('retail-cheap', 50.0, 4.0, 4.0, 4.0),
    'edge' => offer('edge', 20.0, 20.0, 20.0),
    'over' => offer('over', 20.01, 1.0, 1.0),
    'missing' => offer('missing', 1.0, null, 1.0),
    'zero' => offer('zero', 0.0, 1.0, 1.0),
    'xxx' => offer('xxx', 1.0, 1.0, 1.0),
    'de' => offer('de', 5.0, 5.0, 5.0),
    'nl' => offer('nl', 5.0, 5.0, 5.0),
    'es' => offer('es', 5.0, 5.0, 5.0),
    'comes' => offer('com.es', 5.0, 5.0, 5.0),
    'com' => offer('com', 5.0, 5.0, 5.0),
    'uk' => offer('co.uk', 5.0, 5.0, 5.0),
    'net' => offer('net', 5.0, 5.0, 5.0),
    'org' => offer('org', 5.0, 5.0, 5.0),
    'ca' => offer('ca', 5.0, 5.0, 5.0),
    'au' => offer('au', 5.0, 5.0, 5.0),
    'comau' => offer('com.au', 5.0, 5.0, 5.0),
    'netau' => offer('net.au', 5.0, 5.0, 5.0),
    'orgau' => offer('org.au', 5.0, 5.0, 5.0),
    'us' => offer('us', 5.0, 5.0, 5.0),
    'eu' => offer('eu', 5.0, 5.0, 5.0),
    'fr' => offer('fr', 5.0, 5.0, 5.0),
    'it' => offer('it', 5.0, 5.0, 5.0),
    'cn' => offer('cn', 5.0, 5.0, 5.0),
    'comcn' => offer('com.cn', 5.0, 5.0, 5.0),
    'netcn' => offer('net.cn', 5.0, 5.0, 5.0),
    'orgcn' => offer('org.cn', 5.0, 5.0, 5.0),
    'zip' => offer('zip', 5.0, 5.0, 5.0),
    'mov' => offer('mov', 5.0, 5.0, 5.0),
    'ae' => offer('co.ae', 1.0, 1.0, 1.0),
    'shop' => offer('shop', 1.0, 1.0, 1.0),
    'premium' => offer('premium', 1.0, 1.0, 1.0, 99.0, ['premium' => true]),
    'two-year' => offer('two', 1.0, 1.0, 1.0, 99.0, ['min_years' => 2]),
    'closed' => offer('closed', 1.0, 1.0, 1.0, 99.0, ['enabled' => ['register' => false, 'renew' => true, 'transfer' => true]]),
], 20.0, ['shop']);

$kept = ['.cheap', '.co.uk', '.com', '.de', '.edge', '.net', '.org'];
sort($kept);
check($cap['tlds'] === $kept, 'open TLDs under the cap stay eligible, including .com .de and .co.uk');
check(!in_array('.retail-cheap', $cap['tlds'], true), 'a low selling price does not make a high cost eligible');
check($cap['above_cap'] === 2 && $cap['missing_cost'] === 2, 'a cost over the cap, a missing cost and a zero cost are not free');
check($cap['excluded'] === 3 && $cap['premium'] === 1 && $cap['min_years'] === 1 && $cap['not_offered'] === 1, 'sensitive, admin, .ae, premium, multi-year and closed TLDs are counted out');
$examples = ['.au', '.ca', '.cn', '.com.au', '.com.cn', '.com.es', '.es', '.eu', '.fr', '.it', '.net.au', '.net.cn', '.nl', '.org.au', '.org.cn', '.us'];
foreach ($examples as $tld) {
    check(in_array($tld, $cap['restricted_tlds'], true), $tld . ' is left out for residency');
}
check(in_array('.zip', $cap['reputation_tlds'], true) && in_array('.mov', $cap['reputation_tlds'], true), '.zip and .mov are left out for reputation');
$withIo = FreeTlds::select([
    'io' => offer('io', 5.0, 5.0, 5.0),
    'de' => offer('de', 5.0, 5.0, 5.0),
], 20.0, [], ['io']);
check($withIo['tlds'] === ['.de'] && $withIo['restricted_tlds'] === ['.io'], 'Enom extended attributes drop .io and leave .de');
check(FreeTlds::policyBlock('de', []) === null && FreeTlds::automatic('de') === null && FreeTlds::automatic('xxx') === null && FreeTlds::policyBlock('xxx', []) !== null, '.de is not a built-in residency TLD and a sensitive TLD still is');
check(FreeTlds::parseCap('20.00') === 20.0 && FreeTlds::parseCap('0') === null && FreeTlds::parseCap('200.01') === null, 'the cap is a USD amount from 0.01 to 200');
check(FreeTlds::parseProductIds('4, 2, 3, 2') === [4, 2, 3] && FreeTlds::parseProductIds('2, gold') === null, 'product ids are positive numbers');

$kept = [
    'quota' => '10GB',
    'free_tlds' => ['.net', '.shop'],
    'free_domain' => true,
    'free_transfer' => '1',
    'free_domain_periods' => ['1Y', '2Y'],
];

final class FreeDb
{
    /** @var array<int, array<string, mixed>> */
    public array $products = [];
    public int $updates = 0;
    public bool $transactions = true;

    public function transaction(callable $callback): mixed
    {
        if (!$this->transactions) {
            throw new RuntimeException('no transaction support');
        }
        $snapshot = $this->products;
        try {
            return $callback();
        } catch (Throwable $e) {
            $this->products = $snapshot;
            throw $e;
        }
    }

    public function getRow(string $sql, array $params = []): array
    {
        if (!str_contains($sql, 'FOR UPDATE') || !str_contains($sql, 'FROM product')) {
            throw new RuntimeException('product read without a row lock');
        }
        $id = (int) ($params[':id'] ?? 0);

        return $this->products[$id] ?? [];
    }

    public function exec(string $sql, array $params = []): void
    {
        if (!str_starts_with($sql, 'UPDATE product SET config')) {
            throw new RuntimeException('unexpected statement');
        }
        if (($params[':type'] ?? '') !== 'hosting') {
            throw new RuntimeException('update was not limited to hosting');
        }
        $id = (int) $params[':id'];
        if (($this->products[$id]['type'] ?? '') !== 'hosting') {
            throw new RuntimeException('a non-hosting row was updated');
        }
        $this->products[$id]['config'] = $params[':config'];
        ++$this->updates;
    }
}

$db = new FreeDb();
$db->products[2] = ['id' => 2, 'title' => 'Silver', 'type' => 'hosting', 'config' => json_encode($kept, JSON_THROW_ON_ERROR)];
$db->products[3] = ['id' => 3, 'title' => 'Gold', 'type' => 'hosting', 'config' => json_encode(['quota' => '20GB', 'free_tlds' => ['.cheap', '.de', '.edge'], 'free_domain' => '1', 'free_transfer' => '1', 'free_domain_periods' => ['1Y']], JSON_THROW_ON_ERROR)];
$db->products[9] = ['id' => 9, 'title' => 'Domain', 'type' => 'domain', 'config' => json_encode(['tld' => '.com'], JSON_THROW_ON_ERROR)];
$domainConfig = $db->products[9]['config'];

$refused = FreeTlds::writeProducts($db, [2, 9], ['.cheap']);
check($refused['ok'] === false && str_contains($refused['error'], 'not a hosting product') && $db->updates === 0, 'a non-hosting product refuses the whole write');
check($db->products[2]['config'] === json_encode($kept, JSON_THROW_ON_ERROR) && $db->products[9]['config'] === $domainConfig, 'a refused write leaves every config untouched');

$written = FreeTlds::writeProducts($db, [2, 3], ['.cheap', '.de', '.edge']);
check($written['ok'] === true && $written['added'] === ['.cheap', '.de', '.edge'] && $written['removed'] === ['.net', '.shop'], 'added and removed are the change from the previous lists');
check($written['products'][0]['updated'] === true && $written['products'][1]['updated'] === false && $db->updates === 1, 'an already matching product is not written again');
$silver = json_decode($db->products[2]['config'], true);
check($silver['quota'] === '10GB' && $silver['free_tlds'] === ['.cheap', '.de', '.edge'] && $silver['free_domain'] === '1' && $silver['free_transfer'] === '1' && $silver['free_domain_periods'] === ['1Y'], 'only the free-domain keys change, stored as the string 1');

$again = FreeTlds::writeProducts($db, [2, 3], ['.cheap', '.de', '.edge']);
check($again['ok'] === true && $again['added'] === [] && $again['removed'] === [] && $db->updates === 1, 'a second run with the same list writes nothing');

$missing = FreeTlds::writeProducts($db, [2, 8], ['.cheap']);
check($missing['ok'] === false && str_contains($missing['error'], 'was not found') && $db->updates === 1, 'a missing product refuses the write');

$db->products[4] = ['id' => 4, 'title' => 'Platinum', 'type' => 'hosting', 'config' => '[]'];
$bad = FreeTlds::writeProducts($db, [4], ['.cheap']);
check($bad['ok'] === false && str_contains($bad['error'], 'not a JSON object') && $db->products[4]['config'] === '[]', 'a JSON array config is refused');

function hostingProduct(int $id, string $title, array $tlds, string $status = 'enabled', string $type = 'hosting', int $active = 1, int $hidden = 0): array
{
    return [
        'id' => $id,
        'title' => $title,
        'type' => $type,
        'status' => $status,
        'active' => $active,
        'hidden' => $hidden,
        'is_addon' => 0,
        'config' => json_encode([
            'quota' => '10GB',
            'free_tlds' => $tlds,
            'free_domain' => '1',
            'free_transfer' => '1',
            'free_domain_periods' => ['1Y'],
        ], JSON_THROW_ON_ERROR),
    ];
}

$ranAt = '2026-12-06 16:00:00';
$public = FreeTlds::publication(true, $ranAt, [
    hostingProduct(2, 'Silver', ['.net', '.com']),
    hostingProduct(3, 'Gold', ['.org', '.com']),
    hostingProduct(4, 'Platinum plan', ['.net']),
    hostingProduct(1, 'Domains registration and transfer', ['.com'], 'enabled', 'domain'),
    hostingProduct(8, 'Old Silver', ['.com'], 'disabled'),
    hostingProduct(7, 'Hidden', ['.com'], 'enabled', 'hosting', 1, 1),
]);
check($public['updated_at'] === FreeTlds::utc($ranAt) && str_ends_with((string) $public['updated_at'], 'Z'), 'updated_at is UTC ISO 8601');
check($public['tlds'] === ['.com', '.net', '.org'], 'tlds is the sorted union with a leading dot');
check(count($public['products']) === 3 && $public['products'][0]['title'] === 'Silver' && $public['products'][0]['free_transfer'] === true && $public['products'][0]['period'] === '1Y', 'three enabled hosting products are listed');
check($public['products'][0]['free_tlds'] === ['.com', '.net'], 'each product list is normalised and sorted');
$off = FreeTlds::publication(false, $ranAt, [hostingProduct(2, 'Silver', ['.com'])]);
$never = FreeTlds::publication(true, null, [hostingProduct(2, 'Silver', ['.com'])]);
check($off === ['updated_at' => null, 'tlds' => [], 'products' => []] && $never === $off, 'the switch off, or no successful run, is an empty list');
$encoded = json_encode($public, JSON_THROW_ON_ERROR);
$forbidden = ['cost', 'cap', 'price', 'register', 'renew', 'exclude', 'reason', 'enom', 'premium', 'reseller'];
$leaked = array_filter($forbidden, static fn (string $word): bool => preg_match('/"' . $word . '"/i', $encoded) === 1);
check($leaked === [], 'the public JSON has no cost, cap, price or Enom keys: ' . implode(', ', $leaked));

if ($failed > 0) {
    fwrite(STDERR, "$failed failed\n");
    exit(1);
}
echo "all passed\n";
