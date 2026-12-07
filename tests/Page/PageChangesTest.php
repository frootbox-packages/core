<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Page;

use Frootbox\Core\Extension\Extensions;
use Frootbox\Core\Page\ChangePaths;
use Frootbox\Core\Page\CreatePage;
use Frootbox\Core\Page\PageChange;
use Frootbox\Core\Page\PageChanges;
use Frootbox\Core\Page\PageReader;
use Frootbox\Core\Page\PublishPages;
use Frootbox\Core\Page\RemoveBlock;
use Frootbox\Core\Page\ShowPageChanges;
use Frootbox\Core\Page\UpdatePageField;
use Frootbox\Core\Tests\Support\FixtureSite;
use Frootbox\Core\Tests\Support\NotesTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * What publishing a page would change (decision 0395).
 */
#[CoversClass(ShowPageChanges::class)]
#[CoversClass(PageChanges::class)]
#[CoversClass(ChangePaths::class)]
final class PageChangesTest extends NotesTestCase
{
    private string $page;

    private string $teaser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->page = $this->runner()->run(new CreatePage('acme/base/Page', ['de' => ['title' => 'Start', 'content' => ['fields' => ['heading' => 'Willkommen'], 'areas' => ['main' => [
            ['block' => 'acme/base/Teaser', 'fields' => ['title' => 'Frisch']],
            ['block' => 'acme/base/Teaser', 'fields' => ['title' => 'Geröstet']],
        ]]]]]))->id;
    }

    public function testANewPageGoesOnlineAsAWhole(): void
    {
        self::assertEquals(new PageChanges(false, true, []), $this->changes());
    }

    public function testShowsTheDifferenceNotTheSteps(): void
    {
        $this->publish();

        self::assertEquals(new PageChanges(true, false, []), $this->changes(), 'Nothing waits.');

        $this->runner()->run(new UpdatePageField($this->page, 'de', 'title', 'Neu', 'Frisch', $this->teaser));
        $this->runner()->run(new UpdatePageField($this->page, 'de', 'title', 'Neuer', 'Neu', $this->teaser));
        $this->runner()->run(new UpdatePageField($this->page, 'de', 'heading', 'Hallo', 'Willkommen'));
        $this->runner()->run(new UpdatePageField($this->page, 'de', 'heading', 'Willkommen', 'Hallo'));

        $changes = $this->changes();
        self::assertTrue($changes->published);
        self::assertTrue($changes->draft);
        self::assertEquals([new PageChange('update', 'draft', 'de', $this->teaser, 'acme/base/Teaser', 'fields/title', 'Frisch', 'Neuer', 'Teaser', 'Title', 'Frisch', 'Neuer')], $changes->changes, 'Two steps on the title are one change, the heading is back as it was.');
        self::assertCount(1, $this->changes('de')->changes);
    }

    public function testShowsARemovedBlockWithItsContent(): void
    {
        $this->publish();
        $this->runner()->run(new RemoveBlock($this->page, 'de', $this->teaser));

        $changes = $this->changes()->changes;
        $removed = array_values(array_filter($changes, static fn(PageChange $change): bool => '' === $change->path));

        self::assertCount(1, $removed);
        self::assertSame([$this->teaser, 'acme/base/Teaser', 'Teaser', 'Frisch', null], [$removed[0]->block, $removed[0]->blockType, $removed[0]->blockTitle, $removed[0]->oldText, $removed[0]->newText]);
        self::assertSame([], $this->changes('en')->changes, 'Nothing changed in English.');
    }

    protected function extensions(): Extensions
    {
        return FixtureSite::extensions('base', 'site');
    }

    protected function config(): array
    {
        return ['app' => ['url' => 'https://example.org'], 'theme' => 'acme/site', 'languages' => ['de' => ['title' => 'Deutsch']]];
    }

    private function publish(): void
    {
        $this->runner()->run(new PublishPages([$this->page]));

        $areas = $this->get(PageReader::class)->published($this->page)?->translations['de']->content['areas'] ?? null;
        self::assertIsArray($areas);
        self::assertIsArray($areas['main'] ?? null);
        self::assertIsArray($areas['main'][0] ?? null);
        self::assertIsString($areas['main'][0]['id'] ?? null);
        $this->teaser = $areas['main'][0]['id'];
    }

    private function changes(?string $language = null): PageChanges
    {
        return $this->runner()->ask(new ShowPageChanges($this->page, $language));
    }
}
