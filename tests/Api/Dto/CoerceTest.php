<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto;

use Phlix\Console\Api\Dto\CastMember;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\Api\Dto\CrewMember;
use PHPUnit\Framework\TestCase;

final class CoerceTest extends TestCase
{
    // ---- str ----

    public function testStrCoercesScalarToString(): void
    {
        self::assertSame('123', Coerce::str(123));
        self::assertSame('hello', Coerce::str('hello'));
        self::assertSame('1.5', Coerce::str(1.5));
    }

    public function testStrReturnsDefaultForNonScalar(): void
    {
        self::assertSame('default', Coerce::str(null, 'default'));
        self::assertSame('default', Coerce::str([], 'default'));
        self::assertSame('fallback', Coerce::str(new \stdClass(), 'fallback'));
    }

    // ---- nstr ----

    public function testNstrReturnsNullForNull(): void
    {
        self::assertNull(Coerce::nstr(null));
    }

    public function testNstrReturnsNullForEmptyString(): void
    {
        self::assertNull(Coerce::nstr(''));
    }

    public function testNstrReturnsNullForNonScalar(): void
    {
        self::assertNull(Coerce::nstr([]));
        self::assertNull(Coerce::nstr(new \stdClass()));
    }

    public function testNstrCoercesScalarToString(): void
    {
        self::assertSame('123', Coerce::nstr(123));
        self::assertSame('hello', Coerce::nstr('hello'));
    }

    public function testNstrCoercesZeroToString(): void
    {
        // 0 is scalar, (string)0 = '0' which is not empty, so it returns '0'
        self::assertSame('0', Coerce::nstr(0));
    }

    // ---- nint ----

    public function testNintCoercesNumericString(): void
    {
        self::assertSame(123, Coerce::nint('123'));
        self::assertSame(0, Coerce::nint('0'));
        self::assertSame(-5, Coerce::nint('-5'));
    }

    public function testNintCoercesInt(): void
    {
        self::assertSame(42, Coerce::nint(42));
        self::assertSame(0, Coerce::nint(0));
    }

    public function testNintCoercesFloat(): void
    {
        self::assertSame(1, Coerce::nint(1.9));
    }

    public function testNintReturnsNullForNull(): void
    {
        self::assertNull(Coerce::nint(null));
    }

    public function testNintReturnsNullForEmptyString(): void
    {
        self::assertNull(Coerce::nint(''));
    }

    public function testNintReturnsNullForNonNumeric(): void
    {
        self::assertNull(Coerce::nint('abc'));
        self::assertNull(Coerce::nint([]));
        self::assertNull(Coerce::nint(false));
    }

    public function testNintReturnsNullForNonFiniteNumerics(): void
    {
        // is_numeric('1e400') is true, but (int) of the INF it folds to via
        // the cast is 0 on this build — non-finite numerics are absent, not zero.
        self::assertNull(Coerce::nint('1e400'));
        self::assertNull(Coerce::nint(1e400));
        self::assertNull(Coerce::nint(INF));
        self::assertNull(Coerce::nint(-INF));
        self::assertNull(Coerce::nint(NAN));
    }

    public function testNintReturnsNullForOutOfRangeNumerics(): void
    {
        // Finite but beyond the int range: (int) would wrap silently
        // ((int)1e30 is garbage), so they coerce to absent instead.
        self::assertNull(Coerce::nint('1e19'));
        self::assertNull(Coerce::nint(9.3e18));
        self::assertNull(Coerce::nint('-1e30'));
        // json_decode yields float 2^63 for integers past PHP_INT_MAX;
        // casting that wraps to PHP_INT_MIN.
        self::assertNull(Coerce::nint(json_decode('9223372036854775808')));
    }

    public function testNintCoercesBoundaryNumerics(): void
    {
        // The PHP_INT_MAX sentinel still lands exactly.
        self::assertSame(PHP_INT_MAX, Coerce::nint('9223372036854775807'));
        // The largest float below 2^63 is within range and casts without wrap.
        self::assertSame(9223372036854774784, Coerce::nint(9223372036854774784.0));
    }

