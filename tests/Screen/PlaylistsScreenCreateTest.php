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
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Msg\CollectionsLoadedMsg;
use Phlix\Console\Msg\CreateLibrariesLoadedMsg;
use Phlix\Console\Msg\PlaylistCreateFailedMsg;
use Phlix\Console\Msg\PlaylistCreatedMsg;
use Phlix\Console\Msg\PlaylistsLoadedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\CollectionsScreen;
use Phlix\Console\Screen\PlaylistsScreen;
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
 * The playlist-creation flow armed by `n` on both list screens
 * [S-console-once-14b] — part 2 of the S-console-once-14 split.
 *
 * These tests pin the wire: `n` reads GET /api/v1/libraries, the picker
 * walks libraries, Enter opens a typed-name prompt, and a non-empty name
 * fires the real POST /api/v1/playlists. A successful create re-reads the
 * list from the server (screens-005 law: never a locally-appended row),
 * and every failure arm keeps the list intact with the shipped copy.
 */
final class PlaylistsScreenCreateTest extends TestCase
{
    private FakeTransport $transport;

    public function test_both_list_screens_advertise_the_new_key(): void
    {
        foreach (['playlists', 'collections'] as $kind) {
            $screen = $this->loadedListScreen($kind);
            self::assertStringContainsString(
                'n  new',
                $screen->view(),
                'the ' . $kind . ' hint bar must publish the create key it arms [S-console-once-14b].'
            );
        }
    }

