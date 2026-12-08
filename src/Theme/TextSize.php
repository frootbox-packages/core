<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Theme;

/**
 * A size of text editors may give a paragraph of rich text, named by the
 * theme under "text-sizes" (decision 0397), e.g.
 * "large: { label: Large, size: size-l }". Values are names of tokens or
 * CSS values.
 */
final readonly class TextSize
{
    /** The prefix of the class a paragraph in this size gets. */
    public const string CLASS_PREFIX = 'text-size-';

    public function __construct(
        public string $name,
        public string $label,
        public string $size,
        public ?string $leading = null,
    ) {}

    public function className(): string
    {
        return self::CLASS_PREFIX . $this->name;
    }

    /**
     * The rule for the class, a token as its variable, e.g.
     * ".text-size-large{font-size:var(--size-l)}".
     *
     * @param array<string, string> $tokens All tokens of the themes
     */
    public function css(array $tokens): string
    {
        $value = static fn(string $value): string => isset($tokens[$value]) ? 'var(--' . $value . ')' : $value;
        $rules = 'font-size:' . $value($this->size) . ';';

        if (null !== $this->leading) {
            $rules .= 'line-height:' . $value($this->leading) . ';';
        }

        return '.' . $this->className() . '{' . $rules . '}';
    }
}
