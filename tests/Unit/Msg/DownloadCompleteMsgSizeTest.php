<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Msg;

use Phlix\Console\Msg\DownloadCompleteMsg;
use Phlix\Console\Ui\Bytes;
use PHPUnit\Framework\TestCase;

/**
 * Boundary pins for DownloadCompleteMsg::sizeFormatted() [S-msg-17c].
 *
 * Closes the explicit sub-item of the phlix-console-msg-014 roster — the
 * download-complete message had a behavioral toast test but its size string
 * was never exercised: sizeFormatted() now delegates to Bytes::human() after
 * S-msg-16 retired the message's private copy of a ladder that mixed
 * 1024-stepped values with decimal SI names. Since S-admin-20 the ladder law
 * itself lives in sugar-core's Format::iecBytes (Bytes::human is the thin
 * house seam), so these pins walk the delegated chain end to end and convict
 * any future re-fork into a console-private ladder.
 */
final class DownloadCompleteMsgSizeTest extends TestCase
{
    /**
     * The byte arm renders the raw integer with a plain " B" suffix — and a
     * negative keeps its sign ("-7 B", the iecBytes law): a corrupt negative
     * is rendered honestly rather than silently clamped into a fake zero.
     */
    public function testByteArmPrintsRawIntegersAndKeepsTheNegativeSign(): void
    {
        self::assertSame('0 B', self::formatted(0));
        self::assertSame('-7 B', self::formatted(-7));
        self::assertSame('1 B', self::formatted(1));
        self::assertSame('900 B', self::formatted(900));
        self::assertSame('1023 B', self::formatted(1023));
    }

    /**
     * Exactly one step up crosses into the first binary unit, and one
     * halfway sample proves the single-decimal rounding arm.
     */
    public function testKibibyteStepArm(): void
    {
        self::assertSame('1.0 KiB', self::formatted(1024));
        self::assertSame('1.5 KiB', self::formatted(1536));
        self::assertSame('2.0 KiB', self::formatted(2048));
    }

    /**
     * One byte short of the next step rounds to "1024.0" in the lower unit,
     * and the iecBytes law promotes that round-straddle to the next step:
     * 1,048,575 renders as "1.0 MiB" (never the old "1,024.0 KiB" with the
     * thousands comma) — the promotion keeps every rendered mantissa below
     * four digits.
     */
    public function testRoundingStraddlePromotesToTheNextUnit(): void
    {
        self::assertSame('1.0 MiB', self::formatted(1048575));
        self::assertSame('1.0 MiB', self::formatted(1048576));
    }

    /**
     * The full ladder tops and the final unit cap: the walk stops at PiB,
     * so 2^60 renders as "1024.0 PiB" rather than inventing an EiB name —
     * and the no-separator law keeps it bare, never "1,024.0 PiB".
     */
    public function testLadderTopsAndUnitCap(): void
    {
        self::assertSame('1.0 GiB', self::formatted(1073741824));
        self::assertSame('1.0 TiB', self::formatted(1099511627776));
        self::assertSame('1.0 PiB', self::formatted(1125899906842624));
        self::assertSame('1024.0 PiB', self::formatted(1152921504606846976));
    }

    /**
     * The delegation law itself: for every sampled size the message's
     * formatted string is exactly Bytes::human() of the same value. This is
     * what convicts any future re-fork into a message-private ladder (the
     * retired S-msg-16 shape mislabelled binary steps as decimal SI).
     */
    public function testSizeFormattedDelegatesToBytesHumanForEverySample(): void
    {
        foreach (self::SAMPLES as $bytes) {
            self::assertSame(
                Bytes::human($bytes),
                self::formatted($bytes),
                'sizeFormatted() must equal Bytes::human() at ' . $bytes
            );
        }
    }

    /** Every size sampled by the pins above. */
    private const SAMPLES = [
        0,
        -7,
        1,
        900,
        1023,
        1024,
        1536,
        2048,
        1048575,
        1048576,
        1073741824,
        1099511627776,
        1125899906842624,
        1152921504606846976,
    ];

    private static function formatted(int $bytes): string
    {
        return (new DownloadCompleteMsg('m1', '/tmp/m1.mkv', 'm1.mkv', $bytes))->sizeFormatted();
    }
}
