<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Component;

use Frootbox\Core\Field\Field;

/**
 * One view of a block or layout. All variants share the fields and areas.
 */
final readonly class Variant
{
    public const string DEFAULT = 'Default';

    /**
     * @param array<string, Option> $options
     * @param string                $template Absolute path of the Twig file
     * @param string                $from     Package that provides the file, the origin or a theme overriding it
     */
    public function __construct(
        public string $name,
        public string $title,
        public string $description,
        public array $options,
        public string $template,
        public string $from,
        /** Further fields of the objects this view shows (decision 0240) */
        public ?ObjectDefinition $object = null,
        /** @var array<string, string> Sizes of image fields as this view shows them, by path, e.g. "items.image" (decision 0377) */
        public array $sizes = [],
    ) {}

    /**
     * The fields of the block as this view shows them: an image field
     * named under "sizes" gets those sizes, e.g. a photo the view shows
     * large that the block shows small (decision 0377).
     *
     * @param array<string, Field> $fields
     *
     * @return array<string, Field>
     */
    public function fields(array $fields): array
    {
        foreach ($this->sizes as $path => $sizes) {
            $dot = strpos($path, '.');
            $name = false === $dot ? $path : substr($path, 0, $dot);
            $sub = false === $dot ? null : substr($path, $dot + 1);
            $field = $fields[$name] ?? null;

            if (null === $field) {
                continue;
            }

            $fields[$name] = null === $sub
                ? $field->with(['sizes' => $sizes])
                : $field->withFields([...$field->fields, ...(isset($field->fields[$sub]) ? [$sub => $field->fields[$sub]->with(['sizes' => $sizes])] : [])]);
        }

        return $fields;
    }

    /**
     * The chosen options with defaults for the rest.
     *
     * @param array<mixed> $chosen
     *
     * @return array<string, string|int|float|bool|list<int|string>>
     */
    public function options(array $chosen): array
    {
        $options = [];

        foreach ($this->options as $name => $option) {
            $options[$name] = $option->clean($chosen[$name] ?? null);
        }

        return $options;
    }
}
