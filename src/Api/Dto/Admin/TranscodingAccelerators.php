<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * The hardware-accelerator introspection result from
 * `GET /api/v1/admin/transcoding/accelerators`. UNLIKE the server-settings
 * endpoints, the transcoding controller returns its payload at the TOP LEVEL
 * with NO `{success, data}` envelope (admin envelopes are per-controller), so
 * the fields are read straight from `$body`.
 *
 * The wire's `auto_detected` flag is deliberately NOT parsed: no consumer
 * reads it (AdminTranscodingScreen renders accelerators, FFmpeg version and
 * preferred accelerator only) and the api-dto-coercion rule forbids dead
 * DTO fields.
 *
 * Immutable.
 */
final readonly class TranscodingAccelerators
{
    /**
     * @param list<AcceleratorInfo> $accelerators
     */
    public function __construct(
        public array $accelerators,
        public string $ffmpegVersion,
        public ?string $preferredAccelerator,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            accelerators: AcceleratorInfo::listFromArray($data['accelerators'] ?? null),
            ffmpegVersion: Coerce::str($data['ffmpeg_version'] ?? null, 'unknown'),
            preferredAccelerator: Coerce::nstr($data['preferred_accelerator'] ?? null),
        );
    }
}
