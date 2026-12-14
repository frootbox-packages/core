<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Language;

use Frootbox\Core\Config\Config;

/**
 * The name of the website in a language: "name" of the language in
 * config/app.yaml, else "app.name" (decision 0431). For everything
 * visitors of one language see, e.g. the title of a page; mails and the
 * backend keep "app.name".
 */
final readonly class SiteName
{
    public function __construct(
        private Config $config,
        private Languages $languages,
    ) {}

    /**
     * @param string $default Without "app.name"
     */
    public function in(string $language, string $default = 'Frootbox'): string
    {
        $name = $this->languages->has($language) ? $this->languages->get($language)->name : null;

        return $name ?? $this->config->string('app.name', $default);
    }
}
