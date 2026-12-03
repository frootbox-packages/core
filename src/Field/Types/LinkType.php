<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Field\Types;

use Frootbox\Core\Field\AsFieldType;
use Frootbox\Core\Field\Field;
use Frootbox\Core\Field\ReferencesMedia;
use Frootbox\Core\Field\Searchable;
use Frootbox\Core\Media\MediaLinks;
use Frootbox\Core\Url\Target;
use Frootbox\Core\Url\Urls;
use Frootbox\RichText\Attribute;
use Frootbox\RichText\Html;
use LogicException;
use Psr\Container\ContainerInterface;
use Twig\Markup;

/**
 * A link to a target, a URL or a medium, with text and whether it opens in
 * a new window (decisions 0105, 0383):
 *
 *     {"target": "page:01J…", "text": "About us"}
 *     {"url": "https://example.com", "text": "Elsewhere", "newWindow": true}
 *     {"media": "01J…", "text": "Price list", "newWindow": true}
 *
 * A target always gives its current URL in the visitor's language, a
 * medium the current address of its file. A target without URL, e.g. a
 * deleted page, gives only the text.
 *
 * {{ field('button') }} gives the <a> element. For own markup use
 * url(value('button')) and value('button').text.
 */
#[AsFieldType('link', 'A link to a page, a URL or a file of the media library, with text')]
final readonly class LinkType implements ReferencesMedia, Searchable
{
    /**
     * @param ContainerInterface $container The URLs are loaded on first output
     */
    public function __construct(private ContainerInterface $container) {}

    public function settings(): array
    {
        return [];
    }

    public function valueSchema(Field $field): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'url' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
                'target' => ['type' => 'string', 'pattern' => Target::PATTERN],
                'media' => ['type' => 'string', 'pattern' => '^[0-9A-HJKMNP-TV-Z]{26}$'],
                'text' => ['type' => 'string', 'maxLength' => 200],
                'newWindow' => ['type' => 'boolean'],
            ],
        ];
    }

    public function validate(mixed $value, Field $field): array
    {
        $value = \is_array($value) ? $value : [];

        if (1 !== \count(array_intersect_key($value, ['url' => true, 'target' => true, 'media' => true]))) {
            return ['' => 'needs one of "target" (e.g. "page:01J…"), "url" or "media".'];
        }

        // A medium deleted later must not keep the page from being saved.
        if (isset($value['target']) || isset($value['media'])) {
            return [];
        }

        [, $error] = Attribute::url(required: true)->clean($value['url'] ?? null);

        return null === $error ? [] : ['/url' => $error];
    }

    public function output(mixed $value, Field $field): Markup|string
    {
        if (!\is_array($value) || [] !== $this->validate($value, $field)) {
            return '';
        }

        $href = self::href($value, $this->urls(...), $this->mediaLinks(...));
        $own = \is_string($value['text'] ?? null) && '' !== $value['text'];

        if (null === $href) {
            return $own ? $value['text'] : '';
        }

        $newWindow = true === ($value['newWindow'] ?? false);

        return new Markup(Html::element('a', Html::escape($own ? $value['text'] : self::shown($href)), [
            'href' => $href,
            'target' => $newWindow ? '_blank' : null,
            'rel' => $newWindow ? 'noopener noreferrer' : null,
            // An address, phone number or e-mail runs from left to right, also in Arabic (decision 0133).
            'dir' => $own ? null : 'ltr',
        ]), 'UTF-8');
    }

    public function media(mixed $value, Field $field): array
    {
        return \is_array($value) && \is_string($value['media'] ?? null) ? [$value['media']] : [];
    }

    /**
     * The address of a stored link: of its target, its medium or its URL.
     *
     * @param array<mixed>        $value
     * @param callable(): Urls       $urls
     * @param callable(): MediaLinks $media
     */
    public static function href(array $value, callable $urls, callable $media): ?string
    {
        return match (true) {
            \is_string($value['target'] ?? null) => $urls()->href($value['target']),
            \is_string($value['media'] ?? null) => $media()->href($value['media']),
            \is_string($value['url'] ?? null) => trim($value['url']),
            default => null,
        };
    }

    /**
     * What a link without text shows: the address, without "mailto:" and "tel:".
     */
    private static function shown(string $href): string
    {
        return (string) preg_replace('/^(mailto|tel):/i', '', $href);
    }

    private function urls(): Urls
    {
        $urls = $this->container->get(Urls::class);

        return $urls instanceof Urls ? $urls : throw new LogicException('The URLs are not available.');
    }

    private function mediaLinks(): MediaLinks
    {
        $links = $this->container->get(MediaLinks::class);

        return $links instanceof MediaLinks ? $links : throw new LogicException('The links to media are not available.');
    }

    public function searchText(mixed $value, Field $field): string
    {
        return \is_array($value) && \is_string($value['text'] ?? null) ? $value['text'] : '';
    }
}
