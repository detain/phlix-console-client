<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Open a library's full grid — the App pushes the screen the kind selects
 * onto the stack.
 *
 * The discriminator word converges on `$kind` [S-msg-007] (was `$type`) and
 * is enum-backed: {@see LibraryKind} totals the server's libraries.type
 * ENUM plus the client-side Unknown case, so an unknown type takes the
 * App's explicit logged arm instead of a silent poster-grid fallthrough.
 */
final readonly class OpenLibraryMsg implements Msg
{
    public function __construct(
        public string $libraryId,
        public string $name,
        public LibraryKind $kind = LibraryKind::Unknown,
        public int $itemCount = 0,
    ) {
    }
}
