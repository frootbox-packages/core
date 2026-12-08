<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\View;

use Frootbox\Core\Theme\TextSize;
use Frootbox\RichText\Html;
use Twig\Markup;

/**
 * The text size of a plain text field for visitors (decision 0399): its
 * output goes into <fb-size class="text-size-large"> first, and once
 * the component is rendered the class moves onto the element around it
 * if the field stands alone there, otherwise the marker becomes a span.
 */
final class TextSizes
{
    private const string ALONE = '~<([a-zA-Z][a-zA-Z0-9-]*)((?:\s[^>]*)?)>(\s*)<fb-size class="([^"]*)">((?:(?!</?fb-size[\s>]).)*)</fb-size>(\s*)</\1>~s';

    public static function wrap(string|Markup $output, TextSize $size): Markup
    {
        return new Markup(Html::element('fb-size', $output instanceof Markup ? (string) $output : Html::escape($output), ['class' => $size->className()]), 'UTF-8');
    }

    public static function apply(string $html): string
    {
        if (!str_contains($html, '<fb-size')) {
            return $html;
        }

        // On a failure of the pattern, e.g. a very long text, the spans below still apply.
        $html = preg_replace_callback(
            self::ALONE,
            static fn(array $match): string => \sprintf('<%1$s%2$s>%3$s%4$s%5$s</%1$s>', $match[1], self::withClass($match[2], $match[4]), $match[3], $match[5], $match[6]),
            $html,
        ) ?? $html;

        return str_replace(['<fb-size ', '</fb-size>'], ['<span ', '</span>'], $html);
    }

    /**
     * The attributes of an element with one more class, added to the
     * classes it has, e.g. ' class="intro"' with "text-size-large".
     */
    public static function withClass(string $attributes, string $class): string
    {
        if ('' === $class) {
            return $attributes;
        }

        $merged = preg_replace_callback(
            '/(\sclass=")([^"]*)"/',
            static fn(array $match): string => $match[1] . trim($match[2] . ' ' . $class) . '"',
            $attributes,
            1,
            $count,
        );

        return null !== $merged && $count > 0 ? $merged : rtrim($attributes) . ' class="' . $class . '"';
    }
}
