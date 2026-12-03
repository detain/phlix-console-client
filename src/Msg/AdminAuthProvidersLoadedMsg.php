<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\Admin\AuthProviderState;
use SugarCraft\Core\Msg;

/**
 * The auth providers data arrived — the AdminAuthProvidersScreen renders the list.
 *
 * Rows arrive parsed: each is an {@see AuthProviderState} (terminal-sanitize
 * law applied; the legacy `supports_authentication` fallback for `live`
 * resolved) at the rail — there is no 'configured' key on the wire.
 *
 * @param list<AuthProviderState> $providers
 */
final readonly class AdminAuthProvidersLoadedMsg implements Msg
{
    /**
     * @param list<AuthProviderState> $providers
     */
    public function __construct(
        public array $providers,
    ) {
    }
}
