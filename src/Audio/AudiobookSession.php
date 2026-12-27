<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Audio;

use Phlix\Console\Api\Dto\Audiobook;
use Phlix\Console\Api\Dto\AudiobookChapter;
use Phlix\Console\Ui\Clock;
use SugarCraft\Video\AudioPlayer;

/**
 * The App's active AUDIOBOOK session — the one audiobook currently playing,
 * owned by the {@see \Phlix\Console\App} (not the
 * {@see \Phlix\Console\Screen\AudiobookDetailScreen}) so playback persists as the
 * user navigates. One implementation of {@see NowPlayingSession}; the music twin
 * is {@see MusicSession}. Rendered by the persistent
 * {@see \Phlix\Console\Ui\NowPlayingBar} on the bottom row of every screen.
 *
 * An audiobook is ONE signed stream; chapters are seek markers into it. The
 * {@see AudioPlayer} exposes no playhead clock, so the elapsed position is
 * ESTIMATED — and progress is reported (POSTed) throttled off a count of
 * 1-second {@see \Phlix\Console\Msg\AudiobookTickMsg}s.
 *
 * The playhead is pinned to real time [review console__playback 070]:
 * {@see ticked()} measures hrtime deltas since the session's last monotonic
 * anchor (re-captured on every position/pause/epoch change) instead of counting
 * a nominal +1 per synthetic tick — a stalled event loop catches the position
 * UP, it never drifts the displayed time behind the audio it represents. The
 * clock is a constructor seam ({@see $positionClock}) so tests drive it directly.
 *
 * A companion that dies on its own ENDS the session [console-playback-007]: the
 * vendor's `onExit` notice — installed from {@see childExitSeam()} where the
 * player is built, and otherwise read from the very sighting inside
 * {@see AudioPlayer::isPlaying()} that fires it — freezes the playhead at the
 * death point and makes {@see endReached()} honest. The position held when the
 * voice stopped is the position reported, never one the audio never played.
 *
 * Immutable, clone-mutate (like {@see MusicSession}): every transition returns a
 * copy. Only {@see teardown()} mutates `$this` in place — it stops the underlying
 * {@see AudioPlayer} subprocess (idempotent). The {@see $chapterIndexMemo} is
 * likewise mutated in place, but it is a private search cache that is revalidated
 * against the current position on every use — observable state stays copy-only.
 * The {@see $childExitSeam} is a readonly cell assigned once in the constructor,
 * so every clone reads and writes the SAME notice — recording an exit is visible
 * to the whole clone chain without breaking the copy-only rule.
 * The {@see $audiobook},
 * {@see $chapters} and {@see $audiobookId} are stable collaborators (readonly);
 * the rest is mutable view-state (PHP forbids reassigning a readonly property
 * even on a clone, so the mutated fields cannot be readonly — immutability is
 * enforced by only ever exposing copies).
 *
 * The {@see $epoch} is the playback heartbeat generation, bumped on every
 * (re)start (play / chapter-seek / resume / finish) so a tick from a superseded
 * chain is dropped as stale — never two heartbeats at once.
 */
final class AudiobookSession implements NowPlayingSession
{
    /** Nanoseconds per millisecond, the unit the monotonic anchor clock is converted through. */
    public const NS_PER_MS = 1_000_000;

    private bool $tornDown = false;

    /**
     * Monotonic playhead anchor [review console__playback 070]: the position
     * held when {@see $anchorNs} was read (null anchor while paused — a pause
     * gap must never count towards the playhead), re-captured by
     * {@see reanchor()} whenever position, pause state, or epoch changes.
     */
    private ?int $anchorNs = null;

    private int $anchorPositionMs = 0;

    /**
     * The clock this session measures against: production reads
     * {@see \hrtime()}, tests inject their own monotonic counter. Assigned once
     * in the constructor, so it is effectively immutable across clones.
     */
    private \Closure $positionClock;

