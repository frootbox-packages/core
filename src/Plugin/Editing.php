<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Plugin;

/**
 * How the objects of a plugin are edited at its block (decision 0412):
 * the words for a new one and the screens of the backend that hold the
 * forms. The screen for a new object gets the space as "?space=".
 */
final readonly class Editing
{
    /**
     * @param string $create    The label of the button for a new object in English, e.g. "New job"
     * @param string $newRoute  The name of the backend route for a new object, e.g. "acme.news.articles.new"
     * @param string $editRoute The name of the backend route of an object, e.g. "acme.news.articles.show"
     * @param string $parameter The parameter of that route that takes the id
     */
    public function __construct(
        public string $create,
        public string $newRoute,
        public string $editRoute,
        public string $parameter = 'id',
    ) {}
}
