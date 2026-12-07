<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Page;

/**
 * What publishing a page would change (decision 0395): its changes from
 * the published state to the draft. published says whether visitors see
 * the page yet, draft whether it has one; without either nothing differs.
 */
final readonly class PageChanges
{
    /**
     * @param list<PageChange> $changes
     */
    public function __construct(
        public bool $published,
        public bool $draft,
        public array $changes,
    ) {}
}
