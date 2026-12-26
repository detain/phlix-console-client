<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Support;

use SugarCraft\Video\Decode\FfmpegDecodeFailure;
use SugarCraft\Video\Decode\RgbFrame;

/**
 * A FakeDecoder that plays its frames until a test ARMS it, then dies exactly
 * like a crashed ffmpeg: the typed {@see FfmpegDecodeFailure} the vendor
 * Player::update() choke converts into an ended player carrying the sanitized
 * sentence [finding console-playback-069, S-playback-053].
 *
 * The arming is explicit rather than a pull count because the seek paths walk
 * the double's frames too (sugar-video SV-H4/013 records the LANDED walk
 * truth): a count-based fake would die inside a resume seek long before the
 * tick the test means to fail.
 */
class ArmingFailDecoder extends FakeDecoder
{
    /** Set true by the test to make the NEXT pull throw the decode failure. */
    public bool $armed = false;

    public function next(): ?RgbFrame
    {
        if ($this->armed) {
            throw new FfmpegDecodeFailure('HTTP 403 forbidden reading the stream');
        }

        return parent::next();
    }
}
