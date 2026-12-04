<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The server's ui-theme catalogue arrived from GET /api/v1/themes (built-ins
 * included — {@see \Phlix\Console\Ui\Theme::setServerCatalog()} dedupes by id).
 * The Settings picker merges these onto the built-in trio; a failing fetch
 * never emits this message, which is the honest built-in-only degrade.
 * [phlix-console-once-026, S-console-once-19]
 */
final readonly class ThemeCatalogLoadedMsg implements Msg
{
    /** @param list<array{id:string,name:string}> $entries */
    public function __construct(
        public array $entries,
    ) {
    }
}
