<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Ui;

use Phlix\Console\Ui\CellBar;
use PHPUnit\Framework\TestCase;

/**
 * console-admin-029 / S-cadmin-016 — one shared cell-bar helper for both
 * watch-history surfaces.
 *
 * The admin row used to draw 6 cells over a RAW wire percent with no clamp,
 * so a `progress_percent` of 120 made `round((120/100)*6)` fill 7 cells, the
 * empty count went to -1, and `str_repeat('░', -1)` threw a ValueError at
 * draw time. The playback row drew 10 cells over a fraction with its own
 * local clamp. The lift folds both into {@see CellBar}: the clamp and the
 * rounding live here, the width stays a per-screen layout parameter.
 */
final class CellBarTest extends TestCase
{
    public function testWirePercentOverflowDrawsAFullBarInsteadOfThrowing(): void
    {
        // The exact repro the acceptance names: percent=120 over the admin's
        // 6-cell column. Pre-lift this raised ValueError from str_repeat().
        self::assertSame('[' . str_repeat('█', 6) . ']', CellBar::fromPercent(120.0, 6));
    }

    public function testFromPercentClampsTheLowerEnd(): void
    {
        self::assertSame('[' . str_repeat('░', 6) . ']', CellBar::fromPercent(-5.0, 6));
    }

    public function testFromFractionClampsBothEnds(): void
    {
        self::assertSame('[' . str_repeat('░', 10) . ']', CellBar::fromFraction(-0.5, 10));
        self::assertSame('[' . str_repeat('█', 10) . ']', CellBar::fromFraction(1.5, 10));
    }

    public function testNanSaturatesFullRatherThanReachingRound(): void
    {
        // (int) round(NAN) is 0 but emits a deprecation; clamping BEFORE the
        // multiply means a NAN wire value takes the min()'s other arm and
        // paints a full bar — disclosed behaviour, not a crash.
        self::assertSame('[' . str_repeat('█', 10) . ']', CellBar::fromFraction(NAN, 10));
    }

    public function testWidthIsALayoutParameterNotAForkedAlgorithm(): void
    {
        // The two screens keep their own geometry: the same 42% reads as 3 of
        // 6 admin cells and 4 of 10 playback cells (round(2.52)=3,
        // round(4.2)=4) — byte-identical to what each private renderer drew
        // before the lift, so no golden moves.
        self::assertSame('███░░░', substr(CellBar::fromPercent(42.0, 6), 1, -1));
        self::assertSame('████░░░░░░', substr(CellBar::fromFraction(0.42, 10), 1, -1));
    }

    public function testMidpointRoundsAwayFromZeroAsTheForksDid(): void
    {
        self::assertSame('[' . str_repeat('█', 3) . str_repeat('░', 3) . ']', CellBar::fromPercent(50.0, 6));
        self::assertSame('[' . str_repeat('█', 5) . str_repeat('░', 5) . ']', CellBar::fromFraction(0.5, 10));
    }

    public function testDegenerateWidthsPaintEmptyBrackets(): void
    {
        self::assertSame('[]', CellBar::fromPercent(80.0, 0));
        self::assertSame('[]', CellBar::fromFraction(0.8, -3));
    }

    public function testTheWatchHistoryScreensDelegateToTheOneHelper(): void
    {
        // Acceptance "both screens call the same helper; geometry divergence
        // gone": neither screen may keep private bar math again.
        foreach (
            [
                'src/Screen/AdminWatchHistoryScreen.php' => 'CellBar::fromPercent',
                'src/Screen/WatchHistoryScreen.php' => 'CellBar::fromFraction',
            ] as $file => $call
        ) {
            $src = file_get_contents($file);
            self::assertIsString($src, $file);
            self::assertStringContainsString($call, $src, $file . ' must render through CellBar');
            self::assertStringNotContainsString("str_repeat('█'", $src, $file . ' must not fork the bar math');
            self::assertStringNotContainsString("str_repeat('░'", $src, $file . ' must not fork the bar math');
        }
    }
}
