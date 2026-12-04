<?php

declare(strict_types=1);

/**
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance;

final class RefreshLock
{
    public static function key(?int $staffId): string
    {
        return $staffId === null || $staffId < 1 ? 'enombalance.refresh' : 'enombalance.refresh.' . $staffId;
    }

    /**
     * @param array<string, mixed>|null $card the cached card in the reader's language, if there is one
     * @return array<string, mixed>
     */
    public static function inProgress(?array $card, string $locale = 'en'): array
    {
        $card ??= BalanceCard::present(['ok' => false, 'amount' => null, 'available' => null, 'error' => '', 'at' => ''], $locale, null);
        $card['refresh_in_progress'] = true;
        $card['refresh_message'] = ($card['locale'] ?? 'en') === 'ar' ? 'جارٍ التحديث' : 'Refresh in progress';

        return $card;
    }
}
