<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Url;

use Frootbox\Core\Extension\Registry;
use Psr\Container\ContainerInterface;

/**
 * Asks the sources of the extensions for the new address of a request
 * with a query (decision 0372); the first answer counts.
 */
final readonly class QueryRedirects
{
    public function __construct(
        private Registry $registry,
        private ContainerInterface $container,
    ) {}

    /**
     * @param array<array-key, mixed> $query
     */
    public function location(string $path, array $query): ?string
    {
        if ([] === $query) {
            return null;
        }

        foreach ($this->registry->items(QueryRedirect::class) as $item) {
            $source = $this->container->get($item->source);

            if (!$source instanceof QueryRedirectSource) {
                continue;
            }

            $location = $source->location($path, $query);

            // Only addresses of this website, never a redirect to another host.
            if (null !== $location && str_starts_with($location, '/') && !str_starts_with($location, '//')) {
                return $location;
            }
        }

        return null;
    }
}
