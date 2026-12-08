<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Field;

use Frootbox\Core\Theme\TextSize;

/**
 * A field type editors may give text sizes of the theme (decisions 0397
 * and 0399): rich text per paragraph, plain text for the whole field.
 */
interface HasTextSizes extends FieldType
{
    /**
     * The sizes the field offers, by name in their order.
     *
     * @return array<string, TextSize>
     */
    public function textSizes(Field $field): array;
}
