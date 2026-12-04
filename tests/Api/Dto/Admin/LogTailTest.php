<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\LogTail;
use PHPUnit\Framework\TestCase;

final class LogTailTest extends TestCase
{
    public function testMapsASingleFileTail(): void
    {
        $tail = LogTail::fromArray([
            'file' => 'app.log',
            'lines' => ['line one', 'line two'],
            'truncated' => true,
        ]);

        self::assertSame('app.log', $tail->file);
        self::assertSame([], $tail->files);
        self::assertSame(['line one', 'line two'], $tail->lines);
        self::assertTrue($tail->truncated);
    }

    public function testMapsAnAllTail(): void
    {
        $tail = LogTail::fromArray([
            'files' => ['app.log', 'error.log'],
            'lines' => ['app.log   hello', 'error.log boom'],
            'truncated' => false,
        ]);

        self::assertNull($tail->file);
        self::assertSame(['app.log', 'error.log'], $tail->files);
        self::assertSame(['app.log   hello', 'error.log boom'], $tail->lines);
        self::assertFalse($tail->truncated);
    }

    public function testCoercesTruncatedTruthyEncodings(): void
    {
        self::assertTrue(LogTail::fromArray(['truncated' => 1])->truncated);
        self::assertTrue(LogTail::fromArray(['truncated' => 'true'])->truncated);
        self::assertFalse(LogTail::fromArray(['truncated' => 0])->truncated);
    }

    public function testSkipsNonStringLineEntries(): void
    {
        $tail = LogTail::fromArray(['lines' => ['ok', 42, null, ['nested'], 'also ok']]);

        self::assertSame(['ok', '42', 'also ok'], $tail->lines);
    }

    public function testToleratesMissingKeys(): void
    {
        $tail = LogTail::fromArray([]);

        self::assertNull($tail->file);
        self::assertSame([], $tail->files);
        self::assertSame([], $tail->lines);
        self::assertFalse($tail->truncated);
    }

