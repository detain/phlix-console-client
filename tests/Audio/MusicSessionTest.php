<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Audio;

use Phlix\Console\Api\Dto\Album;
use Phlix\Console\Audio\MusicSession;
use Phlix\Console\Tests\Video\FakeAudioPlayer;
use PHPUnit\Framework\TestCase;
use SugarCraft\Video\AudioPlayer;

final class MusicSessionTest extends TestCase
{
    private function album(?string $artist = 'The Beatles'): Album
    {
        return Album::fromArray([
            'name' => 'Abbey Road',
            'artist' => $artist,
            'year' => 1969,
            'track_count' => 2,
            'tracks' => [
                ['id' => 't1', 'metadata' => ['title' => 'Come Together', 'track_number' => 1, 'duration_secs' => 259]],
                ['id' => 't2', 'metadata' => ['title' => 'Something', 'track_number' => 2, 'duration_secs' => 182]],
            ],
        ]);
    }

    private function session(?Album $album = null, int $index = 0, bool $paused = false, int $position = 0, int $epoch = 1): MusicSession
    {
        return new MusicSession(new FakeAudioPlayer('u'), $album ?? $this->album(), $index, $paused, $position, $epoch);
    }

    // ---- accessors -----------------------------------------------------

    public function testAccessorsReflectTheConstructorArguments(): void
    {
        $player = new FakeAudioPlayer('u');
        $album = $this->album();
        $np = new MusicSession($player, $album, 1, true, 42, 7);

        self::assertSame($player, $np->player());
        self::assertSame($album, $np->album());
        self::assertSame(1, $np->trackIndex());
        self::assertTrue($np->paused());
        self::assertSame(42, $np->positionSecs());
        self::assertSame(7, $np->epoch());
    }

    public function testTrackTitleSubtitleAndDurationComeFromTheCurrentTrack(): void
    {
        $np = $this->session(index: 1);

        self::assertSame('Something', $np->track()?->title);
        self::assertSame('Something', $np->title());
        self::assertSame('Abbey Road · The Beatles', $np->subtitle());
        self::assertSame(182, $np->durationSecs());
    }

    public function testSubtitleOmitsAMissingArtist(): void
    {
        $np = $this->session($this->album(artist: null));

        self::assertSame('Abbey Road', $np->subtitle(), 'no " · artist" when the album has no artist');
    }

    public function testAnOutOfRangeIndexYieldsAnEmptyTitleAndNullDuration(): void
    {
        $np = $this->session(index: 9);

        self::assertNull($np->track());
        self::assertSame('', $np->title());
        self::assertNull($np->durationSecs());
        // The subtitle still reflects the album (it does not depend on the track).
        self::assertSame('Abbey Road · The Beatles', $np->subtitle());
    }

    // ---- interface: labels / ticked / endReached -----------------------

    public function testPositionAndDurationLabelsFormatAsClocks(): void
    {
        $np = $this->session(index: 0, position: 83); // 1:23 of a 4:19 track

        self::assertSame('1:23', $np->positionLabel());
        self::assertSame('4:19', $np->durationLabel());
    }

    public function testDurationLabelIsADashWhenUnknown(): void
    {
        $album = Album::fromArray([
            'name' => 'Live',
            'tracks' => [['id' => 't1', 'metadata' => ['title' => 'Jam']]], // no duration
        ]);
        $np = $this->session($album, index: 0, position: 5);

        self::assertSame('0:05', $np->positionLabel());
        self::assertSame('—', $np->durationLabel(), 'an unknown duration renders as a dash');
    }

    public function testHourLongPositionsUseHmmss(): void
    {
        $album = Album::fromArray([
            'name' => 'Long',
            'tracks' => [['id' => 't1', 'metadata' => ['title' => 'Epic', 'duration_secs' => 7200]]],
        ]);
        $np = $this->session($album, index: 0, position: 3661); // 1:01:01

        self::assertSame('1:01:01', $np->positionLabel());
        self::assertSame('2:00:00', $np->durationLabel());
    }

    public function testTickedAdvancesThePositionByOneSecond(): void
    {
        $np = $this->session(position: 4);
        $ticked = $np->ticked();

        self::assertNotSame($np, $ticked);
        self::assertSame(4, $np->positionSecs(), 'the original is unchanged');
        self::assertSame(5, $ticked->positionSecs());
    }

    public function testEndReachedOnceThePositionMeetsTheDuration(): void
    {
        // Track 1 is a 182s song.
        self::assertFalse($this->session(index: 1, position: 181)->endReached());
        self::assertTrue($this->session(index: 1, position: 182)->endReached());
        self::assertTrue($this->session(index: 1, position: 200)->endReached());
    }

    public function testEndReachedIsFalseForAnUnknownDuration(): void
    {
        $album = Album::fromArray([
            'name' => 'Live',
            'tracks' => [['id' => 't1', 'metadata' => ['title' => 'Jam']]], // no duration
        ]);

        self::assertFalse($this->session($album, index: 0, position: 99_999)->endReached(), 'no duration → never ends');
    }

    // ---- scripted clock: pause/resume arithmetic -----------------------

