<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto;

use Phlix\Console\Api\Dto\ShuffleResult;
use PHPUnit\Framework\TestCase;

/**
 * [S-screens-44] The shuffle-play success payload became a typed DTO so the
 * screens' ShufflePlayDoneMsg construction cannot fatal on a degraded wire shape;
 * these pins own that totality contract at the parse boundary.
 */
final class ShuffleResultTest extends TestCase
{
    public function testFromArrayMapsTheFullServerShape(): void
    {
        $result = ShuffleResult::fromArray([
            'shuffled_ids' => ['track-1', 'track-3', 'track-2'],
            'mode' => 'shuffle',
        ]);

        self::assertSame(['track-1', 'track-3', 'track-2'], $result->shuffledIds);
        self::assertSame('shuffle', $result->mode);
    }

    public function testFromArrayCarriesSingleModeThrough(): void
    {
        $result = ShuffleResult::fromArray([
            'shuffled_ids' => ['movie-99'],
            'mode' => 'single',
        ]);

        self::assertSame(['movie-99'], $result->shuffledIds);
        self::assertSame('single', $result->mode);
    }

    /**
     * The degraded branch the finding named: an EMPTY object — both keys
     * absent. Reading $data['shuffled_ids']/$data['mode'] raw and feeding the
     * strict (list<string>, string) constructor TypeError-FATALS here; the
     * parse totalises it instead.
     */
    public function testFromArrayTotalisesTheDegradedMissingKeyPayload(): void
    {
        $result = ShuffleResult::fromArray([]);

        self::assertSame([], $result->shuffledIds);
        self::assertSame('shuffle', $result->mode);
    }

    public function testFromArrayDropsOnlyNonStringEntriesFromTheIdList(): void
    {
        $result = ShuffleResult::fromArray([
            'shuffled_ids' => ['a', 7, null, false, ['x'], 'b'],
        ]);

        // Media ids are opaque keys replayed to the server, not display text,
        // so genuine strings pass through verbatim (no sanitising), and every
        // non-string entry is dropped rather than (string)-cast.
        self::assertSame(['a', 'b'], $result->shuffledIds);
    }

    public function testFromArrayCoercesNonArrayPayloadsToTheEmptyList(): void
    {
        foreach (['nope', 42, true, null] as $hostile) {
            $result = ShuffleResult::fromArray(['shuffled_ids' => $hostile]);

            self::assertSame([], $result->shuffledIds, 'non-array shuffled_ids must yield no ids');
        }
    }

    public function testEmptyModeFallsBackToTheShuffleDefault(): void
    {
        // Coerce::str yields '' for absent/non-scalar; the ?: keeps the default.
        self::assertSame('shuffle', ShuffleResult::fromArray(['mode' => ''])->mode);
        self::assertSame('shuffle', ShuffleResult::fromArray(['mode' => ['array']])->mode);
    }

    public function testScalarModeCoercesToItsDisplayString(): void
    {
        // Honest shape statement: a numeric mode is scalar text to Coerce::str,
        // so '7' survives as the mode string — the parse never fatals, it
        // normalises. (The server sends 'shuffle'|'single'; this pins the
        // degraded-scalar arm, not an advertised value.)
        self::assertSame('7', ShuffleResult::fromArray(['mode' => 7])->mode);
    }
}
