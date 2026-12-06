<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Mail;

/**
 * A file attached to a mail (decision 0390), e.g. a PDF made during the
 * request. Only for mails sent right away with the Mailer: the job
 * mail.send keeps no files in the queue.
 */
final readonly class Attachment
{
    public function __construct(
        public string $name,
        public string $type,
        public string $content,
    ) {}

    /**
     * The name without anything that could break a header or a path.
     */
    public function safeName(): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F"\\\\\/:*?<>|]+/u', '-', $this->name), " .-");

        return '' === $name ? 'attachment' : $name;
    }

    /**
     * The media type, application/octet-stream when it is no type/subtype.
     */
    public function safeType(): string
    {
        return 1 === preg_match('~^[a-z0-9][a-z0-9.+-]*/[a-z0-9][a-z0-9.+-]*$~i', $this->type) ? strtolower($this->type) : 'application/octet-stream';
    }
}