    public function test_n_fetches_the_libraries_and_loads_the_picker(): void
    {
        $screen = $this->loadedListScreen('playlists');
        $this->queueLibraries();

        [$arm, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        self::assertNotNull($cmd, '`n` on a settled list arms the create flow');
        $msg = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(CreateLibrariesLoadedMsg::class, $msg);
        self::assertSame('GET', $this->transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries', $this->transport->requestAt(0)['url']);

        [$picker] = $arm->update($msg);
        $view = Ansi::strip($picker->view());
        self::assertStringContainsString('New playlist', $view, 'the picker names its purpose');
        self::assertStringContainsString('Movies', $view, 'the first library renders selected');
    }

    public function test_full_create_flow_posts_the_typed_name_and_reloads_from_the_server(): void
    {
        $screen = $this->loadedListScreen('playlists');
        $this->queueLibraries();
        $this->transport->json(200, ['collection' => ['id' => 'new-1']]);
        $this->transport->json(200, ['collections' => [
            ['id' => 'p1', 'name' => 'Road Trip', 'library_id' => 'L2'],
            ['id' => 'p0', 'name' => 'Old Mix', 'library_id' => 'L1'],
        ]]);

        [$arm, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        $loaded = $this->runBatch($cmd)[0];
        [$picker] = $arm->update($loaded);

        // Walk to the second library, then into the name prompt.
        [$picker] = $picker->update(new KeyMsg(KeyType::Down));
        [$naming] = $picker->update(new KeyMsg(KeyType::Enter));
        self::assertStringContainsString('Playlist name', Ansi::strip($naming->view()));

        foreach (['R', 'o', 'a', 'd'] as $rune) {
            [$naming] = $naming->update(new KeyMsg(KeyType::Char, $rune));
        }

        [$naming] = $naming->update(new KeyMsg(KeyType::Space, ' '));
        foreach (['T', 'r', 'i', 'p'] as $rune) {
            [$naming] = $naming->update(new KeyMsg(KeyType::Char, $rune));
        }

        [$submitting, $cmd] = $naming->update(new KeyMsg(KeyType::Enter));
        self::assertStringContainsString('Road Trip', Ansi::strip($submitting->view()), 'the submit phase shows what is being created');

        $created = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(PlaylistCreatedMsg::class, $created);
        self::assertSame('POST', $this->transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/playlists', $this->transport->requestAt(1)['url']);
        $body = json_decode((string) $this->transport->requestAt(1)['body'], true);
        self::assertSame('Road Trip', $body['name'], 'the typed name rides the wire');
        self::assertSame('L2', $body['library_id'], 'the picked library rides the wire');

        [$busy, $batch] = $submitting->update($created);
        self::assertTrue($busy->isLoading(), 'the reload puts the list back into its loading state');
        $msgs = $this->runBatch($batch);
        $toast = $msgs[0] ?? null;
        self::assertInstanceOf(ShowToastMsg::class, $toast, 'a success toast announces the created playlist');
        self::assertStringContainsString('Road Trip', (string) $toast->message);
        $reloaded = $msgs[1] ?? null;
        self::assertInstanceOf(PlaylistsLoadedMsg::class, $reloaded, 'the list re-reads from the server [screens-005]');
        self::assertSame('GET', $this->transport->requestAt(2)['method']);
        self::assertStringContainsString('/api/v1/collections', $this->transport->requestAt(2)['url']);

        [$done] = $busy->update($reloaded);
        self::assertSame(
            ['Road Trip', 'Old Mix'],
            array_map(static fn(MediaItem $i): string => $i->name, $done->items()),
            'the visible list is the server truth after the create'
        );
    }

    public function test_escape_walks_back_then_cancels_without_any_post(): void
    {
        $screen = $this->loadedListScreen('playlists');
        $this->queueLibraries();

        [$arm, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        [$picker] = $arm->update($this->runBatch($cmd)[0]);
        [$naming] = $picker->update(new KeyMsg(KeyType::Enter));

        // First Esc: back to the library picker, no cancel toast.
        [$back, $silent] = $naming->update(new KeyMsg(KeyType::Escape));
        self::assertNull($silent, 'walking back from the name prompt dispatches nothing');
        self::assertStringContainsString('Movies', Ansi::strip($back->view()));

        // Second Esc: tear the flow down with the cancel notice.
        [$out, $cmd] = $back->update(new KeyMsg(KeyType::Escape));
        $toast = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('cancel', strtolower((string) $toast->message));
        self::assertStringNotContainsString('New playlist', Ansi::strip($out->view()), 'the overlay is gone');
        self::assertSame(1, $this->transport->requestCount(), 'cancelling never touches the create route');
    }

    public function test_enter_with_an_empty_name_is_inert(): void
    {
        $screen = $this->loadedListScreen('playlists');
        $this->queueLibraries();

        [$arm, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        [$picker] = $arm->update($this->runBatch($cmd)[0]);
        [$naming] = $picker->update(new KeyMsg(KeyType::Enter));

        [$same, $none] = $naming->update(new KeyMsg(KeyType::Enter));
        self::assertNull($none, 'an empty name cannot dispatch a create');
        self::assertSame($naming, $same);
        self::assertSame(1, $this->transport->requestCount());
    }

    public function test_backspace_cuts_the_last_character(): void
    {
        $screen = $this->loadedListScreen('playlists');
        $this->queueLibraries();
        $this->transport->json(200, ['collection' => ['id' => 'new-1']]);
        $this->transport->json(200, ['collections' => []]);

        [$arm, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        [$picker] = $arm->update($this->runBatch($cmd)[0]);
        [$naming] = $picker->update(new KeyMsg(KeyType::Enter));
        [$naming] = $naming->update(new KeyMsg(KeyType::Char, 'a'));
        [$naming] = $naming->update(new KeyMsg(KeyType::Char, 'b'));
        [$naming] = $naming->update(new KeyMsg(KeyType::Backspace));

        [, $cmd] = $naming->update(new KeyMsg(KeyType::Enter));
        $this->runBatch($cmd);
        $body = json_decode((string) $this->transport->requestAt(1)['body'], true);
        self::assertSame('a', $body['name'], 'backspace cut the last codepoint, not a byte');
    }

    public function test_a_rejected_create_walks_back_to_the_name_and_keeps_the_list(): void
    {
        $screen = $this->loadedListScreen('playlists');
        $this->queueLibraries();
        $this->transport->fail(new ApiError('Forbidden', 403));

        [$arm, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        [$picker] = $arm->update($this->runBatch($cmd)[0]);
        [$naming] = $picker->update(new KeyMsg(KeyType::Enter));
        [$naming] = $naming->update(new KeyMsg(KeyType::Char, 'R'));

        [$submitting, $cmd] = $naming->update(new KeyMsg(KeyType::Enter));
        $failed = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(PlaylistCreateFailedMsg::class, $failed);
        self::assertSame(PlaylistCreateFailedMsg::STAGE_CREATE, $failed->stage);

        [$retry, $batchCmd] = $submitting->update($failed);
        $toast = $this->runBatch($batchCmd)[0] ?? null;
        self::assertInstanceOf(ShowToastMsg::class, $toast, 'the refusal is surfaced, never swallowed');
        self::assertStringContainsString('Playlist name', Ansi::strip($retry->view()), 'the name field returns for a retry');
        self::assertStringContainsString('R', Ansi::strip($retry->view()));
        self::assertCount(2, $retry->items(), 'a failed create never wipes the loaded list');
        self::assertFalse($retry->isLoading());
    }

    public function test_an_expired_session_on_create_surfaces_the_session_message(): void
    {
        $screen = $this->loadedListScreen('playlists');
        $this->queueLibraries();
        $this->transport->fail(new AuthError('Session expired', 401));

        [$arm, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        [$picker] = $arm->update($this->runBatch($cmd)[0]);
        [$naming] = $picker->update(new KeyMsg(KeyType::Enter));
        [$naming] = $naming->update(new KeyMsg(KeyType::Char, 'R'));

        [, $cmd] = $naming->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(SessionExpiredMsg::class, $msg, 'an expired session routes to the session arm, not a generic failure');
    }

    public function test_a_failed_library_fetch_tears_the_flow_down_with_a_toast(): void
    {
        $this->transport = (new FakeTransport())->fail(new ApiError('boom', 500));
        $screen = $this->loadInto(new ApiClient('https://srv', $this->transport), 'playlists');

        [$arm, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        $failed = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(PlaylistCreateFailedMsg::class, $failed);
        self::assertSame(PlaylistCreateFailedMsg::STAGE_LIBRARIES, $failed->stage);

        [$torn, $toastCmd] = $arm->update($failed);
        $toast = $this->runBatch($toastCmd)[0] ?? null;
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringNotContainsString('New playlist', Ansi::strip($torn->view()), 'the picker never materialised — the flow is gone');
    }

    public function test_empty_library_list_shows_the_notice_and_enter_is_inert(): void
    {
        $this->transport = (new FakeTransport())->json(200, ['libraries' => []]);
        $screen = $this->loadInto(new ApiClient('https://srv', $this->transport), 'playlists');

        [$arm, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        [$picker] = $arm->update($this->runBatch($cmd)[0]);
        $view = Ansi::strip($picker->view());
        self::assertStringContainsString('No libraries', $view, 'an empty library set explains why nothing can be created');

        [$same, $none] = $picker->update(new KeyMsg(KeyType::Enter));
        self::assertNull($none, 'Enter cannot advance without a single library');

        [$out, $cmd] = $picker->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(ShowToastMsg::class, $this->runBatch($cmd)[0] ?? null);
        self::assertSame(1, $this->transport->requestCount());
    }

    public function test_a_late_libraries_response_after_cancel_is_dropped(): void
    {
        $screen = $this->loadedListScreen('playlists');
        $this->queueLibraries();

        [$arm, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        $loaded = $this->runBatch($cmd)[0];
        [$out] = $arm->update(new KeyMsg(KeyType::Escape)); // cancel first (toast arm)

        [$after, $none] = $out->update($loaded);
        self::assertNull($none, 'a response for a cancelled flow is dropped');
        self::assertStringNotContainsString('New playlist', Ansi::strip($after->view()));
    }

    public function test_modified_n_and_modified_typing_are_inert(): void
    {
        $screen = $this->loadedListScreen('playlists');
        $this->queueLibraries();

        [$same, $none] = $screen->update(new KeyMsg(KeyType::Char, 'n', ctrl: true));
        self::assertNull($none, 'ctrl+n is a command chord, not the create key');
        self::assertSame($screen, $same);

        [$arm, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        [$picker] = $arm->update($this->runBatch($cmd)[0]);
        [$naming] = $picker->update(new KeyMsg(KeyType::Enter));

        [$unchanged, $none] = $naming->update(new KeyMsg(KeyType::Char, 'x', ctrl: true));
        self::assertNull($none, 'ctrl+char never accumulates into the name [M-CONSOLE-65]');
        self::assertSame($naming, $unchanged);
    }

    public function test_collections_screen_mirrors_the_create_flow(): void
    {
        $screen = $this->loadedListScreen('collections');
        $this->queueLibraries();
        $this->transport->json(200, ['collection' => ['id' => 'new-1']]);
        $this->transport->json(200, ['collections' => [
            ['id' => 'p1', 'name' => 'Mix', 'library_id' => 'L1'],
        ]]);

        [$arm, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        [$picker] = $arm->update($this->runBatch($cmd)[0]);
        [$naming] = $picker->update(new KeyMsg(KeyType::Enter));
        foreach (['M', 'i', 'x'] as $rune) {
            [$naming] = $naming->update(new KeyMsg(KeyType::Char, $rune));
        }

        [$submitting, $cmd] = $naming->update(new KeyMsg(KeyType::Enter));
        $created = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(PlaylistCreatedMsg::class, $created);
        $body = json_decode((string) $this->transport->requestAt(1)['body'], true);
        self::assertSame('Mix', $body['name']);
        self::assertSame('L1', $body['library_id']);

        [, $batch] = $submitting->update($created);
        $msgs = $this->runBatch($batch);
        self::assertInstanceOf(ShowToastMsg::class, $msgs[0] ?? null);
        self::assertInstanceOf(CollectionsLoadedMsg::class, $msgs[1] ?? null, 'the collections reload feeds its own loaded msg');
    }

    // ---- harness -------------------------------------------------------

    /** @param 'playlists'|'collections' $kind */
    private function loadedListScreen(string $kind): PlaylistsScreen|CollectionsScreen
    {
        // The list lands via a direct Loaded msg — no transport slot is
        // consumed here, so the queue starts with the flow's own responses.
        $this->transport = new FakeTransport();

        return $this->loadInto(new ApiClient('https://srv', $this->transport), $kind);
    }

    /** @param 'playlists'|'collections' $kind */
    private function loadInto(ApiClient $api, string $kind): PlaylistsScreen|CollectionsScreen
    {
        if ($kind === 'collections') {
            $screen = new CollectionsScreen($api, 80, 24);
            [$next] = $screen->update(new CollectionsLoadedMsg([
                MediaItem::fromArray(['id' => 'c1', 'name' => 'Alpha', 'type' => 'collection']),
                MediaItem::fromArray(['id' => 'c2', 'name' => 'Bravo', 'type' => 'collection']),
            ]));

            return $next;
        }

        $screen = new PlaylistsScreen($api, 80, 24);
        [$next] = $screen->update(new PlaylistsLoadedMsg([
            MediaItem::fromArray(['id' => 'p1', 'name' => 'Alpha', 'type' => 'playlist']),
            MediaItem::fromArray(['id' => 'p2', 'name' => 'Bravo', 'type' => 'playlist']),
        ]));

        return $next;
    }

    private function queueLibraries(): void
    {
        $this->transport->json(200, ['libraries' => [
            ['id' => 'L1', 'name' => 'Movies'],
            ['id' => 'L2', 'name' => 'Series'],
        ]]);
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
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    $msgs[] = $msg;
                }
            }

            return $msgs;
        }

        if ($result instanceof AsyncCmd) {
            $msg = $this->await($result->promise);

            return $msg instanceof Msg ? [$msg] : [];
        }

        return $result instanceof Msg ? [$result] : [];
    }

    private function runCmd(\Closure $cmd): ?Msg
    {
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    return $msg;
                }
            }

            return null;
        }
        if ($result instanceof AsyncCmd) {
            $msg = $this->await($result->promise);
            if ($msg instanceof BatchMsg) {
                foreach ($msg->cmds as $child) {
                    $innerMsg = $this->runCmd($child);
                    if ($innerMsg !== null) {
                        return $innerMsg;
                    }
                }

                return null;
            }

            return $msg;
        }

        return $result instanceof Msg ? $result : null;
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
