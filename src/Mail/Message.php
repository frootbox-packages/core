<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Mail;

/**
 * A plain text email (decision 0222), with files attached when it is
 * sent right away (decision 0390).
 */
final readonly class Message
{
    /**
     * @param list<string>     $to
     * @param list<Attachment> $attachments
     */
    public function __construct(
        public array $to,
        public string $subject,
        public string $text,
        public ?string $replyTo = null,
        public array $attachments = [],
    ) {}
}
