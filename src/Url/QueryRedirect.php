<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Url;

/**
 * Redirects of old addresses that differ only in their query, e.g. the
 * product links of an old shop on the page of the catalog (decision
 * 0372). Redirects of the backend only know paths:
 *
 *     $registry->add(QueryRedirect::class, new QueryRedirect(OldShopLinks::class));
 *
 * The class is loaded from the container for a request with a query.
 */
final readonly class QueryRedirect
{
    /**
     * @param class-string<QueryRedirectSource> $source
     */
    public function __construct(
        public string $source,
    ) {}
}
