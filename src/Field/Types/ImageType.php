<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Field\Types;

use Frootbox\Core\Field\AsFieldType;
use Frootbox\Core\Field\Field;
use Frootbox\Core\Field\HasParts;
use Frootbox\Core\Field\ReferencesMedia;
use Frootbox\Core\Field\Sample;
use Frootbox\Core\Field\Searchable;
use Frootbox\Core\I18n\Translator;
use Frootbox\Core\Media\AiOrigin;
use Frootbox\Core\Media\Crop;
use Frootbox\Core\Media\Media;
use Frootbox\Core\Media\MediaDrafts;
use Frootbox\Core\Media\MediaUrls;
use Frootbox\Core\Media\Medium;
use Frootbox\Core\Theme\Theme;
use Frootbox\Core\Theme\ThemeChain;
use Frootbox\Core\View\Delivery;
use Frootbox\RichText\Html;
use LogicException;
use Psr\Container\ContainerInterface;
use Twig\Markup;

/**
 * An image from the media library (decision 0126):
 *
 *     {"media": "01J…", "alt": "Optional, else the one of the library",
 *      "decorative": true, "caption": "Only with caption: true",
 *      "copyright": "Optional, else the one of the library",
 *      "crop": {"x": 0.1, "y": 0, "width": 0.5, "height": 0.8}}
 *
 * "crop" shows only this part of the image here (decision 0427), as
 * shares of the original; the medium stays as it is. For the output the
 * part counts like a smaller image, its focus point counted from the
 * part. An SVG is always shown whole.
 *
 * "decorative" marks the image as decoration at this place (decision
 * 0384): it gets alt="", whatever the library says. Left out, an SVG
 * without an alternative text in the library counts as decoration
 * (decision 0385), "decorative": false says it is not.
 *
 * Settings: "ratio" cuts it around its focus point, e.g. "16:9"; "sizes"
 * tells the browser how wide it is shown, e.g. "(min-width: 60rem) 50vw,
 * 100vw"; "eager" loads it at once with high priority, for the first
 * image on a page such as in a hero. Without "ratio" the <img> gets its
 * focus point as object-position, so CSS with object-fit: cover keeps it.
 * From "ratio" and "sizes" the core recommends the size an image should
 * have (decision 0416, ImageRecommendation), shown where it is chosen;
 * "minWidth" names the width in pixels instead. {{ field('image') }} gives a <picture> with modern formats and
 * all widths, an SVG a single <img> (decision 0182); a deleted medium gives nothing. The editing mode shows the
 * draft of the medium, visitors the published state (decision 0147).
 *
 * Parts (decision 0203): {{ field('image', 'copyright') }} gives the
 * copyright of this place or else of the medium, {{ field('image',
 * 'caption') }} the caption, which the setting "caption: true" offers.
 *
 * A medium an AI made or changed comes in a wrapper with a badge
 * (decision 0251): <span class="ai-image" data-fb-ai="generated">, the
 * image, then <span class="ai-image__badge"> with a short "AI" for the
 * eye and the full text for screen readers.
 */
