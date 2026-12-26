<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

/**
 * The ONE epoch/ticket law for async screens [S-screens-029, finding
 * console-screens-031].
 *
 * Every screen that arms async work must be able to drop the arrival of a
 * superseded fetch: the user paged on, pressed 'r', or resized while a
 * promise was still in flight, and the late answer must never paint. Before
 * this file that discipline existed in three hand-rolled dialects — raw int
 * fields bumped with `+ 1` and compared with `===` (PhotoViewerScreen), an
 * ArrayObject bag holding a raw int read through `(int)` casts
 * (StatsScreen), and a private readonly int inside the sweep planner
 * (GridSweep) — each re-spelling the same two operations (advance the epoch,
 * is this tag still current?) and each a fresh place for the stale-arrival
 * bug to return.
 *
 * A Ticket is an immutable counter with exactly those operations:
 * {@see next()} produces the successor epoch (clone-mutate screens replace
 * their field with it, matching the repo's screen idiom), and
 * {@see holds()} asks whether a tag stamped on in-flight work still belongs
 * to the live epoch. The raw int crosses the wire only through
 * {@see value()} — messages and ticks keep carrying plain tags, the LAW
 * lives here.
 *
 * The untagged doctrine [phlix-console-screens-025] rides along in
 * {@see holds()}: a null tag is ALWAYS current, so producers that never
 * grew generation tracking are never dropped by the supersession gate.
 * GridSweep's shared rule, spelled once.
 *
 * New screens compose a Ticket instead of declaring another `int $gen` —
 * pinned by tests/Screen/GenerationTicketGuardTest, which fails on any new
 * raw generation counter in src/Screen.
 */
final class Ticket
{
    private function __construct(private readonly int $value)
    {
    }

    /** A fresh epoch: value 0, the tag every producer armed at start() carries. */
    public static function start(): self
    {
        return new self(0);
    }

    /** The successor epoch: work tagged with THIS ticket is superseded from now on. */
    public function next(): self
    {
        return new self($this->value + 1);
    }

    /** The raw tag to stamp on a message or tick armed under this epoch. */
    public function value(): int
    {
        return $this->value;
    }

    /**
     * Does a tag armed under an earlier epoch still belong to this one?
     * An untagged (null) producer is always current — the doctrine every
     * generation-tracking surface shares [phlix-console-screens-025].
     */
    public function holds(?int $tag): bool
    {
        return $tag === null || $tag === $this->value;
    }
}
