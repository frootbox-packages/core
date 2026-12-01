<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Tests\Error;

use Frootbox\Core\Application;
use Frootbox\Core\Config\ConfigException;
use Frootbox\Core\Config\ConfigLoader;
use Frootbox\Core\Config\Environment;
use Frootbox\Core\Error\ErrorDetails;
use Frootbox\Core\Error\ErrorPageRenderer;
use Frootbox\Core\Error\SetupError;
use Frootbox\Core\Http\ResponseEmitter;
use Frootbox\Core\ProjectPaths;
use Frootbox\Core\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A website without its configuration, e.g. uploaded without .env
 * (decision 0374), says what to do instead of an empty 500.
 */
#[CoversClass(SetupError::class)]
#[CoversClass(ErrorPageRenderer::class)]
#[CoversClass(ConfigLoader::class)]
#[CoversClass(Application::class)]
#[UsesClass(Environment::class)]
#[UsesClass(ErrorDetails::class)]
#[UsesClass(ProjectPaths::class)]
#[UsesClass(ResponseEmitter::class)]
final class SetupErrorTest extends TestCase
{
    private const string APP_YAML = "app:\n  name: Testsite\ndatabase:\n  url: '%env(DATABASE_URL)%'\n";

    private ?TemporaryProject $project = null;

    private string|false $errorLog = false;

    protected function setUp(): void
    {
        // serve() writes the reason to the error log of PHP.
        $this->errorLog = ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        $this->project?->remove();

        if (false !== $this->errorLog) {
            ini_set('error_log', $this->errorLog);
        }
    }

    public function testAWebsiteWithoutEnvSaysSo(): void
    {
        $html = $this->serve();

        self::assertStringContainsString('Diese Website ist noch nicht eingerichtet', $html);
        self::assertStringContainsString('<code>.env</code>', $html);
        self::assertStringNotContainsString('DATABASE_URL', $html, 'No details live.');
    }

    public function testABuildWithEnvLiveNamesTheFileToRename(): void
    {
        $this->project = TemporaryProject::create(self::APP_YAML);
        file_put_contents($this->project->root . '/.env.live', "APP_ENV=prod\n");

        $html = $this->serve();

        self::assertStringContainsString('Diese Website ist fast fertig', $html);
        self::assertStringContainsString('Benenne sie in <code>.env</code> um', $html);
    }

    public function testAWrongConfigurationKeepsItsReasonInTheLogLive(): void
    {
        $this->project = TemporaryProject::create(self::APP_YAML, "APP_ENV=prod\n");

        $html = $this->serve();

        self::assertStringContainsString('Die Konfiguration der Website hat einen Fehler', $html);
        self::assertStringContainsString('Fehlerprotokoll', $html);
        self::assertStringNotContainsString('DATABASE_URL', $html);
    }

    public function testDevelopmentShowsTheReason(): void
    {
        $this->project = TemporaryProject::create(self::APP_YAML, "APP_ENV=dev\n");

        $html = $this->serve();

        self::assertStringContainsString('Die Konfiguration der Website hat einen Fehler', $html);
        self::assertStringContainsString('Environment variable &quot;DATABASE_URL&quot; is not set.', $html);
    }

    public function testTheResponseIsATemporaryErrorNoOneKeeps(): void
    {
        $this->project = TemporaryProject::create(self::APP_YAML);

        $response = SetupError::of(new ProjectPaths($this->project->root), new ConfigException('Environment variable "DATABASE_URL" is not set.'))->response(false);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('noindex', $response->getHeaderLine('X-Robots-Tag'));
    }

    public function testTheEnvironmentOfAFailedConfigurationIsProductionUnlessDevIsSure(): void
    {
        $this->project = TemporaryProject::create(self::APP_YAML);
        $paths = new ProjectPaths($this->project->root);

        self::assertSame(Environment::Production, ConfigLoader::environment($paths));
        self::assertSame(Environment::Development, ConfigLoader::environment($paths, ['APP_ENV' => 'dev']));

        file_put_contents($this->project->root . '/.env', "APP_ENV=dev\n");
        self::assertSame(Environment::Development, ConfigLoader::environment($paths));

        file_put_contents($this->project->root . '/.env', "APP_ENV=\"dev\n");
        self::assertSame(Environment::Production, ConfigLoader::environment($paths), 'A broken .env is no proof of development.');
    }

    private function serve(): string
    {
        $this->project ??= TemporaryProject::create(self::APP_YAML);

        ob_start();
        Application::serve($this->project->root, []);

        return (string) ob_get_clean();
    }
}
