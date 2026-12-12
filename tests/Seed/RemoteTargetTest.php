<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Seed;

use Closure;
use Frootbox\Core\Console\SeedCommand;
use Frootbox\Core\ProjectPaths;
use Frootbox\Core\Seed\RemoteException;
use Frootbox\Core\Seed\RemoteTarget;
use Frootbox\Core\Seed\Seeder;
use Frootbox\Core\Seed\SeedException;
use Frootbox\Core\Tests\Support\NotesTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(RemoteTarget::class)]
#[CoversClass(RemoteException::class)]
#[CoversClass(SeedCommand::class)]
final class RemoteTargetTest extends NotesTestCase
{
    private const string URL = 'https://www.example.com';

    /** @var list<array{method: string, url: string, body: string, headers: array<string, string>}> */
    private array $requests = [];

    public function testPostsActionsAsJsonWithTheToken(): void
    {
        $target = $this->target([self::json(['data' => ['id' => 'p1'], 'entry' => 7])]);

        $result = $target->call('page.create', ['layout' => 'acme/base/Page', 'translations' => ['de' => ['title' => 'Jobs']]]);

        self::assertSame(['id' => 'p1'], $result);
        self::assertCount(1, $this->requests);
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame(self::URL . '/api/v1/page.create', $this->requests[0]['url']);
        self::assertSame('{"layout":"acme/base/Page","translations":{"de":{"title":"Jobs"}}}', $this->requests[0]['body']);
        self::assertSame('Bearer secret', $this->requests[0]['headers']['authorization']);
        self::assertSame('application/json', $this->requests[0]['headers']['content-type']);
    }

    public function testAsksAQueryAgainAsGetAfter405(): void
    {
        $target = $this->target([
            self::problem(405, 'method-not-allowed', 'Use GET.'),
            self::json(['data' => ['id' => 'p2', 'slug' => 'karriere']]),
        ]);

        $result = $target->call('page.slug', ['path' => '/karriere', 'published' => true, 'ids' => ['a', 'b'], 'none' => null]);

        self::assertSame(['id' => 'p2', 'slug' => 'karriere'], $result);
        self::assertSame(['POST', 'GET'], array_column($this->requests, 'method'));
        self::assertSame(self::URL . '/api/v1/page.slug?path=%2Fkarriere&published=true&ids%5B%5D=a&ids%5B%5D=b', $this->requests[1]['url']);
    }

    public function testEncodesAQueryStringLikeAForm(): void
    {
        self::assertSame('', RemoteTarget::query([]));
        self::assertSame('a=1&b=false&c%5Bd%5D=x&c%5Be%5D%5B%5D=2', RemoteTarget::query(['a' => 1, 'b' => false, 'c' => ['d' => 'x', 'e' => [2]]]));
    }

    public function testUploadsAFileAsMultipartAndGivesItsToken(): void
    {
        $file = $this->get(ProjectPaths::class)->var('note.txt');
        file_put_contents($file, 'hello');
        $target = $this->target([self::json(['data' => ['upload' => 'tok', 'name' => 'note.txt', 'size' => 5]], 201)]);

        self::assertSame(['token' => 'tok'], $target->upload($file));
        self::assertSame(self::URL . '/api/v1/uploads', $this->requests[0]['url']);
        self::assertStringStartsWith('multipart/form-data; boundary=', $this->requests[0]['headers']['content-type']);
        self::assertStringContainsString('name="file"; filename="note.txt"', $this->requests[0]['body']);
        self::assertStringContainsString('hello', $this->requests[0]['body']);
    }

    public function testUndoesWhatRanWhenALaterStepFails(): void
    {
        $target = $this->target([
            self::json(['data' => ['id' => 'p1'], 'entry' => 11]),
            self::json(['data' => ['id' => 'p2'], 'entry' => 12]),
            self::json(['data' => ['tree' => []]]),
            self::problem(422, 'invalid-input', 'The input is not valid.', [['pointer' => '/title', 'message' => 'Give a title.']]),
            self::json(['data' => []]),
            self::json(['data' => []]),
        ]);
        $seeder = $this->get(Seeder::class);
        $steps = [
            ['page.create', ['layout' => 'x'], 'a'],
            ['page.create', ['layout' => 'x', 'parentId' => '${a.id}'], 'b'],
            ['page.tree', [], null],
            ['page.rename', ['id' => '${b.id}'], null],
        ];

        try {
            $seeder->run($steps, null, $target);
            self::fail('Expected a SeedException.');
        } catch (SeedException $error) {
            self::assertSame("Step 4 (page.rename) has invalid input:\n  /title: Give a title.\nUndone on https://www.example.com: page.create, page.create.", $error->getMessage());
        }

        self::assertSame('{"layout":"x","parentId":"p1"}', $this->requests[1]['body']);
        self::assertSame([self::URL . '/api/v1/action.undo', self::URL . '/api/v1/action.undo'], array_column(\array_slice($this->requests, 4), 'url'));
        self::assertSame(['{"id":12}', '{"id":11}'], array_column(\array_slice($this->requests, 4), 'body'));
    }

