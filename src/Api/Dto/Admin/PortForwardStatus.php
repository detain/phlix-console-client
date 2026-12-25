<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * The port-forward status, mirroring
 * `GET /api/v1/admin/remote/portforward/status` → TOP-LEVEL
 * `{enabled, method, externalIp, externalPort, hostname}` (the
 * {@see \Phlix\Server\Http\Controllers\Admin\AdminHubController} is unenveloped).
 *
 * A `{data:{...}}` wrapper yields the disabled default. Immutable.
 */
final readonly class PortForwardStatus
{
    public function __construct(
        public bool $enabled,
        public ?string $method,
        public ?string $externalIp,
        public ?int $externalPort,
        public ?string $hostname,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            enabled: Coerce::bool($data['enabled'] ?? false),
            method: Coerce::nstr($data['method'] ?? null),
            externalIp: Coerce::nstr($data['externalIp'] ?? null),
            externalPort: Coerce::nint($data['externalPort'] ?? null),
            hostname: Coerce::nstr($data['hostname'] ?? null),
        );
    }

    /**
     * The catalog key for the current state (S-cadmin-006: DTOs emit keys,
     * screens translate via Lang::t).
     */
    public function stateLabel(): string
    {
        return $this->enabled
            ? 'admin.remote_access.state_enabled'
            : 'admin.remote_access.state_disabled';
    }
}