#[AsFieldType('image', 'An image from the media library')]
final readonly class ImageType implements ReferencesMedia, HasParts, Searchable
{
    public const string CAPTION = 'caption';

    public const string COPYRIGHT = 'copyright';

    public const string DECORATIVE = 'decorative';

    public const string CROP = 'crop';

    public const string RATIO_PATTERN = '^[1-9][0-9]?:[1-9][0-9]?$';

    /** The width of the fallback in <img src>. */
    private const int FALLBACK_WIDTH = 960;

    /**
     * @param ContainerInterface $container The media are loaded on first output
     */
    public function __construct(private ContainerInterface $container) {}

    public function settings(): array
    {
        return [
            'ratio' => ['type' => 'string', 'pattern' => self::RATIO_PATTERN],
            'sizes' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 300],
            'minWidth' => ['type' => 'integer', 'minimum' => 1],
            'eager' => ['type' => 'boolean'],
            self::CAPTION => ['type' => 'boolean'],
        ];
    }

    public function valueSchema(Field $field): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['media'],
            'properties' => [
                'media' => ['type' => 'string', 'pattern' => '^[0-9A-HJKMNP-TV-Z]{26}$'],
                'alt' => ['type' => 'string', 'maxLength' => 500],
                self::DECORATIVE => ['type' => 'boolean'],
                self::CAPTION => ['type' => 'string', 'maxLength' => 300],
                self::COPYRIGHT => ['type' => 'string', 'maxLength' => 300],
                self::CROP => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['x', 'y', 'width', 'height'],
                    'properties' => [
                        'x' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                        'y' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                        'width' => ['type' => 'number', 'exclusiveMinimum' => 0, 'maximum' => 1],
                        'height' => ['type' => 'number', 'exclusiveMinimum' => 0, 'maximum' => 1],
                    ],
                ],
            ],
        ];
    }

    public function parts(Field $field): array
    {
        return true === $field->setting(self::CAPTION) ? [self::CAPTION, self::COPYRIGHT] : [self::COPYRIGHT];
    }

    public function part(mixed $value, Field $field, string $part): string
    {
        if (!\is_array($value) || !\in_array($part, $this->parts($field), true)) {
            return '';
        }

        if (self::CAPTION === $part) {
            return \is_string($value[self::CAPTION] ?? null) ? trim($value[self::CAPTION]) : '';
        }

        if (\is_string($value[self::COPYRIGHT] ?? null) && '' !== trim($value[self::COPYRIGHT])) {
            return trim($value[self::COPYRIGHT]);
        }

        $id = $this->media($value, $field)[0] ?? null;
        $medium = null === $id ? null : $this->service(Media::class)->fetchById($id);

        // Nothing for a deleted medium, as the image itself is gone too.
        return null === $medium ? '' : $this->service(MediaDrafts::class)->seen($medium)->copyright;
    }

    public function validate(mixed $value, Field $field): array
    {
        // A medium deleted later must not keep the page from being saved.
        return [];
    }

    public function media(mixed $value, Field $field): array
    {
        return \is_array($value) && \is_string($value['media'] ?? null) ? [$value['media']] : [];
    }

    public function output(mixed $value, Field $field): Markup|string
    {
        $sample = Sample::of($value);

        if (null !== $sample && \is_array($value)) {
            return $this->sample($value, $field, $sample);
        }

        $id = $this->media($value, $field)[0] ?? null;
        $medium = null === $id ? null : $this->service(Media::class)->fetchById($id);

        // A video or document in an image field shows nothing (decisions 0177, 0179).
        if (null === $medium || !\is_array($value) || !$medium->isImage()) {
            return '';
        }

        $medium = $this->service(MediaDrafts::class)->seen($medium);

        if ($medium->isVector()) {
            return $this->labelled($medium, $this->vector($value, $field, $medium));
        }

        // The part of this place (decision 0427): from here on a smaller image.
        $crop = Crop::of($value);
        $medium = $crop?->apply($medium) ?? $medium;
        $urls = $this->service(MediaUrls::class);
        $ratio = self::ratio($field, $medium);
        $widths = MediaUrls::widths($medium);
        $fallback = MediaUrls::fallback($medium);
        $sizes = \is_string($field->setting('sizes')) ? $field->setting('sizes') : '100vw';
        $srcset = static fn(string $extension): string => implode(', ', array_map(
            static fn(int $width): string => $urls->url($medium, $width, self::height($width, $ratio), $extension, $crop) . ' ' . $width . 'w',
            $widths,
        ));

        $sources = '';

        foreach ($urls->modernFormats() as $extension) {
            $sources .= Html::open('source', ['type' => 'image/' . $extension, 'srcset' => $srcset($extension), 'sizes' => $sizes]);
        }

        $eager = true === $field->setting('eager');
        $width = self::fallbackWidth($widths);
        $height = self::height($width, $ratio);
        $img = Html::open('img', [
            'src' => $urls->url($medium, $width, $height, $fallback, $crop),
            'srcset' => $srcset($fallback),
            'sizes' => $sizes,
            'width' => $width,
            'height' => 0 === $height ? max(1, (int) round($width * $medium->height / $medium->width)) : $height,
            'alt' => $this->alt($value, $medium),
            'loading' => $eager ? 'eager' : 'lazy',
            'fetchpriority' => $eager ? 'high' : null,
            'decoding' => 'async',
            'style' => null === $ratio ? self::focus($medium) : null,
        ]);

        return $this->labelled($medium, new Markup(Html::element('picture', $sources . $img), 'UTF-8'));
    }

    /**
     * Holds the place of an image not chosen yet in the editing mode
     * (decision 0420): a grey picture in the size the field recommends,
     * 3:2 without a ratio, with a hint to drop, paste or click (decision 0421). As an
     * <img> the theme styles it like every image, so the page shows where
     * the image goes and how large it is. Icon and hint are drawn at the
     * density of the recommendation, so they read at the size the field
     * is shown, and only where they fit.
     */
    public function placeholder(Field $field): Markup
    {
        $recommended = ImageRecommendation::of($field);
        $width = $recommended->width ?? ImageRecommendation::widthFor('100vw');
        $height = $recommended->height ?? (int) round($width * 2 / 3);
        // One CSS pixel in the units of the picture.
        $px = ImageRecommendation::DENSITY;
        $hint = $this->service(Translator::class)->get('Drop, paste or click to choose an image');
        $icon = min($width, $height) >= 60 * $px;
        $text = $icon && $height >= 100 * $px && mb_strlen($hint) * 6 * $px <= $width * 0.9;
        $middle = $height / 2 - ($text ? 10 * $px : 0);

        $svg = \sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %2$d"><rect width="%1$d" height="%2$d" fill="#e4e4e7"/>', $width, $height)
            . \sprintf('<rect x="%1$s" y="%1$s" width="%2$s" height="%3$s" fill="none" stroke="#a1a1aa" stroke-width="%1$s" stroke-dasharray="%4$s %5$s"/>', $px, $width - 2 * $px, $height - 2 * $px, 6 * $px, 4 * $px);

        if ($icon) {
            $svg .= \sprintf(
                '<g transform="translate(%s %s) scale(%s)" fill="none" stroke="#71717a" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.5"/><path d="m21 15-4.5-4.5L9 18"/><path d="m3 17 4-4 3 3"/></g>',
                round($width / 2 - 16 * $px, 1),
                round($middle - 16 * $px, 1),
                round(32 * $px / 24, 3),
            );
        }

        if ($text) {
            $svg .= \sprintf(
                '<text x="%s" y="%s" text-anchor="middle" font-family="system-ui, sans-serif" font-size="%s" fill="#52525b">%s</text>',
                round($width / 2, 1),
                round($middle + 34 * $px, 1),
                13 * $px,
                htmlspecialchars($hint, \ENT_XML1 | \ENT_QUOTES, 'UTF-8'),
            );
        }

        return new Markup(Html::open('img', [
            'src' => 'data:image/svg+xml;base64,' . base64_encode($svg . '</svg>'),
            'width' => $width,
            'height' => $height,
            'alt' => '',
            'decoding' => 'async',
            'data-fb-placeholder-image' => true,
        ]), 'UTF-8');
    }

    /**
     * The image with the badge of decision 0251, as it is without a label.
     * The texts are in the language of the page, translated by the themes.
     */
    private function labelled(Medium $medium, Markup $image): Markup
    {
        $origin = $medium->aiOrigin();

        if (AiOrigin::None === $origin) {
            return $image;
        }

        $language = $this->service(Delivery::class)->language()->code;
        $themes = array_map(static fn(Theme $theme): string => $theme->name, $this->service(ThemeChain::class)->themes);
        $text = fn(string $text): string => $this->service(Translator::class)->in($language, $text, $themes);
        $badge = Html::element('span', Html::element('span', Html::escape($text('AI')), ['aria-hidden' => 'true']) . Html::element('span', Html::escape($text($origin->label())), ['class' => 'ai-image__label']), ['class' => 'ai-image__badge']);

        return new Markup(Html::element('span', $image . $badge, ['class' => 'ai-image', 'data-fb-ai' => $origin->value]), 'UTF-8');
    }

    /**
     * A file of the theme in an example (decision 0206): one size, cut
     * with CSS where the field asks for a ratio.
     *
     * @param array<mixed> $value
     */
    private function sample(array $value, Field $field, Sample $sample): Markup
    {
        $ratio = self::settingRatio($field);
        $eager = true === $field->setting('eager');
        $width = $sample->width > 0 ? $sample->width : null;
        $height = null === $width ? null : (null === $ratio ? $sample->height : max(1, (int) round($width / $ratio)));

        return new Markup(Html::open('img', [
            'src' => $sample->url,
            'width' => $width,
            'height' => $height,
            'alt' => true !== ($value[self::DECORATIVE] ?? null) && \is_string($value['alt'] ?? null) ? trim($value['alt']) : '',
            'loading' => $eager ? 'eager' : 'lazy',
            'fetchpriority' => $eager ? 'high' : null,
            'decoding' => 'async',
            'style' => null === $ratio ? null : \sprintf('aspect-ratio: %s; object-fit: cover', round($ratio, 4)),
        ]), 'UTF-8');
    }

    /**
     * The ratio the field asks for, null without one.
     */
    private static function settingRatio(Field $field): ?float
    {
        $setting = $field->setting('ratio');

        if (!\is_string($setting) || 1 !== preg_match('/' . self::RATIO_PATTERN . '/', $setting)) {
            return null;
        }

        [$width, $height] = array_map(intval(...), explode(':', $setting));

        return max(0.25, $width / $height);
    }

    /**
     * An SVG (decision 0182): one file, sharp at every width. A ratio cuts
     * it with CSS around the focus point instead of in a generated size.
     *
     * @param array<mixed> $value
     */
    private function vector(array $value, Field $field, Medium $medium): Markup
    {
        $ratio = self::ratio($field, $medium);
        $eager = true === $field->setting('eager');
        $height = null === $ratio ? $medium->height : max(1, (int) round($medium->width / $ratio));
        $focus = self::focus($medium);
        $style = null === $ratio
            ? $focus
            : \sprintf('aspect-ratio: %d / %d; object-fit: cover', $medium->width, $height) . (null === $focus ? '' : '; ' . $focus);

        return new Markup(Html::open('img', [
            'src' => $this->service(MediaUrls::class)->file($medium),
            'width' => $medium->width,
            'height' => $height,
            'alt' => $this->alt($value, $medium),
            'loading' => $eager ? 'eager' : 'lazy',
            'fetchpriority' => $eager ? 'high' : null,
            'decoding' => 'async',
            'style' => $style,
        ]), 'UTF-8');
    }

    /**
     * Width through height, null to keep the ratio of the original.
     */
    private static function ratio(Field $field, Medium $medium): ?float
    {
        $setting = $field->setting('ratio');

        if (!\is_string($setting) || 1 !== preg_match('/' . self::RATIO_PATTERN . '/', $setting)) {
            return null;
        }

        [$width, $height] = array_map(intval(...), explode(':', $setting));
        // Taller than 1:4 is not delivered (MediaHandler).
        $ratio = max(0.25, $width / $height);

        return abs($ratio - $medium->width / $medium->height) < 0.01 ? null : $ratio;
    }

    /**
     * The focus point as object-position, null in the middle.
     */
    private static function focus(Medium $medium): ?string
    {
        if (500 === $medium->focusX && 500 === $medium->focusY) {
            return null;
        }

        return \sprintf('object-position: %s%% %s%%', $medium->focusX / 10, $medium->focusY / 10);
    }

    /**
     * @return int 0 keeps the ratio of the original
     */
    private static function height(int $width, ?float $ratio): int
    {
        return null === $ratio ? 0 : max(1, (int) round($width / $ratio));
    }

    /**
     * @param list<int> $widths
     */
    private static function fallbackWidth(array $widths): int
    {
        $fitting = array_filter($widths, static fn(int $width): bool => $width <= self::FALLBACK_WIDTH);

        return [] === $fitting ? $widths[0] : max($fitting);
    }

    /**
     * @param array<mixed> $value
     */
    private function alt(array $value, Medium $medium): string
    {
        // Decoration only, so screen readers skip it (decision 0384).
        if (true === ($value[self::DECORATIVE] ?? null)) {
            return '';
        }

        if (\is_string($value['alt'] ?? null) && '' !== trim($value['alt'])) {
            return trim($value['alt']);
        }

        $language = $this->service(Delivery::class)->contentLanguage()->code;

        return $this->service(MediaDrafts::class)->seenTexts($medium->id)[$language]['alt'] ?? '';
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = $this->container->get($class);

        return $service instanceof $class ? $service : throw new LogicException(\sprintf('%s is not available.', $class));
    }

    /** The own description and caption; those of the library come with the media. */
    public function searchText(mixed $value, Field $field): string
    {
        $texts = \is_array($value) ? [true === ($value[self::DECORATIVE] ?? null) ? null : $value['alt'] ?? null, $value[self::CAPTION] ?? null] : [];

        return implode("\n", array_filter($texts, static fn(mixed $text): bool => \is_string($text) && '' !== trim($text)));
    }
}
