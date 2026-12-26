<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Audio;

use Phlix\Console\Api\Dto\Album;
use Phlix\Console\Api\Dto\Track;
use Phlix\Console\Ui\Clock;
use SugarCraft\Video\AudioPlayer;

/**
 * The App's active MUSIC session — the one track currently playing, owned by the
 * {@see \Phlix\Console\App} (not the {@see \Phlix\Console\Screen\AlbumScreen}) so
 * playback persists as the user navigates. One implementation of
 * {@see NowPlayingSession}; the audiobook twin is {@see AudiobookSession}.
 * Rendered by the persistent {@see \Phlix\Console\Ui\NowPlayingBar} on the bottom
 * row of every screen.
 *
 * Immutable, clone-mutate (like a screen): every view-state transition
 * (pause/resume, a position tick, an epoch bump) returns a copy; a new track is
 * a FRESH session the App builds after stopping the old player (never a
 * mid-flight player swap on a live clone). Only {@see teardown()} mutates `$this`
 * in place — it stops the underlying {@see AudioPlayer} subprocess (idempotent).
 *
 * The {@see $epoch} is the playback heartbeat generation: it is bumped on every
 * (re)start of the heartbeat (new track / resume / auto-advance) so a
 * {@see \Phlix\Console\Msg\NowPlayingTickMsg} armed by a superseded chain is
 * dropped as stale — guarding against two heartbeats running at once. The App
 * owns the epoch arithmetic; this object just carries the current value.
 *
 * The playhead is pinned to real time [review console__playback 070]:
 * {@see ticked()} measures hrtime deltas since the session's last monotonic
 * anchor (re-captured on every position/pause/epoch change) instead of counting
 * a nominal +1 per synthetic tick — a stalled event loop catches the position
 * UP, it never drifts the displayed time behind the audio it represents. The
 * clock is a constructor seam ({@see $positionClock}) so tests drive it directly.
 */
final class MusicSession implements NowPlayingSession
{
    /** Nanoseconds per second, the unit the monotonic anchor clock is read in. */
    public const NS_PER_SECOND = 1_000_000_000;

    private bool $tornDown = false;

    /**
     * Monotonic playhead anchor [review console__playback 070]: the position
     * held when {@see $anchorNs} was read (null anchor while paused — a pause
     * gap must never count towards the playhead), re-captured by
     * {@see reanchor()} whenever position, pause state, or epoch changes.
     */
    private ?int $anchorNs = null;

    private int $anchorPositionSecs = 0;

    /**
     * The clock this session measures against: production reads
     * {@see \hrtime()}, tests inject their own monotonic counter. Assigned once
     * in the constructor, so it is effectively immutable across clones.
     */
    private \Closure $positionClock;

    /**
     * The {@see $album} is the only stable collaborator (readonly); the rest is
     * mutable view-state copied via clone-mutate (mirroring a screen, where
     * `$selected`/`$paused`/`$position`/`$audioEpoch` are non-readonly). PHP forbids
     * reassigning a readonly property even on a clone, so the mutated fields cannot
     * be readonly — the immutability is enforced by only ever exposing copies.
     *
     * @param \Closure(): int|null $positionClock nanosecond monotonic clock seam (tests),
     *                                           default the production hrtime
     */
    public function __construct(
        private AudioPlayer $player,
        private readonly Album $album,
        private int $trackIndex,
        private bool $paused,
        private int $positionSecs,
        private int $epoch,
        ?\Closure $positionClock = null,
    ) {
        $this->positionClock = $positionClock ?? self::productionClock();
        $this->reanchor();
    }

