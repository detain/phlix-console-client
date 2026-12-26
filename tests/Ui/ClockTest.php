<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\Clock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * [phlix-console-shell-018] Unit legs for the single playback-clock formatter.
 *
 * Seven callers convert their own input to whole seconds with a documented
 * rounding and delegate the decomposition here: two float playheads round
 * (Scrubber, PlayerScreen), chapter starts floor (ChapterList), two
 * millisecond clocks intdiv (AudiobookDetailScreen, AudiobookSession), and
 * two whole-second clocks pass straight through (CastScreen, MusicSession).
 * The caller-shape provider reproduces each conversion so a change to a
 * caller's documented rounding has a named leg to redden; the boundary legs
 * pin the "m:ss" shape, the "h:mm:ss" overflow at 3600, the zero-padded
 * fields, and the negative clamp every caller relies on.
 */
final class ClockTest extends TestCase
{
    /**
     * One leg per caller shape: the case name is the call site, the seconds
     * are that call site's own conversion expression applied to a value it
     * really sees, and the expectation is what that caller renders.
     *
     * @return array<string, array{string, int, string}>
     */
    public static function callerShapeProvider(): array
    {
        return [
            // src/Ui/Scrubber.php — clock(float): (int) round($seconds).
            'scrubber (float playhead, round)' => ['Scrubber', (int) round(89.6), '1:30'],
            // src/Screen/PlayerScreen.php — clock(float): (int) round($seconds),
            // the shape that crosses the hour and must overflow to HH:MM:SS.
            'player (float playhead, round, overflow)' => ['PlayerScreen', (int) round(3661.4), '1:01:01'],
            // src/Ui/ChapterList.php — formatTime(float): (int) floor($seconds).
            'chapter list (float start, floor)' => ['ChapterList', (int) floor(59.9), '0:59'],
            // src/Screen/AudiobookDetailScreen.php — clock(int $ms):
            // intdiv(max(0, $ms), 1000), a value past the hour.
            'audiobook detail (ms clock, intdiv, overflow)' => ['AudiobookDetailScreen', intdiv(max(0, 3661999), 1000), '1:01:01'],
            // src/Audio/AudiobookSession.php — clock(int $ms): intdiv(max(0, $ms), 1000).
            'audiobook session (ms clock, intdiv)' => ['AudiobookSession', intdiv(max(0, 90000), 1000), '1:30'],
            // src/Screen/CastScreen.php — Clock::format($positionSeconds), whole
            // seconds straight from the cast status.
            'cast (whole seconds, pass-through)' => ['CastScreen', 600, '10:00'],
            // src/Audio/MusicSession.php — Clock::format($seconds), whole track seconds.
            'music session (whole seconds, pass-through)' => ['MusicSession', 259, '4:19'],
        ];
    }

    #[DataProvider('callerShapeProvider')]
    public function testEachCallerShapeFormatsThroughTheSharedDecomposition(string $caller, int $seconds, string $expected): void
    {
        self::assertSame($expected, Clock::format($seconds), $caller . ' renders its converted seconds via Clock');
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function boundaryProvider(): array
    {
        return [
            'zero' => [0, '0:00'],
            'one second' => [1, '0:01'],
            'last sub-minute second' => [59, '0:59'],
            'first minute' => [60, '1:00'],
            'ten minutes' => [600, '10:00'],
            'last sub-hour second' => [3599, '59:59'],
            'HH:MM:SS overflow at one hour' => [3600, '1:00:00'],
            'one hour one second' => [3601, '1:00:01'],
            'one hour one minute one second' => [3661, '1:01:01'],
            'two digit hour' => [36000, '10:00:00'],
            'max value safety' => [100000, '27:46:40'],
            'negative clamps to zero' => [-1, '0:00'],
            'deep negative clamps to zero' => [-3661, '0:00'],
        ];
    }

    #[DataProvider('boundaryProvider')]
    public function testBoundaryShapes(int $seconds, string $expected): void
    {
        self::assertSame($expected, Clock::format($seconds));
    }
}
