<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Component;

use Frootbox\Core\Field\Field;
use Frootbox\Core\Theme\Scale;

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
     * large that the block shows small (decision 0377). In "sizes",
     * var(--scale) of an option with that scale becomes the chosen step,
     * e.g. var(--thumb-l), and with the values of the tokens given every
     * var() becomes its value, so the browser gets a plain length
     * (decision 0417).
     *
     * @param array<string, Field>  $fields
     * @param array<mixed>          $options The chosen options, defaults for the rest
     * @param array<string, string> $tokens  Values of the tokens by name
     *
     * @return array<string, Field>
     */
    public function fields(array $fields, array $options = [], array $tokens = []): array
    {
        $fields = $this->sized($fields);
        $steps = [];

        foreach ($this->options($options) as $name => $value) {
            $scale = $this->options[$name]->scale;

            if (null !== $scale && \is_string($value)) {
                $steps[$scale] = 'var(--' . Scale::token($scale, $value) . ')';
            }
        }

        if ([] === $steps && [] === $tokens) {
            return $fields;
        }

        $resolve = static function (string $sizes) use ($steps, $tokens): string {
            foreach ($steps as $scale => $step) {
                $sizes = preg_replace('/var\(--' . preg_quote($scale, '/') . '\s*\)/', $step, $sizes) ?? $sizes;
            }

            return [] === $tokens ? $sizes : Scale::substitute($sizes, $tokens);
        };

        return self::resolved($fields, $resolve);
    }

    /**
     * @param array<string, Field>     $fields
     * @param callable(string): string $resolve
     *
     * @return array<string, Field>
     */
    private static function resolved(array $fields, callable $resolve): array
    {
        foreach ($fields as $name => $field) {
            $sizes = $field->settings['sizes'] ?? null;

            if ('image' === $field->type && \is_string($sizes) && str_contains($sizes, 'var(--')) {
                $field = $field->with(['sizes' => $resolve($sizes)]);
            }

            if ([] !== $field->fields) {
                $field = $field->withFields(self::resolved($field->fields, $resolve));
            }

            $fields[$name] = $field;
        }

        return $fields;
    }

    /**
     * @param array<string, Field> $fields
     *
     * @return array<string, Field>
     */
    private function sized(array $fields): array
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
