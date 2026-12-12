<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Field\Types;

use Frootbox\Core\Field\Field;
use Frootbox\Core\Media\MediaUrls;

/**
 * What an image for a field should look like (decision 0416), so an
 * agency prepares it to fit and the CMS has nothing left to cut: the
 * ratio the field asks for, null when the original keeps its own, and
 * the width in pixels it should have at least, with the height that
 * follows from the ratio.
 *
 * The width comes from "sizes" read as a browser reads it, at a
 * viewport of VIEWPORT CSS pixels with a pixel density of DENSITY,
 * rounded up to tens and capped at the widest size the core delivers.
 * The setting "minWidth" replaces it. A field with none of the three
 * says nothing about its place and gets no recommendation.
 */
final readonly class ImageRecommendation
{
    public const int VIEWPORT = 1440;

    public const int DENSITY = 2;

    public function __construct(
        public ?string $ratio,
        public int $width,
        public ?int $height,
    ) {}

    public static function of(Field $field): ?self
    {
        $ratio = $field->setting('ratio');
        $ratio = \is_string($ratio) && 1 === preg_match('/' . ImageType::RATIO_PATTERN . '/', $ratio) ? $ratio : null;
        $sizes = $field->setting('sizes');
        $minWidth = $field->intSetting('minWidth');

        if (null === $ratio && !\is_string($sizes) && null === $minWidth) {
            return null;
        }

        $width = $minWidth ?? self::widthFor(\is_string($sizes) ? $sizes : '100vw');

        if (null === $ratio) {
            return new self(null, $width, null);
        }

        [$w, $h] = array_map(intval(...), explode(':', $ratio));

        return new self($ratio, $width, max(1, (int) round($width * $h / $w)));
    }

    /**
     * @return array{ratio: string|null, width: int, height: int|null}
     */
    public function toArray(): array
    {
        return ['ratio' => $this->ratio, 'width' => $this->width, 'height' => $this->height];
    }

    /**
     * The width in pixels an image needs at the viewport, by the first
     * entry of "sizes" whose condition holds; unreadable counts as 100vw.
     */
    public static function widthFor(string $sizes, int $viewport = self::VIEWPORT, int $density = self::DENSITY): int
    {
        $max = max(MediaUrls::WIDTHS);
        $css = (float) $viewport;

        foreach (explode(',', $sizes) as $entry) {
            if (1 !== preg_match('/^\s*(?:\((?<condition>.*)\)\s+)?(?<length>\S+)\s*$/', $entry, $match)) {
                continue;
            }

            $length = self::length($match['length'], $viewport);

            if (null === $length) {
                continue;
            }

            if ('' !== $match['condition'] && !self::holds($match['condition'], $viewport)) {
                continue;
            }

            $css = $length;
            break;
        }

        return (int) min($max, max(10, ceil($css * $density / 10) * 10));
    }

    /**
     * Whether a media condition such as "min-width: 48rem" holds; one it
     * cannot read does not.
     */
    private static function holds(string $condition, int $viewport): bool
    {
        $parts = preg_split('/\)\s+and\s+\(/i', $condition);

        foreach (false === $parts ? [$condition] : $parts as $part) {
            if (1 !== preg_match('/^\s*(?<side>min|max)-width\s*:\s*(?<length>\S+)\s*$/i', $part, $match)) {
                return false;
            }

            $length = self::length($match['length'], $viewport);

            if (null === $length || ('min' === strtolower($match['side']) ? $viewport < $length : $viewport > $length)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A length in CSS pixels, null for one it cannot read.
     */
    private static function length(string $length, int $viewport): ?float
    {
        if (1 !== preg_match('/^(?<number>[0-9]*\.?[0-9]+)(?<unit>px|r?em|vw)$/i', $length, $match)) {
            return null;
        }

        $number = (float) $match['number'];

        return match (strtolower($match['unit'])) {
            'px' => $number,
            'vw' => $number * $viewport / 100,
            default => $number * 16,
        };
    }
}
