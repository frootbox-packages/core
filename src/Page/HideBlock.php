<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Page;

use Frootbox\Core\Action\Action;
use Frootbox\Core\Action\AsAction;
use Frootbox\Core\Action\Journal;
use Frootbox\Core\Action\Schema\Description;
use Frootbox\Core\Action\Schema\Pattern;
use Frootbox\Core\Auth\Scope;
use Frootbox\Core\Auth\Scoped;
use Frootbox\Core\Component\Components;
use Frootbox\Core\Component\ContentValidator;
use Frootbox\Database\Ulid;

/**
 * Takes a block off the website without losing it, or puts it back
 * (decision 0414). The block stays in the draft with everything in it;
 * live it is gone once the page is published.
 *
 * @implements Action<BlockChanged>
 */
#[AsAction('page.hide-block', 'Hides a block of a page from the website or shows it again, in its draft; it keeps its content')]
final readonly class HideBlock implements Action, Scoped
{
    public function __construct(
        #[Pattern(Ulid::PATTERN)]
        public string $id,
        #[Description('Language of the translation to change, e.g. "de"')]
        public string $language,
        #[Description('Id of the block')]
        #[Pattern(ContentValidator::ID_PATTERN)]
        public string $block,
        #[Description('true hides the block, false shows it again')]
        public bool $hidden = true,
    ) {}

    /**
     * @return list<Scope>
     */
    public function scopes(): array
    {
        return [Scope::page($this->id)];
    }

    public function handle(PageEditor $editor, Components $components, Journal $journal): BlockChanged
    {
        $page = $editor->current($this->id);
        $blocks = ContentBlocks::of('page.hide-block', $components, $page, $this->language);
        $way = $blocks->find($this->block);
        $blocks->assertPlaced($way);
        $block = $blocks->block($way);
        unset($block['hidden']);

        if ($this->hidden) {
            // Right after the name, so the stored document reads well.
            $block = ['id' => $block['id'] ?? null, 'block' => $block['block'] ?? null, 'hidden' => true, ...$block];
        }

        $blocks->replace($way, $block)->save($editor, $this->id, $page, $this->language);

        return new BlockChanged($this->id, $this->language, $this->block, $journal->currentEntryId());
    }
}
