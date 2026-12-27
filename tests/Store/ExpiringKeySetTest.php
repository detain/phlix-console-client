<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Store;

use Phlix\Console\Store\ExpiringKeySet;
use PHPUnit\Framework\TestCase;

/**
 * The shared TTL key set [finding console-playback-086, step S-playback-061].
 *
 * These pins are the window law itself — admit once, suppress the echo,
 * re-admit after the horizon, and sweep the dead entries — driven by an
 * injected clock so every distance from "now" is a stated number (the
 * console-api-045 seam law the relay consumer already follows).
 */
final class ExpiringKeySetTest extends TestCase
{
    /** The scripted clock's anchor; only the offsets carry meaning. */
    private const NOW = 1_750_000_000;

    /** The window every fixture here is armed with. */
    private const WINDOW = 10;

    public function testFirstAdmissionAnswersNoAndTheEchoAnswersYes(): void
    {
        $now = self::NOW;
        $set = $this->newSet($now);

        self::assertFalse($set->containsOrAdmit('a'), 'a fresh key is admitted');
        self::assertTrue($set->containsOrAdmit('a'), 'the same key inside the window is suppressed');
        self::assertTrue($set->containsOrAdmit('a'), 'and again on a third echo');
    }

    public function testDistinctKeysNeverShareAWindow(): void
    {
        $now = self::NOW;
        $set = $this->newSet($now);

        self::assertFalse($set->containsOrAdmit('a'));
        self::assertFalse($set->containsOrAdmit('b'), 'a different key is its own admission');
        self::assertTrue($set->containsOrAdmit('a'));
        self::assertTrue($set->containsOrAdmit('b'));
    }

    /**
     * Inside the window: one second short of the horizon is still a
     * suppression — the stamp has not aged out yet.
     */
    public function testKeyStillSuppressedOneSecondBeforeTheWindowCloses(): void
    {
        $now = self::NOW;
        $set = $this->newSet($now);

        self::assertFalse($set->containsOrAdmit('a'));

        $now += self::WINDOW - 1;

        self::assertTrue($set->containsOrAdmit('a'), 'age below the window is still inside it');
    }

    /**
     * The boundary law, pinned against drift: age EQUAL to the window is
     * expired (`>=` in the sweep), so the key re-admits on the second the
     * window closes rather than one second later.
     */
    public function testKeyReAdmitsExactlyAtTheWindowBoundary(): void
    {
        $now = self::NOW;
        $set = $this->newSet($now);

        self::assertFalse($set->containsOrAdmit('a'));

        $now += self::WINDOW;

        self::assertFalse($set->containsOrAdmit('a'), 'age equal to the window has expired');
    }

    public function testKeyReAdmitsAfterTheWindowExpires(): void
    {
        $now = self::NOW;
        $set = $this->newSet($now);

        self::assertFalse($set->containsOrAdmit('a'));
        self::assertTrue($set->containsOrAdmit('a'));

        $now += self::WINDOW + 5;

        self::assertFalse($set->containsOrAdmit('a'), 'past the horizon the key is admitted fresh');
        self::assertTrue($set->containsOrAdmit('a'), 'the re-admission opens a new window');
    }

    /**
     * The sweep is what bounds the set: an aged entry is dropped by ANY
     * check, not only by a check of its own key — a key nobody revisits
     * still pays rent until the next admission walks the map.
     */
    public function testSweepRunsOnEveryCheckAndDropsDeadEntries(): void
    {
        $now = self::NOW;
        $set = $this->newSet($now);

        $set->containsOrAdmit('old-1');
        $set->containsOrAdmit('old-2');
        self::assertSame(2, $set->size(), 'precondition: both entries are resident');

        $now += self::WINDOW + 1;
        $set->containsOrAdmit('fresh');

        self::assertSame(1, $set->size(), 'the unrelated check swept both aged entries away');
    }

    /**
     * A mixed map keeps only what is still inside the window: the sweep is
     * per-entry, so a live entry survives a pass that drops its dead
     * neighbour — and the survivor is still suppressed.
     */
    public function testSweepKeepsTheEntriesStillInsideTheWindow(): void
    {
        $now = self::NOW;
        $set = $this->newSet($now);

        $set->containsOrAdmit('dead');

        $now += self::WINDOW - 2;
        $set->containsOrAdmit('alive');

        $now += 4;
        self::assertFalse($set->containsOrAdmit('re-admitted'), 'the aged key was swept');

        self::assertSame(2, $set->size(), 'the aged entry is gone and the live one is kept');
        self::assertTrue($set->containsOrAdmit('alive'), 'the survivor is still inside its own window');
    }

    /**
     * The window is a constructor parameter, not a constant: the same class
     * answers under a different horizon, which is what lets the relay hand it
     * its own {@see \Phlix\Console\Api\SyncPlay\HubRelayConsumer::DUPLICATE_COMMAND_WINDOW_SECONDS}.
     */
    public function testTheHorizonIsTheCallers(): void
    {
        $now = self::NOW;
        $set = new ExpiringKeySet(2, static function () use (&$now): int {
            return $now;
        });

        self::assertFalse($set->containsOrAdmit('a'));

        $now += 3;

        self::assertFalse($set->containsOrAdmit('a'), 'a two-second window closed three seconds on');
    }

    private function newSet(int &$now): ExpiringKeySet
    {
        return new ExpiringKeySet(self::WINDOW, static function () use (&$now): int {
            return $now;
        });
    }
}
