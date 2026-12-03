<?php

declare(strict_types=1);

/**
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance\Api;

class Guest extends \FOSSBilling\Api\AbstractApi
{
    /**
     * Active, sellable TLDs with their prices in the default currency. No cost and no
     * registrar. Cached for ten minutes. The core api_guest rate limit applies.
     *
     * @return list<array{tld: string, register: string, renew: string, transfer: string|null, currency: string, updated_at: string|null}>
     */
    public function catalog(): array
    {
        return $this->getService()->catalog();
    }
}
