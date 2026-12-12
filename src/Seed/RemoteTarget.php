<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Seed;

use Frootbox\Core\Action\InvalidInputException;
use Frootbox\Core\Api\ApiHandler;
use Frootbox\Core\Hub\HubAddress;
use Frootbox\Core\Media\UploadHandler;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Another installation, over its REST API with a Bearer token (decision
 * 0407): actions as POST with JSON, queries as GET with a query string,
 * uploads as multipart to /api/v1/uploads. Results are the "data" of the
 * answers, the same normalized values as locally.
 *
 * There is no transaction over HTTP. If a step fails, the actions that
 * ran are undone in reverse order with action.undo and the "entry" of
 * their answers (decision 0176); what cannot be undone is named.
 */
final class RemoteTarget implements Target
{
    private readonly HttpClientInterface $client;

    /** @var list<array{string, int}> Name and log entry of each undoable action that ran */
    private array $entries = [];

    /**
     * @throws SeedException for an address that is no website
     */
    public function __construct(
        private readonly string $url,
        #[\SensitiveParameter]
        private readonly string $token,
        ?HttpClientInterface $client = null,
    ) {
        $this->client = $client ?? HttpClient::create(['timeout' => 60, 'max_redirects' => 0]);
        $scheme = parse_url($url, \PHP_URL_SCHEME);

        if (1 !== preg_match('#^https?://[^/?\#]+(/[^?\#]*)?$#', $url) || ('https' !== $scheme && !HubAddress::isLocal($url))) {
            throw new SeedException(\sprintf('%s is no address of a website. Give it as https://www.example.com; only a local address may go without HTTPS.', $url));
        }
    }

    /**
     * The address without a trailing slash.
     */
    public function url(): string
    {
        return rtrim($this->url, '/');
    }

    public function run(callable $steps): mixed
    {
        $this->entries = [];

        try {
            return $steps();
        } catch (SeedException $error) {
            throw new SeedException($error->getMessage() . "\n" . $this->undo(), previous: $error);
        }
    }

    public function call(string $name, array $input): mixed
    {
        // Actions and queries share one address, the API tells them apart
        // by the method, and only it knows which is which. An action is the
        // common case, so POST goes first; a query answers 405 before
        // anything runs, then the same input goes as a query string.
        $url = $this->url() . ApiHandler::PREFIX . '/' . $name;

        try {
            $answer = $this->request('POST', $url, ['Content-Type' => 'application/json'], json_encode($input, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        } catch (RemoteException $error) {
            if (405 !== $error->status) {
                throw $error;
            }

            $query = self::query($input);
            $answer = $this->request('GET', $url . ('' === $query ? '' : '?' . $query));
        }

        if (\is_int($answer['entry'] ?? null)) {
            $this->entries[] = [$name, $answer['entry']];
        }

        return $answer['data'] ?? null;
    }

    public function upload(string $file): array
    {
        $form = new FormDataPart(['file' => DataPart::fromPath($file)]);
        $contentType = $form->getPreparedHeaders()->get('Content-Type')?->getBodyAsString() ?? 'multipart/form-data';
        $answer = $this->request('POST', $this->url() . UploadHandler::PATH, ['Content-Type' => $contentType], $form->bodyToString());
        $token = \is_array($answer['data'] ?? null) ? ($answer['data']['upload'] ?? null) : null;

        return ['token' => \is_string($token) ? $token : throw RemoteException::badAnswer($this->url() . UploadHandler::PATH)];
    }

    /**
     * The query string of a query: strings as they are, booleans as
     * "true"/"false", lists with "[]", maps with "[key]", as a form would.
     *
     * @param array<mixed> $input
     */
    public static function query(array $input, string $prefix = ''): string
    {
        $parts = [];

        foreach ($input as $key => $value) {
            $name = '' === $prefix ? (string) $key : $prefix . '[' . (array_is_list($input) ? '' : $key) . ']';

            if (\is_array($value)) {
                $part = self::query($value, $name);

                if ('' !== $part) {
                    $parts[] = $part;
                }

                continue;
            }

            if (!\is_scalar($value)) {
                continue;
            }

            $parts[] = rawurlencode($name) . '=' . rawurlencode(\is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
        }

        return implode('&', $parts);
    }

    /**
     * Undoes the actions that ran, last first. Gives a report for the error.
     */
    private function undo(): string
    {
        if ([] === $this->entries) {
            return \sprintf('Nothing to undo on %s.', $this->url());
        }

        $undone = [];
        $kept = [];

        foreach (array_reverse($this->entries) as [$name, $entry]) {
            try {
                $this->request('POST', $this->url() . ApiHandler::PREFIX . '/action.undo', ['Content-Type' => 'application/json'], json_encode(['id' => $entry], \JSON_THROW_ON_ERROR));
                $undone[] = $name;
            } catch (RemoteException|InvalidInputException $error) {
                $kept[] = \sprintf('%s (entry %d): %s', $name, $entry, $error->getMessage());
            }
        }

        $this->entries = [];
        $report = [] === $undone ? '' : \sprintf('Undone on %s: %s.', $this->url(), implode(', ', $undone));

        if ([] !== $kept) {
            $report .= ([] === $undone ? '' : "\n") . \sprintf("Could not undo on %s, check there:\n  %s", $this->url(), implode("\n  ", $kept));
        }

        return $report;
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<mixed> The decoded answer
     *
     * @throws RemoteException
     * @throws InvalidInputException
     */
    private function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $options = [
            'headers' => ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $this->token, ...$headers],
            ...null === $body ? [] : ['body' => $body],
        ];

        try {
            $response = $this->client->request($method, $url, $options);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $error) {
            throw RemoteException::unreachable($url, $error);
        }

        $data = json_decode($content, true);

        if ($status >= 400) {
            if (!\is_array($data)) {
                throw $status >= 500 ? RemoteException::refused($status, 'the server failed, see its log') : RemoteException::badAnswer($url);
            }

            if ('invalid-input' === ($data['code'] ?? null) && \is_array($data['errors'] ?? null)) {
                $errors = [];

                foreach ($data['errors'] as $item) {
                    if (\is_array($item) && \is_string($item['message'] ?? null)) {
                        $pointer = \is_string($item['pointer'] ?? null) ? $item['pointer'] : '';
                        $errors['/' === $pointer ? '' : $pointer] = $item['message'];
                    }
                }

                throw new InvalidInputException(basename($url), $errors);
            }

            $detail = \is_string($data['detail'] ?? null) ? $data['detail'] : (\is_string($data['title'] ?? null) ? $data['title'] : 'no reason given');

            throw RemoteException::refused($status, $detail);
        }

        if (!\is_array($data)) {
            throw RemoteException::badAnswer($url);
        }

        return $data;
    }
}
