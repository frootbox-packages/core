<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Media;

/**
 * The part of an image shown at one place (decision 0427), kept in the
 * value of the image field as shares from 0 to 1 of the original:
 *
 *     {"media": "01J…", "crop": {"x": 0.1, "y": 0, "width": 0.5, "height": 0.8}}
 *
 * Inside it counts in ten-thousandths, as it stands in the address of a
 * size. The original stays as it is; for the output a cropped medium is
 * an image in the size of the part (apply()).
 */
final readonly class Crop
{
    public const int SCALE = 10000;

    /** The smallest side of a part, a hundredth of the original. */
    public const int MIN = 100;

    /** How a part stands in the address of a size, e.g. "1200_0_5000_8000". */
    public const string KEY_PATTERN = '[0-9]{1,5}_[0-9]{1,5}_[0-9]{1,5}_[0-9]{1,5}';

    private function __construct(
        public int $x,
        public int $y,
        public int $width,
        public int $height,
    ) {}

    /**
     * The part in the value of an image field, null without one, for
     * the whole image or for values that are no part.
     */
    public static function of(mixed $value): ?self
    {
        $crop = \is_array($value) ? $value['crop'] ?? null : null;

        if (!\is_array($crop)) {
            return null;
        }

        $shares = [];

        foreach (['x', 'y', 'width', 'height'] as $key) {
            $share = $crop[$key] ?? null;

            if (!\is_int($share) && !\is_float($share)) {
                return null;
            }

            $shares[] = (int) round(max(0.0, min(1.0, (float) $share)) * self::SCALE);
        }

        return self::make(...$shares);
    }

    /**
     * The part in an address, null for one that is not written as the
     * core writes it, so every part has only one address.
     */
    public static function parse(string $key): ?self
    {
        if (1 !== preg_match('/^' . self::KEY_PATTERN . '$/', $key)) {
            return null;
        }

        $crop = self::make(...array_map(intval(...), explode('_', $key)));

        return null !== $crop && $crop->key() === $key ? $crop : null;
    }

    public function key(): string
    {
        return \sprintf('%d_%d_%d_%d', $this->x, $this->y, $this->width, $this->height);
    }

    /**
     * @return array{x: float, y: float, width: float, height: float}
     */
    public function toArray(): array
    {
        return [
            'x' => $this->x / self::SCALE,
            'y' => $this->y / self::SCALE,
            'width' => $this->width / self::SCALE,
            'height' => $this->height / self::SCALE,
        ];
    }

    /**
     * The part in pixels of an image of this size, at least one pixel.
     *
     * @return array{int, int, int, int} width, height, left, top
     */
    public function box(int $width, int $height): array
    {
        $left = (int) round($this->x * $width / self::SCALE);
        $top = (int) round($this->y * $height / self::SCALE);
        $boxWidth = max(1, min($width - $left, (int) round($this->width * $width / self::SCALE)));
        $boxHeight = max(1, min($height - $top, (int) round($this->height * $height / self::SCALE)));

        return [$boxWidth, $boxHeight, min($left, $width - 1), min($top, $height - 1)];
    }

    /**
     * The medium as the output sees it: in the size of the part, with the
     * focus point counted from the part and moved to its edge if it lies
     * outside.
     */
    public function apply(Medium $medium): Medium
    {
        [$width, $height] = $this->box($medium->width, $medium->height);
        $focus = static fn(int $point, int $start, int $length): int => (int) round(max(0, min(1, ($point * 10 - $start) / $length)) * 1000);

        return new Medium(
            id: $medium->id,
            folderId: $medium->folderId,
            fileName: $medium->fileName,
            type: $medium->type,
            size: $medium->size,
            width: $width,
            height: $height,
            focusX: $focus($medium->focusX, $this->x, $this->width),
            focusY: $focus($medium->focusY, $this->y, $this->height),
            version: $medium->version,
            public: $medium->public,
            hash: $medium->hash,
            createdAt: $medium->createdAt,
            updatedAt: $medium->updatedAt,
            file: $medium->file,
            codec: $medium->codec,
            copyright: $medium->copyright,
            ai: $medium->ai,
        );
    }

    /**
     * Kept inside the image and at least MIN on each side; null for the
     * whole image.
     */
    private static function make(int $x, int $y, int $width, int $height): ?self
    {
        $x = min($x, self::SCALE - self::MIN);
        $y = min($y, self::SCALE - self::MIN);
        $width = max(self::MIN, min($width, self::SCALE - $x));
        $height = max(self::MIN, min($height, self::SCALE - $y));

        if (0 === $x && 0 === $y && self::SCALE === $width && self::SCALE === $height) {
            return null;
        }

        return new self($x, $y, $width, $height);
    }
}
