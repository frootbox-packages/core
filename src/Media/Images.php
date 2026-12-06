<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Media;

use Frootbox\Core\ProjectPaths;
use Frootbox\Core\Support\Message;
use Intervention\Image\Alignment;
use Intervention\Image\Config;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use RuntimeException;
use Throwable;

/**
 * Reads and writes images with intervention/image (decision 0126):
 * Imagick if the extension is there, else GD.
 */
final class Images
{
    /** Media types that can be uploaded, with the extension of their files. */
    public const array TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    /** Larger images would need too much memory on normal webspace. */
    public const int MAX_PIXELS = 50_000_000;

    private const array FORMATS = [
        'avif' => Format::AVIF,
        'webp' => Format::WEBP,
        'jpg' => Format::JPEG,
        'png' => Format::PNG,
    ];

    /** @var array<string, bool> Whether a test image came out, per format, once per process (decision 0382: and in var/cache). */
    private static array $writes = [];

    private ?DriverInterface $driver = null;

    private ?ImageManager $manager = null;

    /** A test that ran longer than this without an answer took its process down. */
    private const int PROBE_SECONDS = 30;

    public function __construct(private readonly ProjectPaths $paths) {}

    /**
     * Checks a file and writes it as original: turned upright by its EXIF
     * data, without metadata, an animation reduced to its first picture.
     *
     * @param int|null $maxEdge Pixels of the longer side at most, null for the size of the file (decision 0328)
     *
     * @return array{type: string, width: int, height: int, size: int}|Message The facts or why not
     */
    public function prepare(string $source, string $target, ?int $maxEdge = null): array|Message
    {
        $type = (string) new \finfo(\FILEINFO_MIME_TYPE)->file($source);

        if (!isset(self::TYPES[$type])) {
            return self::notAnImage();
        }

        $size = @getimagesize($source);

        if (false === $size || $size[0] < 1 || $size[1] < 1) {
            return new Message('The file cannot be read as an image.');
        }

        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            return new Message('The image has too many pixels, at most {max} million.', ['max' => self::MAX_PIXELS / 1_000_000]);
        }

        $folder = \dirname($target);

        if (!is_dir($folder) && !@mkdir($folder, 0o775, true) && !is_dir($folder)) {
            throw new RuntimeException(\sprintf('Could not create %s.', $folder));
        }

        self::makeRoom($size[0], $size[1]);

        try {
            $image = $this->manager()->decodePath($source);

            if (null !== $maxEdge && max($image->width(), $image->height()) > $maxEdge) {
                $image->scaleDown($maxEdge, $maxEdge);
            }

            $format = 'image/gif' === $type ? Format::PNG : Format::create($type);
            $image->encodeUsingFormat($format, ...('image/png' === $type || 'image/gif' === $type ? [] : ['quality' => 92]))->save($target);
        } catch (Throwable) {
            return new Message('The file cannot be read as an image.');
        }

