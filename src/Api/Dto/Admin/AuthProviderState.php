<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * One registered auth provider from `GET /api/v1/admin/auth-providers`.
 *
 * The {@see \Phlix\Server\Http\Controllers\Admin\AuthProviderController}
 * answers with a BARE `{providers: [...]}` object (no envelope) whose rows
 * carry exactly `{name, enabled, supports_authentication, live}` — there is
 * NO `configured` key on the wire, and this DTO defines none. `name` is
 * sanitized at parse (the {@see Coerce} terminal-ingest law); the three
 * states absorb the server's assorted bool/0|1/"0"|"1" shapes. Immutable.
 */
final readonly class AuthProviderState
{
    public function __construct(
        public string $name,
        public bool $enabled,
        public bool $supportsAuthentication,
        public bool $live,
    ) {
    }

    /**
     * The wire name `live` takes precedence when present; pre-`live` servers
     * emitted only `supports_authentication` (equal value), so the fallback
     * chain is resolved here, at the boundary — the screen reads the one
     * honest state and never re-implements the key-presence archaeology.
     *
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: Coerce::str($data['name'] ?? ''),
            enabled: Coerce::bool($data['enabled'] ?? false),
            supportsAuthentication: Coerce::bool($data['supports_authentication'] ?? false),
            live: Coerce::bool($data['live'] ?? $data['supports_authentication'] ?? false),
        );
    }

    /**
     * Decode the auth-providers closure body's `providers` list.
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
