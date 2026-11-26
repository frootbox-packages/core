<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Url;

/**
 * Finds the new address of an old one with a query (decision 0372).
 */
interface QueryRedirectSource
{
    /**
     * The new address (path with or without query), or null when the
     * request is no old address of this source. Asked for every GET with
     * a query before the page cache, so it answers fast, e.g. from the
     * keys of the query alone.
     *
     * @param array<array-key, mixed> $query
     */
    public function location(string $path, array $query): ?string;
}
