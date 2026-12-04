<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\PlaylistsFailedMsg;
use Phlix\Console\Msg\PlaylistsLoadedMsg;
use Phlix\Console\Screen\PlaylistsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\StreamSelectLoop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Util\Ansi;

/**
 * End-to-end delete-confirmation coverage for PlaylistsScreen.
 *
 * [phlix-console-screens-011] the typed "delete" gate existed without any
 * screen-level test driving it; these pins run keypress -> confirm ->
 * execute -> list-state through the real Program loop (and the equivalent
 * direct-update flow at unit level), asserting transport traffic and model
 * state instead of prompt prose alone.
 *
 * [phlix-console-screens-005] deletes must re-issue the list command, so the
 * surviving playlists stay visible after one is removed - asserted below on
 * the final model's items(), not just on absence of an error line.
 */
final class PlaylistsScreenTest extends TestCase
{
    public function testDeletingThroughTheProgramLeavesTheRemainingPlaylistsOnScreen(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['collections' => [
                ['id' => 'p1', 'name' => 'Alpha', 'library_id' => 'l1'],
                ['id' => 'p2', 'name' => 'Bravo', 'library_id' => 'l1'],
                ['id' => 'p3', 'name' => 'Charlie', 'library_id' => 'l1'],
            ]])
            ->json(200, ['message' => 'playlist deleted'])
            ->json(200, ['collections' => [
                ['id' => 'p1', 'name' => 'Alpha', 'library_id' => 'l1'],
                ['id' => 'p3', 'name' => 'Charlie', 'library_id' => 'l1'],
            ]]);

        $keys = [new KeyMsg(KeyType::Down), new KeyMsg(KeyType::Char, 'd')];
        foreach (str_split('delete') as $rune) {
            $keys[] = new KeyMsg(KeyType::Char, $rune);
        }

        $final = $this->runThroughProgram($transport, $keys);

        $this->assertInstanceOf(PlaylistsScreen::class, $final);
        $names = array_map(static fn (MediaItem $item): string => $item->name, $final->items());
        $this->assertSame(['Alpha', 'Charlie'], $names, 'Bravo was deleted; its neighbours survived the reload');
        $this->assertFalse($final->isLoading());

        $view = Ansi::strip($final->view());
        $this->assertStringContainsString('Alpha', $view);
        $this->assertStringContainsString('Charlie', $view);
        $this->assertStringNotContainsString('Bravo', $view);
        $this->assertStringNotContainsString('No playlists yet', $view, 'the blanking regression is what this pin exists to forbid');

