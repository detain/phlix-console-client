<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\MergeResult;
use PHPUnit\Framework\TestCase;

/**
 * Mirror test for the MergeResult DTO (S-cadmin-042, finding console-admin-058):
 * the coercion law pins live here — the rail test only proves the client hands
 * the wire body to this boundary.
 */
final class MergeResultTest extends TestCase
{
    public function testMapsTheFullCounterPair(): void
    {
        $result = MergeResult::fromArray(['moved' => 3, 'deleted' => 2]);

        self::assertSame(3, $result->moved);
        self::assertSame(2, $result->deleted);
    }

    public function testNumericStringCountersCoerceToRealInts(): void
    {
        // The server shapes these as ints or numeric strings depending on the
        // code path; the DTO constructor must never receive a string.
        $result = MergeResult::fromArray(['moved' => '4', 'deleted' => '0']);

        self::assertSame(4, $result->moved);
        self::assertSame(0, $result->deleted);
    }

    public function testAbsentCountersDefaultToZero(): void
    {
        $result = MergeResult::fromArray([]);

        self::assertSame(0, $result->moved);
        self::assertSame(0, $result->deleted);
    }

    public function testHostileShapesDegradeToZeroNotFatal(): void
    {
        // A non-numeric value, a boolean, and a number too large to live in an
        // int all take the 0 default — the Coerce::int() law (an absent answer
        // is honest where a silent wrap would lie).
        $result = MergeResult::fromArray([
            'moved' => ['nested-array'],
            'deleted' => '1e400',
        ]);

        self::assertSame(0, $result->moved);
        self::assertSame(0, $result->deleted);

        $truthy = MergeResult::fromArray(['moved' => true, 'deleted' => false]);

        self::assertSame(0, $truthy->moved, 'booleans are not numeric and take the default');
        self::assertSame(0, $truthy->deleted);
    }
}
