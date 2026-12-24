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
 * The unknown-value trace arm of ShufflePlayMode::fromWire() [S-msg-16].
 *
 * The totalising fallback (an unmapped wire mode yields Shuffle so the TUI
 * never fails closed) used to happen dark: a server sending a mode outside
 * the documented set produced no evidence anywhere. The cure keeps the
 * fallback byte-identical and adds ONE error_log line naming the unknown
 * value — the sanctioned off-tty diagnostics surface, same posture as the
 * SyncPlay unmapped-code trace in SyncPlayErrors.
 *
 * These pins ride fromWire() directly: the trace is a property of the
 * boundary parse itself, not of any emitter site, and the known-value leg
 * proves the trace fires only on the fallback arm — a mapped wire string
 * must stay silent.
 */
final class ShufflePlayModeTraceTest extends TestCase
{
    /**
     * Run $body with error_log pointed at a scratch file; return what landed.
     * Same capture idiom as SyncPlayPlaybackCommandDefaultArmTest.
     */
    private function captureErrorLog(\Closure $body): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'phlix-shuffle-trace-');
        self::assertIsString($logFile);
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            $body();
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }

        $written = (string) file_get_contents($logFile);
        unlink($logFile);

        return $written;
    }

    public function testKnownWireValuesEmitNoTrace(): void
    {
        $written = $this->captureErrorLog(static function (): void {
            ShufflePlayMode::fromWire('shuffle');
            ShufflePlayMode::fromWire('single');
        });

        self::assertSame(
            '',
            $written,
            'the trace belongs to the fallback arm only — a mapped wire string stays silent'
        );
    }

    public function testUnknownModeStillYieldsShuffleAndTracesOnceNamingTheValue(): void
    {
        $mode = 'shuffle_all_containers';

        $result = null;
        $written = $this->captureErrorLog(static function () use (&$result, $mode): void {
            $result = ShufflePlayMode::fromWire($mode);
        });

        self::assertSame(
            ShufflePlayMode::Shuffle,
            $result,
            'the TUI must not fail closed: an unmapped mode still totalises to Shuffle'
        );
        self::assertSame(
            1,
            substr_count($written, 'unrecognized shuffle play mode'),
            'exactly one debug trace per unmapped value'
        );
        self::assertStringContainsString(
            $mode,
            $written,
            'the trace names the unknown wire value so the server surprise is diagnosable [S-msg-16]'
        );
    }

    public function testEmptyWireValueTracesToo(): void
    {
        $written = $this->captureErrorLog(static function (): void {
            ShufflePlayMode::fromWire('');
        });

        self::assertSame(
            1,
            substr_count($written, 'unrecognized shuffle play mode'),
            'the empty-string fallback takes the same traced arm as any stray value'
        );
    }
}