    public function testNintReturnsNullForHugeJsonIntegers(): void
    {
        // Acceptance pin [S-playback-27]: a 1e30-scale number — whether it
        // arrives as a JSON-decoded float or an exponent string — coerces to
        // absent, never to a PHP_INT_MAX sentinel masquerading as a real
        // position down the cast path.
        self::assertNull(Coerce::nint(json_decode('1e30')));
        self::assertNull(Coerce::nint('1e30'));
    }

    // ---- clamped arithmetic ----

    public function testClampedMulKeepsInRangeProductsIntact(): void
    {
        self::assertSame(50000000, Coerce::clampedMul(5000, 10000));
        self::assertSame(-1000, Coerce::clampedMul(-1, 1000));
        self::assertSame(0, Coerce::clampedMul(PHP_INT_MAX, 0));
    }

    public function testClampedMulSaturatesInsteadOfPromotingToFloat(): void
    {
        self::assertSame(PHP_INT_MAX, Coerce::clampedMul(PHP_INT_MAX, 10000));
        self::assertSame(PHP_INT_MIN, Coerce::clampedMul(PHP_INT_MAX, -2));
        self::assertSame(PHP_INT_MIN, Coerce::clampedMul(PHP_INT_MIN, 2));
        self::assertSame(PHP_INT_MAX, Coerce::clampedMul(PHP_INT_MIN, -3));
    }

    public function testClampedMulSaturatesWithoutThrowingOnPhpIntMinFactor(): void
    {
        // Hostile pin [S-playback-27 r1]: a factor of PHP_INT_MIN used to
        // crash the quotient guard — abs(PHP_INT_MIN) overflows to float and
        // intdiv() TypeErrors on it under strict types, reintroducing the
        // exact crash class this step bans on a nint()-producible int. The
        // path must return a saturated int, direction by the sign of the
        // true product (same rule as the tests above), with no throw.
        self::assertSame(PHP_INT_MIN, Coerce::clampedMul(1, PHP_INT_MIN));   // exact product, in range
        self::assertSame(PHP_INT_MAX, Coerce::clampedMul(-1, PHP_INT_MIN));  // true product 2^63, saturates up
        self::assertSame(PHP_INT_MIN, Coerce::clampedMul(2, PHP_INT_MIN));   // true product -2^64, saturates down
        self::assertSame(PHP_INT_MAX, Coerce::clampedMul(-2, PHP_INT_MIN));  // true product 2^64, saturates up
        self::assertSame(0, Coerce::clampedMul(0, PHP_INT_MIN));             // zero short-circuit stays total
    }

    public function testClampedAddSaturatesInsteadOfPromotingToFloat(): void
    {
        self::assertSame(8, Coerce::clampedAdd(5, 3));
        self::assertSame(-2, Coerce::clampedAdd(-5, 3));
        self::assertSame(PHP_INT_MAX, Coerce::clampedAdd(PHP_INT_MAX, 60000));
        self::assertSame(PHP_INT_MIN, Coerce::clampedAdd(PHP_INT_MIN, -60000));
        self::assertSame(PHP_INT_MAX - 10000, Coerce::clampedAdd(PHP_INT_MAX, -10000));
    }

    // ---- int ----

    public function testIntUsesDefaultWhenNull(): void
    {
        self::assertSame(99, Coerce::int(null, 99));
    }

    public function testIntUsesDefaultWhenEmpty(): void
    {
        self::assertSame(5, Coerce::int('', 5));
    }

    public function testIntUsesDefaultForNonFiniteNumeric(): void
    {
        // Pinned clamp: '1e400' passes is_numeric yet folds to INF — it must
        // take the default, never the platform-dependent (int) overflow.
        self::assertSame(0, Coerce::int('1e400'));
        self::assertSame(7, Coerce::int('1e400', 7));
    }