    /**
     * The child-exit notice cell [console-playback-007]: call with an int to
     * record a natural exit (first code wins, mirroring the vendor's fire-once
     * per-spawn law), with nothing to read it back. Assigned once in the
     * constructor and shared by every clone — this is the closure an
     * {@see AudioPlayer} is built with as its `$onExit` seam, and the fallback
     * observation in {@see childExitCode()} writes the same cell.
     *
     * @var \Closure(?int=): ?int
     */
    private readonly \Closure $childExitSeam;

    /**
     * Memoized answer of {@see currentChapterIndex()} for the chapter list this
     * session holds. Never trusted blindly: it is only returned after being
     * re-validated against the CURRENT position, so a clone-mutated copy (seek,
     * tick) can never read a stale index. Internal-only — not observable state.
     */
    private ?int $chapterIndexMemo = null;

    /** The audiobook id (stable; == $audiobook->id), used for progress saves. */
    private readonly string $audiobookId;

    /**
     * @param list<AudiobookChapter> $chapters
     * @param int $positionMs Estimated ABSOLUTE position in MILLISECONDS.
     * @param int $ticksSinceReport ticks since the last throttled progress report.
     * @param null|\Closure(): int $positionClock nanosecond monotonic clock seam (tests),
     *                                           default the production hrtime
     * @param null|\Closure(?int=): ?int $childExitSeam shared exit-notice cell, default a fresh one
     */
    public function __construct(
        private AudioPlayer $player,
        private readonly Audiobook $audiobook,
        private readonly array $chapters,
        private int $positionMs,
        private bool $paused,
        private int $epoch,
        private int $ticksSinceReport = 0,
        ?\Closure $positionClock = null,
        ?\Closure $childExitSeam = null,
    ) {
        $this->audiobookId = $audiobook->id;
        $this->positionClock = $positionClock ?? self::productionClock();
        $this->childExitSeam = $childExitSeam ?? self::freshChildExitSeam();
        $this->reanchor();
    }

    // ---- accessors -----------------------------------------------------

    public function player(): AudioPlayer
    {
        return $this->player;
    }

    public function audiobook(): Audiobook
    {
        return $this->audiobook;
    }

    /** @return list<AudiobookChapter> */
    public function chapters(): array
    {
        return $this->chapters;
    }

    public function audiobookId(): string
    {
        return $this->audiobookId;
    }

    public function paused(): bool
    {
        return $this->paused;
    }

    public function positionMs(): int
    {
        return $this->positionMs;
    }

    public function epoch(): int
    {
        return $this->epoch;
    }

    public function ticksSinceReport(): int
    {
        return $this->ticksSinceReport;
    }

    /**
     * The vendor's `onExit` subscription target [console-playback-007]: the
     * closure an {@see AudioPlayer} is built with so the child's OWN termination
     * is recorded here (parent-initiated pause()/stop() closes never fire it —
     * the vendor's documented law). Read back through {@see childExitCode()}.
     *
     * @return \Closure(?int=): ?int
     */
    public function childExitSeam(): \Closure
    {
        return $this->childExitSeam;
    }

    /**
     * The exit code of a naturally-departed companion, or null while the session
     * has no recorded exit. The seam-wired notice is the primary channel; the
     * fallback reads the same sighting the vendor fires it from — a started,
     * no-longer-playing child on a chain the session still believes is live
     * (not paused, not torn down) has lost its voice, and whatever code the
     * player reports (signal deaths answer -1) settles the notice.
     */
    public function childExitCode(): ?int
    {
        if (($recorded = ($this->childExitSeam)()) !== null) {
            return $recorded;
        }

        if (!$this->paused && !$this->tornDown && $this->player->hasStarted() && !$this->player->isPlaying()) {
            ($this->childExitSeam)($this->player->exitCode() ?? -1);
        }

        return ($this->childExitSeam)();
    }

    /** True once the companion child has exited (naturally) — the session's playhead is frozen. */
    public function childExited(): bool
    {
        return $this->childExitCode() !== null;
    }

    /**
     * The now-playing title — the CURRENT chapter's title, falling back to the
     * audiobook title (a chapterless book, or a position past the last chapter).
     */
    public function title(): string
    {
        return $this->chapters[$this->currentChapterIndex()]->title ?? $this->audiobook->title;
    }

