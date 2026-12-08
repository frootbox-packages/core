<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Field\Types;

use Closure;
use Frootbox\Core\Field\AsFieldType;
use Frootbox\Core\Field\Field;
use Frootbox\Core\Field\OutputsHeadings;
use Frootbox\Core\Field\Searchable;
use Frootbox\Core\Theme\TextSize;
use Frootbox\Core\Theme\ThemeChain;
use Frootbox\RichText\Nodes\Heading;
use Frootbox\RichText\Nodes\Paragraph;
use Frootbox\RichText\RichText;
use Twig\Markup;

/**
 * Formatted text from the editor (Tiptap JSON), output as safe HTML.
 *
 * Headings are stored with their rank: 1 the heading, 2 the subheading,
 * 3 the small heading (decision 0129). On a page
 * the core decides their levels; elsewhere rank 1 is an h2. The setting
 * "headings" limits the ranks, 0 allows none.
 *
 * Paragraphs may have one of the text sizes of the theme (decision
 * 0397). The setting "sizes" limits them, e.g. "sizes: [large]", false
 * allows none.
 */
#[AsFieldType('richtext', 'Formatted text with paragraphs, lists and links')]
final readonly class RichTextType implements OutputsHeadings, Searchable
{
    public const int RANKS = 3;

    public function __construct(private RichText $richText, private ThemeChain $themes) {}

    public function settings(): array
    {
        return [
            'headings' => ['type' => 'integer', 'minimum' => 0, 'maximum' => self::RANKS],
            'sizes' => ['type' => ['boolean', 'array'], 'items' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9]*(-[a-z0-9]+)*$']],
        ];
    }

    public function valueSchema(Field $field): array
    {
        return ['type' => 'object', 'required' => ['type'], 'properties' => ['type' => ['const' => 'doc']]];
    }

    public function validate(mixed $value, Field $field): array
    {
        $errors = [];

        foreach ($this->richText($field)->validate($value) as $violation) {
            $errors[$violation->pointer] = $violation->message;
        }

        return $errors;
    }

    public function output(mixed $value, Field $field): Markup
    {
        return $this->outputWithHeadings($value, $field, static fn(int $rank): int => min(6, $rank + 1));
    }

    public function outputWithHeadings(mixed $value, Field $field, Closure $level): Markup
    {
        return new Markup($this->richText($field, $level)->toHtml($value), 'UTF-8');
    }

    public function headingRanks(Field $field): int
    {
        return max(0, min(self::RANKS, $field->intSetting('headings', self::RANKS) ?? self::RANKS));
    }

    /**
     * The text sizes of the theme the field offers, by name in their order.
     *
     * @return array<string, TextSize>
     */
    public function textSizes(Field $field): array
    {
        $allowed = $field->setting('sizes', true);
        $sizes = $this->themes->textSizes();

        return match (true) {
            false === $allowed => [],
            \is_array($allowed) => array_filter($sizes, static fn(TextSize $size): bool => \in_array($size->name, $allowed, true)),
            default => $sizes,
        };
    }

    /**
     * @param (Closure(int, string): int)|null $level
     */
    private function richText(Field $field, ?Closure $level = null): RichText
    {
        $ranks = $this->headingRanks($field);
        $richText = $this->richText->withNode(new Paragraph(array_map(static fn(TextSize $size): string => $size->className(), $this->textSizes($field))));

        return 0 === $ranks
            ? new RichText($richText->schema->withoutNode('heading'))
            : $richText->withNode(new Heading(match ($ranks) {
                1 => [1],
                2 => [1, 2],
                default => [1, 2, 3],
            }, $level));
    }

    public function searchText(mixed $value, Field $field): string
    {
        return null === $value ? '' : $this->richText->toText($value);
    }
}
