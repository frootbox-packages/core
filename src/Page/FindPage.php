<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Page;

use Frootbox\Core\Action\AsQuery;
use Frootbox\Core\Action\InvalidInputException;
use Frootbox\Core\Action\Query;
use Frootbox\Core\Action\Schema\Length;
use Frootbox\Core\Auth\Scope;
use Frootbox\Core\Auth\Scoped;
use Frootbox\Core\Language\Languages;
use Frootbox\Core\Url\DraftAddresses;
use Frootbox\Core\Url\UrlPath;
use Frootbox\Database\EntityNotFoundException;

/**
 * The page at an address as visitors see it, published or still a draft,
 * e.g. for a seed that adds pages below one that is already there
 * (decision 0407), or for an assistant asked about "/karriere".
 *
 * @implements Query<array{id: string, status: string, language: string, contentLanguage: string, path: string, layout: string, parentId: string|null, title: string}>
 */
#[AsQuery('page.find', 'Finds the page at an address as visitors see it, e.g. "/karriere" or "/en/careers": published, or a draft not yet published', permission: 'page.tree')]
final readonly class FindPage implements Query, Scoped
{
    /**
     * @param string $path The address with the prefix of its language, as in the browser
     * @param string $host The host, only where languages have domains of their own
     */
    public function __construct(
        #[Length(max: 2000)]
        public string $path,
        #[Length(max: 255)]
        public string $host = '',
    ) {}

    /**
     * A role within a branch is enough, as for the tree.
     *
     * @return list<Scope>
     */
    public function scopes(): array
    {
        return [];
    }

    /**
     * @return array{id: string, status: string, language: string, contentLanguage: string, path: string, layout: string, parentId: string|null, title: string}
     *
     * @throws EntityNotFoundException if no page is there
     */
    public function handle(Languages $languages, PageResolver $resolver, DraftAddresses $drafts, PageReader $reader): array
    {
        $path = UrlPath::decode('/' . ltrim($this->path, '/')) ?? throw new InvalidInputException('page.find', ['/path' => 'is no address.']);
        $match = $languages->match($this->host, $path);

        if (null === $match) {
            throw new EntityNotFoundException(\sprintf('There is no page at %s: no language fits.', $this->path));
        }

        [$language, $rest] = $match;
        $published = $resolver->resolve($language, $rest);

        if (null !== $published) {
            return self::found($published->id, 'published', $language->code, $published->contentLanguage, $published->path, $published->data, $published->translation->title);
        }

        $draft = $drafts->at($language->code, trim($rest, '/'));
        $data = null === $draft ? null : $reader->draft($draft->pageId) ?? $reader->published($draft->pageId);
        $translation = null === $draft || null === $data ? null : $data->translations[$draft->contentLanguage] ?? null;

        if (null === $draft || null === $data || null === $translation) {
            throw new EntityNotFoundException(\sprintf('There is no page at %s.', $this->path));
        }

        return self::found($draft->pageId, 'draft', $language->code, $draft->contentLanguage, $language->path($rest), $data, $translation->title);
    }

    /**
     * @return array{id: string, status: string, language: string, contentLanguage: string, path: string, layout: string, parentId: string|null, title: string}
     */
    private static function found(string $id, string $status, string $language, string $contentLanguage, string $path, PageData $data, string $title): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'language' => $language,
            'contentLanguage' => $contentLanguage,
            'path' => $path,
            'layout' => $data->layout,
            'parentId' => $data->parentId,
            'title' => $title,
        ];
    }
}
