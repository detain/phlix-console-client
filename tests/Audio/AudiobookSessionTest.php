<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Audio;

use Phlix\Console\Api\Dto\Audiobook;
use Phlix\Console\Api\Dto\AudiobookChapter;
use Phlix\Console\Audio\AudiobookSession;
use Phlix\Console\Tests\Video\FakeAudioPlayer;
use PHPUnit\Framework\TestCase;
use SugarCraft\Video\AudioPlayer;

final class AudiobookSessionTest extends TestCase
{
    private const MS = AudiobookSession::NS_PER_MS;

    private function audiobook(array $overrides = []): Audiobook
    {
        return Audiobook::fromArray(array_merge([
            'id' => 'ab1',
            'title' => 'Dune',
            'author' => 'Frank Herbert',
            'narrator' => 'Scott Brick',
            'series' => 'Dune',
            'series_position' => 1,
            'description' => 'A desert planet.',
            'duration_ms' => 7_200_000, // 2:00:00
            'language' => 'English',
            'stream_url' => 'https://srv/s/ab1',
        ], $overrides));
    }

    /** Two chapters: [0, 3_600_000) "Beginnings", [3_600_000, 7_200_000) "The Spice". */
    private function chapters(): array
    {
        return [
            AudiobookChapter::fromArray(['index' => 0, 'title' => 'Beginnings', 'start_ms' => 0, 'end_ms' => 3_600_000, 'duration_ms' => 3_600_000], 0),
            AudiobookChapter::fromArray(['index' => 1, 'title' => 'The Spice', 'start_ms' => 3_600_000, 'end_ms' => 7_200_000, 'duration_ms' => 3_600_000], 1),
        ];
    }

    private function session(
        ?Audiobook $audiobook = null,
        ?array $chapters = null,
        int $positionMs = 0,
        bool $paused = false,
        int $epoch = 1,
        int $ticksSinceReport = 0,
        ?\Closure $positionClock = null,
        ?\Closure $childExitSeam = null,
        ?AudioPlayer $player = null,
    ): AudiobookSession {
        return new AudiobookSession(
            $player ?? new FakeAudioPlayer('u'),
            $audiobook ?? $this->audiobook(),
            $chapters ?? $this->chapters(),
            $positionMs,
            $paused,
            $epoch,
            $ticksSinceReport,
            // Frozen at 0 by default: every tick then lands on the +1000ms floor
            // deterministically, instead of reading the real hrtime and letting a
            // loaded runner turn a stall into a playhead jump. Drift tests pass
            // their own scripted clock.
            $positionClock ?? self::scriptedClock()[0],
            $childExitSeam,
        );
    }

    /**
     * A monotonic nanosecond clock the test drives by hand: every read returns
     * the instant last set through the returned setter, so a stalled loop or a
     * pause gap can be made exactly as long as the assertion needs [review
     * console__playback 070].
     *
     * @return array{0: \Closure(): int, 1: \Closure(int): void} the clock seam and its setter
     */
    private static function scriptedClock(int $startNs = 0): array
    {
        $now = $startNs;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $advanceTo = static function (int $ns) use (&$now): void {
            $now = $ns;
        };

        return [$clock, $advanceTo];
    }

    /**
     * A companion double that answers the vendor's real liveness trio — started,
     * no longer running, died with $exitCode — so the session's fallback
     * observation of a natural child death is reachable without a subprocess.
     */
    private function companion(bool $started = true, bool $playing = false, ?int $exitCode = null): AudioPlayer
    {
        return new class ($started, $playing, $exitCode) extends AudioPlayer {
            public function __construct(
                private readonly bool $wasStarted,
                private readonly bool $isAlive,
                private readonly ?int $diedWith,
            ) {
                parent::__construct('u');
            }

            public function hasStarted(): bool
            {
                return $this->wasStarted;
            }

            public function isPlaying(): bool
            {
                return $this->isAlive;
            }

            public function exitCode(): ?int
            {
                return $this->diedWith;
            }
        };
    }

    // ---- accessors -----------------------------------------------------

