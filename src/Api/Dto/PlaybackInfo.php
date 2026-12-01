<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

/**
 * Playback info for an item, mirroring `GET /api/v1/media/{id}/playback`'s
 * `playback_info` object (sources + skip markers + audio tracks + subtitle
 * tracks). Immutable.
 *
 * S413: `subtitle_tracks[]` (same `StreamTrackShaper::subtitleTracks()` wire
 * shape as audio's twin) is now parsed into {@see StreamSubtitleTrack} here —
 * before S413 this DTO parsed `audio_tracks` only and silently dropped the
 * server's subtitle rows at the boundary, which is why PlayerScreen's subtitle
 * menu could never open.
 *
 * S-api-23 (finding phlix-console-api-040): sources and markers are typed.
 * `media_sources[]` rows are parsed into {@see MediaSource}, and the `markers`
 * map — the server's `SkipButtonSpec::toArray()` flat shape (`skip_intro_start`
 * /`skip_intro_end`, `skip_outro_start`/`skip_outro_end`, nullable seconds) —
 * into two {@see Marker} skip windows, reusing the same value type
 * {@see PlaybackMarkers} models for the distinct `/playback-info` route. A
 * window is present only when BOTH bounds are numeric (a half window is no
 * window, fail-closed), and every leaf crosses Coerce (sanitize-on-strings) at
 * ingest — the DTO boundary is the sanitizer, so no unsanitized server string
 * survives for a future renderer to paint into the frame.
 *
 * NOTE: the pre-flight ABR ladder preview (`quality_ladder`) is NOT part of
 * this shape — it is served by the DISTINCT `GET /api/v1/media/{id}/playback-info`
 * route (see {@see \Phlix\Console\Api\Dto\Rendition}), which this DTO does not
 * model. The console's quality picker is driven entirely by a real transcode
 * job's `variants[]` (see {@see \Phlix\Console\Screen\PlayerScreen}), so no
 * pre-flight-ladder field is carried here.
 */
final readonly class PlaybackInfo
{
    /**
     * @param list<MediaSource>         $mediaSources
     * @param list<StreamAudioTrack>    $audioTracks
     * @param list<StreamSubtitleTrack> $subtitleTracks
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $type,
        public array $mediaSources,
        public ?Marker $introSkip,
        public ?Marker $outroSkip,
        public array $audioTracks = [],
        public array $subtitleTracks = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $markers = Coerce::map($data['markers'] ?? null);

        return new self(
            id: Coerce::str($data['id'] ?? ''),
            name: Coerce::str($data['name'] ?? ''),
            type: Coerce::str($data['type'] ?? ''),
            mediaSources: MediaSource::listFromArray($data['media_sources'] ?? null),
            introSkip: self::skipWindow($markers, 'skip_intro'),
            outroSkip: self::skipWindow($markers, 'skip_outro'),
            audioTracks: StreamAudioTrack::listFromArray($data['audio_tracks'] ?? null),
            subtitleTracks: StreamSubtitleTrack::listFromArray($data['subtitle_tracks'] ?? null),
        );
    }

    /**
     * One `skip_<kind>_start`/`skip_<kind>_end` pair from the flat
     * SkipButtonSpec map, or null when either bound is absent or non-numeric.
     *
     * @param array<string,mixed> $markers
     */
    private static function skipWindow(array $markers, string $kind): ?Marker
    {
        $start = Coerce::nfloat($markers[$kind . '_start'] ?? null);
        $end = Coerce::nfloat($markers[$kind . '_end'] ?? null);

        if ($start === null || $end === null) {
            return null;
        }

        return new Marker($start, $end);
    }
}
