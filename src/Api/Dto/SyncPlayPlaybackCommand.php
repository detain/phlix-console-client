<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

/**
 * A playback command received from the SyncPlay WebSocket.
 *
 * @readonly
 */
final readonly class SyncPlayPlaybackCommand
{
    /**
     * @param 'play'|'pause'|'seek' $type
     * @param int $position Position in milliseconds (for seek, this is the target position)
     * @param int $timestamp Server timestamp in milliseconds
     * @param string $memberId Server-stamped sender id (SPEC §9 item 3); empty
     *        when the frame carries none. This is the §9.1 echo discriminator:
     *        SyncPlayService drops an inbound command whose id equals this
     *        connection's adopted identity. Sanitized at parse like every
     *        other server string entering service state (C22/M-CONSOLE-33
     *        ingest law), which also keeps the comparison symmetric with the
     *        adopted your_id's stored (sanitized) form.
     */
    public function __construct(
        public string $type,
        public int $position,
        public int $timestamp,
        public string $memberId = '',
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $type = Coerce::str($data['type'] ?? '', 'play');

        return new self(
            type: $type === 'pause' ? 'pause' : ($type === 'seek' ? 'seek' : 'play'),
            position: Coerce::int($data['position'] ?? $data['to_position'] ?? 0),
            timestamp: Coerce::int($data['timestamp'] ?? $data['server_time'] ?? 0),
            memberId: Coerce::str($data['member_id'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'position' => $this->position,
            'timestamp' => $this->timestamp,
            'member_id' => $this->memberId,
        ];
    }
}
