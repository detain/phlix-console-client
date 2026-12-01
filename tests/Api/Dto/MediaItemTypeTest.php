<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto;

use Phlix\Console\Api\Dto\MediaItemType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ValueError;

/**
 * Pins for the MediaItemType enum [api-037].
 *
 * The enum is the console's only vocabulary for the server's 13-member
 * `media_items.type` ENUM (migrations 001 + 011 + 034). There is no
 * fromArray factory here, so the hostile-member law of api-010/api-011
 * lands as the backed-enum boundary instead: every unknown wire string must
 * fail LOUD through from() (ValueError) and null-quiet through
 * tryFrom() — never resolve to a wrong case, never throw a TypeError. The
 * case set and the library-type subset are pinned by value and order so a
 * silent widening (console shipping a type the server rejects) or a rename
 * reddens here first.
 */
final class MediaItemTypeTest extends TestCase
{
    /** The exact server ENUM, in migration order. */
    private const SERVER_VALUES = [
        'movie', 'series', 'season', 'episode', 'track', 'music', 'album',
        'artist', 'video', 'audio', 'book', 'photo', 'audiobook',
    ];

    public function testTheCaseSetMatchesTheServerEnum(): void
    {
        $values = array_map(
            static fn (MediaItemType $case): string => $case->value,
            MediaItemType::cases(),
        );

        self::assertSame(self::SERVER_VALUES, $values, 'media_items.type is 13 members [api-037]');
    }

    public function testFromAndTryFromResolveEveryWireString(): void
    {
        foreach (MediaItemType::cases() as $case) {
            self::assertSame($case, MediaItemType::from($case->value));
            self::assertSame($case, MediaItemType::tryFrom($case->value));
        }
    }

    #[DataProvider('hostileValues')]
    public function testFromRejectsHostileValuesWithAValueError(string $value): void
    {
        $this->expectException(ValueError::class);

        MediaItemType::from($value);
    }

    #[DataProvider('hostileValues')]
    public function testTryFromReturnsNullForHostileValuesAndNeverThrows(string $value): void
    {
        self::assertNull(MediaItemType::tryFrom($value));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function hostileValues(): array
    {
        return [
            'empty' => [''],
            'wrong case' => ['MOVIE'],
            'mixed case' => ['Movie'],
            'unknown type' => ['musicvideo'],
            'trailing space' => ['movie '],
            'leading space' => [' movie'],
            'null literal' => ['null'],
            'structured junk' => ['{"type":"movie"}'],
            'numeric string' => ['42'],
        ];
    }

    public function testValidLibraryTypesIsThePinnedSubset(): void
    {
        self::assertSame(
            ['movie', 'series', 'music', 'audiobook', 'photo', 'book', 'video'],
            MediaItemType::validLibraryTypes(),
            'libraries.type admits exactly these seven [api-037]',
        );
    }

    public function testIsValidLibraryTypeAgreesWithTheSubsetForEveryCase(): void
    {
        $libraryCount = 0;

        foreach (MediaItemType::cases() as $case) {
            $inSubset = in_array($case->value, MediaItemType::validLibraryTypes(), true);

            self::assertSame($inSubset, $case->isValidLibraryType(), $case->value);
            $libraryCount += $inSubset ? 1 : 0;
        }

        self::assertSame(7, $libraryCount, 'seven of the thirteen cases are library-creatable');
    }
}
