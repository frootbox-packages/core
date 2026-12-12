<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Seed;

use Frootbox\Core\Action\ActionException;
use Frootbox\Database\EntityNotFoundException;

/**
 * Where a seed runs: this installation (LocalTarget) or another one over
 * its REST API (RemoteTarget, decision 0407). The Seeder reads and fills
 * in the steps, the target carries them out.
 */
interface Target
{
    /**
     * Runs all steps as a whole: locally in one transaction, remotely with
     * an undo of what ran if a later step fails.
     *
     * @template T
     *
     * @param callable(): T $steps
     *
     * @return T
     *
     * @throws SeedException
     */
    public function run(callable $steps): mixed;

    /**
     * Calls an action or query and gives its normalized result.
     *
     * @param array<string, mixed> $input
     *
     * @throws ActionException
     * @throws EntityNotFoundException
     */
    public function call(string $name, array $input): mixed;

    /**
     * Keeps a local file for media.create and gives its token.
     *
     * @return array{token: string}
     *
     * @throws ActionException
     */
    public function upload(string $file): array;
}
