<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Field\Types;

use Frootbox\Core\Field\AsFieldType;
use Frootbox\Core\Field\Field;
use Frootbox\Core\Field\Restricted;
use Frootbox\Core\Field\Searchable;
use Twig\Markup;

/**
 * Raw HTML, shown as entered (decision 0403): a privacy policy from a
 * generator, the embed code of a service. Nothing is cleaned or wrapped,
 * so scripts and frames in it run for every visitor without consent.
 * That is why a change needs the permission "html.edit"; everyone
 * else sees the field and may move its block.
 */
#[AsFieldType('html', 'Raw HTML shown as entered, e.g. a privacy policy from a generator or an embed code; changing it needs the permission html.edit')]
final readonly class HtmlType implements Searchable, Restricted
{
    public const string PERMISSION = 'html.edit';

    public const int DEFAULT_MAX_LENGTH = 100000;

    public const int MAX_LENGTH = 500000;

    public function settings(): array
    {
        return [
            'maxLength' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LENGTH],
        ];
    }

    public function valueSchema(Field $field): array
    {
        return ['type' => 'string', 'maxLength' => $field->intSetting('maxLength', self::DEFAULT_MAX_LENGTH)];
    }

    public function validate(mixed $value, Field $field): array
    {
        return [];
    }

    public function output(mixed $value, Field $field): Markup
    {
        return new Markup(\is_string($value) ? trim($value) : '', 'UTF-8');
    }

    public function searchText(mixed $value, Field $field): string
    {
        if (!\is_string($value)) {
            return '';
        }

        // Scripts and styles hold no text to find.
        $text = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', ' ', $value) ?? $value;
        $text = preg_replace('~<(?:br|/p|/div|/li|/h[1-6]|/tr|/td|/th)\b[^>]*>~i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[^\S\n]+/u', ' ', $text) ?? $text;

        return trim(implode("\n", array_filter(array_map(trim(...), explode("\n", $text)), static fn(string $line): bool => '' !== $line)));
    }

    public function permission(): string
    {
        return self::PERMISSION;
    }

    public function permissionDescription(): string
    {
        return 'Changes raw HTML in fields of pages, which runs for every visitor as entered, scripts and frames included';
    }
}
