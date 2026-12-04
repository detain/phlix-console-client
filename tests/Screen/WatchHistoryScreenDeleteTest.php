<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\RecentlyWatchedItem;
use Phlix\Console\Msg\HistoryClearDoneMsg;
use Phlix\Console\Msg\HistoryClearFailedMsg;
use Phlix\Console\Msg\HistoryRemoveDoneMsg;
use Phlix\Console\Msg\HistoryRemoveFailedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\WatchHistoryLoadedMsg;
use Phlix\Console\Screen\WatchHistoryScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * [S-console-once-21] Screen-level pins for the list-side history writes:
 * `d` removes the row under the cursor via DELETE /api/v1/users/me/history/
 * {mediaItemId}, and `D` arms the typed clear-all gate (d4b0716 grammar — the
 * word `clear` is the only trigger, Escape disarms locally, nothing reaches
 * the wire until the word completes). The history read-only screen used to
 * offer no way to forget a row; the hint line now publishes the keys.
 */
final class WatchHistoryScreenDeleteTest extends TestCase
{
    /** @param list<string> $ids */
    private function rows(array $ids): array
    {
        return array_map(
            static fn (string $id): RecentlyWatchedItem => RecentlyWatchedItem::fromArray([
                'media_item_id' => $id,
                'name' => 'Row ' . strtoupper($id),
                'progress' => 0.5,
                'playback_status' => 'paused',
                'updated_at' => time(),
            ]),
            $ids,
        );
    }

    private function screen(FakeTransport $transport): WatchHistoryScreen
    {
        return new WatchHistoryScreen(new ApiClient('https://srv', $transport), 80, 24);
    }

    /** @param list<string> $ids */
    private function loaded(FakeTransport $transport, array $ids = ['m1', 'm2', 'm3']): WatchHistoryScreen
    {
        [$screen] = $this->screen($transport)->update(new WatchHistoryLoadedMsg($this->rows($ids)));
        self::assertInstanceOf(WatchHistoryScreen::class, $screen);
        self::assertFalse($screen->isLoading());

        return $screen;
    }

    public function testHintLinePublishesRemoveAndClearKeys(): void
    {
        $view = Ansi::strip($this->loaded(new FakeTransport())->view());

        self::assertStringContainsString('d  remove', $view, 'the hint names the remove key');
        self::assertStringContainsString('D  clear', $view, 'and the clear-all key');
    }

    public function testDIssuesDeleteWithTheSelectedRowsMediaItemId(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Removed from watch history.']);
        $screen = $this->loaded($transport)->withSelectedIndex(1);

        [$same, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertNotNull($cmd, 'd on a settled, selected row dispatches');

        $command = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $command);
        $msg = $this->await($command->promise);
        self::assertInstanceOf(HistoryRemoveDoneMsg::class, $msg);

        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/users/me/history/m2', $transport->requestAt(0)['url'], 'the DELETE carries the CURSOR row id, not row 0');
        self::assertSame(1, $transport->requestCount(), 'remove is a single write - no opportunistic reload');

        [$after] = $same->update($msg);
        self::assertInstanceOf(HistoryRemoveDoneMsg::class, $msg);
        self::assertSame(['m1', 'm3'], array_map(static fn (RecentlyWatchedItem $i): string => $i->mediaItemId, $after->items()));
        self::assertSame(1, $after->selectedIndex(), 'the cursor clamps into the surviving range');
    }

    public function testRemoveOnTheLastRowKeepsTheCursorInsideTheList(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Removed from watch history.']);
        $screen = $this->loaded($transport, ['m1', 'm2'])->withSelectedIndex(1);

        [$same, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        $msg = $this->await($cmd()
            ->promise);

        [$after] = $same->update($msg);
        self::assertSame(['m1'], array_map(static fn (RecentlyWatchedItem $i): string => $i->mediaItemId, $after->items()));
        self::assertSame(0, $after->selectedIndex());
    }

    public function testDOnEmptyListIsInert(): void
    {
        $transport = new FakeTransport();
        $screen = $this->loaded($transport, []);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertNull($cmd, 'nothing under the cursor - no request');
        self::assertSame(0, $transport->requestCount());
    }

    public function testDArmsTheTypedClearGateWithoutTouchingTheWire(): void
    {
        $transport = new FakeTransport();
        $screen = $this->loaded($transport);

        [$armed, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'D'));
        self::assertNull($cmd, 'arming is local');

        $view = Ansi::strip($armed->view());
        self::assertStringContainsString("Type 'clear' to confirm", $view);
        self::assertStringContainsString('Esc: Cancel', $view);
        self::assertSame(0, $transport->requestCount(), 'the destructive verb waits for the word');
    }