    public function testIntUsesDefaultForBooleans(): void
    {
        // Doc-truth pin: int() never tolerated true|false (is_numeric excludes
        // bools); callers wanting truthy coercion use bool().
        self::assertSame(0, Coerce::int(true));
        self::assertSame(9, Coerce::int(false, 9));
    }

    // ---- nfloat ----

    public function testNfloatCoercesNumericString(): void
    {
        self::assertSame(1.5, Coerce::nfloat('1.5'));
    }

    public function testNfloatReturnsNullForNull(): void
    {
        self::assertNull(Coerce::nfloat(null));
    }

    public function testNfloatReturnsNullForEmptyString(): void
    {
        self::assertNull(Coerce::nfloat(''));
    }

    public function testNfloatReturnsNullForNonNumeric(): void
    {
        self::assertNull(Coerce::nfloat('abc'));
    }

    public function testNfloatReturnsNullForNonFiniteNumerics(): void
    {
        // Acceptance pin [console-api-003]: is_numeric() is true for the
        // INF/-INF/NAN floats and for exponent strings the cast folds to INF
        // ('1e400'), so without the is_finite gate a hostile server number
        // reaches renderers as a value json_encode rejects and sprintf paints
        // as "INF". Non-finite numerics are absent, not infinite.
        self::assertNull(Coerce::nfloat('1e400'));
        self::assertNull(Coerce::nfloat(1e400));
        self::assertNull(Coerce::nfloat(INF));
        self::assertNull(Coerce::nfloat(-INF));
        self::assertNull(Coerce::nfloat(NAN));
    }

    public function testNfloatCoercesFiniteExtremeNumerics(): void
    {
        // The gate is finiteness, not magnitude: the largest finite float and
        // the smallest stay intact.
        self::assertSame(PHP_FLOAT_MAX, Coerce::nfloat(PHP_FLOAT_MAX));
        self::assertSame(-PHP_FLOAT_MAX, Coerce::nfloat('-1.7976931348623157e308'));
        self::assertSame(5e-324, Coerce::nfloat(5e-324));
    }

    // ---- float ----

    public function testFloatUsesDefaultWhenNull(): void
    {
        self::assertSame(9.9, Coerce::float(null, 9.9));
    }

    public function testFloatUsesDefaultForNonFiniteNumerics(): void
    {
        // Acceptance pin [console-api-003]: the default arm shares the
        // nfloat() gate, so AdminWatchHistoryScreen/AdminDashboardScreen
        // callers of float() cannot receive INF, -INF or NaN.
        self::assertSame(0.0, Coerce::float('1e400'));
        self::assertSame(0.0, Coerce::float(INF));
        self::assertSame(0.0, Coerce::float(-INF));
        self::assertSame(0.0, Coerce::float(NAN));
        self::assertSame(7.5, Coerce::float(NAN, 7.5));
    }

    public function testFloatCoercesFiniteNumericString(): void
    {
        self::assertSame(2.25, Coerce::float('2.25'));
        self::assertSame(3.0, Coerce::float(3));
    }

    // ---- bool ----

    public function testBoolReturnsBoolAsIs(): void
    {
        self::assertTrue(Coerce::bool(true));
        self::assertFalse(Coerce::bool(false));
    }

    public function testBoolCoercesOneAndZero(): void
    {
        self::assertTrue(Coerce::bool(1));
        self::assertFalse(Coerce::bool(0));
        self::assertTrue(Coerce::bool('1'));
        self::assertFalse(Coerce::bool('0'));
    }

    public function testBoolCoercesStringTrue(): void
    {
        self::assertTrue(Coerce::bool('true'));
        self::assertTrue(Coerce::bool('yes'));
    }

    public function testBoolReturnsFalseForOtherStrings(): void
    {
        self::assertFalse(Coerce::bool('false'));
        self::assertFalse(Coerce::bool('no'));
        self::assertFalse(Coerce::bool('maybe'));
    }

