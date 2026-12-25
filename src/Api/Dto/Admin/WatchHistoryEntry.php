<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * One row from the admin cross-user watch-history view.
 *
 * Mirrors a row from `GET /api/v1/admin/watch-history`. Tolerant; immutable.
 */
final readonly class WatchHistoryEntry
{
    public function __construct(
        public string $id,
        public string $mediaItemId,
        public string $mediaName,
        public string $mediaType,
        public string $libraryId,
        public string $userId,
        public string $username,
        public string $displayName,
        public string $profileName,
        public string $lastWatchedAt,
        public string $completedAt,
        public float $progressPercent,
        public string $playbackStatus,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: Coerce::str($data['id'] ?? ''),
            mediaItemId: Coerce::str($data['media_item_id'] ?? ''),
            mediaName: Coerce::str($data['media_name'] ?? ''),
            mediaType: Coerce::str($data['media_type'] ?? ''),
            libraryId: Coerce::str($data['library_id'] ?? ''),
            userId: Coerce::str($data['user_id'] ?? ''),
            username: Coerce::str($data['username'] ?? ''),
            displayName: Coerce::str($data['display_name'] ?? ''),
            profileName: Coerce::str($data['profile_name'] ?? ''),
            lastWatchedAt: Coerce::str($data['last_watched_at'] ?? ''),
            completedAt: Coerce::str($data['completed_at'] ?? ''),
            // Clamp the wire percent at the DTO source [console-admin-029]:
            // an out-of-range value (a 120 from a buggy producer) must not
            // reach the admin table, whose bar math turns it into a negative
            // str_repeat() count and a draw-time ValueError.
            progressPercent: max(0.0, min(100.0, Coerce::float($data['progress_percent'] ?? null))),
            playbackStatus: Coerce::str($data['playback_status'] ?? ''),
        );
    }

    /**
     * Decode the watch-history rail's stripped list into entries.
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

    /** Human-readable playback status symbol. */
    public function statusSymbol(): string
    {
        return match ($this->playbackStatus) {
            'completed' => '✓',
            'playing' => '▶',
            'paused' => '⏸',
            default => '○',
        };
    }
}
