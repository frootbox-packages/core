<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Page;

use Frootbox\Core\Action\AsQuery;
use Frootbox\Core\Action\Query;
use Frootbox\Core\Action\RowDiff;
use Frootbox\Core\Action\Schema\Description;
use Frootbox\Core\Action\Schema\Length;
use Frootbox\Core\Action\Schema\Pattern;
use Frootbox\Core\Auth\Scope;
use Frootbox\Core\Auth\Scoped;
use Frootbox\Core\Revision\RevisionStatus;
use Frootbox\Database\EntityNotFoundException;
use Frootbox\Database\Ulid;

/**
 * What publishing a page would change (decision 0395): the published
 * state as visitors see it compared with the draft, by language, block
 * and field with the value now and the one to come. Unlike the history it
 * shows the difference, not the steps.
 *
 * @implements Query<PageChanges>
 */
#[AsQuery('page.changes', 'Returns what publishing a page would change: the differences between the published page and its draft, by language, block and field with the published value and the draft value. Empty when the page was never published or has no draft', permission: 'page.show')]
final readonly class ShowPageChanges implements Query, Scoped
{
    public function __construct(
        #[Pattern(Ulid::PATTERN)]
        public string $id,
        #[Description('Only changes of this language and of the whole page')]
        #[Length(max: 20)]
        public ?string $language = null,
    ) {}

    /**
     * @return list<Scope>
     */
    public function scopes(): array
    {
        return [Scope::page($this->id)];
    }

    /**
     * @throws EntityNotFoundException
     */
    public function handle(PageReader $reader, ChangeLabels $labels): PageChanges
    {
        $published = $reader->published($this->id);
        $draft = $reader->draft($this->id);

        if (null === $published && null === $draft) {
            throw EntityNotFoundException::for(Pages::TABLE, $this->id);
        }

        if (null === $published || null === $draft) {
            return new PageChanges(null !== $published, null !== $draft, []);
        }

        $before = $published->toArray();
        $after = $draft->toArray();
        [$old, $new] = RowDiff::of(['data' => json_encode($before, \JSON_THROW_ON_ERROR)], ['data' => json_encode($after, \JSON_THROW_ON_ERROR)]);
        $wasPaths = \is_array($old['data'] ?? null) ? $old['data'] : [];
        $isPaths = \is_array($new['data'] ?? null) ? $new['data'] : [];
        $changes = [];

        foreach (array_unique([...array_keys($wasPaths), ...array_keys($isPaths)]) as $path) {
            $change = ChangePaths::resolve(RevisionStatus::Draft->value, null, (string) $path, $wasPaths[$path] ?? null, $isPaths[$path] ?? null, $before, $after);

            if (null !== $this->language && null !== $change->language && $change->language !== $this->language) {
                continue;
            }

            $changes[] = $labels->describe($change, $draft->layout);
        }

        return new PageChanges(true, true, $changes);
    }
}
