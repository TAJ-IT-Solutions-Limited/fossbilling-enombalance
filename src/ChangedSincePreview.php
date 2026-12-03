<?php

declare(strict_types=1);

/**
 * A TLD row no longer matches the values its preview was built from.
 *
 * Copyright 2026 TAJHOST (https://tajhost.com)
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Enombalance;

final class ChangedSincePreview extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Changed since the preview. Run Preview again.');
    }
}
