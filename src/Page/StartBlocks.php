<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Page;

use Frootbox\Core\Component\Component;
use Frootbox\Core\Component\Components;

/**
 * The start blocks of a layout (decision 0394): the blocks a new page gets
 * in an area, e.g. a page header, and those a page gets when it changes to
 * the layout, with the fields the old layout had in its head.
 */
final readonly class StartBlocks
{
    /**
     * @param array<string, list<string>> $areas Full block names by area
     */
    private function __construct(
        private array $areas,
    ) {}

    public static function of(Components $components, string $layout): self
    {
        $areas = [];

        foreach ($components->layout($layout)->areas ?? [] as $area) {
            if ([] !== $area->start) {
                $areas[$area->name] = $area->start;
            }
        }

        return new self($areas);
    }

    public function none(): bool
    {
        return [] === $this->areas;
    }

    /**
     * The areas of a new page: each with its start blocks.
     *
     * @return array<string, list<array{block: string}>>
     */
    public function areas(): array
    {
        return array_map(static fn(array $blocks): array => array_map(static fn(string $block): array => ['block' => $block], $blocks), $this->areas);
    }

    /**
     * The content of a page that changes from the layout $old to this
     * one: an area that does not begin with the start blocks gets them in
     * front, and fields of the old layout that the new one lacks move
     * into a start block with a field of the same name and type, e.g.
     * heading and introduction into the page header.
     *
     * @param array<string, mixed> $content
     *
     * @return array<string, mixed>
     */
    public function change(array $content, ?Component $old, ?Component $new, Components $components): array
    {
        $fields = \is_array($content['fields'] ?? null) ? $content['fields'] : [];
        $areas = \is_array($content['areas'] ?? null) ? $content['areas'] : [];

        foreach ($this->areas as $name => $blocks) {
            $list = \is_array($areas[$name] ?? null) ? array_values($areas[$name]) : [];
            $first = array_map(static fn(mixed $block): mixed => \is_array($block) ? $block['block'] ?? null : null, \array_slice($list, 0, \count($blocks)));

            if ($first === $blocks) {
                continue;
            }

            $start = [];

            foreach ($blocks as $block) {
                $entry = ['block' => $block];

                foreach ($components->block($block)->fields ?? [] as $field => $definition) {
                    $from = $old?->fields[$field] ?? null;

                    if (null === $from || isset($new?->fields[$field]) || $from->type !== $definition->type || !\array_key_exists($field, $fields)) {
                        continue;
                    }

                    $entry['fields'][$field] = $fields[$field];
                    unset($fields[$field]);
                }

                $start[] = $entry;
            }

            $areas[$name] = [...$start, ...$list];
        }

        $content['fields'] = $fields;
        $content['areas'] = $areas;

        if ([] === $fields) {
            unset($content['fields']);
        }

        return $content;
    }
}
