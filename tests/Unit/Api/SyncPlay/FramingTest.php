<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Shared\Relay\SyncPlayDialect;
use PHPUnit\Framework\TestCase;

/**
 * Pins for {@see Framing::decode()}'s non-object arm — the guard at
 * `src/Api/SyncPlay/Framing.php` that throws `JsonException('Message must be
 * a JSON object')` when the bytes parse as valid JSON but decode to a bare
 * scalar.
 *
 * Without it, `'5'` or `'"x"'` off the wire would sail past `json_decode`
 * (JSON_THROW_ON_ERROR never fires for a valid scalar) and become a "frame"
 * every downstream `['type']` read would have to survive; the guard is what
 * keeps the dispatcher's input an array. Nothing referenced the message
 * before this file (console-playback-065).
 */
final class FramingTest extends TestCase
{
    public function testDecodeOfAJsonStringRefusesTheNonObjectArm(): void
    {
        $this->expectException(\JsonException::class);
        $this->expectExceptionMessage('Message must be a JSON object');

        Framing::decode('"x"');

        self::fail('a bare JSON string must never decode into a frame');
    }

    public function testDecodeOfAJsonNumberRefusesTheNonObjectArm(): void
    {
        $this->expectException(\JsonException::class);
        $this->expectExceptionMessage('Message must be a JSON object');

        Framing::decode('5');

        self::fail('a bare JSON number must never decode into a frame');
    }

    public function testDecodeOfAnObjectStillRoundTrips(): void
    {
        // The twin proving the guard above is the non-object arm, not decode()
        // refusing everything: an object frame must still come back whole.
        $frame = Framing::frame(SyncPlayDialect::TYPE_GROUP_JOIN, ['group_id' => 'g1']);

        self::assertSame(
            [
                'type' => SyncPlayDialect::TYPE_GROUP_JOIN,
                'group_id' => 'g1',
                'protocol_version' => Framing::PROTOCOL_VERSION,
            ],
            Framing::decode($frame),
        );
    }
}
