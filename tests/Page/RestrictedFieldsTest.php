<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Page;

use Frootbox\Core\Action\AccessDeniedException;
use Frootbox\Core\Action\Action;
use Frootbox\Core\Action\Channel;
use Frootbox\Core\Action\Context;
use Frootbox\Core\Auth\Actor;
use Frootbox\Core\Extension\Extensions;
use Frootbox\Core\Page\CopyBlock;
use Frootbox\Core\Page\CreatePage;
use Frootbox\Core\Page\MoveBlock;
use Frootbox\Core\Page\PageReader;
use Frootbox\Core\Page\RemoveBlock;
use Frootbox\Core\Page\RestrictedFields;
use Frootbox\Core\Page\UpdatePage;
use Frootbox\Core\Page\UpdatePageField;
use Frootbox\Core\Tests\Support\FixtureSite;
use Frootbox\Core\Tests\Support\NotesTestCase;
use Frootbox\Core\User\AssignRole;
use Frootbox\Core\User\CreateRole;
use Frootbox\Core\User\CreateUser;
use Frootbox\Core\User\ListPermissions;
use Frootbox\Core\User\User;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Raw HTML needs a permission of its own, whatever action brings it
 * (decision 0403).
 */
#[CoversClass(RestrictedFields::class)]
#[CoversClass(ListPermissions::class)]
final class RestrictedFieldsTest extends NotesTestCase
{
    private string $page;

    private string $block;

    private User $editor;

    private User $coder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->page = $this->runner()->run(new CreatePage('acme/base/Page', ['de' => ['title' => 'Datenschutz', 'content' => ['fields' => ['heading' => 'Datenschutz'], 'areas' => ['main' => [
            ['block' => 'acme/raw/Embed', 'fields' => ['code' => '<p>Alt</p>', 'note' => 'Notiz', 'items' => [['snippet' => '<b>eins</b>']]]],
        ]]]]]))->id;
        $block = self::at('areas/main/0/id');
        self::assertIsString($block);
        $this->block = $block;