    public function testAccessorsReflectTheConstructorArguments(): void
    {
        $player = new FakeAudioPlayer('u');
        $book = $this->audiobook();
        $chapters = $this->chapters();
        $session = new AudiobookSession($player, $book, $chapters, 4242, true, 7, 3);

        self::assertSame($player, $session->player());
        self::assertSame($book, $session->audiobook());
        self::assertSame($chapters, $session->chapters());
        self::assertSame('ab1', $session->audiobookId(), 'the id is the audiobook id');
        self::assertSame(4242, $session->positionMs());
        self::assertTrue($session->paused());
        self::assertSame(7, $session->epoch());
        self::assertSame(3, $session->ticksSinceReport());
    }

    public function testTitleIsTheCurrentChapterTitle(): void
    {
        // Position inside chapter 1 → its title.
        self::assertSame('The Spice', $this->session(positionMs: 3_600_000)->title());
        // Position inside chapter 0 → its title.
        self::assertSame('Beginnings', $this->session(positionMs: 0)->title());
    }

    public function testTitleFallsBackToTheAudiobookTitleWithoutChapters(): void
    {
        self::assertSame('Dune', $this->session(chapters: [], positionMs: 1000)->title());
    }

    public function testSubtitleIsAuthorAndNarrator(): void
    {
        self::assertSame('Frank Herbert · Scott Brick', $this->session()->subtitle());
    }

    public function testSubtitleOmitsAMissingNarrator(): void
    {
        $session = $this->session($this->audiobook(['narrator' => null]));

        self::assertSame('Frank Herbert', $session->subtitle());
    }

    public function testSubtitleFallsBackToTheTitleWhenAuthorAndNarratorMissing(): void
    {
        $session = $this->session($this->audiobook(['author' => null, 'narrator' => null]));

        self::assertSame('Dune', $session->subtitle());
    }

    // ---- interface: labels / ticked / endReached -----------------------

    public function testPositionAndDurationLabelsFormatAsClocks(): void
    {
        $session = $this->session(positionMs: 3_661_000); // 1:01:01 of a 2:00:00 book

        self::assertSame('1:01:01', $session->positionLabel());
        self::assertSame('2:00:00', $session->durationLabel());
    }

    public function testDurationLabelIsADashWhenUnknown(): void
    {
        $session = $this->session($this->audiobook(['duration_ms' => null]), positionMs: 5000);

        self::assertSame('0:05', $session->positionLabel());
        self::assertSame('—', $session->durationLabel());
    }

    public function testTickedAdvancesByOneSecondAndCountsAReportTick(): void
    {
        $session = $this->session(positionMs: 4000, ticksSinceReport: 2);
        $ticked = $session->ticked();

        self::assertNotSame($session, $ticked);
        self::assertSame(4000, $session->positionMs(), 'the original is unchanged');
        self::assertSame(5000, $ticked->positionMs(), '+1000ms per heartbeat');
        self::assertSame(3, $ticked->ticksSinceReport(), 'the throttle counter advances too');
    }

    public function testEndReachedOnceThePositionMeetsTheDuration(): void
    {
        self::assertFalse($this->session(positionMs: 7_199_999)->endReached());
        self::assertTrue($this->session(positionMs: 7_200_000)->endReached());
        self::assertTrue($this->session(positionMs: 9_000_000)->endReached());
    }

    public function testEndReachedIsFalseForAnUnknownDuration(): void
    {
        $session = $this->session($this->audiobook(['duration_ms' => null]), positionMs: 99_999_999);

        self::assertFalse($session->endReached(), 'no duration → never ends');
    }

    // ---- scripted clock: the monotonic anchor [console-playback-007] ----

    public function testAStalledLoopCatchesThePlayheadUpInsteadOfDriftingBehindIt(): void
    {
        [$clock, $at] = self::scriptedClock();
        $session = $this->session(positionMs: 4000, positionClock: $clock);

        // The loop stalls for 30 seconds and two late heartbeats arrive at once:
        // the anchor, not the tick count, decides where the playhead is.
        $at(30 * 1000 * self::MS);
        $ticked = $session->ticked();

        self::assertSame(
            34_000,
            $ticked->positionMs(),
            '30 s of real playback since the anchor, not the nominal +1000ms',
        );

        // The re-anchor happened with the advance, so the NEXT tick of the same
        // burst adds its own floor only — the 30 s are not counted twice.
        self::assertSame(35_000, $ticked->ticked()->positionMs(), 'no double-billing of the caught-up span');
    }

