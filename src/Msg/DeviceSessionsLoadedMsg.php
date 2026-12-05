<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/** The sign-in sessions list arrived. */
final readonly class DeviceSessionsLoadedMsg implements Msg
{
    /**
     * Rows are parsed at the ApiClient::authSessions() boundary into a fixed
     * shape (`{id: string, current: bool, created_at: ?string, last_used_at:
     * ?string, device_type: ?string, device_name: ?string}` — the server's
     * GET /api/v1/auth/sessions contract), so the screen trusts them without
     * per-field guarding.
     *
     * @param list<array<string, mixed>> $sessions
     */
    public function __construct(
        public array $sessions,
    ) {
    }
}
