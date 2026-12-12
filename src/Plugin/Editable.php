<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Plugin;

/**
 * A plugin whose objects editors create, change and publish right at
 * its block on the website, without the backend (decision 0412). The
 * editor bar offers "New …" at the block and a tab with the entries of
 * the space in the block panel; the forms are the screens of the
 * backend in a dialog.
 *
 * The actions follow the convention of decision 0241, by the type of
 * the objects: "<type>.create", "<type>.publish" with {ids},
 * "<type>.unpublish", "<type>.discard" and "<type>.delete" with {id}.
 * The bar offers only what the catalog knows and the person may do.
 */
interface Editable extends Plugin
{
    public function editing(): Editing;

    /**
     * The objects of a space for the panel, drafts included, the ones
     * to look at first at the top. A plugin with thousands of objects
     * returns the newest ones only.
     *
     * @param string $language The language of the titles
     *
     * @return list<PluginEntry>
     */
    public function entries(string $space, string $language): array;
}