    // ---- stringList ----

    public function testStringListFiltersNonScalars(): void
    {
        $result = Coerce::stringList(['a', 'b', null, 'c', [], 'd']);

        self::assertSame(['a', 'b', 'c', 'd'], $result);
    }

    public function testStringListReturnsEmptyArrayForNonArray(): void
    {
        self::assertSame([], Coerce::stringList(null));
        self::assertSame([], Coerce::stringList('abc'));
    }

    public function testStringListWithAllValidStrings(): void
    {
        $result = Coerce::stringList(['foo', 'bar', 'baz']);

        self::assertSame(['foo', 'bar', 'baz'], $result);
    }

    // ---- actorNames ----

    public function testActorNamesWithPlainStrings(): void
    {
        $result = Coerce::actorNames(['Alice', 'Bob', 'Charlie']);

        self::assertSame(['Alice', 'Bob', 'Charlie'], $result);
    }

    public function testActorNamesWithObjects(): void
    {
        $result = Coerce::actorNames([
            ['name' => 'Alice'],
            ['name' => 'Bob'],
        ]);

        self::assertSame(['Alice', 'Bob'], $result);
    }

    public function testActorNamesWithMixedObjects(): void
    {
        $result = Coerce::actorNames([
            'Plain Name',
            ['name' => 'Alice'],
            123, // integers get stringified via nstr
            ['name' => 'Bob', 'role' => 'Lead'],
        ]);

        self::assertSame(['Plain Name', 'Alice', '123', 'Bob'], $result);
    }

    public function testActorNamesReturnsEmptyForNonArray(): void
    {
        self::assertSame([], Coerce::actorNames(null));
        self::assertSame([], Coerce::actorNames('abc'));
    }

    // ---- castList ----

    public function testCastListWithValidCast(): void
    {
        $result = Coerce::castList([
            ['name' => 'Alice', 'role' => 'Lead', 'profile_url' => 'https://example.com/alice'],
            ['name' => 'Bob', 'role' => 'Support', 'profile_url' => null],
        ]);

        self::assertCount(2, $result);
        self::assertInstanceOf(CastMember::class, $result[0]);
        self::assertSame('Alice', $result[0]->name);
        self::assertSame('Lead', $result[0]->role);
        self::assertSame('https://example.com/alice', $result[0]->profileUrl);
        self::assertSame('Bob', $result[1]->name);
    }

    public function testCastListReturnsNullForEmptyArray(): void
    {
        self::assertNull(Coerce::castList([]));
    }

    public function testCastListReturnsNullForNonArray(): void
    {
        self::assertNull(Coerce::castList(null));
    }

    public function testCastListSkipsItemsWithoutName(): void
    {
        $result = Coerce::castList([
            ['name' => 'Alice'],
            ['role' => 'No name'],
            ['name' => 'Bob', 'role' => 'Lead'],
        ]);

        self::assertCount(2, $result);
    }

    // ---- crewList ----

    public function testCrewListWithValidCrew(): void
    {
        $result = Coerce::crewList([
            ['name' => 'Director', 'job' => 'Director', 'profile_url' => 'https://example.com/dir'],
            ['name' => 'Writer', 'job' => 'Screenplay'],
        ]);

        self::assertCount(2, $result);
        self::assertInstanceOf(CrewMember::class, $result[0]);
        self::assertSame('Director', $result[0]->name);
        self::assertSame('Director', $result[0]->job);
        self::assertSame('Writer', $result[1]->name);
        self::assertSame('Screenplay', $result[1]->job);
    }

    public function testCrewListReturnsNullForEmptyArray(): void
    {
        self::assertNull(Coerce::crewList([]));
    }

    public function testCrewListReturnsNullForNonArray(): void
    {
        self::assertNull(Coerce::crewList(null));
    }

