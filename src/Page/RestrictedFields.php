<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Page;

use Frootbox\Core\Action\AccessDeniedException;
use Frootbox\Core\Action\CurrentContext;
use Frootbox\Core\Auth\Actor;
use Frootbox\Core\Auth\ActorType;
use Frootbox\Core\Auth\Permissions;
use Frootbox\Core\Auth\Scope;
use Frootbox\Core\Auth\ScopeResolvers;
use Frootbox\Core\Component\Components;
use Frootbox\Core\Field\Field;
use Frootbox\Core\Field\FieldTypes;
use Frootbox\Core\Field\Restricted;

/**
 * Fields whose values need a permission of their own to change, e.g. raw
 * HTML (decision 0403). Before a page is saved, the values of such fields
 * are compared with the state before, blocks and entries by their ids, so
 * the rule holds for every action that writes a page: editing a field,
 * updating the whole page, inserting or copying a block, a seed, the
 * REST API, MCP or the AI. The system may always.
 */
final readonly class RestrictedFields
{
    public function __construct(
        private Components $components,
        private FieldTypes $types,
        private Permissions $permissions,
        private ScopeResolvers $resolvers,
        private CurrentContext $context,
    ) {}

    /**
     * Refuses the save if a restricted field got a new or changed value and
     * the current actor lacks its permission, everywhere or within the
     * branch of the page. A copied block counts as new, a moved one not.
     *
     * @param array<string, TranslationData> $before
     * @param array<string, TranslationData> $after
     *
     * @throws AccessDeniedException
     */
    public function check(string $pageId, string $layout, array $before, array $after): void
    {
        $actor = $this->context->get()->actor;

        if (ActorType::System === $actor->type) {
            return;
        }

        $needed = [];

        foreach ($after as $language => $translation) {
            $old = $this->collect($layout, $before[$language]->content ?? []);
            $new = $this->collect($layout, $translation->content);

            // Only a new or changed value counts: emptying or removing raw HTML harms no one.
            foreach ($new as $path => $found) {
                if (null !== $found['value'] && $found['value'] !== ($old[$path]['value'] ?? null)) {
                    $needed[$found['permission']] = true;
                }
            }
        }

        foreach (array_keys($needed) as $permission) {
            if (!$this->allows($actor, $permission, $pageId)) {
                throw AccessDeniedException::forPermission($permission, $actor);
            }
        }
    }

    /**
     * Whether the current actor may change fields with this permission on
     * this page, e.g. for the editor bar to offer the dialog; without a
     * page only with the permission everywhere.
     */
    public function may(string $permission, ?string $pageId): bool
    {
        return $this->allows($this->context->get()->actor, $permission, $pageId);
    }

    private function allows(Actor $actor, string $permission, ?string $pageId): bool
    {
        if (ActorType::System === $actor->type || $this->permissions->allows($actor, $permission)) {
            return true;
        }

        if (null === $pageId) {
            return false;
        }

        $target = Scope::page($pageId);

        return array_any($this->permissions->scopes($actor, $permission), fn(Scope $scope): bool => $this->resolvers->covers($scope, $target));
    }

    /**
     * The values of the restricted fields of a page, by a path that stays
     * the same when blocks or entries move: "block:<id>/items/<id>/code".
     *
     * @param array<mixed> $content
     *
     * @return array<string, array{permission: string, value: mixed}>
     */
    private function collect(string $layout, array $content): array
    {
        $found = [];
        $component = $this->components->layout($layout);

        if (null !== $component) {
            $this->fields($component->fields, self::map($content['fields'] ?? null), 'layout/', $found);
        }

        $this->blocks($content, $found);

        return $found;
    }

    /**
     * @param array<mixed>                                       $node
     * @param array<string, array{permission: string, value: mixed}> $found
     */
    private function blocks(array $node, array &$found): void
    {
        $plugin = $node['plugin'] ?? null;

        if (\is_array($plugin)) {
            $this->block($plugin, 'plugin', $found);
        }

        foreach (self::map($node['areas'] ?? null) as $area => $blocks) {
            foreach (\is_array($blocks) ? $blocks : [] as $index => $block) {
                if (\is_array($block)) {
                    $this->block($block, $area . '/' . $index, $found);
                }
            }
        }
    }

    /**
     * @param array<mixed>                                       $block
     * @param array<string, array{permission: string, value: mixed}> $found
     */
    private function block(array $block, string $place, array &$found): void
    {
        $name = $block['block'] ?? null;
        $component = \is_string($name) ? $this->components->block($name) : null;
        $id = $block['id'] ?? null;
        $prefix = 'block:' . (\is_string($id) ? $id : $place) . '/';

        if (null !== $component) {
            $this->fields($component->fields, self::map($block['fields'] ?? null), $prefix, $found);
        }

        $this->blocks($block, $found);
    }

    /**
     * @param array<string, Field>                               $fields
     * @param array<string, mixed>                               $values
     * @param array<string, array{permission: string, value: mixed}> $found
     */
    private function fields(array $fields, array $values, string $prefix, array &$found): void
    {
        foreach ($fields as $name => $field) {
            $value = $values[$name] ?? null;
            $type = $this->types->has($field->type) ? $this->types->get($field->type) : null;

            if ($type instanceof Restricted) {
                $found[$prefix . $name] = ['permission' => $type->permission(), 'value' => $value];
            }

            if ('list' !== $field->type || !\is_array($value)) {
                continue;
            }

            foreach ($value as $index => $entry) {
                if (\is_array($entry)) {
                    $id = $entry['id'] ?? null;
                    $this->fields($field->fields, self::map($entry), $prefix . $name . '/' . (\is_string($id) ? $id : $index) . '/', $found);
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        $map = [];

        foreach (\is_array($value) ? $value : [] as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }
}
