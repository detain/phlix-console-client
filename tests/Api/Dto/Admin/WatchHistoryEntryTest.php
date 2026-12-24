<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\WatchHistoryEntry;
use PHPUnit\Framework\TestCase;

/**
 * console-admin-029 / S-cadmin-016 — the wire percent is clamped AT THE DTO
 * SOURCE, not left for a screen to survive.
 *
 * `GET /api/v1/admin/watch-history` hands `progress_percent` over the wire
 * unscaled and unvalidated. Before the clamp a buggy producer's 120 landed in
 * the admin row verbatim, and the row's bar math turned it into a negative
 * `str_repeat()` count — a ValueError at draw time, which takes the whole
 * frame down. The screens now clamp defensively too, but the DTO is where the
 * hostile value is made harmless for every consumer.
 */
final class WatchHistoryEntryTest extends TestCase
{
    public function testFromArrayClampsAnOverflowingPercentTo100(): void
    {
        self::assertSame(100.0, WatchHistoryEntry::fromArray(['progress_percent' => 120])->progressPercent);
        self::assertSame(100.0, WatchHistoryEntry::fromArray(['progress_percent' => '1200.5'])->progressPercent);
    }

    public function testFromArrayClampsANegativePercentToZero(): void
    {
        self::assertSame(0.0, WatchHistoryEntry::fromArray(['progress_percent' => -5])->progressPercent);
        self::assertSame(0.0, WatchHistoryEntry::fromArray(['progress_percent' => '-0.5'])->progressPercent);
    }

    public function testFromArrayPassesAnInBandPercentThroughUntouched(): void
    {
        self::assertSame(42.0, WatchHistoryEntry::fromArray(['progress_percent' => 42])->progressPercent);
        self::assertSame(99.9, WatchHistoryEntry::fromArray(['progress_percent' => '99.9'])->progressPercent);
        self::assertSame(0.0, WatchHistoryEntry::fromArray(['progress_percent' => 0])->progressPercent);
        self::assertSame(100.0, WatchHistoryEntry::fromArray(['progress_percent' => 100])->progressPercent);
    }

    public function testFromArrayTolerantDefaultsStillHold(): void
    {
        // Absent / non-numeric stays 0.0 exactly as before the clamp — the
        // clamp widens the guard, it does not move the fallback.
        self::assertSame(0.0, WatchHistoryEntry::fromArray([])->progressPercent);
        self::assertSame(0.0, WatchHistoryEntry::fromArray(['progress_percent' => null])->progressPercent);
        self::assertSame(0.0, WatchHistoryEntry::fromArray(['progress_percent' => 'n/a'])->progressPercent);
    }

    public function testStatusSymbolMapsThePlaybackStates(): void
    {
        self::assertSame('✓', WatchHistoryEntry::fromArray(['playback_status' => 'completed'])->statusSymbol());
        self::assertSame('▶', WatchHistoryEntry::fromArray(['playback_status' => 'playing'])->statusSymbol());
        self::assertSame('⏸', WatchHistoryEntry::fromArray(['playback_status' => 'paused'])->statusSymbol());
        self::assertSame('○', WatchHistoryEntry::fromArray(['playback_status' => 'watching'])->statusSymbol());
    }
}
