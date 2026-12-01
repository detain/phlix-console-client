<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto;

use Phlix\Console\Api\Dto\Marker;
use Phlix\Console\Api\Dto\MediaSource;
use Phlix\Console\Api\Dto\PlaybackInfo;
use Phlix\Console\Api\Dto\StreamAudioTrack;
use PHPUnit\Framework\TestCase;

final class PlaybackInfoTest extends TestCase
{
    public function testFromArrayMapsAllFields(): void
    {
        $info = PlaybackInfo::fromArray([
            'id' => 'playback-1',
            'name' => 'Sintel',
            'type' => 'movie',
            'media_sources' => [
                ['id' => 'src1', 'container' => 'mkv', 'path' => '/media/sintel.mkv', 'direct_play' => true],
            ],
            'markers' => [
                'skip_intro_start' => 10,
                'skip_intro_end' => 60,
                'skip_outro_start' => null,
                'skip_outro_end' => null,
            ],
            'audio_tracks' => [
                ['id' => 'a1', 'codec' => 'aac', 'bitrate' => 128000, 'channels' => 2, 'language' => 'eng'],
            ],
        ]);

        self::assertSame('playback-1', $info->id);
        self::assertSame('Sintel', $info->name);
        self::assertSame('movie', $info->type);

        self::assertContainsOnlyInstancesOf(MediaSource::class, $info->mediaSources);
        self::assertCount(1, $info->mediaSources);
        self::assertSame('src1', $info->mediaSources[0]->id);
        self::assertSame('mkv', $info->mediaSources[0]->container);
        self::assertSame('/media/sintel.mkv', $info->mediaSources[0]->path);
        self::assertTrue($info->mediaSources[0]->directPlay);

        self::assertInstanceOf(Marker::class, $info->introSkip);
        self::assertSame(10.0, $info->introSkip->start);
        self::assertSame(60.0, $info->introSkip->end);
        self::assertNull($info->outroSkip, 'a null-bound window is absent, not a zero-length one');

        self::assertCount(1, $info->audioTracks);
        self::assertContainsOnlyInstancesOf(StreamAudioTrack::class, $info->audioTracks);
        self::assertSame([], $info->subtitleTracks);
    }

    public function testFromArrayDefaults(): void
    {
        $info = PlaybackInfo::fromArray([]);

        self::assertSame('', $info->id);
        self::assertSame('', $info->name);
        self::assertSame('', $info->type);
        self::assertSame([], $info->mediaSources);
        self::assertNull($info->introSkip);
        self::assertNull($info->outroSkip);
        self::assertSame([], $info->audioTracks);
        self::assertSame([], $info->subtitleTracks);
    }

    public function testFromArrayFiltersNonArrayMediaSources(): void
    {
        $info = PlaybackInfo::fromArray([
            'id' => 'p1',
            'media_sources' => [
                null,
                false,
                ['id' => 'src1'],
                'not-an-array',
            ],
        ]);

        self::assertCount(1, $info->mediaSources);
        self::assertSame('src1', $info->mediaSources[0]->id);
    }

    public function testHostileMediaSourceLeavesAreSanitizedAtIngest(): void
    {
        // S-api-23 pin (finding phlix-console-api-040): hostile string and null
        // leaves inside a media_sources row cannot survive past the DTO. Every
        // string crosses Coerce::str() (Sanitize::untrustedForDisplay — CSI/OSC
        // stripped with their payloads, NUL/DEL removed), non-scalar leaves
        // fall back to the absent string, and keys outside the closed shape
        // (evil_extra) are dropped by construction.
        $info = PlaybackInfo::fromArray([
            'media_sources' => [
                [
                    'id' => "\x1b[31mEvil\x1b[0m",
                    'container' => "\x1b]0;stolen\x07mkv",
                    'path' => "/media/\x1b[2Jsecret.mkv\x00\x7f",
                    'direct_play' => 'true',
                    'evil_extra' => "\x1b[2J",
                ],
                ['id' => 42, 'container' => ['nested'], 'path' => null],
            ],
        ]);

        self::assertCount(2, $info->mediaSources);

        self::assertSame('Evil', $info->mediaSources[0]->id);
        self::assertSame('mkv', $info->mediaSources[0]->container, 'the OSC payload is swallowed with the sequence');
        self::assertSame('/media/secret.mkv', $info->mediaSources[0]->path);
        self::assertTrue($info->mediaSources[0]->directPlay, '"true" is a truthy encoding');

        self::assertSame('42', $info->mediaSources[1]->id);
        self::assertSame('', $info->mediaSources[1]->container, 'a nested non-scalar is the absent string');
        self::assertSame('', $info->mediaSources[1]->path, 'a null leaf is the absent string');
        self::assertFalse($info->mediaSources[1]->directPlay, 'an absent direct_play is not direct-playable');
    }

    public function testSkipWindowsRequireNumericBounds(): void
    {
        $info = PlaybackInfo::fromArray([
            'markers' => [
                'skip_intro_start' => '15',
                'skip_intro_end' => 30,
                'skip_outro_start' => "\x1b[1m90\x1b[0m",
                'skip_outro_end' => 120,
            ],
        ]);

        self::assertSame(15.0, $info->introSkip?->start, 'numeric strings coerce like every other wire number');
        self::assertSame(30.0, $info->introSkip?->end);
        self::assertNull($info->outroSkip, 'control-tainted non-numeric seconds mean NO window, not a zero one');
    }

    public function testNestedMarkerMapsAreNotTheWireShape(): void
    {
        // The raw-map era tolerated ['intro' => [...]]; the typed law reads
        // only the flat SkipButtonSpec keys the server actually emits, so a
        // nested map must not fabricate a window.
        $info = PlaybackInfo::fromArray([
            'markers' => ['intro' => ['start' => 10, 'end' => 60]],
        ]);

        self::assertNull($info->introSkip);
        self::assertNull($info->outroSkip);
    }
}
