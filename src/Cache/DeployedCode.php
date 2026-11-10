<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Cache;

use Frootbox\Core\Extension\Source\ExtensionSource;
use Frootbox\Core\ProjectPaths;

/**
 * Empties var/cache once the code of a website in production changes
 * (decision 0366): after composer install or update, or after a build is
 * uploaded, whose file BUILD names it. Otherwise compiled templates, the
 * container, the lists of blocks and pages for guests would stay from
 * before until someone runs cache:clear.
 */
final class DeployedCode
{
    /**
     * Remembers the code the cache was filled with; cache:clear keeps it.
     */
    public const string MARKER = 'cache/deployed';

    /**
     * Written by "workbench build" into the project, a new name per build.
     */
    public const string BUILD = 'BUILD';

    /**
     * Empties the cache when the code changed since the last request and
     * says whether it did.
     *
     * @param list<ExtensionSource> $sources
     */
    public static function check(array $sources, ProjectPaths $paths): bool
    {
        $stamp = self::stamp($sources, $paths);
        $marker = $paths->var(self::MARKER);

        if (is_file($marker) && @file_get_contents($marker) === $stamp) {
            return false;
        }

        new CacheFolder($paths)->clear();

        if (!is_dir(\dirname($marker))) {
            @mkdir(\dirname($marker), 0o775, true);
        }

        // Without a writable var/ the cache is emptied on every request, as before it was never.
        @file_put_contents($marker, $stamp, LOCK_EX);

        return true;
    }

    /**
     * @param list<ExtensionSource> $sources
     */
    private static function stamp(array $sources, ProjectPaths $paths): string
    {
        $parts = array_map(static fn(ExtensionSource $source): string => $source::class . ':' . $source->fingerprint(), $sources);
        $build = $paths->root . '/' . self::BUILD;
        $parts[] = 'build:' . (is_file($build) ? trim((string) @file_get_contents($build)) : '');

        return hash('xxh128', implode('|', $parts));
    }
}
