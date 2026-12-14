<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Action;

use Frootbox\Core\Action\Schema\SchemaFactory;
use ReflectionClass;

/**
 * Everything known about an action or query without running it: name,
 * description, permission and input schema. REST, MCP and the AI are
 * built from this.
 */
final class Descriptor
{
    /** Areas of actions a person confirms before an AI runs them (decision 0289). */
    public const array CONFIRMED_AREAS = ['account', 'user', 'role', 'settings', 'extension', 'system', 'preview'];

    /** Last parts of names that a person confirms, e.g. "page.publish". */
    public const array CONFIRMED_VERBS = ['publish', 'unpublish', 'schedule', 'delete', 'prune'];

    /** @var array<string, mixed>|null */
    private ?array $schema = null;

    /**
     * @param class-string $class
     * @param bool         $confirm Whether a person confirms the action before an AI or
     *                              MCP client runs it: publishing, deleting, everything
     *                              about users, roles, settings and extensions, and what
     *                              cannot be undone. Changes to drafts need no confirmation.
     */
    private function __construct(
        public readonly Kind $kind,
        public readonly string $name,
        public readonly string $description,
        public readonly string $permission,
        public readonly bool $public,
        public readonly bool $signedIn,
        public readonly bool $undoable,
        public readonly string $class,
        public readonly bool $preview = false,
        public readonly bool $transactional = true,
        public readonly bool $confirm = false,
    ) {}

    /**
     * @param class-string $class
     */
    public static function of(string $class): self
    {
        $reflection = new ReflectionClass($class);
        $isAction = $reflection->implementsInterface(Action::class);

        if ($isAction === $reflection->implementsInterface(Query::class)) {
            throw new DefinitionException(\sprintf('%s must implement either %s or %s.', $class, Action::class, Query::class));
        }

        $attribute = $isAction ? $reflection->getAttributes(AsAction::class)[0] ?? null : $reflection->getAttributes(AsQuery::class)[0] ?? null;

        if (null === $attribute) {
            throw new DefinitionException(\sprintf('%s needs the attribute #[%s].', $class, $isAction ? 'AsAction' : 'AsQuery'));
        }

        $info = $attribute->newInstance();

        if (!ActionName::isValid($info->name)) {
            throw new DefinitionException(\sprintf('The name "%s" of %s must be lowercase with at least one dot, e.g. "page.create", or "acme/shop/order.create" in an extension.', $info->name, $class));
        }

        if ($info->public && $info->signedIn) {
            throw new DefinitionException(\sprintf('%s cannot be public and signedIn at once.', $class));
        }

        if ($info->preview && ($info->public || $info->signedIn)) {
            throw new DefinitionException(\sprintf('%s cannot be for preview links and public or signedIn at once.', $class));
        }

        // The AI changes nothing and must not hold the database while the model thinks (decision 0432).
        if ($info instanceof AsAction && !$info->transactional && ((!str_starts_with($info->name, 'system.') && !str_starts_with($info->name, 'ai.')) || $info->undoable)) {
            throw new DefinitionException(\sprintf('%s may only run without a transaction as a system.* or ai.* action with "undoable: false" (decisions 0277, 0432).', $class));
        }

        if (!$reflection->hasMethod('handle') || !$reflection->getMethod('handle')->isPublic() || $reflection->getMethod('handle')->isStatic()) {
            throw new DefinitionException(\sprintf('%s needs a public method handle().', $class));
        }

        return new self(
            $isAction ? Kind::Action : Kind::Query,
            $info->name,
            $info->description,
            $info->permission ?? $info->name,
            $info->public,
            $info->signedIn,
            $info instanceof AsAction && $info->undoable,
            $class,
            $info->preview,
            !$info instanceof AsAction || $info->transactional,
            $info instanceof AsAction && ($info->confirm ?? self::needsConfirmation($info)),
        );
    }

    /**
     * The derived rule for $confirm (decision 0289). An action can set it
     * itself with #[AsAction(confirm: …)].
     */
    private static function needsConfirmation(AsAction $info): bool
    {
        $parts = explode('.', ActionName::local($info->name));
        $verb = $parts[array_key_last($parts)];

        return !$info->undoable
            || \in_array($parts[0], self::CONFIRMED_AREAS, true)
            || \in_array($verb, self::CONFIRMED_VERBS, true)
            || str_ends_with($verb, '-delete');
    }

    public function isAction(): bool
    {
        return Kind::Action === $this->kind;
    }

    /**
     * The JSON schema of the input.
     *
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        return $this->schema ??= SchemaFactory::forClass($this->class);
    }
}
