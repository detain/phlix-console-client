<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * The managed-subdomain status, mirroring
 * `GET /api/v1/admin/remote/subdomain/status` → TOP-LEVEL `{claimed:false}` when
 * unclaimed, else `{claimed:true, subdomain, fqdn, certPath, keyPath}` (the
 * {@see \Phlix\Server\Http\Controllers\Admin\AdminHubController} is unenveloped).
 *
 * A `{data:{...}}` wrapper yields the unclaimed default. Immutable.
 */
final readonly class SubdomainStatus
{
    public function __construct(
        public bool $claimed,
        public ?string $subdomain,
        public ?string $fqdn,
        public ?string $certPath,
        public ?string $keyPath,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            claimed: Coerce::bool($data['claimed'] ?? false),
            subdomain: Coerce::nstr($data['subdomain'] ?? null),
            fqdn: Coerce::nstr($data['fqdn'] ?? null),
            certPath: Coerce::nstr($data['certPath'] ?? null),
            keyPath: Coerce::nstr($data['keyPath'] ?? null),
        );
    }

    /** The catalog key for the current state (S-cadmin-006: screens translate). */
    public function stateLabel(): string
    {
        return $this->claimed
            ? 'admin.remote_access.state_claimed'
            : 'admin.remote_access.state_not_claimed';
    }
}
