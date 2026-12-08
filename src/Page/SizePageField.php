<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Page;

use Frootbox\Core\Action\Action;
use Frootbox\Core\Action\AsAction;
use Frootbox\Core\Action\InvalidInputException;
use Frootbox\Core\Action\Journal;
use Frootbox\Core\Action\Schema\Description;
use Frootbox\Core\Action\Schema\Pattern;
use Frootbox\Core\Auth\Scope;
use Frootbox\Core\Auth\Scoped;
use Frootbox\Core\Component\Components;
use Frootbox\Core\Component\ContentValidator;
use Frootbox\Core\Field\EntryKey;
use Frootbox\Core\Field\FieldTypes;
use Frootbox\Core\Field\Types\TextType;
use Frootbox\Database\Ulid;
use Frootbox\RichText\Nodes\Paragraph;

/**
 * Gives a plain text field of a page one of the text sizes of the theme,
 * in the draft (decision 0399). The size is stored next to the value,
 * under "sizes" of the block or layout, entries by id.
 *
 * @implements Action<FieldSized>
 */
#[AsAction('page.size-field', 'Gives a plain text field of the layout or of a block of a page one of the text sizes of the theme, in its draft; null for the normal size')]
final readonly class SizePageField implements Action, Scoped
{
    public function __construct(
        #[Pattern(Ulid::PATTERN)]
        public string $id,
        #[Description('Language of the translation to change, e.g. "de"')]
        public string $language,
        #[Description('Path of the field, e.g. "intro" or "items/0/text" for a field of the first entry of a list, the entry also by its id: "items/k3f9x2ab/text"')]
        #[Pattern('^[a-zA-Z][a-zA-Z0-9]*(/' . EntryKey::SEGMENT . '/[a-zA-Z][a-zA-Z0-9]*)*$')]
        public string $path,
        #[Description('Name of a text size the field offers, e.g. "large"; null for the normal size')]
        #[Pattern(Paragraph::SIZE_PATTERN)]
        public ?string $size = null,
        #[Description('Id of the block, e.g. "k3x9q2mf"; left out for a field of the layout')]
        #[Pattern(ContentValidator::ID_PATTERN)]
        public ?string $block = null,
    ) {}

    /**
     * @return list<Scope>
     */
    public function scopes(): array
    {
        return [Scope::page($this->id)];
    }

    public function handle(PageEditor $editor, Components $components, FieldTypes $types, Journal $journal): FieldSized
    {
        $current = $editor->current($this->id);
        $translation = $current->translations[$this->language] ?? throw new InvalidInputException('page.size-field', ['/language' => 'The page has no translation in this language.']);
        $field = ContentField::find($components, $current->layout, $translation->content, $this->block, $this->path);

        if (\is_array($field)) {
            throw new InvalidInputException('page.size-field', $field);
        }

        $type = $types->get($field->field->type);
        $offered = $type instanceof TextType ? $type->textSizes($field->field) : [];

        if ([] === $offered) {
            throw new InvalidInputException('page.size-field', ['/path' => 'The field offers no text sizes; a plain text field needs "sizes" in its block.']);
        }

        if (null !== $this->size && !isset($offered[$this->size])) {
            throw new InvalidInputException('page.size-field', ['/size' => \sprintf('The field offers the sizes %s.', implode(', ', array_keys($offered)))]);
        }

        if ($field->size($translation->content) !== $this->size) {
            $translations = $current->translations;
            $translations[$this->language] = $translation->withContent($field->withSize($translation->content, $this->size));
            $editor->saveDraft('page.size-field', $this->id, $current->with(translations: $translations));
        }

        return new FieldSized($this->id, $this->language, $this->block, $this->path, $this->size, null === $this->size ? null : $offered[$this->size]->className(), $journal->currentEntryId());
    }
}
