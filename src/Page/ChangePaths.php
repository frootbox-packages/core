<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Page;

use Frootbox\Core\Action\ChangeKind;
use Frootbox\Core\Action\RowDiff;

/**
 * Resolves a path of RowDiff in the data of a page to language, the
 * innermost block and the rest (decisions 0174, 0395), for the history
 * and for the changes waiting to be published alike.
 */
final class ChangePaths
{
    /**
     * @param mixed $before    the whole value of the column before, to find the type of a block
     * @param mixed $after     the whole value of the column after
     * @param bool  $shortened whether only the changed paths are left, then the type comes from the values
     */
    public static function resolve(string $state, ?string $language, string $path, mixed $old, mixed $new, mixed $before, mixed $after, bool $shortened = false): PageChange
    {
        $segments = explode('/', $path);

        if ('translations' === $segments[0] && isset($segments[1])) {
            $language = str_replace(['~1', '~0'], ['/', '~'], $segments[1]);
            $segments = \array_slice($segments, 2);
        }

        if ('content' === ($segments[0] ?? null)) {
            $segments = \array_slice($segments, 1);
        }

        $block = null;
        $blockAt = null;

        foreach ($segments as $index => $segment) {
            if (str_starts_with($segment, '#') && RowDiff::ORDER !== $segment) {
                $block = str_replace(['~1', '~0'], ['/', '~'], substr($segment, 1));
                $blockAt = $index;
            }
        }

        $type = null;

        if (null !== $blockAt) {
            $prefix = implode('/', \array_slice(explode('/', $path), 0, \count(explode('/', $path)) - \count($segments) + $blockAt + 1));

            if (!$shortened) {
                $found = RowDiff::at($after, $prefix) ?? RowDiff::at($before, $prefix);
                $type = \is_array($found) && \is_string($found['block'] ?? null) ? $found['block'] : null;
            } elseif (\is_array($new) && \is_string($new['block'] ?? null)) {
                $type = $new['block'];
            } elseif (\is_array($old) && \is_string($old['block'] ?? null)) {
                $type = $old['block'];
            }

            $segments = \array_slice($segments, $blockAt + 1);
        }

        return new PageChange(ChangeKind::Update->value, $state, $language, $block, $type, implode('/', $segments), $old, $new);
    }
}
