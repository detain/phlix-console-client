<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Msg\SyncPlayNudgeMsg;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;

/**
 * Pins the SyncPlay nudge carrier (phlix-console-msg-014): feeding a
 * SyncPlayNudgeMsg records its rate on the model immutably and dispatches
 * nothing further.
 */
final class PlayerScreenSyncPlayNudgeTest extends TestCase
{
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

        // The player factory is never called: init() is never driven here.
        $playerFactory = static fn (string $url, int $cols, int $rows): \SugarCraft\Video\Player => throw new \RuntimeException('Not used in this test');

        return new PlayerScreen(
            $item,
            'https://srv',
            $api,
            $playerFactory,
            new SyncPlayService($api),
        );
    }

    public function testTheNudgeCarrierRecordsItsRateOnTheModel(): void
    {
        $screen = $this->createScreen();

        [$next, $cmd] = $screen->update(new SyncPlayNudgeMsg(0.95));

        $this->assertNull($cmd, 'a nudge dispatches no follow-up');
        $this->assertSame(0.95, $next->syncPlayRate());
        $this->assertSame(1.0, $screen->syncPlayRate(), 'the original model stays put');
    }
}
