<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Ui;

use Phlix\Console\Ui\Panel;
use PHPUnit\Framework\TestCase;

/**
 * Pins for the S-admin-29 fold: AdminDashboardScreen and AdminMetricsScreen
 * each carried a private static panel() twin, byte-identical apart from the
 * metrics guard that rendered '' for an empty line list (so body()'s
 * array_filter could drop the section). The fold into Panel::titled keeps the
 * stricter guard; every reachable call site on both screens passes at least
 * one line, so these literals reproduce what both twins rendered.
 */
final class PanelTest extends TestCase
{
    public function testATitledPanelRendersTheHeadingThenIndentedLines(): void
    {
        self::assertSame(
            "  Top Users\n    Ada — 12 plays\n    Bob — 3 plays",
            Panel::titled('Top Users', ['Ada — 12 plays', 'Bob — 3 plays']),
        );
    }

    public function testASingleLinePanelHasNoTrailingNewline(): void
    {
        self::assertSame("  Storage\n    4.2 GiB", Panel::titled('Storage', ['4.2 GiB']));
    }

    public function testAnEmptyLineListRendersNothing(): void
    {
        self::assertSame('', Panel::titled('History', []));
    }
}
