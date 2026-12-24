<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Api\Dto\Chapter;
use Phlix\Console\Ui\Scrubber;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

final class ScrubberTest extends TestCase
{
    /** Strip SGR so the bar glyphs can be counted. */
    private function plain(string $s): string
    {
        return Ansi::strip($s);
    }

    public function testRendersClocksAndABar(): void
    {
        $out = $this->plain(Scrubber::of(30.0, 100.0, 60)->render());

        self::assertStringContainsString('0:30', $out, 'position clock');
        self::assertStringContainsString('1:40', $out, 'duration clock');
        self::assertStringContainsString('█', $out, 'filled portion');
        self::assertStringContainsString('░', $out, 'empty portion');
    }

    public function testFillIsProportionalToPosition(): void
    {
        $half = $this->plain(Scrubber::of(50.0, 100.0, 60)->render());
        $full = $this->plain(Scrubber::of(100.0, 100.0, 60)->render());

        $halfFilled = substr_count($half, '█');
        $fullFilled = substr_count($full, '█');

        self::assertGreaterThan(0, $halfFilled);
        self::assertGreaterThan($halfFilled, $fullFilled, 'further position → more fill');
        self::assertSame(0, substr_count($full, '░'), 'at the end the bar is entirely filled');
    }

    public function testChapterTicksAppearAtBoundaries(): void
    {
        $chapters = [
            new Chapter(0.0, 50.0, 'One'),   // at 0 → no tick (the start)
            new Chapter(50.0, 100.0, 'Two'), // mid-bar → a tick
        ];
        $out = $this->plain(Scrubber::of(0.0, 100.0, 60, $chapters)->render());

        self::assertStringContainsString('│', $out, 'an interior chapter boundary ticks');
    }

    public function testUnknownDurationShowsPlaceholderAndNoFill(): void
    {
        $out = $this->plain(Scrubber::of(0.0, 0.0, 60)->render());

        self::assertStringContainsString('--:--', $out, 'duration unknown');
        self::assertSame(0, substr_count($out, '█'), 'no fill without a known duration');
    }

    public function testPositionBeyondDurationClampsToFull(): void
    {
        $out = $this->plain(Scrubber::of(999.0, 100.0, 60)->render());

        self::assertSame(0, substr_count($out, '░'), 'an over-run position clamps to a full bar');
    }

    public function testHourLongClockFormat(): void
    {
        $out = $this->plain(Scrubber::of(3661.0, 7200.0, 80)->render());

        self::assertStringContainsString('1:01:01', $out, '3661s → 1:01:01');
        self::assertStringContainsString('2:00:00', $out, '7200s → 2:00:00');
    }

    // ---- narrow widths (console-shell-028) --------------------------------
    //
    // The full layout spends W(pos) + W(dur) + 4 cells on clocks and
    // decoration before the bar gets its first cell — 21 cells in the worst
    // case (two 10-hour clocks). The old max(1) floor forced a bar cell past
    // that and overflowed the line; the scrubber now degrades explicitly to
    // bars-only mode. Every leg below asserts total cells ≤ width.

    public function testWidth20NeverOverflows(): void
    {
        // Short clocks (m:ss): the full layout still fits in 20 cells.
        $out = $this->plain(Scrubber::of(30.0, 100.0, 20)->render());
        self::assertLessThanOrEqual(20, Width::of($out), 'width=20 fits');
        self::assertStringContainsString('0:30', $out, 'clocks kept when they fit');

        // Hour clocks (7+7+4 = 18 spent): only 2 bar cells remain, still a fit.
        $h = $this->plain(Scrubber::of(3661.0, 7200.0, 20)->render());
        self::assertLessThanOrEqual(20, Width::of($h), 'width=20 with hour clocks fits');
    }

    public function testTightWidthDegradesToBarsOnly(): void
    {
        // Hour clocks need 19 cells minimum for the full layout; at 18 the
        // scrubber must drop the clocks rather than overflow.
        $out = $this->plain(Scrubber::of(3661.0, 7200.0, 18)->render());

        self::assertLessThanOrEqual(18, Width::of($out), 'never overflows');
        self::assertStringNotContainsString('1:01:01', $out, 'position clock dropped');
        self::assertStringNotContainsString('2:00:00', $out, 'duration clock dropped');
        self::assertSame(18, substr_count($out, '░') + substr_count($out, '█'), 'bar fills every cell');
    }

    public function testWidth1RendersASingleBarCell(): void
    {
        $out = $this->plain(Scrubber::of(50.0, 100.0, 1)->render());

        self::assertLessThanOrEqual(1, Width::of($out), 'width=1 fits');
        self::assertSame(1, substr_count($out, '█') + substr_count($out, '░'), 'exactly one bar cell');
        self::assertSame(1, substr_count($out, '█'), 'half-way position fills the single cell');
    }

    public function testZeroAndNegativeWidthsDoNotOverflow(): void
    {
        foreach ([0, -5] as $w) {
            $out = $this->plain(Scrubber::of(50.0, 100.0, $w)->render());

            self::assertLessThanOrEqual(1, Width::of($out), "width=$w clamps to one cell");
        }
    }

    public function testSweepOfWidthsNeverOverflows(): void
    {
        // The invariant across the whole degradation boundary, for both the
        // m:ss and the h:mm:ss clock shapes, with and without chapter ticks.
        $chapters = [new Chapter(0.0, 50.0, 'One'), new Chapter(50.0, 100.0, 'Two')];
        foreach ([false, true] as $hourly) {
            foreach ([[], $chapters] as $chs) {
                for ($w = 1; $w <= 40; $w++) {
                    $pos = $hourly ? 3661.0 : 30.0;
                    $dur = $hourly ? 7200.0 : 100.0;
                    $out = $this->plain(Scrubber::of($pos, $dur, $w, $chs)->render());

                    self::assertLessThanOrEqual(
                        $w,
                        Width::of($out),
                        sprintf('%s width=%d overflows', $hourly ? 'hourly' : 'minute', $w)
                    );
                }
            }
        }
    }
}
