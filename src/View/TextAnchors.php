<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\View;

use Stringable;

/**
 * The headings with an anchor in rendered running text, for a table of
 * contents (decision 0400). Rich text gives its headings an id on the
 * way out; this reads them back in their order, with level and text.
 */
final class TextAnchors
{
    /**
     * @return list<array{id: string, label: string, level: int}>
     */
    public static function of(string|Stringable|null $html): array
    {
        if (null === $html || 0 === preg_match_all('/<h([1-6])\b[^>]*?\sid="([^"]+)"[^>]*>(.*?)<\/h\1>/is', (string) $html, $matches, \PREG_SET_ORDER)) {
            return [];
        }

        $anchors = [];

        foreach ($matches as [, $level, $id, $content]) {
            $text = strip_tags((string) preg_replace('/<br\s*\/?>/i', ' ', $content));
            $anchors[] = [
                'id' => html_entity_decode($id, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'),
                'label' => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'))),
                'level' => (int) $level,
            ];
        }

        return $anchors;
    }
}