    public function testAHealthyTickChainLandsExactlyOnTheNominalFloor(): void
    {
        [$clock, $at] = self::scriptedClock();
        $session = $this->session(positionMs: 0, positionClock: $clock);

        for ($second = 1; $second <= 10; $second++) {
            $at($second * 1000 * self::MS);
            $session = $session->ticked();

            self::assertSame($second * 1000, $session->positionMs(), "tick $second of a 1 Hz chain");
        }
    }

    public function testTheAnchorNeverMovesThePlayheadBackwards(): void
    {
        // A clock that reads BEFORE the anchor (a hand-set scripted clock, or a
        // resumed session whose anchor was captured later) must not subtract:
        // the +1000ms floor is the minimum advance.
        [$clock, $at] = self::scriptedClock(50 * 1000 * self::MS);
        $session = $this->session(positionMs: 1000, positionClock: $clock);

        $at(10 * 1000 * self::MS);

        self::assertSame(2000, $session->ticked()->positionMs(), 'the floor wins over a negative delta');
    }

    public function testAPauseGapIsExcludedFromTheResumedPosition(): void
    {
        [$clock, $at] = self::scriptedClock();
        $session = $this->session(positionMs: 30_000, positionClock: $clock);

        $at(10 * 1000 * self::MS);
        $paused = $session->withPaused(true);

        $at(610 * 1000 * self::MS); // ten minutes of wall time pass while paused
        self::assertSame(
            31_000,
            $paused->ticked()->positionMs(),
            'a paused chain carries no anchor: the gap advances it by the +1000ms floor alone',
        );

        $resumed = $paused->withPaused(false);
        self::assertSame(30_000, $resumed->positionMs(), 'the resume itself moves nothing');

        $at(615 * 1000 * self::MS);
        self::assertSame(
            35_000,
            $resumed->ticked()->positionMs(),
            'only the five seconds lived after the resume count — the 600 s pause gap is excluded',
        );
    }

    public function testASeekReBasesTheAnchorAtTheSeekInstant(): void
    {
        $second = 1000 * self::MS;
        [$clock, $at] = self::scriptedClock(500 * $second);
        $session = $this->session(positionMs: 40_000, positionClock: $clock);

        $at(530 * $second);
        $seeked = $session->withPositionMs(10_000); // the anchor is re-captured here, at t = 530 s

        $at(531 * $second - 1);
        self::assertSame(
            11_000,
            $seeked->ticked()->positionMs(),
            'one nanosecond short of a full second since the re-base is still the +1000ms floor',
        );

        $at(560 * $second);
        self::assertSame(
            40_000,
            $seeked->ticked()->positionMs(),
            'the position is 10 s plus the time lived since the seek — no drift from the pre-seek anchor',
        );
    }

    // ---- child-exit subscription [console-playback-007] -----------------

    public function testAnExitRecordedThroughTheSeamFreezesThePlayhead(): void
    {
        $session = $this->session(positionMs: 9_000);
        $seam = $session->childExitSeam();

        self::assertNull($session->childExitCode(), 'nothing has departed yet');

        $seam(137); // the vendor's onExit notice, fired at the child's own termination

        $frozen = $session->ticked();

        self::assertSame($session, $frozen, 'an exited session returns itself: no advance, no re-count');
        self::assertSame(9_000, $frozen->positionMs(), 'the clock froze at the death point');
        self::assertSame(0, $frozen->ticksSinceReport(), 'the throttle counter stops too — nothing past it is saved');
        self::assertSame(137, $frozen->childExitCode());
        self::assertTrue($frozen->childExited());
    }

    public function testTheExitNoticeSurvivesTheCloneChain(): void
    {
        // The seam is a readonly cell assigned once, so a clone created BEFORE
        // the notice and one created AFTER it both read the same death.
        $session = $this->session(positionMs: 5_000);
        $older = $session->withPaused(true)->withPaused(false);

        $older->childExitSeam()(1);

        self::assertSame(1, $session->childExitCode(), 'the whole clone chain sees the one notice');
        self::assertSame(1, $older->childExitCode());
    }

    public function testTheFirstExitCodeWinsOverALaterOne(): void
    {
        $session = $this->session();
        $seam = $session->childExitSeam();

        $seam(9);
        $seam(0); // a respawn's clean exit must not overwrite the settled death

        self::assertSame(9, $session->childExitCode(), 'the notice is fire-once, first code wins');
    }

