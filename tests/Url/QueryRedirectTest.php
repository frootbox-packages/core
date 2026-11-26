<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Url;

use Frootbox\Core\Extension\Registry;
use Frootbox\Core\Page\PageHandler;
use Frootbox\Core\Tests\Support\NotesTestCase;
use Frootbox\Core\Url\QueryRedirect;
use Frootbox\Core\Url\QueryRedirects;
use Frootbox\Core\Url\QueryRedirectSource;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Old addresses that differ only in their query lead to their new page
 * (decision 0372), e.g. the product links of an old shop.
 */
#[CoversClass(QueryRedirects::class)]
final class QueryRedirectTest extends NotesTestCase
{
    public function testAnOldAddressWithAQueryMovesPermanently(): void
    {
        $response = $this->get(PageHandler::class)->handle(new ServerRequest('GET', 'https://example.org/katalog?p%5B2%5D%5BProductId%5D=7&p%5B2%5D%5Baction%5D=details'));

        self::assertSame(301, $response->getStatusCode());
        self::assertSame('/katalog/product-7', $response->getHeaderLine('Location'));
    }

    public function testOnlyAddressesOfTheWebsite(): void
    {
        $redirects = $this->get(QueryRedirects::class);

        self::assertNull($redirects->location('/katalog', []), 'Without a query nobody is asked.');
        self::assertNull($redirects->location('/katalog', ['other' => '1']));
        self::assertNull($redirects->location('/away', ['to' => '//evil.example']), 'Never to another host.');
        self::assertNull($redirects->location('/away', ['to' => 'https://evil.example']));
    }

    protected function register(Registry $registry): void
    {
        $registry->add(QueryRedirect::class, new QueryRedirect(OldLinks::class));
    }
}

/**
 * Product links like those of an old shop, and an open redirect it must not become.
 */
final class OldLinks implements QueryRedirectSource
{
    public function location(string $path, array $query): ?string
    {
        if ('/away' === $path && \is_string($query['to'] ?? null)) {
            return $query['to'];
        }

        $old = \is_array($query['p'] ?? null) ? $query['p'] : [];

        foreach ($old as $plugin) {
            if (\is_array($plugin) && 'details' === ($plugin['action'] ?? null) && is_numeric($plugin['ProductId'] ?? null)) {
                return '/katalog/product-' . $plugin['ProductId'];
            }
        }

        return null;
    }
}
