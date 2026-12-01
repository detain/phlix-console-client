<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\AcceleratorInfo;
use Phlix\Console\Api\Dto\Admin\TranscodingAccelerators;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class TranscodingAcceleratorsTest extends TestCase
{
    public function testMapsATopLevelPayload(): void
    {
        $result = TranscodingAccelerators::fromArray([
            'accelerators' => [
                ['name' => 'vaapi', 'encoders' => ['h264_vaapi'], 'isHardware' => 1],
                ['name' => 'libx264', 'encoders' => ['libx264'], 'isHardware' => 0],
            ],
            'ffmpeg_version' => '7.1.1',
            'preferred_accelerator' => 'vaapi',
        ]);

        self::assertCount(2, $result->accelerators);
        self::assertContainsOnlyInstancesOf(AcceleratorInfo::class, $result->accelerators);
        self::assertSame('vaapi', $result->accelerators[0]->name);
        self::assertTrue($result->accelerators[0]->isHardware);
        self::assertFalse($result->accelerators[1]->isHardware);
        self::assertSame('7.1.1', $result->ffmpegVersion);
        self::assertSame('vaapi', $result->preferredAccelerator);
    }

    public function testDefaultsEveryMissingKey(): void
    {
        $result = TranscodingAccelerators::fromArray([]);

        self::assertSame([], $result->accelerators);
        self::assertSame('unknown', $result->ffmpegVersion);
        self::assertNull($result->preferredAccelerator);
    }

    public function testCoerceDefaultsMatchThePreRewriteLiterals(): void
    {
        // Behaviour-identity pins (S-admin-28): the literals the old ternaries
        // fell back to are exactly the Coerce defaults used now.
        self::assertSame('unknown', TranscodingAccelerators::fromArray(['ffmpeg_version' => ['nested']])->ffmpegVersion);
        self::assertSame('unknown', TranscodingAccelerators::fromArray(['ffmpeg_version' => null])->ffmpegVersion);
        self::assertNull(TranscodingAccelerators::fromArray(['preferred_accelerator' => ['nested']])->preferredAccelerator);
    }

    public function testAcceleratorsTolerateJunkRowsAndNonArrays(): void
    {
        $result = TranscodingAccelerators::fromArray(['accelerators' => 'nope']);
        self::assertSame([], $result->accelerators);

        $result = TranscodingAccelerators::fromArray(['accelerators' => [['name' => 'x'], 'junk', 42]]);
        self::assertCount(1, $result->accelerators);
    }

    public function testServerStringsAreNeutralisedAtIngest(): void
    {
        $result = TranscodingAccelerators::fromArray([
            'ffmpeg_version' => "7.1\x07",
            'preferred_accelerator' => "\x1b[31mvaapi\x1b[0m",
        ]);

        self::assertSame('7.1', $result->ffmpegVersion);
        self::assertSame('vaapi', $result->preferredAccelerator);
    }

    public function testEmptyOrNeutralisedPreferredAcceleratorIsAbsentText(): void
    {
        self::assertNull(TranscodingAccelerators::fromArray(['preferred_accelerator' => ''])->preferredAccelerator);
        self::assertNull(TranscodingAccelerators::fromArray(['preferred_accelerator' => "\x07\x1b[2J"])->preferredAccelerator);
    }

    public function testAutoDetectedFieldIsNotParsedAsADeadField(): void
    {
        // phlix-console-admin-060: the wire's auto_detected flag reaches no
        // consumer, so the DTO must not carry it.
        self::assertFalse(
            (new ReflectionClass(TranscodingAccelerators::class))->hasProperty('autoDetected'),
            'dead DTO field auto_detected must stay deleted absent a reader',
        );

        $result = TranscodingAccelerators::fromArray(['auto_detected' => true, 'accelerators' => []]);
        self::assertSame([], $result->accelerators);
        self::assertSame('unknown', $result->ffmpegVersion);
    }
}
