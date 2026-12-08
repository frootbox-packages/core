<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Field\Types;

use Frootbox\Core\Field\AsFieldType;
use Frootbox\Core\Field\Field;
use Frootbox\Core\Field\Searchable;
use Frootbox\RichText\Html;
use Twig\Markup;

/**
 * A line of text for a heading. The template sets the tag:
 * <h2>{{ field('title') }}</h2>. An editor may break it by hand with
 * Shift+Enter: the break becomes <br>, and a space where the heading is
 * read as plain text, as in the search or the outline of the page.
 */
#[AsFieldType('headline', 'A line for a heading, with breaks set by hand')]
final readonly class HeadlineType implements Searchable
{
    public const int MAX_LENGTH = 200;

    public function settings(): array
    {
        return ['maxLength' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000]];
    }

    public function valueSchema(Field $field): array
    {
        return ['type' => 'string', 'maxLength' => $field->intSetting('maxLength', self::MAX_LENGTH)];
    }

    public function validate(mixed $value, Field $field): array
    {
        return [];
    }

    public function output(mixed $value, Field $field): Markup|string
    {
        if (!\is_string($value)) {
            return '';
        }

        $lines = self::lines($value);

        if (1 === \count($lines)) {
            return $lines[0];
        }

        return new Markup(implode('<br>', array_map(Html::escape(...), $lines)), 'UTF-8');
    }

    public function searchText(mixed $value, Field $field): string
    {
        return \is_string($value) ? self::plain($value) : '';
    }

    /**
     * The heading in one line, its breaks as spaces.
     */
    public static function plain(string $value): string
    {
        return implode(' ', self::lines($value));
    }

    /**
     * Breaks by hand come from decision 0398. Its lines without empty ones, so a break at the start, at the end
     * or twice in a row gives no empty line.
     *
     * @return non-empty-list<string>
     */
    private static function lines(string $value): array
    {
        if (!str_contains($value, "\n") && !str_contains($value, "\r")) {
            return [$value];
        }

        $lines = array_values(array_filter(
            array_map(trim(...), explode("\n", str_replace(["\r\n", "\r"], "\n", $value))),
            static fn(string $line): bool => '' !== $line,
        ));

        return [] === $lines ? [$value] : $lines;
    }
}