        return [
            'type' => 'image/gif' === $type ? 'image/png' : $type,
            'width' => $image->width(),
            'height' => $image->height(),
            'size' => (int) filesize($target),
        ];
    }

    /**
     * The longer side prepare() gives an image file, null for a file it
     * does not change in size (SVG) or cannot read.
     */
    public static function longerSide(string $path, ?int $maxEdge = null): ?int
    {
        $size = self::isImage($path) ? @getimagesize($path) : false;

        if (false === $size || $size[0] < 1 || $size[1] < 1) {
            return null;
        }

        $side = max($size[0], $size[1]);

        return null === $maxEdge ? $side : min($side, $maxEdge);
    }

    /**
     * The driver that writes the images, with its version, e.g.
     * "Imagick (ImageMagick 7.1.1-43)" or "GD 2.3.3". Imagick needs the
     * extension of PHP; the program convert alone is not enough.
     */
    public static function describe(): string
    {
        if (\extension_loaded('imagick')) {
            $version = \Imagick::getVersion()['versionString'];

            return 'Imagick' . (1 === preg_match('/ImageMagick ([0-9][0-9.\-]*)/', $version, $match) ? ' (ImageMagick ' . $match[1] . ')' : '');
        }

        $version = \function_exists('gd_info') ? gd_info()['GD Version'] ?? '' : '';
        $version = \is_string($version) ? $version : '';

        return 'GD' . ('' === $version ? '' : ' ' . $version);
    }

    public static function notAnImage(): Message
    {
        return new Message('The file is no image of type JPEG, PNG, WebP, GIF or SVG.');
    }

    /**
     * The copyright a JPEG names in its metadata, "" without (decision
     * 0203): IPTC Copyright Notice, else Credit and By-line, else EXIF
     * Copyright, else Artist. Read before the metadata go.
     */
    public static function copyright(string $path): string
    {
        if ('image/jpeg' !== (string) new \finfo(\FILEINFO_MIME_TYPE)->file($path)) {
            return '';
        }

        $info = [];
        @getimagesize($path, $info);
        $iptc = \is_array($info) && \is_string($info['APP13'] ?? null) ? @iptcparse($info['APP13']) : false;
        $field = static fn(string $key): string => \is_array($iptc) && \is_array($iptc[$key] ?? null) ? self::line(implode(', ', array_filter($iptc[$key], \is_string(...)))) : '';

        $notice = $field('2#116');

        if ('' !== $notice) {
            return $notice;
        }

        $credit = implode(' / ', array_filter([$field('2#080'), $field('2#110')], static fn(string $part): bool => '' !== $part));

        if ('' !== $credit || !\function_exists('exif_read_data')) {
            return $credit;
        }

        $exif = @exif_read_data($path, 'IFD0');

        foreach (['Copyright', 'Artist'] as $key) {
            $value = \is_array($exif) && \is_string($exif[$key] ?? null) ? self::line($exif[$key]) : '';

            if ('' !== $value) {
                return $value;
            }
        }

        return '';
    }

    /**
     * Whether the file of an image says an AI made or changed it
     * (decision 0251): IPTC DigitalSourceType in XMP or a C2PA manifest,
     * both with the same address. "compositeWithTrainedAlgorithmicMedia"
     * is edited, "trainedAlgorithmicMedia" generated. Only searched for,
     * a C2PA signature is not checked. Read before the metadata go.
     */
    public static function aiOrigin(string $path): AiOrigin
    {
        $type = (string) new \finfo(\FILEINFO_MIME_TYPE)->file($path);

        if (!isset(self::TYPES[$type])) {
            return AiOrigin::None;
        }

        $handle = @fopen($path, 'rb');

        if (false === $handle) {
            return AiOrigin::None;
        }

        $generated = false;
        $edited = false;
        $carry = '';

        // In parts, with an overlap, so a large image needs little memory.
        while (!feof($handle)) {
            $chunk = fread($handle, 1 << 20);

            if (false === $chunk || '' === $chunk) {
                break;
            }

            $part = $carry . $chunk;
            $edited = $edited || str_contains($part, 'digitalsourcetype/compositeWithTrainedAlgorithmicMedia');
            $generated = $generated || str_contains($part, 'digitalsourcetype/trainedAlgorithmicMedia');
            $carry = substr($part, -100);
        }

        fclose($handle);

        return match (true) {
            $edited => AiOrigin::Edited,
            $generated => AiOrigin::Generated,
            default => AiOrigin::None,
        };
    }

    /**
     * Text from metadata as UTF-8 on one line; older files write Latin-1.
     */
    private static function line(string $text): string
    {
        $text = mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');

        return trim((string) preg_replace('/[\s\x00]+/u', ' ', $text));
    }

    /**
     * Whether a file is of a type that can be uploaded.
     */
    public static function isImage(string $path): bool
    {
        return isset(self::TYPES[(string) new \finfo(\FILEINFO_MIME_TYPE)->file($path)]);
    }

    /**
     * One size of an image: cut to the ratio of width and height around
     * the focus point, then scaled. A height of 0 keeps the ratio.
     *
     * @param int $focusX Thousandths of the width
     * @param int $focusY Thousandths of the height
     */
    public function render(string $original, int $width, int $height, int $focusX, int $focusY, string $extension): string
    {
        $size = @getimagesize($original);

        if (false !== $size) {
            self::makeRoom($size[0], $size[1]);
        }

        $image = $this->manager()->decodePath($original);
        $sourceWidth = $image->width();
        $sourceHeight = $image->height();

        if ($height > 0) {
            [$cropWidth, $cropHeight, $x, $y] = self::crop($sourceWidth, $sourceHeight, $width / $height, $focusX, $focusY);

            if ($cropWidth !== $sourceWidth || $cropHeight !== $sourceHeight) {
                $image->crop($cropWidth, $cropHeight, $x, $y);
            }

            $image->resize($width, $height);
        } elseif ($width < $sourceWidth) {
            $image->scale($width);
        }

        $format = self::FORMATS[$extension] ?? Format::JPEG;
        $options = match ($format) {
            Format::AVIF => ['quality' => 60],
            Format::WEBP => ['quality' => 80],
            Format::JPEG => ['quality' => 82],
            default => [],
        };

        $contents = $image->encodeUsingFormat($format, ...$options)->toString();

        // Never an empty file, it would be cached as the image for a year.
        if ('' === $contents) {
            throw new RuntimeException(\sprintf('The image driver wrote nothing for "%s" as %s.', $original, $extension));
        }

        return $contents;
    }

    /**
     * A square PNG on an opaque background, e.g. the icon for Apple
     * devices, which shows transparent areas black (decision 0318). An
     * image with a transparent corner gets a margin of a eighteenth.
     *
     * @param string $background A colour such as "#ffffff"
     */
    public function tile(string $original, int $size, string $background): string
    {
        $image = $this->manager()->decodePath($original);
        $margin = $image->colorAt(0, 0)->isTransparent() ? (int) round($size / 18) : 0;
        $inner = $size - 2 * $margin;
        $image->contain($inner, $inner, $background)->fillTransparentAreas($background);

        $contents = $this->manager()->createImage($size, $size)
            ->fill($background)
            ->insert($image, 0, 0, Alignment::CENTER)
            ->encodeUsingFormat(Format::PNG)
            ->toString();

        if ('' === $contents) {
            throw new RuntimeException(\sprintf('The image driver wrote nothing for "%s" as tile.', $original));
        }

        return $contents;
    }

    /**
     * The box of the given ratio around the focus point, as large as fits.
     *
     * @return array{int, int, int, int} width, height, left, top
     */
    public static function crop(int $width, int $height, float $ratio, int $focusX, int $focusY): array
    {
        if ($width / $height > $ratio) {
            $cropHeight = $height;
            $cropWidth = max(1, (int) round($height * $ratio));
        } else {
            $cropWidth = $width;
            $cropHeight = max(1, (int) round($width / $ratio));
        }

        $x = (int) round($focusX / 1000 * $width - $cropWidth / 2);
        $y = (int) round($focusY / 1000 * $height - $cropHeight / 2);

        return [$cropWidth, $cropHeight, max(0, min($x, $width - $cropWidth)), max(0, min($y, $height - $cropHeight))];
    }

    /**
     * Whether the driver can write files of this extension, e.g. "avif".
     * Some builds of GD claim AVIF but have no encoder and write empty
     * files (decision 0173), so a tiny test image has to come out.
     */
    public function supports(string $extension): bool
    {
        $format = self::FORMATS[$extension] ?? null;

        if (null === $format || !$this->driver()->supports($format)) {
            return false;
        }

        // ImageMagick 6 hands AVIF to old builds of libheif that end the
        // whole process instead of failing (decision 0382).
        if (Format::AVIF === $format && $this->driver() instanceof ImagickDriver && \Imagick::getVersion()['versionNumber'] < 0x700) {
            return false;
        }

        $key = $this->driver()::class . ' ' . $extension;

        return self::$writes[$key] ??= $this->probe($key, $format);
    }

    /**
     * Writes a tiny test image and keeps the answer in var/cache. A crash
     * of PHP in the encoder cannot be caught, so a mark is set first: a
     * mark that stays means the test took its process down, and the
     * format counts as unsupported from then on (decision 0382).
     */
    private function probe(string $key, Format $format): bool
    {
        $file = $this->paths->var('cache/images/' . hash('xxh128', $key . ' ' . \PHP_VERSION));
        $known = @file_get_contents($file);

        if ('yes' === $known || 'no' === $known) {
            return 'yes' === $known;
        }

        if (false !== $known && str_starts_with($known, 'probing ')) {
            if (time() - (int) substr($known, 8) < self::PROBE_SECONDS) {
                // Another request is testing right now.
                return false;
            }

            @file_put_contents($file, 'no');

            return false;
        }

        $folder = \dirname($file);
        $marked = (is_dir($folder) || @mkdir($folder, 0o775, true)) && false !== @file_put_contents($file, 'probing ' . time());

        try {
            $writes = '' !== $this->manager()->createImage(2, 2)->encodeUsingFormat($format)->toString();
        } catch (Throwable) {
            $writes = false;
        }

        if ($marked) {
            @file_put_contents($file, $writes ? 'yes' : 'no');
        }

        return $writes;
    }

    /**
     * Raises the memory limit for an image of this size, as far as PHP
     * lets it: GD needs about 14 bytes a pixel to read a JPEG (four for the
     * picture, the rest for copies while it turns it), so a photo of 24
     * million pixels needs 340 MB, more than the usual 128 or 256 MB, though
     * prepare() takes up to MAX_PIXELS. A limit that is high enough stays.
     */
    public static function makeRoom(int $width, int $height): void
    {
        $needed = memory_get_usage() + $width * $height * 16 + 64 * 1024 * 1024;
        $limit = self::bytes(\ini_get('memory_limit'));

        if ($limit < 0 || $limit >= $needed) {
            return;
        }

        @ini_set('memory_limit', (string) $needed);
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function manager(): ImageManager
    {
        return $this->manager ??= new ImageManager($this->driver());
    }

    private function driver(): DriverInterface
    {
        $config = new Config(autoOrientation: true, decodeAnimation: false, strip: true);

        return $this->driver ??= \extension_loaded('imagick') ? new ImagickDriver($config) : new GdDriver($config);
    }
}
