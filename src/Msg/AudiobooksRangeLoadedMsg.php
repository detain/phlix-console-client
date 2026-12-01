<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\Audiobook;
use SugarCraft\Core\Msg;

/**
 * A window of audiobooks for the {@see \Phlix\Console\Screen\AudiobooksScreen}
 * list resolved, keyed by ABSOLUTE index. The `/audiobooks` endpoint sends no
 * total, so the message also carries the `$requestedEnd` the window was asked
 * for: when the highest returned index falls short of it the screen knows the
 * library is exhausted at that point. Carries the `$generation` it was
 * requested under so a superseded fetch can be dropped.
 */
final readonly class AudiobooksRangeLoadedMsg implements Msg
{
    /**
     * @param array<int, Audiobook> $audiobooks absolute index → audiobook
     */
    public function __construct(
        public array $audiobooks,
        public int $generation,
        public int $requestedEnd,
    ) {
    }
}
