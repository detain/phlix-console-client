<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\Format;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Format is the console number family [finding console-admin-055]: the
 * adaptive-decimal count ladder and the millisecond duration ladder that
 * AdminMetricsScreen used to carry as private twins. The estate SSOT
 * (\SugarCraft\Core\Util\Format) has no millis arm and no rate ladder, so
 * these two ladders live here as the one shared home — the seam Bytes.php
 * set up for the byte shape.
 *
 * These pins are the MOVE-ERA law: every value reproduces what the private
 * formatters rendered, byte-for-byte, so the metrics screen tests
 * (AdminMetricsScreenTest's '19ms' / '12ms' rows) keep their exact strings.
 * The straddle edges are pinned deliberately — they are the ladder's real
 * behaviour, not a bug the move introduced.
 */
final class FormatTest extends TestCase
{
    /**
     * The count ladder: `Format::number($value) === $expect`.
     *
     * @return iterable<string, array{float, string}>
     */
    public static function numberLawProvider(): iterable
    {
        // Below 1: two decimals.
        yield 'zero' => [0.0, '0.00'];
        yield 'half' => [0.5, '0.50'];
        yield 'error-rate' => [0.04, '0.04'];

        // 1 to 999.9: one decimal.
        yield 'one' => [1.0, '1.0'];
        yield 'p50-ish rate' => [18.75, '18.8'];
        yield 'below the step' => [999.9, '999.9'];

        // 1000 and above: whole, thousands separators.
        yield 'the step' => [1000.0, '1,000'];
        yield 'requests per sec' => [1234.5, '1,235'];
        yield 'six figures' => [1234567.0, '1,234,567'];
    }

    /**
     * The millis ladder: `Format::ms($value) === $expect`.
     *
     * @return iterable<string, array{float, string}>
     */
    public static function msLawProvider(): iterable
    {
        // Below a second: whole millis (number_format rounds half up).
        yield 'zero' => [0.0, '0ms'];
        yield 'whole millis' => [12.0, '12ms'];
        yield 'fractional rounds' => [18.75, '19ms'];

        // STRADDLE (pinned, not fixed): 999.5 rounds to a thousand and the
        // separator rides along — the legacy ladder rendered '1,000ms' here
        // and the move keeps that byte-for-byte.
        yield 'straddle keeps millis arm' => [999.5, '1,000ms'];

        // A full second and above: seconds with one decimal.
        yield 'one second' => [1000.0, '1.0s'];
        yield 'a second and a half' => [1500.0, '1.5s'];
        yield 'seconds keep the comma' => [123456.0, '123.5s'];
    }

    #[DataProvider('numberLawProvider')]
    public function testNumberRendersTheCountLadder(float $value, string $expect): void
    {
        self::assertSame($expect, Format::number($value), 'count law at ' . $value);
    }

    #[DataProvider('msLawProvider')]
    public function testMsRendersTheDurationLadder(float $value, string $expect): void
    {
        self::assertSame($expect, Format::ms($value), 'millis law at ' . $value);
    }
}