    public function testNamesWhatItCouldNotUndo(): void
    {
        $target = $this->target([
            self::json(['data' => ['id' => 'p1'], 'entry' => 11]),
            self::problem(403, 'access-denied', 'You may not publish.'),
            self::problem(409, 'conflict', 'The page has changed since.'),
        ]);

        try {
            $this->get(Seeder::class)->run([['page.create', [], null], ['page.publish', ['ids' => []], null]], null, $target);
            self::fail('Expected a SeedException.');
        } catch (SeedException $error) {
            self::assertSame("Step 2 (page.publish) failed: HTTP 403: You may not publish. The user of the token may not do this.\nCould not undo on https://www.example.com, check there:\n  page.create (entry 11): HTTP 409: The page has changed since.", $error->getMessage());
        }
    }

    public function testExplainsABadTokenAndABadAddress(): void
    {
        $target = $this->target([self::problem(401, 'unauthorized', 'Sign in.'), new MockResponse('<html>', ['http_code' => 200]), new MockResponse('', ['error' => 'Could not resolve host'])]);

        try {
            $target->call('page.tree', []);
            self::fail('Expected a RemoteException.');
        } catch (RemoteException $error) {
            self::assertSame(401, $error->status);
            self::assertStringContainsString('create one with user:token on that installation', $error->getMessage());
        }

        try {
            $target->call('page.tree', []);
            self::fail('Expected a RemoteException.');
        } catch (RemoteException $error) {
            self::assertStringContainsString('did not answer with JSON', $error->getMessage());
        }

        try {
            $target->call('page.tree', []);
            self::fail('Expected a RemoteException.');
        } catch (RemoteException $error) {
            self::assertStringContainsString('could not be reached', $error->getMessage());
            self::assertInstanceOf(TransportException::class, $error->getPrevious());
        }
    }

    public function testWantsHttpsUnlessLocal(): void
    {
        self::assertSame('http://site.fb.localhost', new RemoteTarget('http://site.fb.localhost/', 't', new MockHttpClient())->url());

        $this->expectException(SeedException::class);
        $this->expectExceptionMessage('http://www.example.com is no address of a website');
        new RemoteTarget('http://www.example.com', 't', new MockHttpClient());
    }

    public function testTheCommandRunsAFileThereWithTheTokenFromTheEnvironment(): void
    {
        $file = $this->get(ProjectPaths::class)->var('remote.yaml');
        file_put_contents($file, <<<'YAML'
            - page.create: { layout: acme/base/Page, translations: { de: { title: Jobs } } }
              as: jobs
            - page.rename: { id: '${jobs.id}', translations: { de: { title: Karriere } } }
            YAML);
        $client = $this->client([self::json(['data' => ['id' => 'p1'], 'entry' => 1]), self::json(['data' => ['id' => 'p1'], 'entry' => 2])]);
        $tester = new CommandTester(new SeedCommand($this->get(Seeder::class), $client, [SeedCommand::TOKEN_VARIABLE => 'from-env']));

        self::assertSame(0, $tester->execute(['file' => [$file], '--url' => self::URL . '/']), $tester->getDisplay());
        self::assertStringContainsString('Ran 2 step(s) on https://www.example.com.', $tester->getDisplay());
        self::assertSame('Bearer from-env', $this->requests[0]['headers']['authorization']);
        self::assertSame('{"id":"p1","translations":{"de":{"title":"Karriere"}}}', $this->requests[1]['body']);
    }

    public function testTheCommandNeedsATokenForAUrl(): void
    {
        $tester = new CommandTester(new SeedCommand($this->get(Seeder::class), $this->client([]), []));

        self::assertSame(1, $tester->execute(['file' => ['none.yaml'], '--url' => self::URL], ['interactive' => false]));
        self::assertStringContainsString('--url needs an API token', $tester->getDisplay());
        self::assertSame([], $this->requests);
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function target(array $responses): RemoteTarget
    {
        return new RemoteTarget(self::URL, 'secret', $this->client($responses));
    }

    /**
     * A client that answers in order and records every request.
     *
     * @param list<MockResponse> $responses
     */
    private function client(array $responses): MockHttpClient
    {
        $this->requests = [];

        return new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $headers = [];
            $normalized = $options['normalized_headers'] ?? [];

            foreach (\is_array($normalized) ? $normalized : [] as $name => $lines) {
                $line = \is_array($lines) ? ($lines[0] ?? null) : null;

                if (\is_string($line)) {
                    $headers[(string) $name] = trim(substr($line, \strlen((string) $name) + 1));
                }
            }

            $body = $options['body'] ?? '';

            if ($body instanceof Closure) {
                $chunks = '';

                while (\is_string($chunk = $body(8192)) && '' !== $chunk) {
                    $chunks .= $chunk;
                }

                $body = $chunks;
            }

            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => \is_string($body) ? $body : '', 'headers' => $headers];

            return array_shift($responses) ?? throw new \LogicException('No response left for ' . $method . ' ' . $url);
        });
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($data, \JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/json']]);
    }

    /**
     * @param list<array{pointer: string, message: string}> $errors
     */
    private static function problem(int $status, string $code, string $detail, array $errors = []): MockResponse
    {
        return new MockResponse(json_encode(['type' => 'about:blank', 'status' => $status, 'code' => $code, 'detail' => $detail, ...([] === $errors ? [] : ['errors' => $errors])], \JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/problem+json']]);
    }
}
