<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Msg\SubtitleDownloadedMsg;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\FakeDecoder;
use PHPUnit\Framework\TestCase;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Player;
use SugarCraft\Video\Subtitle\WebVtt;

/**
 * The player's SubtitleDownloadedMsg arm [S-console-once-15].
 *
 * When the detail screen's candidate picker downloads a subtitle for the item
 * this player is showing, the cached track list must be invalidated so the next
 * captions toggle re-fetches the now-larger set. A download for a different
 * item must leave the cache untouched.
 */
final class PlayerScreenSubtitleDownloadedTest extends TestCase
{
    public function test_a_download_for_this_item_invalidates_the_caption_cache(): void
    {
        $screen = $this->screenWithFetchedCaptions();

        $fetched = new \ReflectionProperty(PlayerScreen::class, 'captionsFetched');
        $captions = new \ReflectionProperty(PlayerScreen::class, 'captions');

        [$next, $cmd] = $screen->update(new SubtitleDownloadedMsg('m1'));

        self::assertNull($cmd, 'the invalidation is a pure state transition');
        self::assertFalse($fetched->getValue($next), 'the cached track list is dropped so the next toggle re-fetches');
        self::assertNull($captions->getValue($next), 'the parsed captions clear so the new track is picked fresh');
        self::assertTrue($fetched->getValue($screen), 'the original screen is never mutated');
    }

    public function test_a_download_for_a_different_item_keeps_the_cache(): void
    {
        $screen = $this->screenWithFetchedCaptions();

        $fetched = new \ReflectionProperty(PlayerScreen::class, 'captionsFetched');
        $captions = new \ReflectionProperty(PlayerScreen::class, 'captions');

        [$next, $cmd] = $screen->update(new SubtitleDownloadedMsg('other'));

        self::assertNull($cmd);
        self::assertTrue($fetched->getValue($next), 'a foreign download must not reset this player\'s cache');
        self::assertNotNull($captions->getValue($next));
    }

    /**
     * A constructed player with its caption cache warm (captionsFetched=true and
     * a parsed WebVtt loaded) — the exact state the arm must invalidate.
     */
    private function screenWithFetchedCaptions(): PlayerScreen
    {
        $item = MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/m1/stream?exp=1&sig=abc',
        ]);
        $transport = (new FakeTransport())->json(200, [
            'item_id' => 'm1',
            'intro_marker' => null,
            'outro_marker' => null,
            'chapters' => [],
            'skip_button_spec' => null,
        ]);
        $api = new ApiClient('https://srv', $transport);
        $decoder = new FakeDecoder($this->frames());
        $factory = static fn (string $url, int $c, int $r): Player => Player::fromDecoder(
            $decoder,
            fps: 24.0,
            totalFrames: 2400,
            cellsW: $c,
            cellsH: $r,
            videoPath: '/fake',
            paused: true,
        );
        $screen = new PlayerScreen($item, 'https://srv', $api, $factory, new SyncPlayService($api), cols: 80, rows: 24);

        (new \ReflectionProperty(PlayerScreen::class, 'captionsFetched'))->setValue($screen, true);
        (new \ReflectionProperty(PlayerScreen::class, 'captions'))->setValue(
            $screen,
            WebVtt::parse("WEBVTT\n\n00:00.000 --> 00:01.000\nhello\n"),
        );

        return $screen;
    }

    /** @return list<RgbFrame> small RGB frames; content is irrelevant to these tests */
    private function frames(int $count = 60): array
    {
        $frames = [];
        for ($i = 0; $i < $count; $i++) {
            $frames[] = new RgbFrame(str_repeat("\x20\x30\x40", 64), 8, 8);
        }

        return $frames;
    }
}
