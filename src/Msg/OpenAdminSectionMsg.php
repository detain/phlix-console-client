<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Route;
use SugarCraft\Core\Msg;

/**
 * Open one admin section from the admin menu — the App pushes the section's
 * screen onto the stack. Carries the destination {@see Route} (e.g.
 * {@see Route::AdminDashboard}); the menu only emits available sections, and
 * the handler re-checks the account's is_admin flag regardless [phlix-console-admin-022]:
 * a forced send from a non-admin (or logged-out) session is refused with a
 * warning toast and no admin screen is mounted.
 */
final readonly class OpenAdminSectionMsg implements Msg
{
    public function __construct(
        public Route $section,
    ) {
    }
}
