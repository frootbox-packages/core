<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Ai\Chat;

use Frootbox\Core\Ai\Message;
use Frootbox\Core\Ai\Opaque;
use Frootbox\Core\Ai\Part;
use Frootbox\Core\Ai\Text;
use Frootbox\Core\Ai\ToolCall;
use Frootbox\Core\Ai\ToolResult;
use InvalidArgumentException;

/**
 * A conversation with the assistant in a form any client can keep
 * (decision 0432): messages with a role and parts of the types "text",
 * "call" (the model asks for a tool), "result" (the answer of the tool)
 * and "opaque" (e.g. the thinking of the model, sent back unchanged).
 *
 *     [{"role": "user", "parts": [{"type": "text", "text": "Hello"}]},
 *      {"role": "assistant", "parts": [{"type": "call", "id": "c1", "name": "page_tree", "input": {}}]},
 *      {"role": "user", "parts": [{"type": "result", "call": "c1", "content": "{…}", "error": false}]}]
 */
final readonly class Conversation
{
    public const int MAX_MESSAGES = 400;

    /** Longer results are cut, a page as JSON is rarely longer. */
    public const int MAX_RESULT = 30000;

    public const int MAX_TEXT = 20000;

    /**
     * @param list<Message> $messages
     */
    private function __construct(public array $messages) {}

    /**
     * @param array<mixed> $messages
     *
     * @throws InvalidArgumentException with the place of the error, e.g. "/messages/2/parts/0: …"
     */
    public static function from(array $messages): self
    {
        if (!array_is_list($messages) || [] === $messages) {
            throw new InvalidArgumentException('/messages: is a list of at least one message.');
        }

        if (\count($messages) > self::MAX_MESSAGES) {
            throw new InvalidArgumentException(\sprintf('/messages: has more than %d messages, start a new conversation.', self::MAX_MESSAGES));
        }

        $list = [];

        foreach ($messages as $index => $message) {
            $at = '/messages/' . $index;

            if (!\is_array($message) || !\in_array($message['role'] ?? null, [Message::USER, Message::ASSISTANT], true) || !\is_array($message['parts'] ?? null) || !array_is_list($message['parts'])) {
                throw new InvalidArgumentException($at . ': needs "role" ("user" or "assistant") and a list "parts".');
            }

            $role = $message['role'];
            $parts = [];

            foreach ($message['parts'] as $number => $part) {
                $parts[] = self::part($part, $role, $at . '/parts/' . $number);
            }

            $list[] = new Message($role, $parts);
        }

        if (Message::USER !== $list[array_key_last($list)]->role) {
            throw new InvalidArgumentException('/messages: ends with a message of the user.');
        }

        return new self($list);
    }

    /**
     * The neutral form of a message, e.g. the answer of the model.
     *
     * @return array{role: string, parts: list<array<string, mixed>>}
     */
    public static function export(Message $message): array
    {
        return ['role' => $message->role, 'parts' => array_values(array_filter(array_map(self::exportPart(...), $message->parts), static fn(?array $part): bool => null !== $part))];
    }

    /**
     * The tool names the conversation used or found with action.find, so
     * the model keeps them in the next round.
     *
     * @return list<string>
     */
    public function tools(string $finder): array
    {
        $found = [];
        $finders = [];

        foreach ($this->messages as $message) {
            foreach ($message->parts as $part) {
                if ($part instanceof ToolCall) {
                    $found[$part->name] = true;

                    if ($finder === $part->name) {
                        $finders[$part->id] = true;
                    }
                } elseif ($part instanceof ToolResult && isset($finders[$part->callId]) && !$part->error) {
                    foreach (self::foundTools($part->content) as $tool) {
                        $found[$tool] = true;
                    }
                }
            }
        }

        return array_keys($found);
    }

    /**
     * @return list<string>
     */
    private static function foundTools(string $content): array
    {
        $data = json_decode($content, true);
        $data = \is_array($data) && \is_array($data['data'] ?? null) ? $data['data'] : $data;
        $tools = [];

        foreach (\is_array($data) ? $data : [] as $entry) {
            if (\is_array($entry) && \is_string($entry['tool'] ?? null)) {
                $tools[] = $entry['tool'];
            }
        }

        return $tools;
    }

    private static function part(mixed $part, string $role, string $at): Part
    {
        if (!\is_array($part)) {
            throw new InvalidArgumentException($at . ': is an object with "type".');
        }

        $string = static function (string $key, int $max = \PHP_INT_MAX) use ($part, $at): string {
            $value = $part[$key] ?? null;

            return \is_string($value) ? mb_substr($value, 0, $max) : throw new InvalidArgumentException(\sprintf('%s/%s: is a string.', $at, $key));
        };

        return match ($part['type'] ?? null) {
            'text' => new Text($string('text', self::MAX_TEXT)),
            'call' => Message::ASSISTANT === $role
                ? new ToolCall($string('id'), $string('name'), self::input($part['input'] ?? [], $at))
                : throw new InvalidArgumentException($at . ': only the assistant calls tools.'),
            'result' => Message::USER === $role
                ? new ToolResult($string('call'), $string('content', self::MAX_RESULT), true === ($part['error'] ?? false))
                : throw new InvalidArgumentException($at . ': only the user answers calls.'),
            'opaque' => Message::ASSISTANT === $role && \is_array($part['data'] ?? null)
                ? new Opaque($string('provider'), self::input($part['data'], $at))
                : throw new InvalidArgumentException($at . ': opaque parts come from the assistant with "provider" and "data".'),
            default => throw new InvalidArgumentException($at . '/type: is "text", "call", "result" or "opaque".'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function input(mixed $input, string $at): array
    {
        if (!\is_array($input) || ([] !== $input && array_is_list($input))) {
            throw new InvalidArgumentException($at . ': the input is an object.');
        }

        /** @var array<string, mixed> $input */
        return $input;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function exportPart(Part $part): ?array
    {
        return match (true) {
            $part instanceof Text => ['type' => 'text', 'text' => $part->text],
            // An object also when empty, so JSON keeps {} for clients.
            $part instanceof ToolCall => ['type' => 'call', 'id' => $part->id, 'name' => $part->name, 'input' => (object) $part->input],
            $part instanceof ToolResult => ['type' => 'result', 'call' => $part->callId, 'content' => $part->content, 'error' => $part->error],
            $part instanceof Opaque => ['type' => 'opaque', 'provider' => $part->provider, 'data' => $part->data],
            default => null,
        };
    }
}
