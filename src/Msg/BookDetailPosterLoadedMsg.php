<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/** The BookDetailScreen's hero cover finished rendering to ANSI. */
final readonly class BookDetailPosterLoadedMsg implements Msg
{
    public function __construct(
        public string $marker,
    ) {
    }
}
