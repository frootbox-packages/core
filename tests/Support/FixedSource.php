<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Support;

use Frootbox\Core\Extension\Source\ExtensionSource;

/**
 * A source without packages whose fingerprint a test sets, as after
 * composer update.
 */
final class FixedSource implements ExtensionSource
{
    public function __construct(public string $fingerprint) {}

    public function packages(): array
    {
        return [];
    }

    public function fingerprint(): string
    {
        return $this->fingerprint;
    }
}