    /**
     * A monotonic nanosecond clock the test drives by hand: every read returns
     * the instant last set through the returned setter, so a pause gap can be
     * made exactly as long as the assertion needs [review console-playback-031].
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

    public function testAPauseGapIsExcludedFromTheResumedPosition(): void
    {
        [$clock, $at] = self::scriptedClock();
        $np = new MusicSession(new FakeAudioPlayer('u'), $this->album(), 0, false, 30, 1, $clock);

        $at(10 * MusicSession::NS_PER_SECOND);
        $paused = $np->withPaused(true);

        $at(610 * MusicSession::NS_PER_SECOND); // ten minutes of wall time pass while paused
        self::assertSame(
            31,
            $paused->ticked()->positionSecs(),
            'a paused chain carries no anchor: the gap advances it by the +1 floor alone',
        );

        $resumed = $paused->withPaused(false);
        self::assertSame(30, $resumed->positionSecs(), 'the resume itself moves nothing');

        $at(615 * MusicSession::NS_PER_SECOND);
        self::assertSame(
            35,
            $resumed->ticked()->positionSecs(),
            'only the five seconds lived after the resume count — the 600 s pause gap is excluded',
        );
    }

    public function testTheResumeReBaseIsExactToTheInstantTheResumeHappenedAt(): void
    {
        $second = MusicSession::NS_PER_SECOND;
        [$clock, $at] = self::scriptedClock(500 * $second);
        $np = new MusicSession(new FakeAudioPlayer('u'), $this->album(), 0, true, 42, 1, $clock);

        $resumed = $np->withPaused(false); // the anchor is re-captured here, at t = 500 s

        $at(501 * $second - 1);
        self::assertSame(
            43,
            $resumed->ticked()->positionSecs(),
            'one nanosecond short of a full second since the re-base is still the +1 floor',
        );

        $at(501 * $second);
        self::assertSame(43, $resumed->ticked()->positionSecs(), 'the exact one-second boundary counts one second');

        $at(530 * $second);
        self::assertSame(
            72,
            $resumed->ticked()->positionSecs(),
            'the position is 42 plus the time lived since the resume instant — no drift from the pre-pause anchor',
        );
    }

    // ---- clone-mutate --------------------------------------------------

    public function testWithPausedIsImmutable(): void
    {
        $np = $this->session(paused: false);
        $paused = $np->withPaused(true);

        self::assertNotSame($np, $paused);
        self::assertFalse($np->paused(), 'the original is unchanged');
        self::assertTrue($paused->paused());
    }

    public function testWithPositionSecsIsImmutable(): void
    {
        $np = $this->session(position: 0);
        $advanced = $np->withPositionSecs(5);

        self::assertNotSame($np, $advanced);
        self::assertSame(0, $np->positionSecs());
        self::assertSame(5, $advanced->positionSecs());
    }

    public function testWithEpochIsImmutable(): void
    {
        $np = $this->session(epoch: 1);
        $bumped = $np->withEpoch(2);

        self::assertNotSame($np, $bumped);
        self::assertSame(1, $np->epoch());
        self::assertSame(2, $bumped->epoch());
    }

    // ---- teardown ------------------------------------------------------

    public function testTeardownStopsThePlayer(): void
    {
        $player = new FakeAudioPlayer('u');
        $np = new MusicSession($player, $this->album(), 0, false, 0, 1);

        $np->teardown();

        self::assertSame(1, $player->stopCalls);
    }

    public function testTeardownIsIdempotent(): void
    {
        $player = new FakeAudioPlayer('u');
        $np = new MusicSession($player, $this->album(), 0, false, 0, 1);

        $np->teardown();
        $np->teardown(); // must not double-stop or throw

        self::assertSame(1, $player->stopCalls);
    }

    public function testProductionAudioFactoryBuildsAnAudioPlayer(): void
    {
        $factory = MusicSession::productionAudioFactory();

        $player = $factory('https://srv/s/t1', null);

        self::assertInstanceOf(AudioPlayer::class, $player);
    }

    /**
     * SSRF transport pin [console-playback-005, S-playback-005]: the App's
     * music AND audiobook arms both build through this factory, and every URL
     * they hand it has already passed resolveMediaUrl()'s server-authority
     * gate — so an http(s) URL here is server-bound by law and must open with
     * the vendor's hostRestricted pin (`-max_redirects 0` on ffplay/mpv), or a
     * listed server's 302 rides audio out of the allowlist. Load-bearing: drop
     * the arg in productionAudioFactory() and the restricted arms redden.
     */
    public function testProductionAudioFactoryPinsTheSsrfTransportOnHttpSources(): void
    {
        $read = static fn (AudioPlayer $p): bool => (new \ReflectionProperty(AudioPlayer::class, 'hostRestricted'))->getValue($p);
        $factory = MusicSession::productionAudioFactory();

        self::assertTrue(
            $read($factory('https://srv/s/t1', null)),
            'an https track URL must open host-restricted',
        );
        self::assertTrue(
            $read($factory('http://srv/s/t2', 1000)),
            'an http track URL (a local-LAN server) is a network source too',
        );

        // A local path has no transport to pin: the vendor default stays off.
        self::assertFalse(
            $read($factory('/tmp/clip.mp3', null)),
            'a scheme-less local source must not be pinned',
        );
    }
}
