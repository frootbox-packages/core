<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Ai\Chat;

/**
 * One round of the assistant (decision 0432): the message of the model to
 * add to the conversation, and the tools to run before the next round.
 */
final readonly class ChatAnswer
{
    /**
     * @param array{role: string, parts: list<array<string, mixed>>} $message
     * @param list<ChatCall>                                         $calls
     */
    public function __construct(
        public array $message,
        /** The text of the answer, its parts one after the other */
        public string $text,
        public array $calls,
        /** "done", "tools", "limit" (the answer got too long) or "refused" */
        public string $stop,
    ) {}
}
