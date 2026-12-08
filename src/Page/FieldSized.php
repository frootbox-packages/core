<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Page;

/**
 * The text size of a field after page.size-field (decision 0399).
 */
final readonly class FieldSized
{
    public function __construct(
        public string $id,
        public string $language,
        public ?string $block,
        public string $path,
        public ?string $size,
        /** The class of the size, e.g. "text-size-large", null for the normal size */
        public ?string $class,
        /** The entry in the action log, null inside another action or without change */
        public ?int $entry,
    ) {}
}
