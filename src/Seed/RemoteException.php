<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Seed;

use Frootbox\Core\Action\ActionException;
use Throwable;

/**
 * The REST API of a remote installation refused a step or could not be
 * reached (decision 0407).
 */
final class RemoteException extends ActionException
{
    /** The HTTP status of a refused request, e.g. 405 for a query asked as an action. */
    public ?int $status = null;

    public static function unreachable(string $url, Throwable $error): self
    {
        return new self(\sprintf('%s could not be reached: %s', $url, $error->getMessage()), previous: $error);
    }

    public static function refused(int $status, string $detail): self
    {
        $hint = match ($status) {
            401 => ' The token is not valid there: create one with user:token on that installation.',
            403 => ' The user of the token may not do this.',
            default => '',
        };

        $error = new self(\sprintf('HTTP %d: %s%s', $status, $detail, $hint));
        $error->status = $status;

        return $error;
    }

    public static function badAnswer(string $url): self
    {
        return new self(\sprintf('%s did not answer with JSON as the REST API of Frootbox does. Is it the address of the website, without /cms or /api?', $url));
    }
}
