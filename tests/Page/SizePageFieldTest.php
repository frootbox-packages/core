<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Page;

use DateTimeImmutable;
use Frootbox\Core\Action\InvalidInputException;
use Frootbox\Core\Action\Undo\UndoAction;
use Frootbox\Core\Auth\AccessToken;
use Frootbox\Core\Auth\Actor;
use Frootbox\Core\Auth\Authentication;
use Frootbox\Core\Auth\TokenType;
use Frootbox\Core\Extension\Extensions;
use Frootbox\Core\Page\ContentField;
use Frootbox\Core\Page\CreatePage;
use Frootbox\Core\Page\EditMode;
use Frootbox\Core\Page\FieldSized;
use Frootbox\Core\Page\MoveListEntry;
use Frootbox\Core\Page\PageHandler;
use Frootbox\Core\Page\PageOutline;
use Frootbox\Core\Page\PageReader;
use Frootbox\Core\Page\PublishPages;
use Frootbox\Core\Page\SizePageField;
use Frootbox\Core\Page\UpdatePage;
use Frootbox\Core\Tests\Support\FixtureSite;
use Frootbox\Core\Tests\Support\NotesTestCase;
use Frootbox\Core\Url\Urls;
use Frootbox\Core\User\AssignRole;
use Frootbox\Core\User\CreateUser;
use Frootbox\Core\View\TextSizes;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Text sizes of plain text fields (decision 0399).
 */
#[CoversClass(SizePageField::class)]
#[CoversClass(FieldSized::class)]
#[CoversClass(ContentField::class)]
#[CoversClass(TextSizes::class)]
final class SizePageFieldTest extends NotesTestCase
{
    private string $start;

