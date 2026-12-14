<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Ai\Chat;

/**
 * A tool the model wants to run, for the client that runs it
 * (decision 0432).
 */
final readonly class ChatCall
{
    /**
     * @param array<string, mixed> $input
     */
    public function __construct(
        /** The id to answer with a part "result" */
        public string $id,
        /** The tool name, e.g. "page_create" */
        public string $tool,
        /** The action or query in the catalog, e.g. "page.create"; null when the person may not run it or it does not exist */
        public ?string $name,
        /** Whether it changes data: run it as an action, else as a query */
        public bool $action,
        /** Whether the person confirms it before it runs */
        public bool $confirm,
        public array $input,
    ) {}
}
