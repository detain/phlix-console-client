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

    /**
     * The mirror-coverage leg [console-admin-019]: every snake_case wire key is
     * pinned to the camelCase field it feeds, so a key rename on either side of
     * `GET /api/v1/admin/watch-history` fails here instead of silently blanking
     * a column of the admin table.
     */
    public function testFromArrayMapsEveryWireKeyToItsField(): void
    {
        $entry = WatchHistoryEntry::fromArray([
            'id' => 'wh-1',
            'media_item_id' => 'm-7',
            'media_name' => 'Heat',
            'media_type' => 'movie',
            'library_id' => 'lib-2',
            'user_id' => 'u-9',
            'username' => 'joe',
            'display_name' => 'Joe Huss',
            'profile_name' => 'Home',
            'last_watched_at' => '2026-12-01 09:00:00',
            'completed_at' => '2026-12-01 11:30:00',
            'progress_percent' => 62.5,
            'playback_status' => 'paused',
        ]);

        self::assertSame('wh-1', $entry->id);
        self::assertSame('m-7', $entry->mediaItemId);
        self::assertSame('Heat', $entry->mediaName);
        self::assertSame('movie', $entry->mediaType);
        self::assertSame('lib-2', $entry->libraryId);
        self::assertSame('u-9', $entry->userId);
        self::assertSame('joe', $entry->username);
        self::assertSame('Joe Huss', $entry->displayName);
        self::assertSame('Home', $entry->profileName);
        self::assertSame('2026-12-01 09:00:00', $entry->lastWatchedAt);
        self::assertSame('2026-12-01 11:30:00', $entry->completedAt);
        self::assertSame(62.5, $entry->progressPercent);
        self::assertSame('paused', $entry->playbackStatus);
    }

    public function testAnAbsentRowFoldsToEmptyFieldsRatherThanMissingProperties(): void
    {
        $entry = WatchHistoryEntry::fromArray([]);

        self::assertSame('', $entry->id);
        self::assertSame('', $entry->mediaItemId);
        self::assertSame('', $entry->mediaName);
        self::assertSame('', $entry->mediaType);
        self::assertSame('', $entry->libraryId);
        self::assertSame('', $entry->userId);
        self::assertSame('', $entry->username);
        self::assertSame('', $entry->displayName);
        self::assertSame('', $entry->profileName);
        self::assertSame('', $entry->lastWatchedAt);
        self::assertSame('', $entry->completedAt);
        self::assertSame('', $entry->playbackStatus);
        self::assertSame('○', $entry->statusSymbol(), 'an unknown status is the neutral open circle');
    }

    public function testServerTextPassesTheTerminalInjectionBoundaryAtParseTime(): void
    {
        // Coerce::str law (api-dto-coercion): a hostile title or username is
        // neutralised on the way IN, so no screen can paint it into the
        // frame-diff renderer.
        self::assertSame('Heat', WatchHistoryEntry::fromArray(['media_name' => "Heat\x1b[31m"])->mediaName);
        self::assertSame('joe', WatchHistoryEntry::fromArray(['username' => "jo\x00e"])->username);
        self::assertSame("heat\nx", WatchHistoryEntry::fromArray(['media_name' => "heat\r\nx"])->mediaName);
    }

    public function testNonScalarWireValuesFoldToTheEmptyDefault(): void
    {
        // A server that shapes a field as an object or array must not blow up
        // the DTO's string typing.
        $entry = WatchHistoryEntry::fromArray([
            'media_name' => ['Heat'],
            'username' => ['name' => 'joe'],
            'progress_percent' => ['value' => 50],
        ]);

        self::assertSame('', $entry->mediaName);
        self::assertSame('', $entry->username);
        self::assertSame(0.0, $entry->progressPercent);
    }

    public function testListFromArraySkipsNonArrayRows(): void
    {
        $rows = WatchHistoryEntry::listFromArray([
            ['id' => 'wh-1', 'media_name' => 'Heat'],
            'garbage',
            ['id' => 'wh-2', 'media_name' => 'Alien'],
        ]);

        self::assertCount(2, $rows);
        self::assertContainsOnlyInstancesOf(WatchHistoryEntry::class, $rows);
        self::assertSame('wh-1', $rows[0]->id);
        self::assertSame('Alien', $rows[1]->mediaName);
    }

    public function testListFromArrayToleratesScalarInput(): void
    {
        self::assertSame([], WatchHistoryEntry::listFromArray('nope'));
    }
}
