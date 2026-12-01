<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Theme;

use Frootbox\Core\Action\ActionExecuted;

/**
 * After an action the fonts of extensions are read again, it may have
 * imported or removed one (decision 0375).
 */
final readonly class ForgetExtensionFonts
{
    public function __construct(private ExtensionFonts $fonts) {}

    public function __invoke(ActionExecuted $event): void
    {
        $this->fonts->forget();
    }
}
