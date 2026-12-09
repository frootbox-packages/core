<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\View;

use Frootbox\Core\View\TextAnchors;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Twig\Markup;

#[CoversClass(TextAnchors::class)]
final class TextAnchorsTest extends TestCase
{
    public function testReadsTheHeadingsWithAnAnchorInTheirOrder(): void
    {
        $html = new Markup('<p>Intro</p><h2 id="kosten" data-rank="1">Kosten &amp; <strong>Zeit</strong></h2><h3>Without</h3>'
            . '<h3 dir="rtl" id="a-2">Eins<br>zwei</h3>', 'UTF-8');

        self::assertSame([
            ['id' => 'kosten', 'label' => 'Kosten & Zeit', 'level' => 2],
            ['id' => 'a-2', 'label' => 'Eins zwei', 'level' => 3],
        ], TextAnchors::of($html));
        self::assertSame([], TextAnchors::of(null));
        self::assertSame([], TextAnchors::of('<p>No headings</p>'));
    }
}
