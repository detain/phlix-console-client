<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\ToneMappingSettings;
use PHPUnit\Framework\TestCase;

final class ToneMappingSettingsTest extends TestCase
{
    public function testMapsATopLevelPayload(): void
    {
        $tone = ToneMappingSettings::fromArray([
            'tone_mapping_mode' => 'libplacebo',
            'prefer_hdr_output' => true,
        ]);

        self::assertSame('libplacebo', $tone->toneMappingMode);
        self::assertTrue($tone->preferHdrOutput);
    }

    public function testDefaultsEveryMissingKey(): void
    {
        $tone = ToneMappingSettings::fromArray([]);

        self::assertSame('zscale', $tone->toneMappingMode);
        self::assertFalse($tone->preferHdrOutput);
    }

    public function testCoerceDefaultMatchesThePreRewriteLiteral(): void
    {
        // Behaviour-identity pin (S-admin-28): the literal the old is_string
        // ternary fell back to is exactly the Coerce::str default used now.
        self::assertSame('zscale', ToneMappingSettings::fromArray(['tone_mapping_mode' => ['nested']])->toneMappingMode);
        self::assertSame('zscale', ToneMappingSettings::fromArray(['tone_mapping_mode' => null])->toneMappingMode);
    }

    public function testCoercesTinyintAndStringFlagShapes(): void
    {
        self::assertTrue(ToneMappingSettings::fromArray(['prefer_hdr_output' => 1])->preferHdrOutput);
        self::assertFalse(ToneMappingSettings::fromArray(['prefer_hdr_output' => 0])->preferHdrOutput);
        self::assertTrue(ToneMappingSettings::fromArray(['prefer_hdr_output' => '1'])->preferHdrOutput);
        self::assertTrue(ToneMappingSettings::fromArray(['prefer_hdr_output' => 'true'])->preferHdrOutput);
        self::assertFalse(ToneMappingSettings::fromArray(['prefer_hdr_output' => 'false'])->preferHdrOutput);
    }

    public function testServerModeStringIsNeutralisedAtIngest(): void
    {
        $tone = ToneMappingSettings::fromArray(['tone_mapping_mode' => "\x1b[31mnone\x1b[0m"]);

        self::assertSame('none', $tone->toneMappingMode);
    }

    public function testValidModesConstant(): void
    {
        self::assertSame(['none', 'zscale', 'libplacebo'], ToneMappingSettings::VALID_MODES);
    }
}
