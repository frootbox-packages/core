<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\View;

use Frootbox\Core\Extension\Extensions;
use Frootbox\Core\Theme\Theme;
use Frootbox\Core\Theme\ThemeChain;
use Twig\Error\LoaderError;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * Loads Twig files by their absolute path, as resolved through the theme
 * chain by the ComponentLoader, and partials of the themes by name
 * (decision 0108):
 *
 *     {% include '@theme/header.twig' %}
 *
 * finds partials/header.twig in the active theme or else its parents,
 * and last in partials/ of the core, which brings a few for every theme
 * to override, e.g. consent/banner.twig (decision 0264).
 *
 * An extension shares markup between the views of its blocks by the
 * name of its package (decision 0429):
 *
 *     {% include '@frootbox/forms/form.twig' %}
 *
 * finds overrides/frootbox/forms/partials/form.twig in the active theme
 * or else its parents, like a view of a block (decision 0095), and last
 * partials/form.twig of the extension.
 */
final class FileLoader implements LoaderInterface
{
    public const string NAMESPACE = '@theme/';

    private const string PARTIAL = '/^@theme\/(?:[A-Za-z0-9_-]+\/)*[A-Za-z0-9_-]+\.twig$/';

    /** @<vendor>/<package>/<path>, the name of the package as Composer writes it */
    private const string OWN = '/^@([a-z0-9][a-z0-9_.-]*\/[a-z0-9][a-z0-9_.-]*)\/((?:[A-Za-z0-9_-]+\/)*[A-Za-z0-9_-]+\.twig)$/';

    /** The partials of the core, after those of the themes */
    public const string CORE = __DIR__ . '/../../partials';

    public function __construct(
        private readonly ThemeChain $themes = new ThemeChain(),
        private readonly Extensions $extensions = new Extensions(),
    ) {}

    public function getSourceContext(string $name): Source
    {
        $file = $this->file($name);

        return new Source((string) file_get_contents($file), $name, $file);
    }

    public function getCacheKey(string $name): string
    {
        return $this->file($name);
    }

    public function isFresh(string $name, int $time): bool
    {
        return filemtime($this->file($name)) < $time;
    }

    public function exists(string $name): bool
    {
        return null !== $this->find($name);
    }

    private function find(string $name): ?string
    {
        if (str_starts_with($name, self::NAMESPACE)) {
            return 1 === preg_match(self::PARTIAL, $name) ? $this->partial(substr($name, \strlen(self::NAMESPACE))) : null;
        }

        if (1 === preg_match(self::OWN, $name, $match)) {
            return $this->own($match[1], $match[2]);
        }

        return str_starts_with($name, '/') && str_ends_with($name, '.twig') && is_file($name) ? $name : null;
    }

    private function partial(string $path): ?string
    {
        foreach ($this->themes->themes as $theme) {
            $file = $theme->path . '/partials/' . $path;

            if (is_file($file)) {
                return $file;
            }
        }

        $file = self::CORE . '/' . $path;

        return is_file($file) ? (string) realpath($file) : null;
    }

    private function own(string $package, string $path): ?string
    {
        $extension = $this->extensions->get($package);

        if (null === $extension) {
            return null;
        }

        foreach ($this->themes->themes as $theme) {
            $file = $theme->path . '/overrides/' . $package . '/partials/' . $path;

            if (is_file($file)) {
                return $file;
            }
        }

        $file = $extension->path . '/partials/' . $path;

        return is_file($file) ? $file : null;
    }

    private function file(string $name): string
    {
        $file = $this->find($name);

        if (null !== $file) {
            return $file;
        }

        if (1 === preg_match(self::OWN, $name, $match)) {
            throw new LoaderError(null === $this->extensions->get($match[1])
                ? \sprintf('The partial "%s" belongs to the extension %s, which is not installed.', $name, $match[1])
                : \sprintf('The partial "%s" does not exist. Looked in partials/ of %s and in overrides/%s/partials/ of the themes.', $name, $match[1], $match[1]));
        }

        if (!str_starts_with($name, self::NAMESPACE)) {
            throw new LoaderError(\sprintf('The template "%s" does not exist.', $name));
        }

        throw new LoaderError(1 === preg_match(self::PARTIAL, $name)
            ? \sprintf(
                'The partial "%s" does not exist. Looked in partials/ of %s and of the core.',
                $name,
                [] === $this->themes->themes ? 'no theme, there is no active one' : implode(', ', array_map(static fn(Theme $theme): string => $theme->name, $this->themes->themes)),
            )
            : \sprintf('"%s" is no valid partial name: letters, digits, "-", "_" and "/", ending in .twig, e.g. "@theme/header.twig".', $name));
    }
}
