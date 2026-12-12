<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Theme;

/**
 * A scale of sizes a theme defines as tokens, e.g. "thumb-s" to
 * "thumb-xl" for the width of images in a row or a grid (decision 0417).
 * The steps and their labels are the same for every scale, so a view
 * option with `scale: thumb` offers them without choices of its own,
 * and the core writes a class per step, e.g.
 * ".thumb-l{--thumb:var(--thumb-l)}", so a view sets "thumb-l" on its
 * root and its CSS works with var(--thumb).
 */
final readonly class Scale
{
    /** The steps of every scale with their labels, from small to extra large. */
    public const array STEPS = ['s' => 'Small', 'm' => 'Medium', 'l' => 'Large', 'xl' => 'Extra large'];

    public const string DEFAULT = 'm';

    public const string PATTERN = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/';

    /** The token of a step, e.g. "thumb-l". */
    public static function token(string $scale, string $step): string
    {
        return $scale . '-' . $step;
    }

    /**
     * The classes of the steps of the given scales.
     *
     * @param list<string> $scales
     */
    public static function css(array $scales): string
    {
        $css = '';

        foreach (array_unique($scales) as $scale) {
            foreach (array_keys(self::STEPS) as $step) {
                $css .= '.' . self::token($scale, $step) . '{--' . $scale . ':var(--' . self::token($scale, $step) . ')}';
            }
        }

        return $css;
    }

    /**
     * The CSS with var(--name) replaced by the value of the token, also
     * inside the values themselves, e.g. "var(--radius-button)" that is
     * "var(--radius)"; a var() with a fallback and no token takes the
     * fallback, one without stays as written.
     *
     * @param array<string, string> $tokens Values by name, without "--"
     */
    public static function substitute(string $css, array $tokens): string
    {
        for ($round = 0; $round < 8 && str_contains($css, 'var(--'); ++$round) {
            $replaced = preg_replace_callback(
                '/var\(--([a-z0-9-]+)\s*(?:,\s*([^()]*(?:\([^()]*\)[^()]*)*))?\)/i',
                static fn(array $match): string => $tokens[$match[1]] ?? (isset($match[2]) ? trim($match[2]) : $match[0]),
                $css,
            );

            if (null === $replaced || $replaced === $css) {
                break;
            }

            $css = $replaced;
        }

        return $css;
    }
}
