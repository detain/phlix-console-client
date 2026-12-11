<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use SugarCraft\Core\Util\Format;

/**
 * The house byte formatter: a byte count rendered as a human-readable binary
 * (1024-step) size. [CU-021: review console__uxdesign #9] StatsScreen used to
 * print raw integers for storage Used/Total — the admin screens had already
 * established the readable form, each with its own private copy; this became
 * the public single source. [S-admin-20: PLATE row 11] the ladder itself is
 * now delegated to sugar-core's Format::iecBytes — the estate-wide binary
 * byte formatter — so console and every other sugar-core consumer print one
 * byte string. The delegation replaces the dashboard-verbatim copy here and
 * folds the admin screens' private copies (humanBytes x3, formatSize) onto it.
 */
final class Bytes
{
    /**
     * Humanize a byte count to a KiB/MiB/GiB/… string (binary 1024 steps),
     * one decimal above bytes, rounds promoted to the next unit (1,048,575
     * renders "1.0 MiB"), negatives sign-preserved ("-7 B"), capped at PiB.
     * Thousands separators are NOT used ("1024.0 PiB", never "1,024.0 PiB").
     *
     * The law is sugar-core's Format::iecBytes verbatim — this method is a
     * thin named seam so call sites keep the house vocabulary; see
     * tests/Ui/BytesTest for the pin against the live vendor implementation.
     */
    public static function human(int $bytes): string
    {
        return Format::iecBytes($bytes);
    }
}
