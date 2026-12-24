<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

/**
 * A music artist, mirroring the client-relevant subset of the server's
 * `/music/artists` shape `{name, image_url, album_count, track_count,
 * albums_truncated, albums:[…]}`.
 *
 * Artists are name-keyed (no client-visible integer PK). Immutable.
 * `image_url`/`albums_truncated` are deliberately NOT modelled [console-api-026]:
 * the grep census found zero readers in src/, bin/ or tests/, and a dead
 * server-sourced field is dead attack surface — re-add them WITH a reader and
 * a render-boundary pin when the UI learns to use them.
 */
final readonly class MusicArtist
{
    /**
     * @param list<string> $albums Embedded album titles (capped by the server)
     */
    public function __construct(
        public string $name,
        public int $albumCount,
        public int $trackCount,
        public array $albums,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: Coerce::str($data['name'] ?? ''),
            albumCount: Coerce::int($data['album_count'] ?? 0),
            trackCount: Coerce::int($data['track_count'] ?? 0),
            albums: Coerce::stringList($data['albums'] ?? null),
        );
    }
}