        $this->assertSame(3, $transport->requestCount());
        $this->assertSame('GET', $transport->requestAt(0)['method'], 'mount fetched the list');
        $this->assertSame('DELETE', $transport->requestAt(1)['method']);
        $this->assertStringContainsString('/api/v1/collections/p2', $transport->requestAt(1)['url'], 'the delete hit the row the selector was on');
        $this->assertSame('GET', $transport->requestAt(2)['method'], 'the delete was followed by the list re-issue');
    }

    public function testTheWrongWordThroughTheProgramNeverDeletesAnything(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['collections' => [
                ['id' => 'p1', 'name' => 'Alpha', 'library_id' => 'l1'],
                ['id' => 'p2', 'name' => 'Bravo', 'library_id' => 'l1'],
            ]]);

        $keys = [new KeyMsg(KeyType::Down), new KeyMsg(KeyType::Char, 'd')];
        foreach (str_split('delett') as $rune) {
            $keys[] = new KeyMsg(KeyType::Char, $rune);
        }

        $final = $this->runThroughProgram($transport, $keys);

        $this->assertInstanceOf(PlaylistsScreen::class, $final);
        $view = Ansi::strip($final->view());
        $this->assertStringContainsString("confirm: delett", $view, 'the gate is still armed at exit, echoing the frozen prefix');
        $this->assertCount(2, $final->items(), 'the list is untouched');
        $this->assertSame(1, $transport->requestCount(), 'only the mount GET ever reached the wire');
    }

    public function testEscapeThroughTheProgramDisarmsTheDeleteGate(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['collections' => [
                ['id' => 'p1', 'name' => 'Alpha', 'library_id' => 'l1'],
            ]]);

        $final = $this->runThroughProgram($transport, [
            new KeyMsg(KeyType::Char, 'd'),
            new KeyMsg(KeyType::Escape),
        ]);

        $this->assertInstanceOf(PlaylistsScreen::class, $final);
        $this->assertStringNotContainsString('DELETE playlist', Ansi::strip($final->view()));
        $this->assertSame(1, $transport->requestCount(), 'cancel is local - the server saw only the mount fetch');
    }

    public function testTheGateArmsAgainstTheSelectedRowNotTheFirstRow(): void
    {
        $transport = new FakeTransport();
        $screen = $this->loadedScreen($transport, [
            ['id' => 'p1', 'name' => 'Alpha'],
            ['id' => 'p2', 'name' => 'Bravo'],
            ['id' => 'p3', 'name' => 'Charlie'],
        ])->withSelectedIndex(2);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));

        $this->assertStringContainsString("DELETE playlist 'Charlie'?", Ansi::strip($armed->view()));
        $this->assertSame(0, $transport->requestCount());
    }

    public function testACompletedWordExecutesDeleteAsLegalCommandAndResolvesToTheReloadedList(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['message' => 'playlist deleted'])
            ->json(200, ['collections' => [
                ['id' => 'p1', 'name' => 'Alpha', 'library_id' => 'l1'],
            ]]);
        $screen = $this->loadedScreen($transport, [
            ['id' => 'p1', 'name' => 'Alpha'],
            ['id' => 'p2', 'name' => 'Bravo'],
        ])->withSelectedIndex(1);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        foreach (['d', 'e', 'l', 'e', 't'] as $rune) {
            [$armed] = $armed->update(new KeyMsg(KeyType::Char, $rune));
        }

        [$inFlight, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'e'));
        $this->assertTrue($inFlight->isLoading(), 'execute flips the screen to loading');
        $this->assertStringNotContainsString('DELETE playlist', Ansi::strip($inFlight->view()), 'and closes the gate');

        $command = $cmd();
        $this->assertInstanceOf(AsyncCmd::class, $command, 'a legal dispatchable command message is the only acceptable return (S-admin-01 class)');
        $msg = $this->await($command->promise);
        $this->assertInstanceOf(PlaylistsLoadedMsg::class, $msg, 'the word resolves to the reload, not an empty list');

        [$final] = $inFlight->update($msg);
        $names = array_map(static fn (MediaItem $item): string => $item->name, $final->items());
        $this->assertSame(['Alpha'], $names);
        $this->assertSame(2, $transport->requestCount(), 'DELETE then the follow-up GET - exactly once each');
    }

    public function testAServerRejectedDeleteKeepsTheServerSentenceAndStaysRetryable(): void
    {
        // [phlix-console-screens-005] a rejected delete must not blank the
        // list either: the failure lands as the error line, and the screen's
        // 'r' retry arm re-issues the fetch from the SAME selected position.
        $transport = (new FakeTransport())
            ->fail(new ApiError('Server exploded', 500))
            ->json(200, ['collections' => [
                ['id' => 'p1', 'name' => 'Alpha', 'library_id' => 'l1'],
                ['id' => 'p2', 'name' => 'Bravo', 'library_id' => 'l1'],
            ]]);
        $screen = $this->loadedScreen($transport, [
            ['id' => 'p1', 'name' => 'Alpha'],
            ['id' => 'p2', 'name' => 'Bravo'],
        ])->withSelectedIndex(1);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'd'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'e'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'l'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'e'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 't'));
        [$inFlight, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'e'));

        $command = $cmd();
        $this->assertInstanceOf(AsyncCmd::class, $command);
        $msg = $this->await($command->promise);
        $this->assertInstanceOf(PlaylistsFailedMsg::class, $msg);

        [$failed] = $inFlight->update($msg);
        $this->assertSame('Could not delete the playlist: Server exploded', $failed->error());
        $this->assertFalse($failed->isLoading());

        // the retry arm takes the screen back through loading and re-fetches
        [$retrying, $retry] = $failed->update(new KeyMsg(KeyType::Char, 'r'));
        $this->assertTrue($retrying->isLoading());
        $this->assertTrue($retrying->error() === null, 'the retry clears the error line');

        $retryMsg = $this->await($retry()->promise);
        $this->assertInstanceOf(PlaylistsLoadedMsg::class, $retryMsg);
        [$recovered] = $retrying->update($retryMsg);
        $names = array_map(static fn (MediaItem $item): string => $item->name, $recovered->items());
        $this->assertSame(['Alpha', 'Bravo'], $names, 'after the failed delete + retry the full list is back - nothing was lost locally');
        $this->assertNull($recovered->error());

        $this->assertSame(2, $transport->requestCount(), 'the failed delete chained no reload; the retry issued its own GET');
        $this->assertSame('DELETE', $transport->requestAt(0)['method']);
        $this->assertSame('GET', $transport->requestAt(1)['method']);
    }

    // ---- harness ---------------------------------------------------------

    /**
     * Drive the screen through the real program loop: keys arrive as running
     * dispatches (timer-scheduled send, the same entry point a decoded key
     * takes), the async load settles on the loop, and run() hands back the
     * final model - exercising the scheduleCmd/dispatch path the delete's
     * command closure has to survive.
     *
     * @param list<Msg> $keys
     */
    private function runThroughProgram(FakeTransport $transport, array $keys): Model
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('t', 'r'));
        $screen = new PlaylistsScreen($api, 100, 30);

        $loop = new StreamSelectLoop();
        // select()able input (a memory stream is not): one end of a socket pair.
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP)
            ?: throw new \RuntimeException('socket pair unavailable');
        $program = new Program($screen, new ProgramOptions(
            input: $pair[0],
            output: fopen('php://memory', 'r+') ?: throw new \RuntimeException('memory stream unavailable'),
            loop: $loop,
            windowSize: ['cols' => 100, 'rows' => 30],
        ));

        // Keys must land AFTER the mount fetch settles: a pre-run send drains
        // before the loop processes the async load, so every key here is
        // scheduled as a running-time timer dispatch.
        $delay = 0.05;
        foreach ($keys as $key) {
            $loop->addTimer($delay, static function () use ($program, $key): void {
                $program->send($key);
            });
            $delay += 0.02;
        }
        $loop->addTimer($delay + 0.4, static function () use ($program): void {
            $program->quit();
        });

        $final = $program->run();
        fclose($pair[0]);
        fclose($pair[1]);

        return $final;
    }

    /**
     * Seed a loaded screen by dispatching the very message init() resolves
     * to, the same way the program loop feeds it.
     *
     * @param list<array{id:string,name:string}> $rows
     */
    private function loadedScreen(FakeTransport $transport, array $rows): PlaylistsScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('t', 'r'));
        $screen = new PlaylistsScreen($api, 80, 24);

        $items = array_map(
            static fn (array $row): MediaItem => MediaItem::fromArray([
                'id' => $row['id'],
                'name' => $row['name'],
                'type' => 'playlist',
            ]),
            $rows,
        );
        $this->assertNotEmpty($items, 'the harness only ever seeds a non-empty list');

        [$screen] = $screen->update(new PlaylistsLoadedMsg($items));

        return $screen;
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
