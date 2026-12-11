<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\Bytes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Format;

/**
 * Bytes::human is THE console's byte formatter, and from S-admin-20 it is a
 * pure delegation to the estate SSOT, {@see Format::iecBytes()} (sugar-core
 * shipped the helper; the console's lock now carries it — the old
 * "vendor lacks it" finding was a stale vendor mirror).
 *
 * These pins are the DELEGATION-ERA law. Three arms genuinely rotated when
 * the private ladder was replaced by the SSOT, and each rotation is pinned
 * deliberately here (the step body names them: "pin comma/clamp deltas"):
 *
 *  - NEGATIVES no longer clamp to "0 B": the SSOT keeps the sign
 *    (`-7` → "-7 B"), a strictly more truthful render of a corrupt count.
 *  - NO THOUSANDS COMMA: the SSOT renders `1023.9 KiB` where the old
 *    number_format default produced `1,023.9 KiB`.
 *  - ROUND-UP STRADDLES promote: one byte under the next step renders
 *    `1.0 MiB`, never the old `1,024.0 KiB` self-contradiction; the PiB
 *    cap is the ladder top, so the biggest int renders `8192.0 PiB`
 *    comma-free rather than `1,024.0 PiB`-style artefacts.
 *
 * Everything a healthy count of realistic magnitude rendered before
 * (`1.0 KiB`, `11.5 GiB`, `512 B`…) renders identically now — those pins
 * stay in the table and in their screen tests untouched.
 */
final class BytesTest extends TestCase
{
    /**
     * The full new-law table: `Bytes::human($bytes) === $expect`.
     *
     * @return iterable<string, array{int, string}>
     */
    public static function lawProvider(): iterable
    {
        // Sub-KiB raw arm (positive + zero): whole bytes, no decimal.
        yield 'zero' => [0, '0 B'];
        yield 'one byte' => [1, '1 B'];
        yield 'just under a kibibyte' => [1023, '1023 B'];

        // KiB arm and a mid-ladder sample.
        yield 'one kibibyte' => [1024, '1.0 KiB'];
        yield 'one and a half kibibytes' => [1536, '1.5 KiB'];

        // Realistic magnitudes: unchanged from the ladder era.
        yield 'mebibyte' => [1048576, '1.0 MiB'];
        yield 'gibibyte' => [1073741824, '1.0 GiB'];
        yield 'tebibyte' => [1099511627776, '1.0 TiB'];
        yield 'pebibyte' => [1125899906842624, '1.0 PiB'];
        yield 'stats-scale' => [12345678901, '11.5 GiB'];

        // ROTATION (comma law): 1023.9 KiB never carries a thousands comma.
        yield 'no thousands comma' => [1048499, '1023.9 KiB'];

        // ROTATION (straddle law): one byte under the step promotes.
        yield 'straddle promotes to MiB' => [1048575, '1.0 MiB'];

        // ROTATION (cap law): PiB is the top, comma-free beyond 1024.
        yield 'ladder top renders comma-free' => [1152921504606846976, '1024.0 PiB'];
        yield 'biggest int stays PiB' => [PHP_INT_MAX, '8192.0 PiB'];

        // ROTATION (clamp retired): negatives keep the SSOT's sign.
        yield 'negative bytes' => [-7, '-7 B'];
        yield 'negative kibibytes' => [-1536, '-1.5 KiB'];
    }

    #[DataProvider('lawProvider')]
    public function testHumanRendersTheSsotLaw(int $bytes, string $expect): void
    {
        self::assertSame($expect, Bytes::human($bytes), 'law at ' . $bytes);
    }

    /**
     * The delegation identity itself: for every sampled count the console
     * surface returns EXACTLY what the sugar-core SSOT returns. This is what
     * convicts any future re-fork of a private ladder.
     */
    public function testHumanIsByteIdenticalToTheSharedHelper(): void
    {
        foreach (self::lawProvider() as [$bytes]) {
            self::assertSame(
                Format::iecBytes($bytes),
                Bytes::human($bytes),
                'Bytes::human must equal Format::iecBytes at ' . $bytes,
            );
        }
    }
}
