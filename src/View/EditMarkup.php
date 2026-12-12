<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\View;

use Frootbox\Core\Component\Component;
use Frootbox\Core\Component\Instance;
use Frootbox\Core\Field\Field;
use Frootbox\RichText\Html;
use Twig\Markup;

/**
 * What the editing mode adds to fields, blocks and areas (decision 0119),
 * only for users who may change the page. Visitors never get it.
 *
 *     <fb-field data-fb-field="slides/0/title" data-fb-type="headline" data-fb-label="Title" data-fb-placeholder="Fresh every week" tabindex="0">…</fb-field>
 *     <fb-field data-fb-field="address" data-fb-type="text" data-fb-label="Address" data-fb-optional data-fb-site tabindex="0">…</fb-field>
 *     <section data-fb-block="01J…" data-fb-name="acme/website/Teaser" data-fb-title="Teaser" data-fb-area="main">…</section>
 *     <section data-fb-block="01J…" … data-fb-hidden>…</section>
 *     <fb-area data-fb-area="main" data-fb-empty></fb-area>
 *
 * In a preview only light marks to comment on (decision 0156): blocks as
 * above, fields with path and label on the element they are alone in,
 * no <fb-field> left, nothing for empty fields and areas.
 */
final readonly class EditMarkup
{
    /** Up to the first tag of a rendered block, after comments. */
    private const string ROOT = '/^\s*(?:<!--.*?-->\s*)*</s';

    /** A field that was not moved onto its element. */
    private const string WRAPPER = '~<fb-field\s[^>]*>((?:(?!</?fb-field[\s>]).)*)</fb-field>~s';

    /**
     * @param bool $site    For the fields of the website rather than of the page (decision 0128)
     * @param bool $anchors Only light marks for comments in a preview (decision 0156)
     */
    public function __construct(
        private bool $site = false,
        public bool $anchors = false,
    ) {}

    /**
     * The markup for fields of the website, saved with site.update-field.
     */
    public function forSite(): self
    {
        return new self(true, $this->anchors);
    }

    /**
     * Only light marks for comments in a preview (decision 0156).
     */
    public function forPreview(): self
    {
        return new self($this->site, true);
    }

    /**
     * Wraps the output of a field that is text or markup. The stored value
     * goes along as JSON for the editors (decision 0122).
     *
     * @param string                $path  Inside the block or layout, e.g. "title" or "slides/0/title"
     * @param array<string, int|string> $extra More attributes for the editors, e.g. the level of headings in rich text
     */
    public function field(string $path, Field $field, string|Markup $output, mixed $value = null, array $extra = []): Markup
    {
        if ($this->anchors) {
            return new Markup(\sprintf(
                '<fb-field data-fb-field="%s" data-fb-label="%s"%s>%s</fb-field>',
                Html::escape($path),
                Html::escape($field->label),
                $this->site ? ' data-fb-site' : '',
                $output instanceof Markup ? (string) $output : Html::escape($output),
            ), 'UTF-8');
        }

        return new Markup(\sprintf(
            '<fb-field data-fb-field="%s" data-fb-type="%s" data-fb-label="%s"%s%s%s%s tabindex="0"%s>%s</fb-field>',
            Html::escape($path),
            Html::escape($field->type),
            Html::escape($field->label),
            // The bar offers to remove only what may stay empty (decision 0150).
            $field->optional ? ' data-fb-optional' : '',
            '' === $field->placeholder ? '' : ' data-fb-placeholder="' . Html::escape($field->placeholder) . '"',
            $this->site ? ' data-fb-site' : '',
            implode('', array_map(static fn(string $name, int|string $item): string => ' ' . $name . '="' . Html::escape((string) $item) . '"', array_keys($extra), $extra)),
            null === $value ? '' : ' data-fb-value="' . Html::escape(json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)) . '"',
            $output instanceof Markup ? (string) $output : Html::escape($output),
        ), 'UTF-8');
    }

    /**
     * Moves the marks of a field that is alone in its element onto that
     * element, so the page keeps the structure visitors get and rules of
     * the theme such as ".text__body > * + *" still apply (decision 0121).
     * The outer element of a block keeps the wrapper when $keepRoot is
     * set, because it gets the marks of the block. Elements that carry
     * marks or a tabindex already keep it as well.
     */
    public function unwrap(string $html, bool $keepRoot = false): string
    {
        $root = $keepRoot && 1 === preg_match(self::ROOT, $html, $match) ? \strlen($match[0]) - 1 : -1;

        // On a failure of the pattern, e.g. a very long text, the page stays as it is.
        return preg_replace_callback(
            '~<([a-zA-Z][a-zA-Z0-9-]*)((?:\s[^>]*)?)>(\s*)<fb-field ([^>]*)>((?:(?!</?fb-field[\s>]).)*)</fb-field>(\s*)</\1>~s',
            static function (array $match) use ($root): string {
                [$whole, $offset] = $match[0];
                $attributes = $match[2][0];

                if ($offset === $root || str_contains($attributes, 'data-fb-') || str_contains($attributes, 'tabindex')) {
                    return $whole;
                }

                // The class of a text size joins the classes of the element (decision 0399).
                $marks = $match[4][0];
                $class = 1 === preg_match('/\sclass="([^"]*)"/', ' ' . $marks, $found) ? $found[1] : '';
                $marks = '' === $class ? $marks : trim(preg_replace('/(^|\s)class="[^"]*"/', '', $marks) ?? $marks);

                return \sprintf('<%1$s%2$s %3$s>%4$s%5$s%6$s</%1$s>', $match[1][0], rtrim(TextSizes::withClass($attributes, $class)), $marks, $match[3][0], $match[5][0], $match[6][0]);
            },
            $html,
            flags: \PREG_OFFSET_CAPTURE,
        ) ?? $html;
    }

    /**
     * Removes the fields that could not be moved onto their element, so a
     * preview keeps the structure visitors get (decision 0156).
     */
    public function strip(string $html): string
    {
        do {
            $before = $html;
            $html = preg_replace(self::WRAPPER, '$1', $html) ?? $before;
        } while ($html !== $before);

        return $html;
    }

    /**
     * Adds the block and its area to the outer element of a rendered block.
     *
     * The lists of the block without entries go along with their labels,
     * so the bar can hold their place on the page (decision 0336). The ids
     * of the entries of every list go along in order, so the bar names
     * entries by id even before the page shows a change (decision 0344).
     *
     * A hidden block carries data-fb-hidden (decision 0414).
     *
     * @param bool $fixed The view of a plugin: no moving, copying or deleting (decision 0232)
     */
    public function block(string $html, Instance $block, Component $component, string $area, bool $fixed = false): string
    {
        $empty = [];

        foreach ($component->fields as $name => $field) {
            if ('list' === $field->type && [] === ($block->fields[$name] ?? [])) {
                $empty[$name] = $field->label;
            }
        }

        $entries = $this->anchors ? [] : self::entries($component->fields, $block->fields);
        $attributes = \sprintf(
            '%s data-fb-name="%s" data-fb-title="%s" data-fb-area="%s"%s%s%s%s',
            null === $block->id ? '' : ' data-fb-block="' . Html::escape($block->id) . '"',
            Html::escape($component->name),
            Html::escape($component->title),
            Html::escape($area),
            $fixed ? ' data-fb-fixed' : '',
            $block->hidden ? ' data-fb-hidden' : '',
            [] === $empty || $this->anchors ? '' : ' data-fb-empty-lists="' . Html::escape(json_encode($empty, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE)) . '"',
            [] === $entries ? '' : ' data-fb-entries="' . Html::escape(json_encode($entries, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)) . '"',
        );

        return (string) preg_replace('/^(\s*(?:<!--.*?-->\s*)*<[a-zA-Z][a-zA-Z0-9-]*)(?=[\s>\/])/s', '$1' . $attributes, $html, 1);
    }

    /**
     * The ids of the entries of each list with entries, by the path of the
     * list, lists in lists too: {"items": ["k3f9x2ab", …], "items/0/links":
     * […]}. An entry saved before ids has null.
     *
     * @param array<string, Field> $fields
     * @param array<mixed>         $values
     *
     * @return array<string, list<string|null>>
     */
    private static function entries(array $fields, array $values, string $prefix = ''): array
    {
        $found = [];

        foreach ($fields as $name => $field) {
            $list = $values[$name] ?? null;

            if ('list' !== $field->type || !\is_array($list) || [] === $list || !array_is_list($list)) {
                continue;
            }

            $found[$prefix . $name] = [];

            foreach ($list as $index => $entry) {
                $entry = $entry instanceof \stdClass ? (array) $entry : $entry;
                $id = \is_array($entry) ? $entry['id'] ?? null : null;
                $found[$prefix . $name][] = \is_string($id) ? $id : null;
                $found += \is_array($entry) ? self::entries($field->fields, $entry, $prefix . $name . '/' . $index . '/') : [];
            }
        }

        return $found;
    }

    /**
     * Holds the place of a block whose extension is gone (decision 0276):
     * it can be moved and removed, not edited.
     */
    public function missing(Instance $block, string $area, string $title, string $text): string
    {
        return \sprintf(
            '<fb-missing%s data-fb-name="%s" data-fb-title="%s" data-fb-area="%s" data-fb-missing><strong>%s</strong> <code>%s</code><br>%s</fb-missing>',
            null === $block->id ? '' : ' data-fb-block="' . Html::escape($block->id) . '"',
            Html::escape($block->name),
            Html::escape($title),
            Html::escape($area),
            Html::escape($title),
            Html::escape($block->name),
            Html::escape($text),
        );
    }

    /**
     * Holds the place of an area without blocks: its name for the label
     * and what a click does, in the language of the backend.
     */
    public function emptyArea(string $area, string $label = '', string $hint = ''): string
    {
        return \sprintf(
            '<fb-area data-fb-area="%s"%s%s data-fb-empty></fb-area>',
            Html::escape($area),
            '' === $label ? '' : ' data-fb-label="' . Html::escape($label) . '"',
            '' === $hint ? '' : ' data-fb-hint="' . Html::escape($hint) . '"',
        );
    }
}
