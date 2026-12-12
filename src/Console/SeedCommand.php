<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Console;

use Frootbox\Core\Seed\RemoteTarget;
use Frootbox\Core\Seed\Seeder;
use Frootbox\Core\Seed\SeedException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Runs the actions of a seed file, e.g. demo content:
 *
 *     php bin/frootbox seed frootbox/theme-bohnenglueck:demo/site.yaml
 *
 * With --url the same steps run on another installation over its REST
 * API (decision 0407), e.g. new pages for a website that is maintained
 * live, as drafts to publish there:
 *
 *     php bin/frootbox seed content/jobs.yaml --url https://www.example.com
 */
#[AsCommand(name: 'seed', description: 'Runs the actions of a YAML file, e.g. to create demo content, here or on another installation')]
final class SeedCommand extends Command
{
    /** The variable with the token for --url, so it stays out of the shell history. */
    public const string TOKEN_VARIABLE = 'FROOTBOX_API_TOKEN';

    /**
     * @param array<string, string>|null $serverEnvironment Defaults to the real environment (getenv())
     */
    public function __construct(
        private readonly Seeder $seeder,
        private readonly ?HttpClientInterface $client = null,
        private readonly ?array $serverEnvironment = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Path of the file, or vendor/package:path in an extension; several run as one, so a later one may use what an earlier one remembered with "as"')
            ->addOption('url', null, InputOption::VALUE_REQUIRED, 'Run the steps on another installation over its REST API, e.g. https://www.example.com; files of "upload" steps stay local')
            ->addOption('token', null, InputOption::VALUE_REQUIRED, 'API token of a user there (user:token); without it ' . self::TOKEN_VARIABLE . ' from the environment, else asked for');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $paths = $input->getArgument('file');
        $url = $input->getOption('url');
        $url = \is_string($url) ? trim($url) : '';
        $target = null;
        $steps = [];

        try {
            $target = '' === $url ? null : new RemoteTarget($url, $this->token($input, $io), $this->client);

            // Several files are one seed (decision 0391), e.g. a takeover from
            // Frootbox 1 and the pages added to it, which name its pages.
            // A single path as a string, e.g. from ArrayInput, is one file, not none.
            foreach (\is_array($paths) ? $paths : [$paths] as $path) {
                $steps = [...$steps, ...$this->seeder->read($this->seeder->file(\is_string($path) ? $path : '', (string) getcwd()))];
            }

            $this->seeder->run($steps, static fn(int $number, string $name) => $io->writeln(\sprintf('<comment>%3d</comment> %s', $number, $name), OutputInterface::VERBOSITY_VERBOSE), $target);
        } catch (SeedException $error) {
            $io->error([$error->getMessage(), '' === $url ? 'Nothing was saved: fix the file and run it again.' : 'Fix the file and run it again.']);

            return Command::FAILURE;
        }

        $io->success(null === $target ? \sprintf('Ran %d step(s).', \count($steps)) : \sprintf('Ran %d step(s) on %s.', \count($steps), $target->url()));

        return Command::SUCCESS;
    }

    /**
     * The token for --url: the option, the environment, or a hidden question.
     *
     * @throws SeedException without one
     */
    private function token(InputInterface $input, SymfonyStyle $io): string
    {
        $token = $input->getOption('token');
        $token = \is_string($token) ? trim($token) : '';

        if ('' === $token) {
            $environment = $this->serverEnvironment ?? getenv();
            $token = trim($environment[self::TOKEN_VARIABLE] ?? '');
        }

        if ('' === $token && $input->isInteractive()) {
            $answer = $io->askHidden('API token of the other installation');
            $token = \is_string($answer) ? trim($answer) : '';
        }

        return '' !== $token ? $token : throw new SeedException(\sprintf('--url needs an API token: give --token, set %s, or answer the question. Create one with user:token on that installation.', self::TOKEN_VARIABLE));
    }
}
