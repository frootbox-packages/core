<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Plugin;

/**
 * One object of a plugin as the block panel lists it (decision 0412).
 */
final readonly class PluginEntry
{
    /**
     * @param string $title     In the language asked for, else in another one; empty without one
     * @param bool   $draft     Whether it has a draft, a new one or changes to the published version
     * @param bool   $published Whether visitors see a version of it
     */
    public function __construct(
        public string $id,
        public string $title,
        public bool $draft,
        public bool $published,
    ) {}
}
