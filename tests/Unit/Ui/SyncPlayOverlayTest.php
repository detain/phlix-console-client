<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Ui;

use Phlix\Console\Ui\SyncPlayOverlay;
use PHPUnit\Framework\TestCase;

/**
 * The overlay grew optional room-context legs [finding phlix-console-once-034]:
 * a queue/typing line and a latest-chat line under the status. The two-line
 * shape every pre-existing caller renders must stay byte-identical.
 */
final class SyncPlayOverlayTest extends TestCase
{
    private const BASE = "....playback....\n........................\n........................\n........................\n........................";

    public function testDefaultsStayBackCompatible(): void
    {
        $legacy = SyncPlayOverlay::render(self::BASE, 'Movie Night', 3, 'Synced', 60, 5);
        $explicit = SyncPlayOverlay::render(self::BASE, 'Movie Night', 3, 'Synced', 60, 5, null, false, null, null);

        self::assertSame($legacy, $explicit, 'the new params must default to the old two-line box');
        self::assertStringContainsString('Movie Night', $legacy);
        self::assertStringContainsString('Synced', $legacy);
        self::assertStringNotContainsString('Queue', $legacy);
        self::assertStringNotContainsString('Chat', $legacy);
    }

    public function testContextLinesRideTheBox(): void
    {
        $rendered = SyncPlayOverlay::render(
            self::BASE,
            'Movie Night',
            3,
            'Synced',
            60,
            5,
            null,
            false,
            'Queue: 2  ·  Typing: Alice',
            'Chat Bob: hi there',
        );

        self::assertStringContainsString('Movie Night', $rendered);
        self::assertStringContainsString('Synced', $rendered);
        self::assertStringContainsString('Queue: 2', $rendered);
        self::assertStringContainsString('Typing: Alice', $rendered);
        self::assertStringContainsString('Chat Bob: hi there', $rendered);
    }

    public function testShortContextLegsOnlyPaintWhenPresent(): void
    {
        $infoOnly = SyncPlayOverlay::render(self::BASE, 'Movie Night', 3, 'Synced', 60, 5, null, false, 'Queue: 1', null);

        self::assertStringContainsString('Queue: 1', $infoOnly);
        self::assertStringNotContainsString('Chat', $infoOnly);
    }

    public function testSmallScreenClampsVerticalGrowth(): void
    {
        $base = "line one\nline two\nline three\nline four";
        $rendered = SyncPlayOverlay::render($base, 'Night', 2, 'Synced', 40, 4, null, false, 'Queue: 9', 'Chat A: yo');

        self::assertIsString($rendered);
        self::assertCount(
            4,
            explode("\n", $rendered),
            'the box may grow but never beyond the terminal rows it is painted into'
        );
        self::assertStringContainsString('Night', $rendered);
    }

    public function testOutsideARoomNothingIsPainted(): void
    {
        self::assertSame(
            self::BASE,
            SyncPlayOverlay::render(self::BASE, null, 0, '', 60, 3, null, false, 'Queue: 2', 'Chat Bob: hi'),
            'no room means no overlay, context legs included'
        );
    }
}
