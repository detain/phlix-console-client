<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Media;

/**
 * Where the next sibling hunt should open in the season paging — the positional
 * memo an advance hands the incoming player [S-playback-022, finding
 * console-playback-028].
 *
 * The up-next hunt is a sequential page walk: on a long season the successor
 * episode's own hunt re-walks every page up to its position from offset 0, so a
 * binge pays the whole walk per advance. The leaving player already knows the
 * page its episode resolved on and the index inside that page, so it seeds the
 * next hunt with the page the neighbour's slot falls on. A seeded hunt costs at
 * most two page requests — the seeded page, plus one probe for the neighbour
 * slot that page cannot see — instead of one request per hundred episodes.
 *
 * The seed is a hint, never an authority: the hunt verifies the episode id on
 * the seeded page, and a seed that does not hold (a season reorder, a shrunken
 * season) drops back to the full walk from offset 0. It is same-season only —
 * {@see self::sameSeason()} gates it — and it rides the single hunt that
 * follows the advance, never a later one.
 */
final readonly class SiblingsHuntSeed
{
    /**
     * Episodes per season page — the server clamps `limit` to
     * PageLimit::MAX = 100, so this is also the walk's page stride.
     */
    public const PAGE_SIZE = 100;

    private function __construct(
        /** The season (`parentId`) whose paging this offset locates in. */
        public string $parentId,
        /** The season-page offset the next hunt opens on. */
        public int $startOffset,
    ) {
    }

    /**
     * The seed for the hunt of the episode one `step` away from the one this
     * player located: `+1` after an advance to the next episode, `-1` after a
     * step back. The neighbour's overall season index is the located index plus
     * the step (never below zero), and the hunt opens on the page that index
     * falls on.
     *
     * @param string $parentId    The season the window was hunted in
     * @param int    $pageOffset  The page offset the current episode resolved on
     * @param int    $indexOnPage The current episode's index within that page
     * @param int    $step        +1 forward, -1 back
     */
    public static function fromWindow(string $parentId, int $pageOffset, int $indexOnPage, int $step): self
    {
        $neighbourIndex = max(0, $pageOffset + $indexOnPage + $step);

        return new self($parentId, intdiv($neighbourIndex, self::PAGE_SIZE) * self::PAGE_SIZE);
    }

    /** Whether this seed locates in the season the caller is hunting. */
    public function sameSeason(string $parentId): bool
    {
        return $this->parentId === $parentId;
    }
}
