<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Support;

use SugarCraft\Fuzzy\FuzzyMatcher;
use SugarCraft\Fuzzy\MatchResult;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;

/**
 * A {@see FuzzyMatcher} that counts its `match()` calls while delegating every
 * decision to a real {@see SmithWatermanMatcher}, so the highlighted output is
 * byte-identical to the production default.
 *
 * Injected into {@see \Phlix\Console\Screen\SearchScreen} to pin the reuse
 * contract [review console__screens-020]: a result set is scored once, and a
 * poster burst or a re-landed window over it triggers zero further scorings.
 */
final class CountingFuzzyMatcher implements FuzzyMatcher
{
    public int $matchCalls = 0;

    private SmithWatermanMatcher $inner;

    public function __construct()
    {
        $this->inner = new SmithWatermanMatcher();
    }

    public function match(string $query, string $candidate): ?MatchResult
    {
        ++$this->matchCalls;

        return $this->inner->match($query, $candidate);
    }

    public function score(string $query, string $candidate): int
    {
        return $this->inner->score($query, $candidate);
    }

    /**
     * @param iterable<string> $candidates
     * @return array<MatchResult>
     */
    public function matchAll(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): array
    {
        return $this->inner->matchAll($query, $candidates, $limit, $minScore);
    }

    /**
     * @param iterable<string> $candidates
     * @return \Generator<MatchResult>
     */
    public function matchAllGenerator(
        string $query,
        iterable $candidates,
        ?int $limit = null,
        int $minScore = 1,
    ): \Generator {
        return $this->inner->matchAllGenerator($query, $candidates, $limit, $minScore);
    }
}
