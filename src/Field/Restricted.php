<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Field;

/**
 * A field type whose values only people with a permission of its own may
 * change, e.g. raw HTML that runs for every visitor (decision 0403).
 * Before a page is saved, the core compares the values of such fields
 * with the state before and refuses a change without the permission,
 * whatever action brought it. Moving the block and changing other
 * fields stay open to everyone who may edit the page.
 */
interface Restricted extends FieldType
{
    /**
     * The permission a change of a value needs, e.g. "html.edit".
     */
    public function permission(): string;

    /**
     * What the permission allows, for the list of permissions a role can grant.
     */
    public function permissionDescription(): string;
}
