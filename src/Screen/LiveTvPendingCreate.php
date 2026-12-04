<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\Admin\GuideProgram;

/**
 * A create-from-guide-program action that has been armed and is awaiting an
 * inline (y/n) confirmation carried by the {@see AdminLiveTvScreen}'s
 * {@see \Phlix\Console\Ui\ConfirmGate} [review phlix-console-admin-024].
 * Immutable payload: kind + program.
 *
 * `record` schedules a one-off recording of the selected program; `series`
 * creates a series-recording rule from the program's `series_id` (only ever armed
 * when that id is non-blank). Both schedule DVR work, so they confirm first.
 * The prompt sentence lives in AdminLiveTvScreen::armCreate().
 */
final readonly class LiveTvPendingCreate
{
    public const RECORD = 'record';
    public const SERIES = 'series';

    public function __construct(
        public string $kind,
        public GuideProgram $program,
    ) {
    }
}
