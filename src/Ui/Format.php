<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

/**
 * The house number family: the adaptive-decimal count ladder and the
 * millisecond duration ladder, one shared home [finding console-admin-055].
 *
 * Both ladders were private twins inside AdminMetricsScreen. The estate-wide
 * sugar-core \SugarCraft\Core\Util\Format carries the byte and whole-duration
 * shapes (iecBytes, duration) but has no millis arm and no rate ladder, so
 * the metrics formatters join the console-side shared family here — the same
 * seam Bytes.php set up when it folded the screens' private byte copies onto
 * one source. Screens call this class instead of re-forking a private twin.
 *
 * Both ladders are pinned byte-for-byte in tests/Ui/FormatTest.php; the
 * screen renders that motivated the move (AdminMetricsScreenTest latency and
 * rate rows) keep their exact strings.
 */
final class Format
{
    private function __construct()
    {
    }

    /**
     * Adaptive-decimal count: 1000 and above render whole with thousands
     * separators ("1,235"), 1 to 999.9 take one decimal ("18.8"), below 1
     * takes two ("0.50"). The rate ladder AdminMetricsScreen printed before
     * it moved here verbatim.
     */
    public static function number(float $value): string
    {
        if ($value >= 1000) {
            return number_format($value, 0);
        }
        if ($value >= 1) {
            return number_format($value, 1);
        }

        return number_format($value, 2);
    }

    /**
     * Millisecond duration: a full second and above render in seconds with
     * one decimal ("1.5s"), below a second render whole millis ("19ms").
     * The library gap this arm fills [console-admin-055].
     */
    public static function ms(float $value): string
    {
        if ($value >= 1000) {
            return number_format($value / 1000, 1) . 's';
        }

        return number_format($value, 0) . 'ms';
    }
}
