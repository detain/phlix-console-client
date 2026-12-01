<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

/**
 * One entry of `playback_info.media_sources[]` — the source rows
 * `GET /api/v1/media/{id}/playback` (WebPortalRouter::getPlaybackInfo())
 * emits as `{id, container, path, direct_play}`. Immutable.
 *
 * S-api-23 (finding phlix-console-api-040): the rows used to cross
 * {@see PlaybackInfo} as raw `Coerce::map()` arrays, so any future renderer
 * would have inherited unsanitized server strings (a hostile `path` or
 * `container` could paint terminal control sequences into the frame). Every
 * string leaf now passes {@see Coerce::str()} — the sanitizer IS the boundary
 * (the {@see StreamAudioTrack} pattern) — non-scalar leaves fall back to the
 * absent string, and keys outside this closed shape are dropped.
 */
final readonly class MediaSource
{
    public function __construct(
        public string $id,
        public string $container,
        /** Server-side source path — display-sanitized, never raw server text. */
        public string $path,
        /** The SV-3.3 direct-play verdict for this source. */
        public bool $directPlay,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: Coerce::str($data['id'] ?? ''),
            container: Coerce::str($data['container'] ?? ''),
            path: Coerce::str($data['path'] ?? ''),
            directPlay: Coerce::bool($data['direct_play'] ?? false),
        );
    }

    /**
     * Decode a `media_sources` field into a list of sources; non-array rows
     * (null, bools, strings) are dropped the way the track lists drop them.
     *
     * @return list<self>
     */
    public static function listFromArray(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $row) {
            if (is_array($row)) {
                $out[] = self::fromArray($row);
            }
        }

        return $out;
    }
}
