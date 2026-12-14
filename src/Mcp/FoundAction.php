<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Mcp;

/**
 * An action or query that action.find found.
 */
final readonly class FoundAction
{
    /**
     * @param array<string, mixed> $schema
     */
    public function __construct(
        /** The tool name for MCP and the AI, e.g. "page_create" */
        public string $tool,
        /** The name in the catalog, e.g. "page.create" */
        public string $name,
        public string $description,
        /** Whether it changes data */
        public bool $action,
        /** Whether a person confirms it before an AI runs it */
        public bool $confirm,
        /** JSON Schema of the input */
        public array $schema,
    ) {}
}
