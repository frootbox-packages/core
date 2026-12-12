<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Field;

/**
 * One field from the YAML header or block.yaml, e.g.
 * "title: { type: headline, maxLength: 80 }".
 */
final readonly class Field
{
    /**
     * @param array<string, mixed> $settings Further keys of its type, e.g. maxLength
     * @param array<string, Field> $fields      Fields of each entry, for list fields
     * @param string               $placeholder Shown in the empty field while editing, never to visitors (decision 0142)
     * @param bool                 $refresh     Whether saving the field on the website rebuilds the page, because other parts of the block depend on its value, e.g. the address of a video
     */
    public function __construct(
        public string $name,
        public string $type,
        public string $label,
        public string $description = '',
        public bool $optional = false,
        public array $settings = [],
        public array $fields = [],
        public string $placeholder = '',
        public bool $refresh = false,
    ) {}

    /**
     * The same field with further settings, e.g. other sizes of an image.
     *
     * @param array<string, mixed> $settings
     */
    public function with(array $settings): self
    {
        return new self($this->name, $this->type, $this->label, $this->description, $this->optional, [...$this->settings, ...$settings], $this->fields, $this->placeholder, $this->refresh);
    }

    /**
     * The same field with other fields of its entries.
     *
     * @param array<string, Field> $fields
     */
    public function withFields(array $fields): self
    {
        return new self($this->name, $this->type, $this->label, $this->description, $this->optional, $this->settings, $fields, $this->placeholder, $this->refresh);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->settings[$key] ?? $default;
    }

    public function intSetting(string $key, ?int $default = null): ?int
    {
        $value = $this->settings[$key] ?? null;

        return \is_int($value) ? $value : $default;
    }
}
