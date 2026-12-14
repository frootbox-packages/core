<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Ai;

use Frootbox\Core\Action\InvalidInputException;
use Frootbox\Core\Ai\Chat\ChatAnswer;
use Frootbox\Core\Ai\Chat\ChatCall;
use Frootbox\Core\Ai\Chat\ChatWithAi;
use Frootbox\Core\Ai\Chat\Conversation;
use Frootbox\Core\Ai\Opaque;
use Frootbox\Core\Ai\Provider;
use Frootbox\Core\Ai\StopReason;
use Frootbox\Core\Ai\Text;
use Frootbox\Core\Ai\Tool;
use Frootbox\Core\Ai\ToolCall;
use Frootbox\Core\Ai\ToolResult;
use Frootbox\Core\Ai\UsageLog;
use Frootbox\Core\Extension\Registry;
use Frootbox\Core\Mcp\FindActions;
use Frootbox\Core\Mcp\FoundAction;
use Frootbox\Core\Tests\Fixtures\Ai\FakeAi;
use Frootbox\Core\Tests\Support\NotesTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ChatWithAi::class)]
#[CoversClass(Conversation::class)]
#[CoversClass(ChatAnswer::class)]
#[CoversClass(ChatCall::class)]
#[CoversClass(FindActions::class)]
#[CoversClass(FoundAction::class)]
final class ChatTest extends NotesTestCase
{
    protected function setUp(): void
    {
        FakeAi::reset();
        parent::setUp();
    }

    public function testOneRoundReturnsTheAnswerAndTheToolsToRunWithoutRunningThem(): void
    {
        FakeAi::$parts = [
            new Opaque('acme/fake-ai', ['thinking' => 'Erst die Seiten.', 'signature' => 's1']),
            new Text('Ich schaue nach.'),
            new ToolCall('c1', 'page_tree', []),
            new ToolCall('c2', 'page_publish', ['ids' => ['01J0000000000000000000000A']]),
            new ToolCall('c3', 'made_up', []),
        ];
        FakeAi::$stop = StopReason::Tools;
        $before = $this->connection()->fetchOne('SELECT COUNT(*) FROM revisions');

        $answer = $this->runner()->run(new ChatWithAi([['role' => 'user', 'parts' => [['type' => 'text', 'text' => 'Veröffentliche die Startseite']]]]));

        self::assertSame('tools', $answer->stop);
        self::assertSame('Ich schaue nach.', $answer->text);
        self::assertEquals([
            new ChatCall('c1', 'page_tree', 'page.tree', false, false, []),
            new ChatCall('c2', 'page_publish', 'page.publish', true, true, ['ids' => ['01J0000000000000000000000A']]),
            new ChatCall('c3', 'made_up', null, false, false, []),
        ], $answer->calls, 'Publishing is confirmed by the person, an unknown tool has no action.');
        self::assertSame('assistant', $answer->message['role']);
        self::assertSame(['opaque', 'text', 'call', 'call', 'call'], array_column($answer->message['parts'], 'type'), 'The thinking goes back with the next round.');
        self::assertSame($before, $this->connection()->fetchOne('SELECT COUNT(*) FROM revisions'), 'Nothing ran.');

        $request = FakeAi::$requests[0];
        self::assertStringStartsWith(ChatWithAi::SYSTEM, $request->system);
        self::assertStringContainsString('Website: Testsite', $request->system);
        self::assertStringContainsString('Deutsch (de), English (en)', $request->system);
        self::assertSame(['action_find', 'search_find', 'help_list', 'help_show', 'page_tree'], array_map(static fn(Tool $tool): string => $tool->name, $request->tools), 'Only the fixed tools at first.');
        self::assertSame('assistant', $this->connection()->fetchOne('SELECT feature FROM ' . UsageLog::TABLE));
        self::assertSame('ai.chat', $this->lastEntry()->action);
    }

    public function testToolsFoundOrUsedStayForTheNextRounds(): void
    {
        $found = json_encode(['data' => [['tool' => 'page_create'], ['tool' => 'nothing_like_this'], ['tool' => 'ai_field-write']]], \JSON_THROW_ON_ERROR);

        $this->runner()->run(new ChatWithAi([
            ['role' => 'user', 'parts' => [['type' => 'text', 'text' => 'Lege eine Seite an']]],
            ['role' => 'assistant', 'parts' => [['type' => 'call', 'id' => 'c1', 'name' => 'action_find', 'input' => ['query' => 'create page']], ['type' => 'call', 'id' => 'c2', 'name' => 'page_show', 'input' => []]]],
            ['role' => 'user', 'parts' => [['type' => 'result', 'call' => 'c1', 'content' => $found], ['type' => 'result', 'call' => 'c2', 'content' => 'Not found', 'error' => true]]],
        ]));

        $request = FakeAi::$requests[0];
        $tools = array_map(static fn(Tool $tool): string => $tool->name, $request->tools);
        self::assertSame(['action_find', 'search_find', 'help_list', 'help_show', 'page_tree', 'page_show', 'page_create'], $tools, 'Found and used tools after the fixed ones; none that do not exist, never ai.*.');
        self::assertCount(3, $request->messages);
        $result = $request->messages[2]->parts[1];
        self::assertInstanceOf(ToolResult::class, $result);
        self::assertTrue($result->error);
    }

    public function testRejectsABrokenConversation(): void
    {
        $cases = [
            '/messages' => [],
            '/messages/0/parts/0' => [['role' => 'user', 'parts' => [['type' => 'call', 'id' => 'c1', 'name' => 'page_tree', 'input' => []]]]],
            '/messages/0/parts/0/type' => [['role' => 'user', 'parts' => [['type' => 'image']]]],
        ];
        $cases['/messages '] = [['role' => 'user', 'parts' => [['type' => 'text', 'text' => 'Hallo']]], ['role' => 'assistant', 'parts' => [['type' => 'text', 'text' => 'Hallo!']]]];

        foreach ($cases as $pointer => $messages) {
            try {
                $this->runner()->run(new ChatWithAi($messages));
                self::fail('Accepted ' . $pointer);
            } catch (InvalidInputException $error) {
                self::assertArrayHasKey(trim($pointer), $error->errors, (string) json_encode($error->errors));
            }
        }

        self::assertSame([], FakeAi::$requests, 'Nothing went to the provider.');
    }

    public function testFindsActionsByWordsWithoutThoseOfTheAi(): void
    {
        $found = $this->runner()->ask(new FindActions('create pages', 30));
        $tools = array_map(static fn(FoundAction $action): string => $action->tool, $found);

        self::assertSame('page_create', $tools[0], 'Both words in the name, the plural too.');
        self::assertTrue($found[0]->action);
        self::assertFalse($found[0]->confirm);
        self::assertSame('object', $found[0]->schema['type'] ?? null);
        self::assertSame([], array_filter($tools, static fn(string $tool): bool => str_starts_with($tool, 'ai_')));
        self::assertSame([], $this->runner()->ask(new FindActions('xylophone')));
    }

    protected function config(): array
    {
        return ['app' => ['name' => 'Testsite', 'url' => 'https://example.org'], 'theme' => 'acme/site', 'languages' => ['de' => ['title' => 'Deutsch'], 'en' => ['title' => 'English']]];
    }

    protected function register(Registry $registry): void
    {
        $registry->forPackage('acme/fake-ai', static fn() => $registry->add(Provider::class, new Provider('acme/fake-ai', 'Fake', FakeAi::class)));
    }
}
