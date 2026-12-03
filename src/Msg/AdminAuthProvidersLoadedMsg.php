<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The auth providers data arrived — the AdminAuthProvidersScreen renders the list.
 *
 * Rows arrive RAW from the server's bare `{providers: [...]}` reply (each is
 * {name, enabled, supports_authentication, live} — there is no 'configured'
 * key on the wire) and are guard-read at every consumption site, so the type
 * is the honest unvalidated passthrough, not a phantom validated shape.
 *
 * @param list<array<string,mixed>> $providers
 */
final readonly class AdminAuthProvidersLoadedMsg implements Msg
{
    /**
     * @param list<array<string,mixed>> $providers
     */
    public function __construct(
        public array $providers,
    ) {
    }
}