    public function testAStartedCompanionThatStoppedPlayingReportsAHonestEnd(): void
    {
        // No seam was wired into the player (a foreign factory built it), so the
        // session falls back to the vendor's own sighting: started, not playing,
        // not paused, not torn down — the voice is gone.
        $session = $this->session(positionMs: 1_000, player: $this->companion(exitCode: 1));

        self::assertSame(1, $session->childExitCode());
        self::assertTrue($session->endReached(), 'the book ends honestly when the voice stops');
        self::assertSame($session, $session->ticked(), 'and the playhead never advances past it');
    }

    public function testASignalDeathWithNoVendorCodeSettlesToMinusOne(): void
    {
        $session = $this->session(player: $this->companion(exitCode: null));

        self::assertSame(-1, $session->childExitCode(), 'the vendor reserves -1 for signal deaths');
    }

    public function testAPausedSessionNeverReadsAParentInitiatedCloseAsAChildDeath(): void
    {
        // pause() TERMINATES the vendor subprocess on purpose, so a paused
        // session's player is legitimately not-running — that is the user's
        // pause, not a death, and must not freeze or end anything.
        $session = $this->session(positionMs: 2_000, paused: true, player: $this->companion());

        self::assertNull($session->childExitCode(), 'a pause close is not a child exit');
        self::assertFalse($session->endReached());
        self::assertSame(3_000, $session->ticked()->positionMs(), 'the paused chain still advances by the floor');
    }

    public function testAnUnstartedPlayerIsNotADeathAndALivePlayerNeverIs(): void
    {
        self::assertNull(
            $this->session(player: $this->companion(started: false, playing: false))->childExitCode(),
            'a never-spawned companion has nothing to have exited from',
        );
        self::assertNull(
            $this->session(player: $this->companion(playing: true, exitCode: 0))->childExitCode(),
            'a playing companion has not exited',
        );
    }

    public function testATornDownSessionReportsNoDeath(): void
    {
        // teardown() is the parent's own close — the session is over by request,
        // and must not be re-read as a child that died on its own.
        $session = $this->session(player: $this->companion());
        $session->teardown();

        self::assertNull($session->childExitCode());
    }

    public function testTheExitSeamIsTheClosureShapeTheVendorAccepts(): void
    {
        // The vendor's $onExit is `(\Closure(int):void)|null`; the session's cell
        // is callable with an int, so it can be handed straight to the player at
        // the construction site.
        $session = $this->session();

        self::assertIsCallable($session->childExitSeam());
        $session->childExitSeam()(0);
        self::assertSame(0, $session->childExitCode(), 'a clean natural end is still an exit');
    }

    // ---- audiobook-specific progress -----------------------------------

    public function testCurrentChapterIndexLocatesThePositionWithinChapterBounds(): void
    {
        self::assertSame(0, $this->session(positionMs: 0)->currentChapterIndex());
        self::assertSame(0, $this->session(positionMs: 3_599_999)->currentChapterIndex());
        self::assertSame(1, $this->session(positionMs: 3_600_000)->currentChapterIndex());
        self::assertSame(1, $this->session(positionMs: 7_199_999)->currentChapterIndex());
    }

    public function testCurrentChapterIndexIsZeroWithNoChapters(): void
    {
        self::assertSame(0, $this->session(chapters: [], positionMs: 5_000_000)->currentChapterIndex());
    }

    public function testCurrentChapterIndexFallsToTheLastStartedChapterPastTheEnd(): void
    {
        // A position past the last chapter's end falls back to the last chapter
        // that started at/before it.
        self::assertSame(1, $this->session(positionMs: 8_000_000)->currentChapterIndex());
    }

    public function testCurrentChapterIndexIsZeroBeforeTheFirstChapterStarts(): void
    {
        // Late-opening timeline: a position before every start still yields the
        // legacy fallback index 0.
        $opensAtTen = AudiobookChapter::fromArray(
            ['index' => 0, 'title' => 'Ch 0', 'start_ms' => 10_000, 'end_ms' => 20_000, 'duration_ms' => 10_000],
            0,
        );
        $opensAtTwenty = AudiobookChapter::fromArray(
            ['index' => 1, 'title' => 'Ch 1', 'start_ms' => 20_000, 'end_ms' => 30_000, 'duration_ms' => 10_000],
            1,
        );
        $chapters = [$opensAtTen, $opensAtTwenty];

        self::assertSame(0, $this->session(chapters: $chapters, positionMs: 0)->currentChapterIndex());
        self::assertSame(0, $this->session(chapters: $chapters, positionMs: 9_999)->currentChapterIndex());
        self::assertSame(0, $this->session(chapters: $chapters, positionMs: 10_000)->currentChapterIndex());
    }