    /**
     * The now-playing subtitle — the author (plus ` · narrator` when present),
     * falling back to the audiobook title when neither is known.
     */
    public function subtitle(): string
    {
        $parts = [];
        if ($this->audiobook->author !== null && $this->audiobook->author !== '') {
            $parts[] = $this->audiobook->author;
        }
        if ($this->audiobook->narrator !== null && $this->audiobook->narrator !== '') {
            $parts[] = $this->audiobook->narrator;
        }

        return $parts === [] ? $this->audiobook->title : implode(' · ', $parts);
    }

    public function positionLabel(): string
    {
        return self::clock($this->positionMs);
    }

    public function durationLabel(): string
    {
        return $this->audiobook->durationMs !== null ? self::clock($this->audiobook->durationMs) : '—';
    }

    /**
     * True once the elapsed position reaches the audiobook's known duration —
     * or once the companion child has exited: the voice stopped, so the session
     * has honestly ended at the position it holds, and that death-point
     * position is what a final report carries [console-playback-007].
     */
    public function endReached(): bool
    {
        return $this->childExited()
            || ($this->audiobook->durationMs !== null && $this->positionMs >= $this->audiobook->durationMs);
    }

    // ---- audiobook-specific progress -----------------------------------

    /**
     * The index of the chapter whose [startMs, endMs) contains the current
     * position (or the last chapter starting at/before it); 0 when no chapters.
     *
     * The chapter list is a sorted, non-overlapping timeline — startMs
     * ascending and each endMs not past the next startMs (endMs <= 0 means the
     * chapter runs to the next marker / end of stream). On such a timeline the
     * scan reduces to "the last chapter that started at/before the position,
     * else 0", found by binary search in O(log n) instead of the O(n) walk.
     *
     * The playhead advances one second per tick, so the answer usually is
     * unchanged between calls: a previously computed index is reused in O(1)
     * whenever its chapter still contains the current position; otherwise it
     * is recomputed and re-memoized. Every clone (withPositionMs/ticked)
     * carries the memo, but the containment re-validation makes a carried memo
     * serve only positions it genuinely covers.
     */
    public function currentChapterIndex(): int
    {
        if ($this->chapters === []) {
            return 0;
        }

        $positionMs = $this->positionMs;

        $memo = $this->chapterIndexMemo;
        if ($memo !== null && $this->chapterContains($memo, $positionMs)) {
            return $memo;
        }

        $index = $this->searchChapterIndex($positionMs);
        $this->chapterIndexMemo = $index;

        return $index;
    }

    /** True when the chapter at $index covers $positionMs on the timeline. */
    private function chapterContains(int $index, int $positionMs): bool
    {
        $chapter = $this->chapters[$index];

        return $positionMs >= $chapter->startMs && ($chapter->endMs <= 0 || $positionMs < $chapter->endMs);
    }

