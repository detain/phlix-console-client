<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use SugarCraft\Core\Msg;

/**
 * The duplicate groups for a library arrived — the AdminDuplicatesScreen
 * builds its list.
 *
 * `$seq` is the attempt token [phlix-console-admin-025]: every dispatched
 * fetch carries the screen's fetch generation at issue time, and an arrival
 * whose token is not the live one is a stale refetch (superseded by a
 * post-merge reload) — the screen drops it instead of letting it clear the
 * merge-busy flag or repaint a pre-merge list.
 */
final readonly class AdminDuplicatesLoadedMsg implements Msg
{
    /**
     * @param string $libraryId The library the groups belong to
     * @param list<DuplicateGroup> $groups Typed rows parsed at the Coerce boundary (S-admin-22c)
     * @param int $seq The fetch generation this arrival was issued under
     */
    public function __construct(
        public string $libraryId,
        public array $groups,
        public int $seq = 0,
    ) {
    }
}