    // ---- chapter index: binary search vs linear-scan oracle ------------

    /**
     * The pre-optimisation linear scan, kept verbatim as the test oracle: the
     * binary search + memo must return exactly this for every probe position.
     */
    private static function linearChapterIndex(array $chapters, int $positionMs): int
    {
        if ($chapters === []) {
            return 0;
        }

        $index = 0;
        foreach ($chapters as $i => $chapter) {
            if ($positionMs >= $chapter->startMs && ($chapter->endMs <= 0 || $positionMs < $chapter->endMs)) {
                return $i;
            }
            if ($chapter->startMs <= $positionMs) {
                $index = $i;
            }
        }

        return $index;
    }

    /**
     * A deterministic sorted, non-overlapping chapter ladder: 1..15-minute
     * chapters, sometimes separated by short gaps (seed % 4), and a tail
     * chapter with an unknown end (seed % 3) — the shapes the server produces.
     *
     * @return list<AudiobookChapter>
     */
    private static function chapterLadder(int $seed, int $count): array
    {
        mt_srand($seed);

        $chapters = [];
        $start = 0;
        for ($i = 0; $i < $count; $i++) {
            $durationMs = mt_rand(1, 900) * 1000;
            $isLast = $i === $count - 1;
            $endMs = $isLast && $seed % 3 === 0 ? 0 : $start + $durationMs;
            $gapMs = $seed % 4 === 0 ? mt_rand(0, 30) * 1000 : 0;

            $chapters[] = AudiobookChapter::fromArray([
                'index' => $i,
                'title' => "Ch $i",
                'start_ms' => $start,
                'end_ms' => $endMs,
                'duration_ms' => $durationMs,
            ], $i);

            $start = $endMs > 0 ? $endMs + $gapMs : $start + $durationMs;
        }

        return $chapters;
    }

    /**
     * Property-style equality: over generated ladders (deterministic seeds),
     * the binary-search implementation returns exactly the linear scan at
     * every chapter boundary ±1, every midpoint, 0, and past the end.
     */
    public function testCurrentChapterIndexEqualsLinearScanAcrossGeneratedLadders(): void
    {
        for ($seed = 1; $seed <= 24; $seed++) {
            $chapters = self::chapterLadder($seed, 1 + $seed % 40);

            $positions = [0, 1];
            foreach ($chapters as $chapter) {
                $positions[] = max(0, $chapter->startMs - 1);
                $positions[] = $chapter->startMs;
                $positions[] = $chapter->startMs + 1;
                $positions[] = $chapter->endMs > 0
                    ? intdiv($chapter->startMs + $chapter->endMs, 2)
                    : $chapter->startMs + intdiv($chapter->durationMs, 2);
                if ($chapter->endMs > 0) {
                    $positions[] = max(0, $chapter->endMs - 1);
                    $positions[] = $chapter->endMs;
                    $positions[] = $chapter->endMs + 1;
                }
            }
            $last = $chapters[count($chapters) - 1];
            $positions[] = $last->startMs + 5_000_000;
            $positions[] = $last->startMs + ($last->endMs > 0 ? $last->endMs - $last->startMs : $last->durationMs) + 1;

            foreach (array_unique($positions) as $positionMs) {
                $session = $this->session(chapters: $chapters, positionMs: $positionMs);

                self::assertSame(
                    self::linearChapterIndex($chapters, $positionMs),
                    $session->currentChapterIndex(),
                    "seed $seed at position $positionMs",
                );
            }
        }
    }