    /**
     * Binary search for the last chapter starting at/before $positionMs; 0
     * when the position precedes every chapter (the legacy fallback index).
     */
    private function searchChapterIndex(int $positionMs): int
    {
        $low = 0;
        $high = count($this->chapters) - 1;
        $lastStarted = 0;

        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            if ($this->chapters[$mid]->startMs <= $positionMs) {
                $lastStarted = $mid;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return $lastStarted;
    }

    /**
     * The indices of chapters fully behind the current position.
     *
     * @return list<int>
     */
    public function completedChapterIndices(): array
    {
        $completed = [];
        foreach ($this->chapters as $i => $chapter) {
            if ($chapter->endMs > 0 && $chapter->endMs <= $this->positionMs) {
                $completed[] = $i;
            }
        }

        return $completed;
    }

    /** The 0–100 completion percentage from the position over the duration. */
    public function percentComplete(): float
    {
        $duration = $this->audiobook->durationMs;

        return $duration !== null && $duration > 0
            ? min(100.0, $this->positionMs / $duration * 100)
            : 0.0;
    }

    /** True once ~10 ticks have elapsed since the last throttled progress save. */
    public function shouldReport(): bool
    {
        return $this->ticksSinceReport >= 10;
    }

    // ---- clone-mutate --------------------------------------------------

    public function withPaused(bool $paused): static
    {
        $next = clone $this;
        $next->paused = $paused;
        $next->reanchor();

        return $next;
    }

    public function withEpoch(int $epoch): static
    {
        $next = clone $this;
        $next->epoch = $epoch;
        $next->reanchor();

        return $next;
    }

    public function withPositionMs(int $positionMs): static
    {
        $next = clone $this;
        $next->positionMs = $positionMs;
        $next->reanchor();

        return $next;
    }

    /** Reset the throttle counter after a progress report has been issued. */
    public function withReported(): static
    {
        $next = clone $this;
        $next->ticksSinceReport = 0;

        return $next;
    }

    /**
     * Advance one heartbeat: the floor is +1 nominal second (a healthy 1 Hz
     * chain lands exactly there), but the anchor wins when the loop lagged —
     * the position is at least `anchorPositionMs + elapsed-millis-since-
     * (re)anchor`, so a stalled loop never moves the playhead 1:1 with ticks
     * [review console__playback 070]. A paused chain carries no anchor and
     * advances by the floor alone (the App never ticks a paused session). A
     * session whose companion exited is FROZEN: it returns itself — no advance,
     * no throttle count — because the death-point position is the honest end
     * and a position the audio never played must never be reported
     * [console-playback-007].
     */
    public function ticked(): static
    {
        if ($this->childExited()) {
            return $this;
        }

        $floor = $this->positionMs + 1000;
        $next = $this->anchorNs === null ? $this->withPositionMs($floor) : $this->withPositionMs(max(
            $floor,
            $this->anchorPositionMs + intdiv(($this->positionClock)() - $this->anchorNs, self::NS_PER_MS),
        ));
        $next->ticksSinceReport = $this->ticksSinceReport + 1;

        return $next;
    }

    /** Stop the underlying audio subprocess (idempotent — leaving the app calls this). */
    public function teardown(): void
    {
        if ($this->tornDown) {
            return;
        }
        $this->tornDown = true;
        $this->player->stop();
    }

    /** Milliseconds → "m:ss" (or "h:mm:ss" once an hour or longer). */
    private static function clock(int $ms): string
    {
        return Clock::format(intdiv(max(0, $ms), 1000));
    }

    /**
     * Re-capture the monotonic anchor for this object's CURRENT state: an
     * unpaused session marks "position X started now"; a paused one carries no
     * anchor at all, so the resume (or first play) re-marks from the pause
     * boundary and the gap never counts [review console__playback 070].
     */
    private function reanchor(): void
    {
        $this->anchorNs = $this->paused ? null : ($this->positionClock)();
        $this->anchorPositionMs = $this->positionMs;
    }

    /**
     * The production anchor clock: nanoseconds since an arbitrary boot epoch
     * ({@see \hrtime()} — monotonic, immune to wall-clock steps).
     *
     * @return \Closure(): int
     */
    private static function productionClock(): \Closure
    {
        return static fn (): int => hrtime(true);
    }

    /**
     * A fresh exit-notice cell: call with an int to record a natural exit (the
     * FIRST code wins — a later respawn's notice, or a second observation of
     * the same death, cannot overwrite the settled one), with nothing to read
     * the recorded code back. The captured variable is the cell: every clone
     * shares the closure, so the notice survives the clone chain.
     *
     * Public so the OWNER of the player can mint the cell and hand the same
     * one to the session [owner item 72, step S-screens-022 fix r1]:
     * {@see \Phlix\Console\App::playAudiobook()} builds the companion first and
     * the session second, so a cell minted privately here could never be the
     * cell the construction site shares. Passing it in is what makes the
     * session's notice cell an App-owned hand-off rather than a per-session
     * secret the fallback in {@see childExitCode()} has to reconstruct.
     *
     * @return \Closure(?int=): ?int
     */
    public static function freshChildExitSeam(): \Closure
    {
        $code = null;

        return static function (?int $exitCode = null) use (&$code): ?int {
            if ($exitCode !== null) {
                $code ??= $exitCode;
            }

            return $code;
        };
    }
}
