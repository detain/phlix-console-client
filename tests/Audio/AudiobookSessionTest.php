<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Audio;

use Phlix\Console\Api\Dto\Audiobook;
use Phlix\Console\Api\Dto\AudiobookChapter;
use Phlix\Console\Audio\AudiobookSession;
use Phlix\Console\Tests\Video\FakeAudioPlayer;
use PHPUnit\Framework\TestCase;

final class AudiobookSessionTest extends TestCase
{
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
    ): AudiobookSession {
        return new AudiobookSession(
            new FakeAudioPlayer('u'),
            $audiobook ?? $this->audiobook(),
            $chapters ?? $this->chapters(),
            $positionMs,
            $paused,
            $epoch,
            $ticksSinceReport,
        );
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
