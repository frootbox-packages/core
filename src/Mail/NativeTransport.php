<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Mail;

/**
 * Sends with PHP's mail(), which works on normal webspace
 * (MAILER_DSN=native://default).
 */
final readonly class NativeTransport implements Transport
{
    public function send(Message $message, string $from): void
    {
        $headers = [
            'From' => $from,
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'base64',
        ];

        if (null !== $message->replyTo) {
            $headers['Reply-To'] = $message->replyTo;
        }

        $body = self::base64($message->text);

        if ([] !== $message->attachments) {
            $boundary = 'fb-' . bin2hex(random_bytes(12));
            $headers['Content-Type'] = 'multipart/mixed; boundary="' . $boundary . '"';
            unset($headers['Content-Transfer-Encoding']);
            $parts = ["Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $body];

            foreach ($message->attachments as $attachment) {
                $name = mb_encode_mimeheader($attachment->safeName(), 'UTF-8', 'B', '');
                $parts[] = 'Content-Type: ' . $attachment->safeType() . "\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"" . $name . "\"\r\n\r\n" . self::base64($attachment->content);
            }

            $body = '--' . $boundary . "\r\n" . implode("\r\n--" . $boundary . "\r\n", $parts) . "\r\n--" . $boundary . '--';
        }
        $subject = mb_encode_mimeheader($message->subject, 'UTF-8', 'B', "\r\n");

        if (!mail(implode(', ', $message->to), $subject, $body, $headers)) {
            throw new MailException('PHP could not hand the mail over, see the mail log of the server.');
        }
    }

    private static function base64(string $content): string
    {
        return rtrim(chunk_split(base64_encode($content), 76, "\r\n"));
    }
}
