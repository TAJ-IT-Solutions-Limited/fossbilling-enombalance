<?php

declare(strict_types=1);

/**
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance\Controller;

class Admin implements \FOSSBilling\InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function fetchNavigation(): array
    {
        return [
            'subpages' => [
                [
                    'location' => 'extensions',
                    'index' => 3000,
                    'label' => __trans('Enom Tools'),
                    'uri' => $this->di['url']->adminLink('enombalance'),
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(\Box_App &$app): void
    {
        $app->get('/enombalance', 'get_index', [], static::class);
        $app->get('/enombalance/pricing', 'get_pricing', [], static::class);
    }

    public function get_index(\Box_App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_enombalance_settings');
    }

    /**
     * The preview runs only when the admin asks for it, because it reads every Enom price.
     */
    public function get_pricing(\Box_App $app): string
    {
        $this->di['is_admin_logged'];
        $service = $this->di['mod_service']('enombalance');
        $preview = null;
        if ($this->di['request']->query->get('preview') === '1') {
            $preview = $service->pricingPreview();
        }

        return $app->render('mod_enombalance_pricing', [
            'preview' => $preview,
            'margin_check' => $service->pricingMarginCheck(),
            'audit' => $service->pricingAudit(),
            'pricing_settings' => $service->pricingSettings(),
            'free_tld_settings' => $service->freeTldSettings(),
            'free_tld_run' => $service->latestFreeTldRun(),
            'free_tld_automatic' => [
                'restricted' => \Box\Mod\Enombalance\FreeTlds::dotted(\Box\Mod\Enombalance\FreeTlds::RESTRICTED),
                'reputation' => \Box\Mod\Enombalance\FreeTlds::dotted(\Box\Mod\Enombalance\FreeTlds::REPUTATION),
            ],
        ]);
    }
}