        // The default role "editor" has page.* and must not get it (decision 0403).
        $this->editor = $this->runner()->run(new CreateUser('jane@example.org', 'Jane', 'kaffeebohne42'))->user;
        $this->runner()->run(new AssignRole($this->editor->id, 'editor'));
        $this->runner()->run(new CreateRole('coder', 'Coder', ['page.*', 'html.edit']));
        $this->coder = $this->runner()->run(new CreateUser('kim@example.org', 'Kim', 'kaffeebohne42'))->user;
        $this->runner()->run(new AssignRole($this->coder->id, 'coder'));
    }

    protected function extensions(): Extensions
    {
        return FixtureSite::extensions('base', 'raw');
    }

    protected function config(): array
    {
        return ['app' => ['url' => 'https://example.org'], 'theme' => 'acme/raw', 'languages' => ['de' => ['title' => 'Deutsch']]];
    }

    public function testOnlyThePermissionChangesRawHtml(): void
    {
        $this->assertDenied(new UpdatePageField($this->page, 'de', 'code', '<script>x()</script>', '<p>Alt</p>', $this->block), $this->editor);
        self::assertSame('<p>Alt</p>', self::at('areas/main/0/fields/code'), 'Nothing was saved.');

        $this->assertDenied(new UpdatePageField($this->page, 'de', 'items/0/snippet', '<i>zwei</i>', '<b>eins</b>', $this->block), $this->editor, 'Also in a list.');

        $this->runner()->run(new UpdatePageField($this->page, 'de', 'note', 'Neu', 'Notiz', $this->block), $this->as($this->editor));
        self::assertSame('Neu', self::at('areas/main/0/fields/note'), 'Other fields of the block stay open.');

        $this->runner()->run(new UpdatePageField($this->page, 'de', 'code', '<script>x()</script>', '<p>Alt</p>', $this->block), $this->as($this->coder));
        self::assertSame('<script>x()</script>', self::at('areas/main/0/fields/code'));

        $this->runner()->run(new UpdatePageField($this->page, 'de', 'code', null, '<script>x()</script>', $this->block), $this->as($this->editor));
        self::assertNull(self::at('areas/main/0/fields/code'), 'Emptying harms no one.');
    }

    public function testHoldsForEveryWayToWriteAPage(): void
    {
        $content = self::with($this->content(), ['areas', 'main', 0, 'fields', 'code'], '<iframe src="https://example.org"></iframe>');
        $this->assertDenied(new UpdatePage($this->page, ['de' => ['content' => $content]]), $this->editor, 'The whole page.');

        $unchanged = self::with($this->content(), ['fields', 'heading'], 'Privatsphäre');
        $this->runner()->run(new UpdatePage($this->page, ['de' => ['content' => $unchanged]]), $this->as($this->editor));
        self::assertSame('Privatsphäre', self::at('fields/heading'), 'Unchanged HTML passes with the page.');

        $this->assertDenied(new CopyBlock($this->page, 'de', $this->block), $this->editor, 'A copy is new HTML.');
        $this->runner()->run(new CopyBlock($this->page, 'de', $this->block), $this->as($this->coder));
        self::assertSame('<p>Alt</p>', self::at('areas/main/1/fields/code'));

        $copy = self::at('areas/main/1/id');
        self::assertIsString($copy);
        $this->runner()->run(new MoveBlock($this->page, 'de', $this->block, 'main', after: $copy), $this->as($this->editor));
        self::assertSame($this->block, self::at('areas/main/1/id'), 'Moving keeps the value and is free.');

        $this->runner()->run(new RemoveBlock($this->page, 'de', $this->block), $this->as($this->editor));
        self::assertCount(1, (array) self::at('areas/main'), 'Removing is free as well.');

        $this->assertDenied(new CreatePage('acme/base/Page', ['de' => ['title' => 'Neu', 'content' => ['areas' => ['main' => [['block' => 'acme/raw/Embed', 'fields' => ['code' => '<p>x</p>']]]]]]], parentId: $this->page), $this->editor, 'A new page with HTML.');
    }

    public function testGrantsItWithinABranch(): void
    {
        $child = $this->runner()->run(new CreatePage('acme/base/Page', ['de' => ['title' => 'Kind', 'content' => ['areas' => ['main' => [['block' => 'acme/raw/Embed', 'fields' => ['code' => '<p>a</p>']]]]]]], parentId: $this->page))->id;
        $this->runner()->run(new CreateRole('branch-coder', 'Branch coder', ['page.*', 'html.edit']));
        $local = $this->runner()->run(new CreateUser('lee@example.org', 'Lee', 'kaffeebohne42'))->user;
        // Pages everywhere, raw HTML only below the child.
        $this->runner()->run(new AssignRole($local->id, 'editor'));
        $this->runner()->run(new AssignRole($local->id, 'branch-coder', 'page:' . $child));
        $block = self::at('areas/main/0/id', $child);
        self::assertIsString($block);

        $this->runner()->run(new UpdatePageField($child, 'de', 'code', '<p>b</p>', '<p>a</p>', $block), $this->as($local));
        self::assertSame('<p>b</p>', self::at('areas/main/0/fields/code', $child));
        $this->assertDenied(new UpdatePageField($this->page, 'de', 'code', '<p>b</p>', '<p>Alt</p>', $this->block), $local, 'Not outside the branch.');

        $restricted = $this->get(RestrictedFields::class);
        self::assertTrue($restricted->may('html.edit', null), 'The tests run as the system, which may always.');
    }

    public function testListsThePermissionForRoles(): void
    {
        $permissions = $this->runner()->ask(new ListPermissions());
        $found = array_values(array_filter($permissions, static fn(array $permission): bool => 'html.edit' === $permission['name']));

        self::assertCount(1, $found);
        self::assertSame('field', $found[0]['kind']);
        self::assertStringContainsString('raw HTML', $found[0]['description']);
    }

    /**
     * @param Action<mixed> $action
     */
    private function assertDenied(Action $action, User $user, string $message = ''): void
    {
        try {
            $this->runner()->run($action, $this->as($user));
            self::fail('The change was saved. ' . $message);
        } catch (AccessDeniedException $error) {
            self::assertStringContainsString('html.edit', $error->getMessage(), $message);
        }
    }

    private function as(User $user): Context
    {
        return new Context(Actor::user($user->id, $user->name), Channel::Api);
    }

    /**
     * @return array<string, mixed>
     */
    private function content(?string $page = null): array
    {
        $content = $this->get(PageReader::class)->draft($page ?? $this->page)?->translations['de']->content;
        self::assertIsArray($content);

        return $content;
    }

    /**
     * The content with one value replaced.
     *
     * @param array<mixed>     $content
     * @param list<string|int> $path
     *
     * @return array<mixed>
     */
    private static function with(array $content, array $path, mixed $value): array
    {
        $key = array_shift($path);
        \assert(null !== $key);
        $inner = $content[$key] ?? null;
        $content[$key] = [] === $path ? $value : self::with(\is_array($inner) ? $inner : [], $path, $value);

        return $content;
    }

    private function at(string $path, ?string $page = null): mixed
    {
        $value = $this->content($page);

        foreach (explode('/', $path) as $key) {
            $value = \is_array($value) ? $value[$key] ?? null : null;
        }

        return $value;
    }
}