    /**
     * [S-admin-13, finding 019] Composite wire path: every value that arrives
     * through fromArray() is display-safe — C0 (except TAB/LF) and DEL never
     * leave the DTO, CR endings arrive as LF. Coerce::stringList sanitises
     * first, so on this path the belt's bytes are already gone; the assertion
     * that actually carries teeth against the belt regex itself lives in
     * {@see testTheScrubBeltStripsEveryPinnedByteClass} below (r1 review:
     * a payload cannot pierce Coerce with a belt-class byte intact, so the
     * belt is pinned directly — narrowing its class must redden a pin).
     */
    public function testFromArrayStripsControlBytesAndFoldsCarriageReturns(): void
    {
        $tail = LogTail::fromArray([
            'files' => ["we\x01ird\x7f.log"],
            'lines' => ["al\x07ert\x08 bell\x0bvt\x0cff\x1besc keep\ttab", "cr\r\nlf"],
        ]);

        self::assertSame(['weird.log'], $tail->files);
        self::assertSame(["alert bellvtffesc keep\ttab", "cr\nlf"], $tail->lines);
        foreach ($tail->lines as $line) {
            self::assertSame(0, preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $line), 'belt leaves only TAB/LF');
        }
    }

    /**
     * [S-admin-13 fix1, review r1 MAJOR] The belt regex itself, byte-class by
     * byte-class. LogTail::fromArray Coerces first, so no wire payload can
     * reach {@see LogTail::scrub()} with a belt-class byte alive — pinning the
     * belt only through fromArray would leave it untested (a \x00-\x08
     * narrowing that lets BEL through stayed green). Reflection pins the
     * private static directly: every stripped class is convicted one byte at a
     * time (NUL..BS incl \x07/\x08, VT, FF, SO..US incl ESC, DEL), whitespace
     * structure (TAB/LF) is preserved, and CR endings fold to LF.
     */
    public function testTheScrubBeltStripsEveryPinnedByteClass(): void
    {
        $scrub = new \ReflectionMethod(LogTail::class, 'scrub');

        /** @var list<int> $classes every byte the belt class claims to strip */
        $classes = array_merge(range(0x00, 0x08), [0x0B, 0x0C], range(0x0E, 0x1F), [0x7F]);
        foreach ($classes as $byte) {
            $line = 'a' . chr($byte) . 'b';
            self::assertSame('ab', $scrub->invoke(null, $line), sprintf('belt strips 0x%02X', $byte));
        }

        // The belt's named exceptions: TAB and LF are line structure, not noise.
        self::assertSame("keep\ttab", $scrub->invoke(null, "keep\ttab"));
        self::assertSame("two\nlines", $scrub->invoke(null, "two\nlines"));

        // Carriage endings fold to LF before the strip (a CR piercing Coerce as
        // a raw control still cannot survive the belt's fold).
        self::assertSame("x\ny", $scrub->invoke(null, "x\r\ny"));
        self::assertSame("x\ny", $scrub->invoke(null, "x\ry"));
    }

    /**
     * [S-admin-13b, r1 INFO decision row] The belt widened over the C1 class:
     * U+0080-U+009F reaches the belt as the UTF-8 pair \xc2\x80-\xc2\x9f (CSI
     * \xc2\x9b is the cursor-move introducer, decoded and honored on any UTF-8
     * mode terminal) or, in a broken/legacy context, as a raw 0x80-0x9F byte.
     * Both forms are convicted; a pair embedded in an otherwise-invalid run
     * still cannot survive. The preservation half of the bargain: well-formed
     * multibyte text whose continuation bytes legally sit inside the 80-9F
     * window (€ = E2 82 AC, 𝄞 = F0 9D 84 9E) must pass byte-identical — a
     * belt that strips those is the mangling it exists to prevent.
     */
    public function testTheScrubBeltStripsC1AndPreservesWellFormedMultibyte(): void
    {
        $scrub = new \ReflectionMethod(LogTail::class, 'scrub');

        foreach (range(0x80, 0x9F) as $cp) {
            $pair = "\xc2" . chr($cp);
            self::assertSame('ab', $scrub->invoke(null, 'a' . $pair . 'b'), sprintf('belt strips U+%04X', $cp));
        }

        // Raw stray C1 bytes (the subject cannot decode as UTF-8 anyway) are
        // the same cursor-move family on an 8-bit terminal — stripped too.
        self::assertSame('ab', $scrub->invoke(null, "a\x9bb"), 'belt strips raw 0x9B');
        self::assertSame('xy', $scrub->invoke(null, "x\x9by"));

        // Preservation: every byte of a well-formed character stays, including
        // continuation bytes inside the 0x80-0x9F window.
        $glyphs = ['À', 'ß', '€', 'あ', '你', '🎉', '𝄞'];
        foreach ($glyphs as $glyph) {
            $hex = bin2hex($glyph);
            self::assertSame($glyph, $scrub->invoke(null, $glyph), sprintf('belt preserves %s intact', $hex));
        }
        $text = 'Ünïcödé—€あ你𝄞🎉 ok';
        self::assertSame($text, $scrub->invoke(null, $text));

        // A pair inside an otherwise broken sequence still loses its C1.
        self::assertStringNotContainsString("\xc2\x9b", $scrub->invoke(null, "x\xe4\xc2\x9by"));
    }

    /**
     * [S-admin-13b fix1, review r1 MAJOR] The shelter is Unicode-exact, not
     * shape-loose: overlong C1 encodings are never well-formed, so they are
     * never shelterable — E0 82 9B / F0 80 82 9B (non-canonical U+009B = CSI)
     * and E0 80 9F lose their 80-9F bytes to the raw class, keeping only
     * harmless lead residue. Surrogate halves (ED A0 80) and out-of-range F4
     * leads collapse the same way — collateral of the identical fix: the
     * belt's stated C1 class, documented honestly. The boundary glyphs of the
     * exact ranges must still pass byte-identical: a tightening that widened
     * over restriction would corrupt real text, so these convictions pin both
     * directions. The under-shelter mutation law: reverting to the r1
     * shape-loose shelter reddens exactly this test (verified, see commit
     * body).
     */
    public function testTheScrubBeltShelterRefusesOverlongSurrogateAndOutOfRangeForms(): void
    {
        $scrub = new \ReflectionMethod(LogTail::class, 'scrub');

        // Overlong C1 (the reviewer's executed bypass class): the dangerous
        // continuation bytes are convicted; the inert lead byte is residue.
        self::assertSame("a\xe0b", $scrub->invoke(null, "a\xe0\x82\x9bb"), 'overlong 3-byte U+009B: 82/9B die');
        self::assertSame("a\xe0b", $scrub->invoke(null, "a\xe0\x80\x9fb"), 'overlong 3-byte U+009F: 80/9F die');
        self::assertSame("a\xf0b", $scrub->invoke(null, "a\xf0\x80\x82\x9bb"), 'overlong 4-byte U+009B: 80/82/9B die');

        // Surrogate form (ED A0 80) is not well-formed either: the 80 falls,
        // ED/A0 are inert residue — never a C1 carrier, documented.
        self::assertSame("\xed\xa0", $scrub->invoke(null, "\xed\xa0\x80"));

        // Out-of-range 4-byte lead (above U+10FFFF) collapses to the F4 lead.
        self::assertSame("\xf4", $scrub->invoke(null, "\xf4\x90\x80\x80"));

        // Both directions of the exact ranges at their well-formed boundaries:
        // every one of these is legal UTF-8 and must pass byte-identical.
        $boundary = [
            "\xdf\xbf",         // U+07FF: top of the 2-byte space
            "\xe0\xa0\x80",     // U+0800: E0's lowest legal second byte
            "\xed\x9f\xbf",     // U+D7FF: ED's highest legal second byte
            "\xee\x80\x80",     // U+E000: just above the surrogate gap
            "\xef\xbf\xbf",     // U+FFFF: top of the 3-byte space
            "\xf0\x90\x80\x80", // U+10000: F0's lowest legal second byte
            "\xf4\x8f\xbf\xbf", // U+10FFFF: the last legal codepoint
        ];
        foreach ($boundary as $glyph) {
            $hex = bin2hex($glyph);
            self::assertSame($glyph, $scrub->invoke(null, $glyph), sprintf('belt preserves %s intact', $hex));
        }
    }
}