    /**
     * The memo path under real playback: a long clone chain of +1s ticks must
     * agree with the oracle at every step (memo hits and recomputes alike),
     * and seeks forward/backward through the same chain must never serve a
     * stale memoized index.
     */
    public function testChapterIndexMemoTracksTheOracleAcrossTicksAndSeeks(): void
    {
        $chapters = self::chapterLadder(101, 30);
        $session = $this->session(chapters: $chapters, positionMs: 0);

        for ($tick = 1; $tick <= 2_000; $tick++) {
            $session = $session->ticked();

            self::assertSame(
                self::linearChapterIndex($chapters, $session->positionMs()),
                $session->currentChapterIndex(),
                "tick $tick",
            );
        }

        foreach ([9_000_000, 1, 4_500_000, 0, 12_345_678, 29_999_999, 2_000] as $positionMs) {
            $session = $session->withPositionMs($positionMs);

            self::assertSame(
                self::linearChapterIndex($chapters, $positionMs),
                $session->currentChapterIndex(),
                "seek to $positionMs",
            );
        }
    }

    public function testCompletedChapterIndicesAreTheOnesFullyBehind(): void
    {
        self::assertSame([], $this->session(positionMs: 0)->completedChapterIndices());
        self::assertSame([], $this->session(positionMs: 3_599_999)->completedChapterIndices());
        self::assertSame([0], $this->session(positionMs: 3_600_000)->completedChapterIndices());
        self::assertSame([0, 1], $this->session(positionMs: 7_200_000)->completedChapterIndices());
    }

    public function testPercentCompleteIsThePositionOverTheDuration(): void
    {
        self::assertSame(0.0, $this->session(positionMs: 0)->percentComplete());
        self::assertEqualsWithDelta(50.0, $this->session(positionMs: 3_600_000)->percentComplete(), 0.0001);
        self::assertSame(100.0, $this->session(positionMs: 7_200_000)->percentComplete(), 'clamped at 100');
        self::assertSame(100.0, $this->session(positionMs: 9_000_000)->percentComplete(), 'never above 100');
    }

    public function testPercentCompleteIsZeroWhenDurationUnknown(): void
    {
        $session = $this->session($this->audiobook(['duration_ms' => null]), positionMs: 5000);

        self::assertSame(0.0, $session->percentComplete());
    }

    public function testShouldReportEveryTenTicks(): void
    {
        self::assertFalse($this->session(ticksSinceReport: 9)->shouldReport());
        self::assertTrue($this->session(ticksSinceReport: 10)->shouldReport());
        self::assertTrue($this->session(ticksSinceReport: 11)->shouldReport());
    }

    public function testWithReportedResetsTheThrottleCounter(): void
    {
        $session = $this->session(ticksSinceReport: 10);
        $reported = $session->withReported();

        self::assertNotSame($session, $reported);
        self::assertSame(10, $session->ticksSinceReport(), 'the original is unchanged');
        self::assertSame(0, $reported->ticksSinceReport());
    }

    // ---- clone-mutate --------------------------------------------------

    public function testWithPausedIsImmutable(): void
    {
        $session = $this->session(paused: false);
        $paused = $session->withPaused(true);

        self::assertNotSame($session, $paused);
        self::assertFalse($session->paused());
        self::assertTrue($paused->paused());
    }

    public function testWithEpochIsImmutable(): void
    {
        $session = $this->session(epoch: 1);
        $bumped = $session->withEpoch(2);

        self::assertNotSame($session, $bumped);
        self::assertSame(1, $session->epoch());
        self::assertSame(2, $bumped->epoch());
    }

    public function testWithPositionMsIsImmutable(): void
    {
        $session = $this->session(positionMs: 0);
        $moved = $session->withPositionMs(5000);

        self::assertNotSame($session, $moved);
        self::assertSame(0, $session->positionMs());
        self::assertSame(5000, $moved->positionMs());
    }

    // ---- teardown ------------------------------------------------------

    public function testTeardownStopsThePlayer(): void
    {
        $player = new FakeAudioPlayer('u');
        $session = new AudiobookSession($player, $this->audiobook(), $this->chapters(), 0, false, 1);

        $session->teardown();

        self::assertSame(1, $player->stopCalls);
    }

    public function testTeardownIsIdempotent(): void
    {
        $player = new FakeAudioPlayer('u');
        $session = new AudiobookSession($player, $this->audiobook(), $this->chapters(), 0, false, 1);

        $session->teardown();
        $session->teardown(); // must not double-stop or throw

        self::assertSame(1, $player->stopCalls);
    }
}
