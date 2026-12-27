<?php

declare(strict_types=1);

namespace Box\Mod\Enombalance;

/**
 * Read-only margin check: FOSSBilling selling prices vs Enom cost and card-fee break-even.
 */
final class PricingMarginCheck
{
    /**
     * @param list<array{id: int, tld: string, enom: bool, active: bool, price: array<string, float>}> $billing
     * @param array<string, array<string, mixed>> $enom
     * @param array{code: string, rate: float} $currency
     * @param array{fixed: float, percent: float} $fees
     * @return array{rows: list<array<string, mixed>>, summary: array{ok: int, below: int, no_cost: int}}
     */
    public static function build(array $billing, array $enom, array $currency, array $fees): array
    {
        $rows = [];
        $summary = ['ok' => 0, 'below' => 0, 'no_cost' => 0];
        foreach ($billing as $tld) {
            if (!$tld['active'] || !$tld['enom']) {
                continue;
            }
            $name = PriceRules::normalize((string) $tld['tld']);
            if (PriceRules::isAeFamily($name)) {
                continue;
            }
            $offer = $enom[$name] ?? null;
            $fields = [];
            $rank = 0;
            foreach (PriceSource::FIELDS as $field) {
                $sell = round((float) $tld['price'][$field], 2);
                $sellUsd = self::toUsd($sell, $currency);
                $cost = is_array($offer) ? ($offer['cost'][$field] ?? null) : null;
                $breakEven = null;
                $status = 'ok';
                if ($cost === null || $sellUsd === null || !is_float($cost) && !is_int($cost)) {
                    // Never ok without a cost or a usable rate.
                    $status = 'no_cost';
                    $rank = max($rank, 1);
                } else {
                    $breakEven = CardFeeBreakEven::breakEvenUsd((float) $cost, $fees['fixed'], $fees['percent']);
                    if ($sellUsd < $breakEven) {
                        $status = 'below';
                        // A loss outranks a missing cost, so it is never hidden.
                        $rank = max($rank, 2);
                    }
                }
                $fields[$field] = [
                    'sell' => $sell,
                    'sell_usd' => $sellUsd,
                    'cost' => $cost === null ? null : round((float) $cost, 2),
                    'break_even' => $breakEven,
                    'status' => $status,
                ];
            }
            $rowStatus = match ($rank) {
                2 => 'below',
                1 => 'no_cost',
                default => 'ok',
            };
            ++$summary[$rowStatus];
            $rows[] = ['tld' => $name, 'status' => $rowStatus, 'fields' => $fields];
        }
        usort($rows, static function (array $a, array $b): int {
            $order = ['below' => 0, 'no_cost' => 1, 'ok' => 2];

            return [$order[$a['status']] ?? 9, $a['tld']] <=> [$order[$b['status']] ?? 9, $b['tld']];
        });

        return ['rows' => $rows, 'summary' => $summary];
    }

    /**
     * @param array{code: string, rate: float} $currency
     */
    public static function toUsd(float $amount, array $currency): ?float
    {
        if (strtoupper((string) $currency['code']) === 'USD') {
            return round($amount, 2);
        }
        $rate = (float) $currency['rate'];
        if (!is_finite($rate) || $rate <= 0.0) {
            return null;
        }

        return round($amount / $rate, 2);
    }
}