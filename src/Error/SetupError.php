<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Error;

use Frootbox\Core\Config\ConfigException;
use Frootbox\Core\ProjectPaths;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * The website cannot start because its configuration is missing or wrong
 * (decision 0374), e.g. after an upload without .env. Before the
 * configuration there is neither a logger nor a theme, so the plain page
 * of the core says what to do instead of an empty 500.
 */
final class SetupError extends RuntimeException
{
    /** No .env, but the .env.live of a build of the workbench. */
    public const string ENV_LIVE = 'env-live';

    /** No .env at all. */
    public const string ENV_MISSING = 'env-missing';

    /** .env exists, something else in the configuration is wrong. */
    public const string CONFIG = 'config';

    private function __construct(public readonly string $reason, ConfigException $previous)
    {
        parent::__construct($previous->getMessage(), 0, $previous);
    }

    public static function of(ProjectPaths $paths, ConfigException $error): self
    {
        $reason = match (true) {
            is_file($paths->root . '/.env') => self::CONFIG,
            is_file($paths->root . '/.env.live') => self::ENV_LIVE,
            default => self::ENV_MISSING,
        };

        return new self($reason, $error);
    }

    /**
     * 503: the website is not broken for good, and search engines keep
     * what they know of it. $showDetails only in development.
     */
    public function response(bool $showDetails): ResponseInterface
    {
        return new Response(503, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
        ], new ErrorPageRenderer()->render(503, $this, $showDetails));
    }
}