    public function testEscapeDisarmsTheClearGateLocally(): void
    {
        $transport = new FakeTransport();
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'D'));
        [$calm] = $armed->update(new KeyMsg(KeyType::Escape));

        self::assertStringNotContainsString('Type', Ansi::strip($calm->view()), 'the prompt is gone');
        self::assertCount(3, $calm->items(), 'cancel never removes anything');
        self::assertSame(0, $transport->requestCount());
    }

    public function testAPartialOrWrongWordKeepsTheGateArmed(): void
    {
        $transport = new FakeTransport();
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'D'));
        foreach (['c', 'l', 'x'] as $rune) {
            [$armed] = $armed->update(new KeyMsg(KeyType::Char, $rune));
        }

        self::assertStringContainsString('clear', Ansi::strip($armed->view()));
        self::assertCount(3, $armed->items());
        self::assertSame(0, $transport->requestCount(), 'only the exact word executes');
    }

    public function testTheCompletedWordClearsThenReReadsTheList(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['message' => 'Watch history cleared.'])
            ->json(200, ['items' => []]);
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'D'));
        foreach (['c', 'l', 'e', 'a'] as $rune) {
            [$armed] = $armed->update(new KeyMsg(KeyType::Char, $rune));
        }

        [$inFlight, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertTrue($inFlight->isLoading(), 'execute flips to loading and closes the gate');
        self::assertStringNotContainsString('Type', Ansi::strip($inFlight->view()));

        $msg = $this->await($cmd()->promise);
        self::assertInstanceOf(HistoryClearDoneMsg::class, $msg);

        [$cleared, $reload] = $inFlight->update($msg);
        self::assertNotNull($reload, 'the clear answers with a fresh read, not a locally blanked list');
        $reloaded = $this->await($reload()->promise);
        self::assertInstanceOf(WatchHistoryLoadedMsg::class, $reloaded);

        self::assertSame(2, $transport->requestCount(), 'DELETE then the follow-up GET - exactly once each');
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringEndsWith('/api/v1/users/me/history', $transport->requestAt(0)['url'], 'the bare collection route clears everything');
    }

    public function testAFailedRemoveShowsTheSentenceAndKeepsTheRows(): void
    {
        $transport = (new FakeTransport())->fail(new ApiError('Server exploded', 500));
        $screen = $this->loaded($transport)->withSelectedIndex(1);

        [$same, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        $msg = $this->await($cmd()->promise);
        self::assertInstanceOf(HistoryRemoveFailedMsg::class, $msg);

        [$failed] = $same->update($msg);
        self::assertSame('Could not remove the item from your watch history.', $failed->error());
        self::assertCount(3, $failed->items(), 'a rejected remove loses nothing locally');
        self::assertStringContainsString('r  retry', Ansi::strip($failed->view()));
    }

    public function testAFailedClearShowsTheSentenceAndKeepsTheRows(): void
    {
        $transport = (new FakeTransport())->fail(new ApiError('Server exploded', 500));
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'D'));
        foreach (['c', 'l', 'e', 'a'] as $rune) {
            [$armed] = $armed->update(new KeyMsg(KeyType::Char, $rune));
        }

        [$inFlight, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'r'));
        $msg = $this->await($cmd()->promise);
        self::assertInstanceOf(HistoryClearFailedMsg::class, $msg);

        [$failed] = $inFlight->update($msg);
        self::assertSame('Could not clear the watch history.', $failed->error());
        self::assertCount(3, $failed->items(), 'a rejected clear loses nothing locally');
        self::assertStringContainsString('r  retry', Ansi::strip($failed->view()));
    }

    public function testAuthFailureOnRemoveEscalatesToSessionExpired(): void
    {
        $transport = (new FakeTransport())->fail(new AuthError('gone'));
        $screen = $this->loaded($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        $msg = $this->await($cmd()->promise);
        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    public function testDWhileLoadingIsInert(): void
    {
        $transport = new FakeTransport();
        $screen = $this->screen($transport); // still loading

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertNull($cmd, 'no cursor target before the list lands');

        [, $cmd2] = $screen->update(new KeyMsg(KeyType::Char, 'D'));
        self::assertNull($cmd2, 'and the gate never arms over a skeleton');
        self::assertSame(0, $transport->requestCount());
    }

    private function await(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        $state = ['done' => false, 'value' => null];
        $timer = null;
        $settle = static function () use (&$timer): void {
            if ($timer !== null) {
                Loop::cancelTimer($timer);
                $timer = null;
            }
            Loop::stop();
        };
        $promise->then(
            static function ($v) use (&$state, $settle): void {
                $state['value'] = $v;
                $state['done'] = true;
                $settle();
            },
            static function (\Throwable $e) use (&$state, $settle): void {
                $state['done'] = true;
                $settle();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            if ($timer !== null) {
                Loop::cancelTimer($timer);
            }
        }

        $this->assertTrue($state['done'], 'the promise settled within the timeout');

        return $state['value'];
    }
}
