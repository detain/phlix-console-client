<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto;

use Phlix\Console\Api\Dto\RecentlyWatchedItem;
use PHPUnit\Framework\TestCase;

/**
 * console-api-025 [S-api-021]: RecentlyWatchedItem must strict-decode
 * metadata_json and sanitize the metadata subtree at ingest.
 *
 * Before the cure the DTO ran json_decode without JSON_THROW_ON_ERROR (a
 * malformed payload arrived as a silent null-shaped DTO) and kept the
 * decoded/inline subtree verbatim, bypassing the sanitizedTree/sanitizedMap
 * ingest law the rest of the kernel enforces (C22 "neutralize at ingest").
 * The hostile vectors below mirror {@see \Phlix\Console\Tests\Api\ServerTextControlInjectionTest}
 * so the family law is pinned by one shared truth.
 */
final class RecentlyWatchedItemTest extends TestCase
{
    /** ESC/CSI/OSC + BEL + DEL + NUL run, as it survives a JSON round trip. */
    private const HOSTILE = "\x1b[31mRed\x1b[0m";

    /**
     * Minimal well-formed row; every test overrides the metadata arms.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function row(array $extra = []): array
    {
        return $extra + [
            'id' => 'ps-1',
            'media_item_id' => 'm1',
            'name' => 'Some Show',
            'type' => 'episode',
            'position_ticks' => 1000,
            'duration_ticks' => 4000,
            'playback_status' => 'stopped',
            'progress_percent' => 25.0,
            'updated_at' => '2026-12-01T00:00:00Z',
        ];
    }

    public function testMalformedMetadataJsonRejectsInsteadOfNullShaping(): void
    {
        $this->expectException(\JsonException::class);

        RecentlyWatchedItem::fromArray(self::row(['metadata_json' => '{"broken":']));
    }

    public function testTruncatedNestedMetadataJsonRejects(): void
    {
        $this->expectException(\JsonException::class);

        RecentlyWatchedItem::fromArray(self::row(['metadata_json' => '{"a":{"b":1}']));
    }

    public function testScalarJsonDecodesFoldToEmptyMapNotSilentNull(): void
    {
        // Explicit decision (r1 info 3): a well-formed JSON scalar under an
        // object-shaped field is present-but-non-object — Coerce::map folds
        // it to [] rather than the old silent is_array swallow to null.
        $item = RecentlyWatchedItem::fromArray(self::row(['metadata_json' => '123']));

        self::assertSame([], $item->metadata);
    }

    public function testControlByteLeavesInDecodedMetadataArriveSanitized(): void
    {
        $json = (string) json_encode([
            'label' => self::HOSTILE,
            "map\x07key" => "trail\x7f",
            'count' => 7,
            'flag' => true,
        ]);

        $item = RecentlyWatchedItem::fromArray(self::row(['metadata_json' => $json]));

        self::assertSame(
            ['label' => 'Red', 'mapkey' => 'trail', 'count' => 7, 'flag' => true],
            $item->metadata,
            'keys and string leaves are neutralised; non-string types stay faithful',
        );
    }

    public function testControlByteLeavesInInlineMetadataArriveSanitized(): void
    {
        $item = RecentlyWatchedItem::fromArray(self::row([
            'metadata' => [
                'label' => self::HOSTILE,
                "nested\x1b]0;x\x07" => ['deep' => "\x9b[2Jhi\xC2\x9B2Jho"],
            ],
        ]));

        self::assertSame(
            ['label' => 'Red', 'nested' => ['deep' => '2Jhi2Jho']],
            $item->metadata,
            'the inline row arm rides the same sanitizedMap law as the JSON arm',
        );
    }

    public function testAbsentMetadataStaysNull(): void
    {
        $item = RecentlyWatchedItem::fromArray(self::row());

        self::assertNull($item->metadata);
    }

    public function testHappyPathFieldsMapAndProgressHolds(): void
    {
        $item = RecentlyWatchedItem::fromArray(self::row([
            'metadata_json' => (string) json_encode(['season' => 3]),
        ]));

        self::assertSame('ps-1', $item->id);
        self::assertSame('m1', $item->mediaItemId);
        self::assertSame(['season' => 3], $item->metadata);
        self::assertSame(0.25, $item->progress());
        self::assertSame(0, $item->remainingSeconds());
    }
}
