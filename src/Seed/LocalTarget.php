<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Seed;

use Doctrine\DBAL\Connection;
use Frootbox\Core\Action\Normalizer;
use Frootbox\Core\Action\Runner;
use Frootbox\Core\Media\Uploads;

/**
 * This installation: every step runs through the Runner as the system,
 * all of them in one transaction (decision 0194).
 */
final readonly class LocalTarget implements Target
{
    public function __construct(
        private Runner $runner,
        private Uploads $uploads,
        private Connection $connection,
    ) {}

    public function run(callable $steps): mixed
    {
        return $this->connection->transactional(static fn(): mixed => $steps());
    }

    public function call(string $name, array $input): mixed
    {
        return Normalizer::normalize($this->runner->call($name, $input));
    }

    public function upload(string $file): array
    {
        return ['token' => $this->uploads->store($file, basename($file), move: false)];
    }
}
