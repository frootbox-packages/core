<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Action;

use Attribute;

/**
 * Describes an action for the runner, the REST API, MCP and the AI.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsAction
{
    /**
     * @param string      $name        Unique, lowercase, with a dot: "page.create"
     * @param string      $description What the action does, in one sentence. The AI reads it.
     * @param string|null $permission  Needed permission, by default the name
     * @param bool        $public      Anyone may run it, e.g. sending a contact form
     * @param bool        $signedIn    Every signed-in user may run it, e.g. signing out
     * @param bool        $undoable    False if it has effects outside the database, such as sending a mail
     * @param bool        $preview     Guests with a valid preview link may run it as well, e.g. commenting (decision 0156)
     * @param bool        $transactional False to run without a database transaction, e.g. to change the schema; only for system.* and ai.* and not undoable (decisions 0277, 0432)
     * @param bool|null   $confirm     Whether a person confirms it before an AI or MCP client runs it; null derives it, see Descriptor::$confirm
     */
    public function __construct(
        public string $name,
        public string $description,
        public ?string $permission = null,
        public bool $public = false,
        public bool $signedIn = false,
        public bool $undoable = true,
        public bool $preview = false,
        public bool $transactional = true,
        public ?bool $confirm = null,
    ) {}
}
