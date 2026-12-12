<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Theme;

use Frootbox\Core\Extension\Extensions;

/**
 * The active theme and its parents, most specific first, e.g.
 * acme/website → frootbox/library → frootbox/base.
 *
 * The active theme is set in config/app.yaml: "theme: acme/website".
 */
final readonly class ThemeChain
{
    /**
     * @param list<Theme>         $themes     Active theme first
     * @param array<string, Font> $added      Fonts of extensions by key (decision 0252)
     * @param ExtensionFonts|null $extensions Fonts of extensions read when needed, also those
     *                                        imported after the chain was built (decision 0375)
     */
    public function __construct(public array $themes = [], public array $added = [], public ?ExtensionFonts $extensions = null) {}

    /**
     * The same themes with fonts of extensions (decision 0252); a font of
     * a theme with the same key wins.
     *
     * @param list<Font> $fonts
     */
    public function withFonts(array $fonts): self
    {
        return new self($this->themes, [...$this->added, ...array_column($fonts, null, 'key')], $this->extensions);
    }

    /**
     * The same themes with the fonts of extensions as they are when
     * asked, not when the chain was built (decision 0375).
     */
    public function withExtensionFonts(ExtensionFonts $fonts): self
    {
        return new self($this->themes, $this->added, $fonts);
    }

    public static function resolve(Extensions $extensions, ?string $active): self
    {
        if (null === $active || '' === $active) {
            return new self();
        }

        $themes = [];
        $name = $active;

        while (null !== $name) {
            if (isset($themes[$name])) {
                throw new ThemeException(\sprintf('The themes %s inherit from each other in a circle.', implode(' → ', [...array_keys($themes), $name])));
            }

            $package = $extensions->get($name);

            if (null === $package) {
                throw new ThemeException($name === $active
                    ? \sprintf('The theme %s from config/app.yaml is not installed.', $name)
                    : \sprintf('The theme %s needs its parent %s, which is not installed.', array_key_last($themes), $name));
            }

            $theme = Theme::fromPackage($package)
                ?? throw new ThemeException(\sprintf('%s is not a theme: its frootbox.yaml has no "theme:" section.', $name));
            $themes[$name] = $theme;
            $name = $theme->parent;
        }

        $chain = new self(array_values($themes));
        $chain->check();

        return $chain;
    }

    public function active(): ?Theme
    {
        return $this->themes[0] ?? null;
    }

    /**
     * The icon of the most specific theme that has one (decision 0318).
     */
    public function icon(): ?string
    {
        foreach ($this->themes as $theme) {
            if (null !== $theme->icon) {
                return $theme->icon;
            }
        }

        return null;
    }

    public function contains(string $package): bool
    {
        return array_any($this->themes, static fn(Theme $theme): bool => $theme->name === $package);
    }

    /**
     * The frames of the design page by name (decision 0208): of the first
     * theme in the chain that names the list, the child first.
     *
     * @param Frame::PLACES|Frame::SURFACES $list
     *
     * @return array<string, Frame>
     */
    public function frames(string $list): array
    {
        foreach ($this->themes as $theme) {
            $frames = Frame::PLACES === $list ? $theme->places : $theme->surfaces;

            if (null !== $frames) {
                return $frames;
            }
        }

        return [];
    }

    /**
     * All tokens, children overriding their parents.
     *
     * @return array<string, string>
     */
    public function tokens(): array
    {
        $tokens = [];

        foreach (array_reverse($this->themes) as $theme) {
            $tokens = [...$tokens, ...$theme->tokens];
        }

        return $tokens;
    }

    /**
     * The tokens editors may change, by name, children overriding their
     * parents (decision 0127). Contrast names the full token.
     *
     * @return array<string, TokenDefinition>
     */
    public function definitions(): array
    {
        $definitions = [];

        foreach (array_reverse($this->themes) as $theme) {
            $definitions = [...$definitions, ...$theme->definitions];
        }

        foreach ($definitions as $name => $definition) {
            if (null !== $definition->contrast) {
                $definitions[$name] = $definition->withContrast($this->contrastOf($name, $definition->contrast, $definitions));
            }
        }

        return $definitions;
    }

    /**
     * The fields with content for every page as the manifests describe
     * them, by name (decision 0128); a child replaces a field of the same
     * name or drops it with false (decision 0386).
     *
     * @return array<string, array<mixed>>
     */
    public function fields(): array
    {
        $fields = [];

        foreach (array_reverse($this->themes) as $theme) {
            $fields = [...$fields, ...$theme->fields];
        }

        return array_filter($fields, \is_array(...));
    }

    /**
     * The fonts a font token can choose: the system fonts, those of
     * extensions (decision 0252), then those of the themes, children
     * overriding their parents.
     *
     * @return array<string, Font>
     */
    public function fonts(): array
    {
        $fonts = [...Font::system(), ...$this->extensions?->fonts() ?? [], ...$this->added];

        foreach (array_reverse($this->themes) as $theme) {
            $fonts = [...$fonts, ...$theme->fonts];
        }

        return $fonts;
    }

    /**
     * The sizes editors may give a paragraph of rich text, by name in the
     * order of the parents; a child replaces a size of the same name or
     * drops it with false (decision 0397).
     *
     * @return array<string, TextSize>
     */
    public function textSizes(): array
    {
        $sizes = [];

        foreach (array_reverse($this->themes) as $theme) {
            $sizes = [...$sizes, ...$theme->textSizes];
        }

        return array_filter($sizes, static fn(TextSize|false $size): bool => false !== $size);
    }

    /**
     * The widths of the tablet and the phone in the preview: the most
     * specific theme that names one wins, else the defaults (decision 0410).
     *
     * @return array{tablet: int, phone: int}
     */
    public function preview(): array
    {
        $widths = [];

        foreach (array_reverse($this->themes) as $theme) {
            $widths = [...$widths, ...$theme->preview];
        }

        return ['tablet' => $widths['tablet'] ?? Theme::SCREENS['tablet'], 'phone' => $widths['phone'] ?? Theme::SCREENS['phone']];
    }

    /**
     * The text sizes a field offers by its setting "sizes": true for all,
     * a list of names for those, false for none; left out gives what
     * $byDefault says (decisions 0397 and 0399).
     *
     * @return array<string, TextSize>
     */
    public function offeredSizes(mixed $setting, bool $byDefault): array
    {
        $setting ??= $byDefault;

        return match (true) {
            true === $setting => $this->textSizes(),
            \is_array($setting) => array_filter($this->textSizes(), static fn(TextSize $size): bool => \in_array($size->name, $setting, true)),
            default => [],
        };
    }

    /**
     * The classes of the text sizes, e.g.
     * ".text-size-large{font-size:var(--size-l);}".
     */
    public function textSizeCss(): string
    {
        $tokens = $this->tokens();

        return implode('', array_map(static fn(TextSize $size): string => $size->css($tokens), $this->textSizes()));
    }

    /**
     * The tokens of each script, children overriding their parents per
     * token (decision 0159).
     *
     * @return array<string, array<string, string>>
     */
    public function scripts(): array
    {
        $scripts = [];

        foreach (array_reverse($this->themes) as $theme) {
            foreach ($theme->scripts as $script => $tokens) {
                $scripts[$script] = [...$scripts[$script] ?? [], ...$tokens];
            }
        }

        return $scripts;
    }

    /**
     * The tokens as CSS variables, e.g. ":root{--color-primary:#0a6e4f;}".
     * Overrides are values editors chose; those the themes do not
     * describe or that do not fit are left out. The tokens of a script
     * follow for the languages written in it, e.g.
     * ":lang(ar),:lang(fa){--font-body:…;}", after a rule that gives the
     * other languages the values of :root back (decision 0159).
     *
     * @param array<string, string>       $overrides
     * @param array<string, list<string>> $languages Language codes by script
     */
    public function css(array $overrides = [], array $languages = []): string
    {
        $resolved = $this->resolved($overrides);

        if ([] === $resolved) {
            return '';
        }

        $definitions = $this->definitions();
        $fonts = $this->fonts();
        $lines = '';

        foreach ($resolved as $name => $value) {
            $lines .= '--' . $name . ':' . $value . ';';
        }

        $css = ':root{' . $lines . '}';
        $all = array_merge(...array_values($languages));

        foreach ($this->scripts() as $script => $values) {
            $codes = $languages[$script] ?? [];

            if ([] === $codes || [] === $values) {
                continue;
            }

            $lines = '';
            $reset = '';

            foreach ($values as $name => $value) {
                // A font key such as "serif" becomes its family, anything else stays as written.
                $definition = $definitions[$name] ?? null;
                $lines .= '--' . $name . ':' . (null !== $definition && null === $definition->problem($value, $fonts) ? $definition->css($value, $fonts) : $value) . ';';
                $reset .= '--' . $name . ':' . $resolved[$name] . ';';
            }

            // Content of another language inside, e.g. a German fallback on an Arabic page, gets the values back.
            $others = array_values(array_diff($all, $codes));

            if ([] !== $others) {
                $css .= self::lang($others) . '{' . $reset . '}';
            }

            $css .= self::lang($codes) . '{' . $lines . '}';
        }

        return $css;
    }

    /**
     * The values of all tokens as CSS, by name: a described token with
     * the value editors chose if it fits, a choice as its CSS value, a
     * font as its family (decision 0127).
     *
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    public function resolved(array $overrides = []): array
    {
        $tokens = $this->tokens();

        if ([] === $tokens) {
            return [];
        }

        $definitions = $this->definitions();
        $fonts = $this->fonts();
        $resolved = [];

        foreach ($tokens as $name => $value) {
            $definition = $definitions[$name] ?? null;

            if (null !== $definition) {
                $override = $overrides[$name] ?? null;
                $value = $definition->css(null !== $override && null === $definition->problem($override, $fonts) ? $override : $value, $fonts);
            }

            $resolved[$name] = $value;
        }

        return $resolved;
    }

    /**
     * @param list<string> $codes
     */
    private static function lang(array $codes): string
    {
        return implode(',', array_map(static fn(string $code): string => ':lang(' . $code . ')', $codes));
    }

    /**
     * Checks the values the themes give their described tokens.
     *
     * @throws ThemeException
     */
    private function check(): void
    {
        $tokens = $this->tokens();
        $fonts = $this->fonts();

        foreach ($this->scripts() as $script => $values) {
            $unknown = array_keys(array_diff_key($values, $tokens));

            if ([] !== $unknown) {
                throw new ThemeException(\sprintf('The script "%s" of the theme %s changes tokens the themes do not have: %s.', $script, $this->active()?->name, implode(', ', $unknown)));
            }
        }

        foreach ($this->definitions() as $name => $definition) {
            $value = $tokens[$name] ?? '';
            $problem = $definition->problem($value, $fonts);

            if (null !== $problem) {
                throw new ThemeException(\sprintf('The token "%s" of the theme %s is "%s" but %s', $name, $this->active()?->name, $value, $problem));
            }
        }
    }

    /**
     * "primary-contrast" next to "color-primary" is "color-primary-contrast".
     *
     * @param array<string, TokenDefinition> $definitions
     *
     * @throws ThemeException
     */
    private function contrastOf(string $name, string $contrast, array $definitions): string
    {
        $cut = strrpos($name, '-');
        $candidates = false === $cut ? [$contrast] : [substr($name, 0, $cut + 1) . $contrast, $contrast];

        $tokens = $this->tokens();

        foreach ($candidates as $candidate) {
            $fixed = !isset($definitions[$candidate]) && 1 === preg_match(TokenDefinition::COLOR, $tokens[$candidate] ?? '');

            if ($fixed || TokenType::Color === ($definitions[$candidate]->type ?? null)) {
                return $candidate;
            }
        }

        throw new ThemeException(\sprintf('The token "%s" of the theme %s is read against "%s", which is no colour token.', $name, $this->active()?->name, $contrast));
    }
}
