<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Theme;

use Frootbox\Core\Extension\Registry;
use Psr\Container\ContainerInterface;

/**
 * The fonts of extensions (decision 0252), read from their sources when
 * first needed and again after every action, which may have imported or
 * removed one (ForgetExtensionFonts). So a design chooses a font imported
 * earlier in the same run, e.g. in a seed.
 */
final class ExtensionFonts
{
    /** @var array<string, Font>|null */
    private ?array $fonts = null;

    public function __construct(
        private readonly Registry $registry,
        private readonly ContainerInterface $container,
    ) {}

    /**
     * @return array<string, Font> By key
     */
    public function fonts(): array
    {
        if (null === $this->fonts) {
            $fonts = [];

            foreach ($this->registry->items(Fonts::class) as $item) {
                $source = $this->container->get($item->source);

                if ($source instanceof FontSource) {
                    $fonts = [...$fonts, ...array_column($source->fonts(), null, 'key')];
                }
            }

            $this->fonts = $fonts;
        }

        return $this->fonts;
    }

    public function forget(): void
    {
        $this->fonts = null;
    }
}
