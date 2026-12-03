<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Msg;

use Phlix\Console\Msg\ShufflePlayMode;
use PHPUnit\Framework\TestCase;

/**
 * Direct unit coverage of the shuffle-mode boundary parse [S-msg-13b r2 fix].
 *
 * The emitter sites feed raw wire strings from POST /api/v1/shuffle through
 * ShufflePlayMode::fromWire() into ShufflePlayDoneMsg::$mode; the real-path
 * pins in LibraryScreenTest convict a hard-coded case at an emitter site,
 * and these three pins convict the parse arms themselves — including the
 * documented fallback (an unrecognised value totalises to Shuffle, mirroring
 * ShuffleResult::fromArray()'s missing-key default). Flipping the
 * `?? self::Shuffle` arm to `?? self::Single` reddens testUnknownMode...
 * directly.
 */
final class ShufflePlayModeTest extends TestCase
{
    public function testShuffleWireValueParsesToTheShuffleCase(): void
    {
        self::assertSame(ShufflePlayMode::Shuffle, ShufflePlayMode::fromWire('shuffle'));
    }

    public function testSingleWireValueParsesToTheSingleCase(): void
    {
        self::assertSame(ShufflePlayMode::Single, ShufflePlayMode::fromWire('single'));
    }

    public function testUnknownModeFallsBackToTheShuffleCase(): void
    {
        // The totalising arm: a stray wire value must never escape the
        // documented set; the default is Shuffle, not Single.
        self::assertSame(ShufflePlayMode::Shuffle, ShufflePlayMode::fromWire('garbage'));
        self::assertSame(
            ShufflePlayMode::Shuffle,
            ShufflePlayMode::fromWire(''),
            'an empty wire string takes the same fallback',
        );
    }
}
