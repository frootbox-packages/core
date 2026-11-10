<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Cache;

use Frootbox\Core\Cache\CacheFolder;
use Frootbox\Core\Cache\DeployedCode;
use Frootbox\Core\ProjectPaths;
use Frootbox\Core\Tests\Support\FixedSource;
use Frootbox\Core\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * After an upload or composer update, production builds its cache anew
 * without cache:clear (decision 0366).
 */
#[CoversClass(DeployedCode::class)]
#[CoversClass(CacheFolder::class)]
#[CoversClass(ProjectPaths::class)]
final class DeployedCodeTest extends TestCase
{
    private TemporaryProject $project;

    private ProjectPaths $paths;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::create();
        $this->paths = new ProjectPaths($this->project->root);
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    public function testEmptiesTheCacheOnlyWhenTheCodeChanged(): void
    {
        $source = $this->source('installed-1');
        self::assertTrue(DeployedCode::check([$source], $this->paths), 'Nothing remembered yet.');

        $this->fill();
        self::assertFalse(DeployedCode::check([$source], $this->paths));
        self::assertFileExists($this->paths->var('cache/twig/ab/template.php'));

        $source->fingerprint = 'installed-2';
        self::assertTrue(DeployedCode::check([$source], $this->paths), 'composer update');
        self::assertFileDoesNotExist($this->paths->var('cache/twig/ab/template.php'));
        self::assertFileDoesNotExist($this->paths->var('cache/pages/de/index.html'));
    }

    public function testANewBuildEmptiesTheCacheEvenWithTheSamePackages(): void
    {
        $source = $this->source('installed');
        file_put_contents($this->project->root . '/BUILD', "website-20261110-054939\n");
        DeployedCode::check([$source], $this->paths);
        $this->fill();

        // An upload of only what changed may leave vendor/composer/installed.json as it was.
        file_put_contents($this->project->root . '/BUILD', "website-20261110-071131\n");

        self::assertTrue(DeployedCode::check([$source], $this->paths));
        self::assertFileDoesNotExist($this->paths->var('cache/twig/ab/template.php'));
        self::assertFalse(DeployedCode::check([$source], $this->paths));
    }

    public function testClearingByHandKeepsWhatTheCacheWasFilledWith(): void
    {
        $source = $this->source('installed');
        DeployedCode::check([$source], $this->paths);
        $this->fill();

        self::assertSame(2, new CacheFolder($this->paths)->clear());
        self::assertFalse(DeployedCode::check([$source], $this->paths), 'Not emptied once more on the next request.');
    }

    private function fill(): void
    {
        foreach (['twig/ab/template.php', 'pages/de/index.html'] as $file) {
            @mkdir(\dirname($this->paths->var('cache/' . $file)), 0o775, true);
            file_put_contents($this->paths->var('cache/' . $file), 'cached');
        }
    }

    private function source(string $fingerprint): FixedSource
    {
        return new FixedSource($fingerprint);
    }
}
