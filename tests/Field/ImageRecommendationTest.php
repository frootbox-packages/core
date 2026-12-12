<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Field;

use Frootbox\Core\Field\Field;
use Frootbox\Core\Field\Types\ImageRecommendation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The size an image should have for a field (decision 0416).
 */
#[CoversClass(ImageRecommendation::class)]
final class ImageRecommendationTest extends TestCase
{
    public function testRecommendsRatioAndSizeFromTheField(): void
    {
        $field = new Field('image', 'image', 'Portrait', settings: ['ratio' => '4:5', 'sizes' => '(min-width: 72rem) 23rem, (min-width: 48rem) 33vw, 50vw']);
        $recommended = ImageRecommendation::of($field);

        // 23rem = 368 CSS pixels at 1440, twice for the density, rounded up to tens.
        self::assertSame(['ratio' => '4:5', 'width' => 740, 'height' => 925], $recommended?->toArray());
    }

    public function testRecommendsOnlyAWidthWithoutARatio(): void
    {
        self::assertSame(['ratio' => null, 'width' => 2560, 'height' => null], ImageRecommendation::of(new Field('image', 'image', 'Photo', settings: ['sizes' => '100vw']))?->toArray());
    }

    public function testAFieldThatSaysNothingAboutItsPlaceGetsNoRecommendation(): void
    {
        self::assertNull(ImageRecommendation::of(new Field('image', 'image', 'Photo')));
    }

    public function testMinWidthReplacesTheDerivedWidth(): void
    {
        $field = new Field('image', 'image', 'Logo', settings: ['ratio' => '1:1', 'sizes' => '6rem', 'minWidth' => 400]);

        self::assertSame(['ratio' => '1:1', 'width' => 400, 'height' => 400], ImageRecommendation::of($field)?->toArray());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function sizes(): iterable
    {
        yield 'full width, capped at the widest size delivered' => ['100vw', 2560];
        yield 'content width' => ['(min-width: 72rem) 72rem, 100vw', 2310];
        yield 'pixels' => ['(min-width: 72rem) 600px, 100vw', 1200];
        yield 'half once wide' => ['(min-width: 48rem) 50vw, 100vw', 1440];
        yield 'small avatar' => ['3rem', 100];
        yield 'max-width that does not hold' => ['(max-width: 40rem) 100vw, 20rem', 640];
        yield 'two conditions' => ['(min-width: 40rem) and (max-width: 100rem) 10rem, 100vw', 320];
        yield 'unreadable counts as full width' => ['calc(100vw - 2rem)', 2560];
        yield 'unreadable entry is skipped' => ['(orientation: landscape) 10rem, 20rem', 640];
    }

    #[DataProvider('sizes')]
    public function testReadsSizesLikeABrowser(string $sizes, int $width): void
    {
        self::assertSame($width, ImageRecommendation::widthFor($sizes));
    }
}
