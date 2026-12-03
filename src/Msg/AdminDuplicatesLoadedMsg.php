<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use SugarCraft\Core\Msg;

/** The duplicate groups for a library arrived — the AdminDuplicatesScreen builds its list. */
final readonly class AdminDuplicatesLoadedMsg implements Msg
{
    /**
     * @param string $libraryId The library the groups belong to
     * @param list<DuplicateGroup> $groups Typed rows parsed at the Coerce boundary (S-admin-22c)
     */
    public function __construct(
        public string $libraryId,
        public array $groups,
    ) {
    }
}
