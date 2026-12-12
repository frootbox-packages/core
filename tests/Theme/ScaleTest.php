<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Theme;

use Frootbox\Core\Theme\Scale;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Scale::class)]
final class ScaleTest extends TestCase
{
    public function testWritesAClassPerStep(): void
    {
        self::assertSame('', Scale::css([]));
        self::assertSame(
            '.thumb-s{--thumb:var(--thumb-s)}.thumb-m{--thumb:var(--thumb-m)}.thumb-l{--thumb:var(--thumb-l)}.thumb-xl{--thumb:var(--thumb-xl)}',
            Scale::css(['thumb', 'thumb']),
        );
    }

    public function testPutsTheValuesOfTokensIn(): void
    {
        $tokens = ['thumb-m' => '12rem', 'radius' => '8px', 'radius-button' => 'var(--radius)', 'width' => 'clamp(1rem, 2vw, 3rem)'];

        self::assertSame('(min-width: 72rem) 12rem, 50vw', Scale::substitute('(min-width: 72rem) var(--thumb-m), 50vw', $tokens));
        self::assertSame('8px', Scale::substitute('var(--radius-button)', $tokens), 'A token that names a token.');
        self::assertSame('clamp(1rem, 2vw, 3rem)', Scale::substitute('var(--width)', $tokens));
        self::assertSame('var(--gone)', Scale::substitute('var(--gone)', $tokens), 'An unknown token stays.');
        self::assertSame('10rem', Scale::substitute('var(--gone, 10rem)', $tokens), 'An unknown token with a fallback takes the fallback.');
        self::assertSame('calc(12rem * 2)', Scale::substitute('var(--gone, calc(var(--thumb-m) * 2))', $tokens));
        self::assertSame('var(--loop)', Scale::substitute('var(--loop)', ['loop' => 'var(--loop)']), 'A token that names itself ends.');
    }
}
