<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\SyncPlayPlaybackCommand;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Msg\PlayerReadyMsg;
use Phlix\Console\Msg\SyncPlayPlaybackCommandMsg;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\FakeDecoder;
use PHPUnit\Framework\TestCase;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Player;

/**
 * SPEC §5 bounded-correction law on the remote-command seek path (finding
 * phlix-console-once-012, step S-cononce-012): a playback command whose
 * adjusted target moves the playhead by no more than the ±1 s floor
 * uncertainty plus the player's drift tolerance must NOT seek to the
 * inflated spot — the pair does not explain a jump that small — while a
 * command carrying a genuinely explained jump still seeks to the
 * adjusted position.
 *
 * The DTO has already normalized the wire stamp to ms, so the screen sees
 * only an ms timestamp; the bound is the coarse floor the law names, and
 * the service helper owns the arithmetic and the 'bounded drop'
 * diagnostic. With an unseeded estimator (offset 0, driftRate 1.0) the
 * correction is the wall time between the stamp and consumption, so the
 * two leads below pin the two sides of the floor.
 *
 * Positions ride the FakeDecoder double (2401 frames at 24 fps = 100 s):
 * 10 s raw, 40 s adjusted. The seek lands on exact frame boundaries, so
 * the pins are equality on PlayerScreen::position().
 */
final class PlayerScreenBoundedCommandCorrectionTest extends TestCase
{
    /** Commanded position, ms — the raw anchor both legs start from. */
    private const RAW_MS = 10_000;

    /** Correction inside the floor band: no seek to the inflated spot. */
    private const WITHIN_LEAD_MS = 1_500;

    /** Correction beyond the floor band: the explained jump still seeks. */
    private const BEYOND_LEAD_MS = 30_000;

    protected function setUp(): void
    {
        \SugarCraft\Core\I18n\T::reset();
    }

    protected function tearDown(): void
    {
        \SugarCraft\Core\I18n\T::reset();
    }

    private function createScreen(): PlayerScreen
    {
        $item = MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'Test Movie',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/m1/stream?exp=1&sig=abc',
        ]);
        $api = new ApiClient('https://srv', new FakeTransport());
        $playerFactory = static fn (
            string $url,
            int $cols,
            int $rows
        ): Player => throw new \RuntimeException('Not used in this test');

        return new PlayerScreen(
            $item,
            'https://srv',
            $api,
            $playerFactory,
            new SyncPlayService($api),
        );
    }

    /** @return list<RgbFrame> content is irrelevant; the double just replays these. */
    private function frames(int $count): array
    {
        $frames = [];
        for ($i = 0; $i < $count; $i++) {
            $frames[] = new RgbFrame(str_repeat("\x20\x30\x40", 64), 8, 8);
        }

        return $frames;
    }

    /** A playing screen whose pump is live (the seek arms must not be the subject). */
    private function playingScreen(): PlayerScreen
    {
        $player = Player::fromDecoder(
            new FakeDecoder($this->frames(2401)),
            fps: 24.0,
            totalFrames: 2400,
            videoPath: '/fake',
            paused: true,
        );
        [$ready] = $this->createScreen()->update(new PlayerReadyMsg($player));

        return $ready;
    }

    /**
     * A seek command whose ms stamp leaves roughly $leadMs of adjusted
     * correction against the real clock (elapsed ∈ [lead, lead + a
     * handful] — the test body's own microseconds).
     */
    private function seekCommand(int $leadMs): SyncPlayPlaybackCommand
    {
        $stampMs = (int) floor(microtime(true) * 1000) - $leadMs;

        return new SyncPlayPlaybackCommand('seek', self::RAW_MS, $stampMs);
    }

    public function testWithinFloorCorrectionSeeksToTheRawPositionNotTheInflatedOne(): void
    {
        $screen = $this->playingScreen();

        [$next] = $screen->update(new SyncPlayPlaybackCommandMsg($this->seekCommand(self::WITHIN_LEAD_MS)));

        self::assertSame(
            self::RAW_MS / 1000.0,
            $next->position(),
            'SPEC §5: a correction inside the 1000 ms floor plus drift tolerance is not '
            . 'explained by the pair — the bounded drop holds the commanded position, no inflated seek'
        );
    }

    public function testBeyondFloorCorrectionStillSeeksToTheAdjustedPosition(): void
    {
        $screen = $this->playingScreen();

        [$next] = $screen->update(new SyncPlayPlaybackCommandMsg($this->seekCommand(self::BEYOND_LEAD_MS)));

        self::assertSame(
            (self::RAW_MS + self::BEYOND_LEAD_MS) / 1000.0,
            $next->position(),
            'two-sided pin: a 30 s jump the pair does explain still lands the seek — '
            . 'the bound must never swallow honest re-anchors'
        );
    }
}
