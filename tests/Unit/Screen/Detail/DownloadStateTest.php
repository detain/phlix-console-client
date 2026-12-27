<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen\Detail;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Screen\Detail\DownloadState;
use PHPUnit\Framework\TestCase;

/**
 * The download seam [step S-screens-022] tested on its own: the 'd' chain's
 * busy marker, generation stamp and byte readings without a screen, an API
 * or an event loop. The DetailScreen arms that used to hand-mutate the four
 * loose fields are the same transitions these tests drive directly.
 */
final class DownloadStateTest extends TestCase
{
    public function testAnIdleChainIsNotBusyAndAcceptsNoTick(): void
    {
        $idle = DownloadState::idle('m1');

        self::assertFalse($idle->busy(), 'a screen that never pressed d is idle');
        self::assertSame(0, $idle->epoch(), 'the idle generation is zero');
        self::assertFalse($idle->acceptsTick('m1', 0), 'with no chain in flight no tick belongs to it');
        self::assertSame(Lang::t('detail.download_busy'), $idle->statusLine(), 'the idle status line is the bare busy hint');
    }

    public function testLaunchOpensANewGenerationAndArmsTheBusyMarker(): void
    {
        $launched = DownloadState::idle('m1')->launch();

        self::assertTrue($launched->busy(), 'a launch releases no further d presses [review console-screens-023]');
        self::assertSame(1, $launched->epoch(), 'each press opens the next generation');
        self::assertTrue($launched->acceptsTick('m1', 1), 'a tick of the live generation lands');
        self::assertFalse($launched->acceptsTick('m1', 0), 'a tick of a dead generation is inert');
        self::assertFalse($launched->acceptsTick('other', 1), 'a sibling screen\'s tick is inert');

        $again = $launched->launch();
        self::assertSame(2, $again->epoch(), 'a second launch supersedes the first');
        self::assertFalse($again->acceptsTick('m1', 1), 'the superseded generation stays inert on the live chain [step S-console-once-16]');
    }

    public function testTheLiveCounterIsSharedAcrossGenerations(): void
    {
        $idle = DownloadState::idle('m1');

        self::assertSame($idle->progress(), $idle->launch()->progress(), 'the transfer legs write into the one holder the view samples');
    }

    public function testLaunchResetsTheSharedCounter(): void
    {
        $state = DownloadState::idle('m1');
        $state->progress()->report(999, 1000);

        $launched = $state->launch();
        self::assertSame(0, $launched->progress()->bytes(), 'a new chain starts its own accounting');
    }

    public function testSampledCarriesTheCounterReading(): void
    {
        $launched = DownloadState::idle('m1')->launch();
        $launched->progress()->report(1024, 4096);

        $sampled = $launched->sampled();
        self::assertStringContainsString('1.0', $sampled->statusLine(), 'the declared total renders a fraction');
        self::assertStringContainsString('25', $sampled->statusLine(), 'percent of 1024/4096 is 25');
    }

    public function testAnUndeclaredTotalFallsBackToTheOpenEndedForm(): void
    {
        $launched = DownloadState::idle('m1')->launch();
        $launched->progress()->report(2048, null);

        $sampled = $launched->sampled();
        self::assertStringContainsString('2.0', $sampled->statusLine(), 'the open form names the bytes');
        self::assertStringNotContainsString('%', $sampled->statusLine(), 'an undeclared total promises no percent');
    }

    public function testReleasedClearsMarkerCounterAndGeneration(): void
    {
        $launched = DownloadState::idle('m1')->launch();
        $launched->progress()->report(512, 1024);
        $released = $launched->sampled()->released();

        self::assertFalse($released->busy(), 'the terminal releases d [review console-screens-023]');
        self::assertSame(0, $released->epoch(), 'the generation returns to its start so a late tick stays inert');
        self::assertSame(0, $released->progress()->bytes(), 'the live counter is cleared');
        self::assertSame(Lang::t('detail.download_busy'), $released->statusLine(), 'no stale reading rides the status line');
    }

    public function testReleasedAfterCoverDropsAFrozenChainAndIgnoresAnIdleOne(): void
    {
        $idle = DownloadState::idle('m1');
        self::assertSame($idle, $idle->releasedAfterCover(), 'an idle state returns untouched [review console-screens-012]');

        $busy = $idle->launch();
        $released = $busy->releasedAfterCover();
        self::assertFalse($released->busy(), 'a covered frame\'s stranded marker is dropped on re-show');
        self::assertSame(0, $released->epoch(), 'and its dead generation retires with it');
    }

    public function testTickCmdArmsTheHeartbeatForTheLiveGeneration(): void
    {
        $launched = DownloadState::idle('m1')->launch();

        // The cmd is a closure over the generation; dispatching it is the
        // loop's business — the seam's law is that the armed generation is
        // the one acceptsTick() honors.
        self::assertInstanceOf(\Closure::class, $launched->tickCmd());
        self::assertTrue($launched->acceptsTick('m1', $launched->epoch()));
    }
}
