<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\I18n\Lang;

/**
 * The five tabbed sections of {@see AdminLiveTvScreen}, in display (tab) order.
 * The backing string value keys the screen's per-section loading / error /
 * selection maps; {@see label()} is the tab-bar caption.
 */
enum LiveTvSection: string
{
    case Tuners = 'tuners';
    case Channels = 'channels';
    case Guide = 'guide';
    case Recordings = 'recordings';
    case Rules = 'rules';

    /** The human tab-bar caption. */
    public function label(): string
    {
        return match ($this) {
            self::Tuners => Lang::t('livetv.section_tuners'),
            self::Channels => Lang::t('livetv.section_channels'),
            self::Guide => Lang::t('livetv.section_guide'),
            self::Recordings => Lang::t('livetv.section_recordings'),
            self::Rules => Lang::t('livetv.section_series_rules'),
        };
    }
}
