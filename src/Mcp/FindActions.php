<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Mcp;

use Frootbox\Core\Action\AsQuery;
use Frootbox\Core\Action\CurrentContext;
use Frootbox\Core\Action\Descriptor;
use Frootbox\Core\Action\Query;
use Frootbox\Core\Action\Schema\Description;
use Frootbox\Core\Action\Schema\Length;
use Frootbox\Core\Action\Schema\Range;
use Frootbox\Core\Ai\Tools as AiTools;

/**
 * Finds actions and queries by words (decision 0432), so an AI loads only
 * the tools it needs instead of all of them. Only what the person may run,
 * without ai.* and actions for visitors, as over MCP.
 *
 * @implements Query<list<FoundAction>>
 */
#[AsQuery('action.find', 'Finds the actions and queries the user may run by words in their name and description, best hits first, with description, input schema, whether it changes data and whether a person confirms it before an AI runs it. Use English words, e.g. "publish page" or "news article"', signedIn: true)]
final readonly class FindActions implements Query
{
    public function __construct(
        #[Length(min: 1, max: 200)]
        #[Description('English words, e.g. "create page" or "event date"')]
        public string $query,
        #[Range(1, 30)]
        public int $limit = 10,
    ) {}

    /**
     * @return list<FoundAction>
     */
    public function handle(AiTools $tools, CurrentContext $context): array
    {
        $words = self::words($this->query);
        $scores = [];
        $descriptors = $tools->descriptors($context->get()->actor);

        foreach ($descriptors as $tool => $descriptor) {
            $score = self::score($descriptor, $words);

            if ($score > 0) {
                $scores[$tool] = $score;
            }
        }

        // Best first, then by name, so the order is the same every time.
        uksort($scores, static fn(string $a, string $b): int => [$scores[$b], $a] <=> [$scores[$a], $b]);
        $found = [];

        foreach (\array_slice(array_keys($scores), 0, $this->limit) as $tool) {
            $descriptor = $descriptors[$tool];
            $found[] = new FoundAction($tool, $descriptor->name, $descriptor->description, $descriptor->isAction(), $descriptor->confirm, $descriptor->schema());
        }

        return $found;
    }

    /**
     * A hit in the name counts thrice, one in the description once. A word
     * also matches without a plural "s", e.g. "pages" finds "page.create".
     *
     * @param list<string> $words
     */
    private static function score(Descriptor $descriptor, array $words): int
    {
        $name = strtolower(strtr($descriptor->name, ['.' => ' ', '/' => ' ', '-' => ' ', '_' => ' ']));
        $description = strtolower($descriptor->description);
        $score = 0;

        foreach ($words as $word) {
            $stem = \strlen($word) > 3 && str_ends_with($word, 's') ? substr($word, 0, -1) : $word;

            if (str_contains($name, $stem)) {
                $score += 3;
            } elseif (str_contains($description, $stem)) {
                ++$score;
            }
        }

        return $score;
    }

    /**
     * @return list<string>
     */
    private static function words(string $query): array
    {
        $words = preg_split('~[^\pL\pN]+~u', mb_strtolower($query), -1, \PREG_SPLIT_NO_EMPTY);
        $words = false === $words ? [] : $words;

        return array_values(array_unique(array_filter($words, static fn(string $word): bool => mb_strlen($word) > 1 && !\in_array($word, ['a', 'an', 'the', 'of', 'to', 'in', 'on', 'for', 'and', 'or', 'with'], true))));
    }
}
