<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\AcceleratorInfo;
use PHPUnit\Framework\TestCase;

final class AcceleratorInfoTest extends TestCase
{
    public function testMapsAFullHardwareEntry(): void
    {
        $info = AcceleratorInfo::fromArray([
            'name' => 'vaapi',
            'encoders' => ['h264_vaapi', 'hevc_vaapi'],
            'isHardware' => true,
        ]);

        self::assertSame('vaapi', $info->name);
        self::assertSame(['h264_vaapi', 'hevc_vaapi'], $info->encoders);
        self::assertTrue($info->isHardware);
    }

    public function testDefaultsEveryMissingKey(): void
    {
        $info = AcceleratorInfo::fromArray([]);

        self::assertSame('Unknown', $info->name);
        self::assertSame([], $info->encoders);
        self::assertFalse($info->isHardware);
    }

    public function testCoercesTinyintAndStringFlagShapes(): void
    {
        self::assertTrue(AcceleratorInfo::fromArray(['isHardware' => 1])->isHardware);
        self::assertFalse(AcceleratorInfo::fromArray(['isHardware' => 0])->isHardware);
        self::assertTrue(AcceleratorInfo::fromArray(['isHardware' => '1'])->isHardware);
        self::assertTrue(AcceleratorInfo::fromArray(['isHardware' => 'true'])->isHardware);
        self::assertFalse(AcceleratorInfo::fromArray(['isHardware' => 'false'])->isHardware);
    }

    public function testCoerceDefaultsMatchThePreRewriteLiterals(): void
    {
        // Behaviour-identity pins (S-admin-28): the literals the old inline
        // ternaries fell back to are exactly the Coerce defaults used now.
        self::assertSame('Unknown', AcceleratorInfo::fromArray(['name' => ['nested']])->name);
        self::assertSame('Unknown', AcceleratorInfo::fromArray(['name' => null])->name);
        self::assertSame('7.5', AcceleratorInfo::fromArray(['name' => 7.5])->name);
    }

    public function testEncodersCoerceNumericScalarsAndDropJunk(): void
    {
        $info = AcceleratorInfo::fromArray([
            'encoders' => ['ok', '', null, ['nested'], 7],
        ]);

        self::assertSame(['ok', '7'], $info->encoders);
    }

    public function testEncodersToleratesANonArray(): void
    {
        self::assertSame([], AcceleratorInfo::fromArray(['encoders' => 'nope'])->encoders);
    }

    public function testServerStringsAreNeutralisedAtIngest(): void
    {
        $info = AcceleratorInfo::fromArray([
            'name' => "\x1b[31mvaapi\x1b[0m",
            'encoders' => ["\x07h264_vaapi"],
        ]);

        self::assertSame('vaapi', $info->name);
        self::assertSame(['h264_vaapi'], $info->encoders);
    }

    public function testListFromArraySkipsNonRowsAndToleratesNonArrays(): void
    {
        $list = AcceleratorInfo::listFromArray([
            ['name' => 'vaapi', 'encoders' => ['h264_vaapi'], 'isHardware' => 1],
            'not-a-row',
            42,
        ]);

        self::assertCount(1, $list);
        self::assertContainsOnlyInstancesOf(AcceleratorInfo::class, $list);
        self::assertSame('vaapi', $list[0]->name);
        self::assertTrue($list[0]->isHardware);

        self::assertSame([], AcceleratorInfo::listFromArray('nope'));
        self::assertSame([], AcceleratorInfo::listFromArray(null));
    }
}