    private string $block;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = $this->runner()->run(new CreatePage('acme/base/Page', ['de' => ['title' => 'Start', 'content' => ['fields' => ['heading' => 'Willkommen'], 'areas' => ['main' => [
            ['block' => 'acme/sized/Sized', 'fields' => ['lead' => 'Groß & klar', 'note' => 'Klein', 'plain' => 'Schlicht', 'items' => [['text' => 'Eins'], ['text' => 'Zwei']]]],
        ]]]]]))->id;
        $block = self::at('areas/main/0/id');
        self::assertIsString($block);
        $this->block = $block;
    }

    public function testStoresTheSizeNextToTheValue(): void
    {
        $result = $this->runner()->run(new SizePageField($this->start, 'de', 'lead', 'large', $this->block));

        self::assertSame('text-size-large', $result->class);
        self::assertSame($this->lastEntry()->id, $result->entry);

        $this->runner()->run(new SizePageField($this->start, 'de', 'note', 'small', $this->block));
        $this->runner()->run(new SizePageField($this->start, 'de', 'items/0/text', 'large', $this->block));
        $first = self::at('areas/main/0/fields/items/0/id');
        self::assertIsString($first);

        self::assertSame(['items/' . $first . '/text' => 'large', 'lead' => 'large', 'note' => 'small'], self::at('areas/main/0/sizes'), 'Entries by id.');
        self::assertSame('Groß & klar', self::at('areas/main/0/fields/lead'), 'The value stays a string.');

        $this->runner()->run(new SizePageField($this->start, 'de', 'lead', null, $this->block));
        $this->runner()->run(new SizePageField($this->start, 'de', 'note', null, $this->block));
        $last = $this->runner()->run(new SizePageField($this->start, 'de', 'items/' . $first . '/text', null, $this->block));
        $block = self::at('areas/main/0');
        self::assertIsArray($block);
        self::assertArrayNotHasKey('sizes', $block, 'No sizes left, no map.');

        $this->runner()->run(new UndoAction((int) $last->entry));
        self::assertSame(['items/' . $first . '/text' => 'large'], self::at('areas/main/0/sizes'), 'Undone like other changes.');
    }

    public function testOffersOnlyTheSizesOfTheField(): void
    {
        $this->assertInvalid(['/path' => 'The field offers no text sizes; a plain text field needs "sizes" in its block.'], new SizePageField($this->start, 'de', 'plain', 'large', $this->block));
        $this->assertInvalid(['/size' => 'The field offers the sizes small.'], new SizePageField($this->start, 'de', 'note', 'large', $this->block));
        $this->assertInvalid(['/path' => 'There is no field "nope".'], new SizePageField($this->start, 'de', 'nope', 'large', $this->block));
        $this->assertInvalid(['/path' => 'The field offers no text sizes; a plain text field needs "sizes" in its block.'], new SizePageField($this->start, 'de', 'heading', 'large'));
    }

    public function testChecksTheFormOfTheSizes(): void
    {
        try {
            $this->runner()->run(new UpdatePage($this->start, ['de' => ['content' => ['fields' => ['heading' => 'x'], 'sizes' => ['heading/0' => 'large', 'heading' => 'Big']]]]));
            self::fail('Wrong sizes were saved.');
        } catch (InvalidInputException $error) {
            self::assertArrayHasKey('/translations/de/content/sizes/heading~10', $error->errors);
            self::assertArrayHasKey('/translations/de/content/sizes/heading', $error->errors);
        }
    }

    public function testMovesTheClassOntoTheElementOfTheField(): void
    {
        $this->runner()->run(new SizePageField($this->start, 'de', 'lead', 'large', $this->block));
        $this->runner()->run(new SizePageField($this->start, 'de', 'note', 'small', $this->block));
        $this->runner()->run(new SizePageField($this->start, 'de', 'items/0/text', 'large', $this->block));
        $this->runner()->run(new MoveListEntry($this->start, 'de', 'items/0', 1, $this->block));
        $this->runner()->run(new PublishPages([$this->start]));

        $html = $this->html(null);

        self::assertStringContainsString('<p class="sized__lead text-size-large">Groß &amp; klar</p>', $html, 'Alone in its element: the class joins the classes.');
        self::assertStringContainsString('<div>Note: <span class="text-size-small">Klein</span></div>', $html, 'Next to others: a span.');
        self::assertStringContainsString('<li class="item">Zwei</li><li class="item text-size-large">Eins</li>', $html, 'The size moves with its entry.');
        self::assertStringContainsString('<p>Schlicht</p>', $html);
        self::assertStringContainsString('@layer theme {.text-size-small{font-size:0.8rem;}.text-size-large{font-size:1.4rem;line-height:1.3;}}', $html);
        self::assertStringNotContainsString('fb-size', $html);

        $admin = $this->runner()->run(new CreateUser('admin@example.org', 'Admin', 'kaffeebohne42'))->user;
        $this->runner()->run(new AssignRole($admin->id, 'admin'));
        $editing = $this->html(Actor::user($admin->id, $admin->name));

        self::assertStringContainsString('<p class="sized__lead text-size-large" data-fb-field="lead" data-fb-type="text" data-fb-label="Lead" data-fb-optional data-fb-sizes="small large" data-fb-size="large" tabindex="0"', $editing, 'While editing the element carries the marks and one class attribute.');
        self::assertStringContainsString('data-fb-field="plain" data-fb-type="text" data-fb-label="Plain" data-fb-optional data-fb-refresh="" tabindex="0"', $editing, 'Without sizes no choice; "refresh: true" marks the field for rebuilding the page.');
    }

    /**
     * @param array<string, string> $errors
     */
    private function assertInvalid(array $errors, SizePageField $action): void
    {
        try {
            $this->runner()->run($action);
            self::fail('The size was saved.');
        } catch (InvalidInputException $error) {
            self::assertSame($errors, $error->errors);
        }
    }

    private function html(?Actor $actor): string
    {
        $this->get(Urls::class)->clear();
        $this->get(PageOutline::class)->clear();
        $request = new ServerRequest('GET', 'https://example.org/');

        if (null !== $actor) {
            $token = new AccessToken(1, (int) $actor->id, TokenType::Session, null, null, null, new DateTimeImmutable());
            $request = $request->withCookieParams([EditMode::COOKIE => '1'])->withAttribute(Authentication::class, new Authentication($actor, $token));
        }

        return (string) $this->get(PageHandler::class)->handle($request)->getBody();
    }

    /**
     * The value at a path such as "areas/main/0/id" in the content of the draft.
     */
    private function at(string $path): mixed
    {
        $page = $this->get(PageReader::class)->draft($this->start) ?? $this->get(PageReader::class)->published($this->start);
        self::assertNotNull($page);
        $value = $page->translations['de']->content;

        foreach (explode('/', $path) as $key) {
            self::assertIsArray($value, $path);
            self::assertArrayHasKey($key, $value, $path);
            $value = $value[$key];
        }

        return $value;
    }

    protected function extensions(): Extensions
    {
        return FixtureSite::extensions('base', 'sized');
    }

    protected function config(): array
    {
        return ['app' => ['url' => 'https://example.org'], 'theme' => 'acme/sized', 'languages' => ['de' => ['title' => 'Deutsch']]];
    }
}