    public function testCrewListSkipsItemsWithoutName(): void
    {
        $result = Coerce::crewList([
            ['name' => 'Director'],
            ['job' => 'No name'],
        ]);

        self::assertCount(1, $result);
    }

    // ---- map ----

    public function testMapReturnsArrayAsIs(): void
    {
        $input = ['key' => 'value', 'num' => 42];
        $result = Coerce::map($input);

        self::assertSame($input, $result);
    }

    public function testMapReturnsEmptyArrayForNonArray(): void
    {
        self::assertSame([], Coerce::map(null));
        self::assertSame([], Coerce::map('string'));
        self::assertSame([], Coerce::map(123));
    }

    // ---- sanitizedTree ----

    public function testSanitizedTreeNeutralisesNestedControlBytes(): void
    {
        // Terminal-injection boundary at every depth: each string leaf is
        // run through str(), so 7-bit CSI, raw 8-bit C1, stray C0/DEL bytes
        // and CR line endings all come out inert.
        $result = Coerce::sanitizedTree([
            'title' => "Be\x1b[31mauty\x00\x7fend",
            'deep' => ['k' => ["a\x9b2Jb", "c\x07d", "line1\r\nline2"]],
        ]);

        self::assertSame([
            'title' => 'Beautyend',
            'deep' => ['k' => ['ab', 'cd', "line1\nline2"]],
        ], $result);
    }

    public function testSanitizedTreePassesNonStringLeavesThroughUntouched(): void
    {
        // The walker sanitises strings and touches nothing else: INF leaves
        // survive as floats — the non-finite gate is nfloat()/float()'s
        // job, and type-preserving pass-through is this walker's contract
        // (the settings editor round-trips the shape without type drift).
        $result = Coerce::sanitizedTree([
            'rate' => INF,
            'down' => -INF,
            'n' => 42,
            'b' => true,
            'z' => null,
            'e' => '1e400',
        ]);

        self::assertSame(INF, $result['rate']);
        self::assertSame(-INF, $result['down']);
        self::assertSame(42, $result['n']);
        self::assertTrue($result['b']);
        self::assertNull($result['z']);
        // a numeric-looking STRING stays a sanitized string, never coerced
        self::assertSame('1e400', $result['e']);
    }

    public function testSanitizedTreeSanitisesStringKeysAndKeepsNonStringKeys(): void
    {
        // String keys pass str() like leaves; int keys stay ints so a list
        // still encodes as a JSON array and the round-trip keeps key types.
        $result = Coerce::sanitizedTree([
            7 => "x\x00y",
            "\x1b[0mkey" => 'v',
            'ok' => ['plain'],
        ]);

        self::assertSame([7 => 'xy', 'key' => 'v', 'ok' => ['plain']], $result);
        self::assertSame([7, 'key', 'ok'], array_keys($result));
    }

    public function testSanitizedTreePassesNonArrayValuesThrough(): void
    {
        self::assertSame('ab', Coerce::sanitizedTree("a\x00b"));
        self::assertSame(5, Coerce::sanitizedTree(5));
        self::assertNull(Coerce::sanitizedTree(null));
        self::assertSame([], Coerce::sanitizedTree([]));
    }

    // ---- sanitizedMap ----

    public function testSanitizedMapSanitisesWireRowLeafByLeaf(): void
    {
        // map() + sanitizedTree() in one step: an OSC hyperlink smuggled
        // into a title, a stray STX, and a nested tag string all come out
        // inert while the int leaf keeps its type.
        $result = Coerce::sanitizedMap([
            'name' => "R\x02ob\x1b]8;;http://evil\x07",
            'size' => 10,
            'tags' => ["dr\x1ba"],
        ]);

        self::assertSame(['name' => 'Rob', 'size' => 10, 'tags' => ['dra']], $result);
    }

    public function testSanitizedMapReturnsEmptyArrayForEmptyRow(): void
    {
        self::assertSame([], Coerce::sanitizedMap([]));
    }
}
