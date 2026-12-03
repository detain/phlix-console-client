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
     * SPEC §4 delivery-policy epoch-magnitude bands (finding
     * phlix-console-once-044, step S-console-once-36). A playhead frame's
     * stamp is normalized to milliseconds AT PARSE: a value at or above
     * EPOCH_MS_FLOOR is an epoch-millisecond stamp and is trusted verbatim;
     * a value inside the LW-050 epoch-SECONDS window [EPOCH_SEC_FLOOR,
     * EPOCH_SEC_CEIL) is a seconds-scale stamp (the :8097 server_time shape)
     * and is converted by x1000 at this boundary; any other finite stamp
     * (relative uptimes, junk) is untrusted and lands in the same lane as
     * absent — zero, meaning "no trustworthy as-of instant".
     *
     * Without the conversion a seconds stamp fed into TimeSync's
     * adjusted-position formula as if it were milliseconds reads as 1970 and
     * the adoption seek adds decades of phantom elapsed time (the ~55-year
     * mis-seek this law exists to kill).
     */
    private const EPOCH_MS_FLOOR = 1_000_000_000_000;
    private const EPOCH_SEC_FLOOR = 1_000_000_000;
    private const EPOCH_SEC_CEIL = 4_000_000_000;

    /**
     * @param 'play'|'pause'|'seek' $type
     * @param int $position Position in milliseconds (for seek, this is the target position)
     * @param int $timestamp Server timestamp normalized to milliseconds per
     *        the SPEC §4 bands above; 0 means no trusted stamp was present
     *        and consumers must adopt the position verbatim (no elapsed
     *        interpolation is lawful without a trustworthy as-of instant).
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
            timestamp: self::normalizeTimestamp(Coerce::int($data['timestamp'] ?? $data['server_time'] ?? 0)),
            memberId: Coerce::str($data['member_id'] ?? ''),
        );
    }

    /**
     * Apply the SPEC §4 epoch-magnitude law to one raw wire stamp.
     */
    private static function normalizeTimestamp(int $raw): int
    {
        if ($raw >= self::EPOCH_MS_FLOOR) {
            return $raw;
        }

        if ($raw >= self::EPOCH_SEC_FLOOR && $raw < self::EPOCH_SEC_CEIL) {
            return $raw * 1000;
        }

        return 0;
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
