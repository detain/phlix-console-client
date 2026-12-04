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
}
