<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Field\Types;

use Frootbox\Core\Field\AsFieldType;
use Frootbox\Core\Field\Field;
use Frootbox\Core\Field\HasParts;
use Frootbox\Core\Field\Normalizes;
use Frootbox\Core\Field\Searchable;
use Frootbox\RichText\Html;
use Twig\Markup;

/**
 * A line of text for a heading. The template sets the tag:
 * <h2>{{ field('title') }}</h2>. An editor may break it by hand with
 * Shift+Enter: the break becomes <br>, and a space where the heading is
 * read as plain text, as in the search or the outline of the page.
 *
 * With "parts: [eyebrow, subline]" the field offers a line above and a
 * line below the heading (decision 0415). The value is then
 * {"text": "…", "eyebrow": "…", "subline": "…"} with the empty parts
 * left out, or still a string when only the heading itself is filled.
 * heading() gives all three as an <hgroup>; {{ field('title', 'eyebrow') }}
 * gives one part for own markup.
 */
#[AsFieldType('headline', 'A line for a heading, with breaks set by hand')]
final readonly class HeadlineType implements Searchable, HasParts, Normalizes
{
    public const int MAX_LENGTH = 200;

    public const string EYEBROW = 'eyebrow';

    public const string SUBLINE = 'subline';

    /** The parts a field may switch on, in the order they stand on the page. */
    public const array PARTS = [self::EYEBROW, self::SUBLINE];

    public function settings(): array
    {
        return [
            'maxLength' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
            'parts' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::PARTS], 'uniqueItems' => true],
        ];
    }

    public function valueSchema(Field $field): array
    {
        $text = ['type' => 'string', 'maxLength' => $field->intSetting('maxLength', self::MAX_LENGTH)];
        $parts = $this->parts($field);

        if ([] === $parts) {
            return $text;
        }

        // A form may send an empty part as null; normalize() drops it.
        $properties = ['text' => [...$text, 'type' => ['string', 'null']]];

        foreach ($parts as $part) {
            $properties[$part] = ['type' => ['string', 'null'], 'maxLength' => self::MAX_LENGTH];
        }

        return ['anyOf' => [$text, ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false]]];
    }

    public function validate(mixed $value, Field $field): array
    {
        return [];
    }

    /**
     * The value in its lean form (decision 0415): parts the field does
     * not offer or that are empty go, a value with only the heading
     * itself becomes a string, one without anything null.
     */
    public function normalize(mixed $value, Field $field): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }

        if (!\is_array($value)) {
            return $value;
        }

        $text = self::text($value);
        $text = null === $text || '' === trim($text) ? null : $text;
        $lean = [];

        foreach ($this->parts($field) as $part) {
            $partText = self::partText($value, $part);

            if (null !== $partText) {
                $lean[$part] = $partText;
            }
        }

        if ([] === $lean) {
            return $text;
        }

        return null === $text ? $lean : ['text' => $text, ...$lean];
    }

    public function output(mixed $value, Field $field): Markup|string
    {
        $text = self::text($value);

        if (null === $text) {
            return '';
        }

        $lines = self::lines($text);

        if (1 === \count($lines)) {
            return $lines[0];
        }

        return new Markup(implode('<br>', array_map(Html::escape(...), $lines)), 'UTF-8');
    }

    /**
     * @return list<string>
     */
    public function parts(Field $field): array
    {
        $parts = $field->setting('parts');

        if (!\is_array($parts)) {
            return [];
        }

        return array_values(array_filter(self::PARTS, static fn(string $part): bool => \in_array($part, $parts, true)));
    }

    public function part(mixed $value, Field $field, string $part): string
    {
        if (!\in_array($part, $this->parts($field), true)) {
            return '';
        }

        return self::partText($value, $part) ?? '';
    }

    public function searchText(mixed $value, Field $field): string
    {
        $text = self::text($value);

        if (null === $text) {
            return '';
        }

        $texts = [self::plain($text)];

        foreach (self::PARTS as $part) {
            $texts[] = self::partText($value, $part);
        }

        return implode(' ', array_filter($texts, static fn(?string $text): bool => null !== $text && '' !== $text));
    }

    /**
     * The heading itself from either form of the value (decision 0415),
     * null when there is none.
     */
    public static function text(mixed $value): ?string
    {
        if (\is_string($value)) {
            return $value;
        }

        if (\is_array($value) && \is_string($value['text'] ?? null)) {
            return $value['text'];
        }

        return null;
    }

    /**
     * One part of the value, null when it is missing or empty.
     */
    public static function partText(mixed $value, string $part): ?string
    {
        if (!\is_array($value) || !\is_string($value[$part] ?? null)) {
            return null;
        }

        $text = trim(preg_replace('~\s+~u', ' ', $value[$part]) ?? $value[$part]);

        return '' === $text ? null : $text;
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