    /**
     * The real factory: a sugar-video {@see AudioPlayer} over the resolved stream
     * URL (it spawns ffplay/mpv on start(), or silently no-ops if neither is
     * installed). Lives here — the neutral audio home — rather than on a screen,
     * since the App now owns the music audio. The App's audiobook session is
     * built through this same factory, so the SSRF transport pin below covers
     * music AND audiobooks.
     *
     * SSRF transport pin [console-playback-005, S-playback-005]: every URL the
     * App hands this factory has already passed the media-authority gate
     * ({@see \Phlix\Console\Screen\ResolvesUrls::resolveMediaUrl()} — a foreign
     * host resolves to '' and never reaches a play arm), so an http(s) URL at
     * this site is by law server-bound. It still opens with the vendor's
     * `$hostRestricted` pin (`-max_redirects 0` on ffplay/mpv): the gate
     * validates the URL STRING — the first hop only — and the default
     * transport follows redirects, so a listed server answering
     * `302 → http://169.254.169.254/…` would otherwise ride audio out of the
     * allowlist. A local path has no transport to pin and keeps the default.
     *
     * @return \Closure(string $url, ?int $startMs=): AudioPlayer
     */
    public static function productionAudioFactory(): \Closure
    {
        return static fn (string $url, ?int $startMs = null): AudioPlayer => new AudioPlayer(
            $url,
            $startMs,
            hostRestricted: preg_match('#^https?://#i', $url) === 1,
        );
    }

    // ---- accessors -----------------------------------------------------

    public function player(): AudioPlayer
    {
        return $this->player;
    }

    public function album(): Album
    {
        return $this->album;
    }

    public function trackIndex(): int
    {
        return $this->trackIndex;
    }

    public function paused(): bool
    {
        return $this->paused;
    }

    public function positionSecs(): int
    {
        return $this->positionSecs;
    }

    public function epoch(): int
    {
        return $this->epoch;
    }

    /** The track currently playing, or null when the index has fallen out of range. */
    public function track(): ?Track
    {
        return $this->album->tracks[$this->trackIndex] ?? null;
    }

    /** The now-playing title — the track's title (empty when the track is gone). */
    public function title(): string
    {
        return $this->track()->title ?? '';
    }

    /**
     * The now-playing subtitle — the album name, plus the artist (`Album · Artist`)
     * when the album carries one.
     */
    public function subtitle(): string
    {
        $artist = $this->album->artist;
        if ($artist !== null && $artist !== '') {
            return $this->album->name . ' · ' . $artist;
        }

        return $this->album->name;
    }

    /** The current track's duration in seconds, or null when unknown. */
    public function durationSecs(): ?int
    {
        return $this->track()?->durationSecs;
    }

    public function positionLabel(): string
    {
        return self::clock($this->positionSecs);
    }

    public function durationLabel(): string
    {
        $duration = $this->durationSecs();

        return $duration !== null ? self::clock($duration) : '—';
    }

    /** True once the elapsed position reaches the current track's known duration. */
    public function endReached(): bool
    {
        $duration = $this->durationSecs();

        return $duration !== null && $this->positionSecs >= $duration;
    }

    // ---- clone-mutate --------------------------------------------------

    public function withPaused(bool $paused): static
    {
        $next = clone $this;
        $next->paused = $paused;
        $next->reanchor();

        return $next;
    }

    public function withPositionSecs(int $positionSecs): static
    {
        $next = clone $this;
        $next->positionSecs = $positionSecs;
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

    /**
     * Advance one heartbeat: the floor is +1 nominal second (a healthy 1 Hz
     * chain lands exactly there), but the anchor wins when the loop lagged —
     * the position is at least `anchorPositionSecs + elapsed-seconds-since-
     * (re)anchor`, so a stalled loop never moves the playhead 1:1 with ticks
     * [review console__playback 070]. A paused chain carries no anchor and
     * advances by the floor alone (the App never ticks a paused session).
     */
    public function ticked(): static
    {
        $floor = $this->positionSecs + 1;
        if ($this->anchorNs === null) {
            return $this->withPositionSecs($floor);
        }

        $elapsed = intdiv(($this->positionClock)() - $this->anchorNs, self::NS_PER_SECOND);

        return $this->withPositionSecs(max($floor, $this->anchorPositionSecs + $elapsed));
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

    /** Seconds → "m:ss" (or "h:mm:ss" past an hour). */
    private static function clock(int $seconds): string
    {
        return Clock::format($seconds);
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
        $this->anchorPositionSecs = $this->positionSecs;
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
}
