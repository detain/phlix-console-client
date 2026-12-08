<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Msg\PlaylistAddChoicesLoadedMsg;
use Phlix\Console\Msg\PlaylistDetailLoadedMsg;
use Phlix\Console\Msg\PlaylistDetailFailedMsg;
use Phlix\Console\Msg\PlaylistItemAddedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\PlaylistDetailScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * The add half of the membership screen's add/remove pair [S-console-once-14c].
 *
 * `a` on the membership screen opens a real title picker fed by
 * GET /api/v1/collections (the playlist's library lives on the list row) and
 * GET /api/v1/media?libraryId=…; `Enter` fires the real
 * POST /api/v1/collections/{id}/items/{media_id} and the members re-read from
 * the server — the same server-truth law the create and remove flows ship
 * under [phlix-console-screens-005].
 */
final class PlaylistDetailScreenAddTest extends TestCase
{
    public function testAArmsThePickerFromThePlaylistLibrary(): void
    {
        $transport = $this->membershipTransport()
            ->json(200, ['collections' => [
                ['id' => 'p1', 'name' => 'Road Trip', 'library_id' => 'l1'],
            ]])
            ->json(200, ['items' => [
                ['id' => 'm9', 'name' => 'Zulu', 'type' => 'movie'],
                ['id' => 'm8', 'name' => 'Yankee', 'type' => 'movie'],
            ], 'total' => 2]);

        $screen = $this->loadedMembership($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertNotNull($cmd, 'a arms the add fetch');

        $loaded = $this->await($cmd()->promise);
        self::assertInstanceOf(PlaylistAddChoicesLoadedMsg::class, $loaded);

        [$open] = $screen->update($loaded);
        $view = Ansi::strip($open->view());
        self::assertStringContainsString('Zulu', $view, 'the picker lists the library titles');
        self::assertStringContainsString('Add a title — choose from the library:', $view);

        self::assertStringContainsString('/api/v1/collections', $transport->requestAt(1)['url']);
        self::assertStringContainsString('/api/v1/media', $transport->requestAt(2)['url']);
        self::assertStringContainsString(
            'libraryId=l1',
            $transport->requestAt(2)['url'],
            'the candidates are scoped to the playlist own library'
        );
    }

    public function testPickerEnterFiresTheRealMembershipCallAndReReadsTheMembers(): void
    {
        $transport = $this->membershipTransport()
            ->json(200, ['collections' => [['id' => 'p1', 'name' => 'Road Trip', 'library_id' => 'l1']]])
            ->json(200, ['items' => [
                ['id' => 'm9', 'name' => 'Zulu', 'type' => 'movie'],
            ], 'total' => 1])
            ->json(200, ['message' => 'Item added to collection.'])
            ->json(200, ['items' => [
                ['id' => 'm1', 'name' => 'Alpha', 'type' => 'movie'],
                ['id' => 'm9', 'name' => 'Zulu', 'type' => 'movie'],
            ]]);

        $screen = $this->loadedMembership($transport);
        [$open] = $screen->update($this->await($screen->update(new KeyMsg(KeyType::Char, 'a'))[1]()->promise));

        [$armed, $cmd] = $open->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($cmd, 'Enter on a highlighted title dispatches the real add');

        $added = $this->await($cmd()->promise);
        self::assertInstanceOf(PlaylistItemAddedMsg::class, $added);
        self::assertSame('POST', $transport->requestAt(3)['method']);
        self::assertStringContainsString('/api/v1/collections/p1/items/m9', $transport->requestAt(3)['url']);

        $msgs = $this->runBatch($armed->update($added)[1]);
        $toast = $msgs[0] ?? null;
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('Zulu', (string) $toast->message);

        $reload = $msgs[1] ?? null;
        self::assertInstanceOf(
            PlaylistDetailLoadedMsg::class,
            $reload,
            'the post-add view is the server truth, never a locally-appended row'
        );
        self::assertSame(['Alpha', 'Zulu'], array_map(static fn (MediaItem $i): string => $i->name, $reload->items));
    }

    public function testEscDismissesThePickerAndReturnsTheKeysToTheScreen(): void
    {
        $transport = $this->pickerTransport()
            ->json(200, ['message' => 'removed'])
            ->json(200, ['items' => [['id' => 'm1', 'name' => 'Alpha', 'type' => 'movie']]]);
        $screen = $this->loadedMembership($transport);

        [$open] = $screen->update($this->await($screen->update(new KeyMsg(KeyType::Char, 'a'))[1]()->promise));
        [$closed, $cmd] = $open->update(new KeyMsg(KeyType::Escape));

        self::assertNull($cmd, 'dismiss is silent — like the detail-screen picker it mirrors');
        $after = Ansi::strip($closed->view());
        self::assertStringNotContainsString(
            'Add a title — choose from the library:',
            $after,
            'the picker is gone after Esc'
        );

        // r belongs to the screen again: it removes, no add POST was ever sent.
        $before = $transport->requestCount();
        [, $removeCmd] = $closed->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNotNull($removeCmd);
        self::await($removeCmd()->promise);
        self::assertSame('DELETE', $transport->requestAt($before)['method']);
        self::assertSame(5, $transport->requestCount(), 'GET members, GET list, GET media, DELETE item, re-read — no add POST');
    }

    public function testOtherKeysAreInertWhileThePickerIsOpen(): void
    {
        $transport = $this->pickerTransport();
        $screen = $this->loadedMembership($transport);

        [$open] = $screen->update($this->await($screen->update(new KeyMsg(KeyType::Char, 'a'))[1]()->promise));

        [$after, $cmd] = $open->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertNull($cmd, 'q cannot navigate back out from under the open picker');
        self::assertStringContainsString('Add a title — choose from the library:', Ansi::strip($after->view()));
    }

    public function testAPlaylistMissingFromTheListRefusesWithTheHonestToast(): void
    {
        $transport = $this->membershipTransport()
            ->json(200, ['collections' => [['id' => 'other', 'name' => 'Elsewhere', 'library_id' => 'l1']]]);

        $screen = $this->loadedMembership($transport);
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a'));

        $toast = $this->await($cmd()->promise);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame('Could not load the titles to add.', (string) $toast->message);
        self::assertSame(2, $transport->requestCount(), 'the media fetch is never armed with no library to scope it to');
    }

    public function testAFailedTitleFetchToastsTheCatalogSentence(): void
    {
        $transport = $this->membershipTransport()
            ->json(200, ['collections' => [['id' => 'p1', 'name' => 'Road Trip', 'library_id' => 'l1']]])
            ->fail(new ApiError('Server exploded', 500));

        $screen = $this->loadedMembership($transport);
        $toast = $this->await($screen->update(new KeyMsg(KeyType::Char, 'a'))[1]()->promise);

        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame('Could not load the titles to add.', (string) $toast->message);
    }

    public function testAnExpiredSessionOnTheAddArmReportsThroughTheSharedChannel(): void
    {
        $transport = $this->membershipTransport()
            ->json(200, ['collections' => [['id' => 'p1', 'name' => 'Road Trip', 'library_id' => 'l1']]])
            ->fail(new AuthError('token expired'));

        $screen = $this->loadedMembership($transport);
        $msg = $this->await($screen->update(new KeyMsg(KeyType::Char, 'a'))[1]()->promise);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    public function testAFailedAddLandsTheErrorSentenceTheRetryHintArms(): void
    {
        $transport = $this->pickerTransport()
            ->fail(new ApiError('Forbidden', 403));

        $screen = $this->loadedMembership($transport);
        [$open] = $screen->update($this->await($screen->update(new KeyMsg(KeyType::Char, 'a'))[1]()->promise));

        [$after, $cmd] = $open->update(new KeyMsg(KeyType::Enter));
        $failed = $this->await($cmd()->promise);
        self::assertInstanceOf(PlaylistDetailFailedMsg::class, $failed);

        [$final] = $after->update($failed);
        self::assertSame('Add failed: Forbidden', $final->error());
        self::assertStringContainsString(
            'r  retry',
            Ansi::strip($final->view()),
            'the failure state publishes the retry it arms [CON-44]'
        );
    }

    public function testTheHintAdvertisesTheAddKey(): void
    {
        $transport = $this->membershipTransport();
        $screen = $this->loadedMembership($transport);

        self::assertStringContainsString(
            'a  add',
            Ansi::strip($screen->view()),
            'the hint describes the armed key [CU-028 law: the hint names what the keys do]'
        );
    }

    public function testAnEmptyLibraryPickerSaysSoAndStillDismisses(): void
    {
        $transport = $this->membershipTransport()
            ->json(200, ['collections' => [['id' => 'p1', 'name' => 'Road Trip', 'library_id' => 'l1']]])
            ->json(200, ['items' => [], 'total' => 0]);

        $screen = $this->loadedMembership($transport);
        [$open] = $screen->update($this->await($screen->update(new KeyMsg(KeyType::Char, 'a'))[1]()->promise));

        $view = Ansi::strip($open->view());
        self::assertStringContainsString('No titles found in this playlist library.', $view);

        [$closed, $cmd] = $open->update(new KeyMsg(KeyType::Enter));
        self::assertNull($cmd, 'Enter on an empty picker is inert — there is nothing to add');
    }

    // ---- harness -------------------------------------------------------

    private function membershipTransport(): FakeTransport
    {
        return (new FakeTransport())->json(200, ['items' => [
            ['id' => 'm1', 'name' => 'Alpha', 'type' => 'movie'],
        ]]);
    }

    /** GET list + GET media scripted as the picker arm's two fetches. */
    private function pickerTransport(): FakeTransport
    {
        return $this->membershipTransport()
            ->json(200, ['collections' => [['id' => 'p1', 'name' => 'Road Trip', 'library_id' => 'l1']]])
            ->json(200, ['items' => [['id' => 'm9', 'name' => 'Zulu', 'type' => 'movie']], 'total' => 1]);
    }

    private function loadedMembership(FakeTransport $transport): PlaylistDetailScreen
    {
        $screen = new PlaylistDetailScreen(new ApiClient('https://srv', $transport), 'p1', 'Road Trip', 80, 24);
        [$loaded] = $screen->update($this->await($screen->init()()->promise));

        self::assertFalse($loaded->isLoading());

        return $loaded;
    }

    /** @return list<Msg> */
    private function runBatch(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }

        $result = $cmd();

        if ($result instanceof BatchMsg) {
            $msgs = [];
            foreach ($result->cmds as $child) {
                $inner = $child();
                if ($inner instanceof AsyncCmd) {
                    $msg = $this->await($inner->promise);
                    if ($msg instanceof Msg) {
                        $msgs[] = $msg;
                    }
                } elseif ($inner instanceof Msg) {
                    $msgs[] = $inner;
                }
            }

            return $msgs;
        }

        return $result instanceof Msg ? [$result] : [];
    }

    private function await(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $timer = null;
        $settle = static function () use (&$timer): void {
            if ($timer !== null) {
                Loop::cancelTimer($timer);
                $timer = null;
            }
            Loop::stop();
        };
        $promise->then(
            function ($v) use (&$state, $settle): void {
                $state['value'] = $v;
                $state['done'] = true;
                $settle();
            },
            function ($e) use (&$state, $settle): void {
                $state['error'] = $e;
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

        if (!$state['done']) {
            throw new \RuntimeException('cmd did not settle in time');
        }
        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }
}
