<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminFilesystemFailedMsg;
use Phlix\Console\Msg\AdminFilesystemLoadedMsg;
use Phlix\Console\Screen\AdminFilesystemScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * S406 fix-round guard: the roots view's local '/' sentinel must NEVER ride
 * the wire. The server's fs/browse rail jails a literal '/' against its
 * configured browse roots (403 unless '/' is itself a root) and only the
 * empty-path request answers with the roots list, so `r`-refresh and ←-back
 * onto the roots view must both re-send the no-param request.
 */
final class AdminFilesystemScreenTest extends TestCase
{
    /**
     * Real FsBrowseController wire shapes: the roots view answers with
     * data.path null; a jailed directory echoes its realpath.
     *
     * @return array<string,mixed>
     */
    private function rootsBody(): array
    {
        return [
            'success' => true,
            'data' => [
                'path' => null,
                'parent' => null,
                'entries' => [['name' => 'media', 'path' => '/srv/media']],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function dirBody(): array
    {
        return [
            'success' => true,
            'data' => [
                'path' => '/srv/media',
                'parent' => null,
                'entries' => [],
            ],
        ];
    }

    private function screenWith(FakeTransport $transport): AdminFilesystemScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminFilesystemScreen(new AdminClient($api), cols: 120, rows: 40);
    }

    public function testTheRootsSentinelIsNeverPutOnTheWire(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->rootsBody())
            ->json(200, $this->rootsBody())
            ->json(200, $this->dirBody())
            ->json(200, $this->rootsBody());

        $screen = $this->screenWith($transport);
        $loaded = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminFilesystemLoadedMsg::class, $loaded);
        [$screen] = $screen->update($loaded);
        self::assertSame('/', $screen->currentPath(), 'the roots view shows the local sentinel');
        self::assertStringNotContainsString(
            'path=',
            $transport->requestAt(0)['url'],
            'the opening roots request is param-less',
        );

        // Leg 1: 'r' on the roots view re-fetches via currentPath '/' → the
        // sentinel must be normalized to the NO-PARAM roots request.
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        $loaded = $this->runCmd($cmd);
        self::assertInstanceOf(AdminFilesystemLoadedMsg::class, $loaded);
        [$screen] = $screen->update($loaded);
        self::assertStringContainsString('/api/v1/admin/fs/browse', $transport->requestAt(1)['url']);
        self::assertStringNotContainsString(
            'path=',
            $transport->requestAt(1)['url'],
            "the roots sentinel '/' must not ride the wire — the server jails a literal '/' (403)",
        );

        // Leg 2: a REAL directory still rides as path=… (the normalization is surgical).
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $loaded = $this->runCmd($cmd);
        self::assertInstanceOf(AdminFilesystemLoadedMsg::class, $loaded);
        [$screen] = $screen->update($loaded);
        self::assertSame('/srv/media', $screen->currentPath());
        self::assertStringContainsString('path=%2Fsrv%2Fmedia', $transport->requestAt(2)['url']);

        // Leg 3: ← pops the '/' sentinel off the history; the up-fetch is
        // likewise re-sent as the no-param roots request.
        [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Left));
        $loaded = $this->runCmd($cmd);
        self::assertInstanceOf(AdminFilesystemLoadedMsg::class, $loaded);
        self::assertSame('/', $loaded->currentPath, 'the header keeps the local sentinel');
        self::assertStringContainsString('/api/v1/admin/fs/browse', $transport->requestAt(3)['url']);
        self::assertStringNotContainsString(
            'path=',
            $transport->requestAt(3)['url'],
            'up-navigation onto the roots sentinel must not send path=/ either',
        );
    }

    /**
     * S-admin-11: navigation fetches are serialized. While an Enter dispatch
     * is unanswered, a second Enter must stack nothing onto the wire — the
     * busy screen absorbs the key. Leaving the returned cmd unrun is the true
     * in-flight simulation: the app only resolves a response once the cmd has
     * run, so nothing lands for the path the screen now shows.
     */
    public function testEnterIsBlockedWhileANavigationFetchIsInFlight(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->rootsBody())
            ->json(200, $this->dirBody());

        $screen = $this->screenWith($transport);
        $loaded = $this->runCmd($screen->init());
        [$screen] = $screen->update($loaded);
        self::assertTrue($screen->isLoaded());

        [$nav, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertInstanceOf(\Closure::class, $cmd);
        self::assertSame('/srv/media', $nav->currentPath());
        self::assertTrue($nav->isBusy(), 'the dispatch arms the busy flag');
        self::assertFalse($nav->isLoaded(), 'a pending view is not a loaded view');

        [$again, $stacked] = $nav->update(new KeyMsg(KeyType::Enter));
        self::assertNull($stacked, 'Enter is ignored while a navigation fetch is in flight');
        self::assertSame($nav, $again);
        self::assertSame(1, $transport->requestCount(), 'the gated Enter put nothing on the wire');

        $loaded = $this->runCmd($cmd);
        self::assertInstanceOf(AdminFilesystemLoadedMsg::class, $loaded);
        [$final] = $nav->update($loaded);
        self::assertTrue($final->isLoaded());
        self::assertFalse($final->isBusy(), 'the landing response releases the flag');
        self::assertSame('/srv/media', $final->currentPath());
    }

    /**
     * S-admin-11: ← cannot pop the history underneath an unanswered
     * navigation fetch; once the fetch lands, ← is the live route again.
     */
    public function testLeftIsBlockedWhileANavigationFetchIsInFlight(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->rootsBody())
            ->json(200, $this->dirBody())
            ->json(200, $this->rootsBody());

        $screen = $this->screenWith($transport);
        $loaded = $this->runCmd($screen->init());
        [$screen] = $screen->update($loaded);

        [$nav, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertInstanceOf(\Closure::class, $cmd);

        [$blocked, $stacked] = $nav->update(new KeyMsg(KeyType::Left));
        self::assertNull($stacked, '← cannot interleave a second navigation under a pending one');
        self::assertSame($nav, $blocked);
        self::assertSame(1, $transport->requestCount());

        $loaded = $this->runCmd($cmd);
        [$at] = $nav->update($loaded);
        self::assertTrue($at->isLoaded());
        self::assertFalse($at->isBusy());

        [$up, $upCmd] = $at->update(new KeyMsg(KeyType::Left));
        self::assertInstanceOf(\Closure::class, $upCmd);
        self::assertSame('/', $up->currentPath());
    }

    /**
     * S-admin-11 loaded-flag honesty: a FAILED fetch is not a loaded view.
     * The error branch renders the retry hint, Enter cannot act on the
     * hidden list, and the busy flag releases so `r`/← stay live.
     */
    public function testAFailedFetchKeepsTheLoadedFlagFalse(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('boom'));

        $screen = $this->screenWith($transport);
        $failed = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminFilesystemFailedMsg::class, $failed);

        [$errorState] = $screen->update($failed);
        self::assertFalse($errorState->isLoaded(), 'a failed fetch never masquerades as a loaded view');
        self::assertSame('Could not load the filesystem.', $errorState->error());
        self::assertFalse($errorState->isBusy(), 'the failure releases the flag so r and ← can fire');
        self::assertStringContainsString('Press r to retry.', $errorState->view());

        [, $enterCmd] = $errorState->update(new KeyMsg(KeyType::Enter));
        self::assertNull($enterCmd, 'Enter cannot act on a hidden entry list');
    }

    /**
     * S-admin-11 response supersede: a loaded message whose requested path
     * is not the path the screen shows now is dropped whole — it can never
     * stamp stale entries under a newer currentPath.
     */
    public function testAStaleBrowseResponseIsSupersededNotApplied(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->rootsBody())
            ->json(200, $this->dirBody());

        $screen = $this->screenWith($transport);
        $loaded = $this->runCmd($screen->init());
        [$screen] = $screen->update($loaded);

        [$nav, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $loaded = $this->runCmd($cmd);
        [$at] = $nav->update($loaded);
        self::assertSame('/srv/media', $at->currentPath());
        self::assertSame([], $at->entries());

        $stale = new AdminFilesystemLoadedMsg(
            [['name' => 'media', 'path' => '/srv/media', 'type' => 'dir', 'size' => 0, 'modified' => '']],
            '/',
        );
        [$after, $cmd] = $at->update($stale);
        self::assertSame($at, $after, 'the stale response is dropped, not applied');
        self::assertNull($cmd);
        self::assertSame('/srv/media', $after->currentPath(), 'entries and header cannot desync');
        self::assertSame([], $after->entries(), 'the stale roots row never leaked into the shown directory');
        self::assertTrue($after->isLoaded());
        self::assertFalse($after->isBusy());
    }

    /**
     * S-admin-11 clone-then-mutate: navigateUp pops the CLONE's history, never
     * the live screen's. Under the old pop-before-clone order, one ← from a
     * loaded screen emptied that screen's own history, so a second ← dispatched
     * from it was a silent no-op. Both must still answer with a fetch.
     */
    public function testNavigateUpPopsTheClonesHistoryNotTheLiveScreens(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->rootsBody())
            ->json(200, $this->dirBody())
            ->json(200, $this->rootsBody())
            ->json(200, $this->rootsBody());

        $screen = $this->screenWith($transport);
        $loaded = $this->runCmd($screen->init());
        [$screen] = $screen->update($loaded);
        [$nav, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $loaded = $this->runCmd($cmd);
        [$at] = $nav->update($loaded);
        self::assertSame('/srv/media', $at->currentPath());

        [$up1, $upCmd1] = $at->update(new KeyMsg(KeyType::Left));
        self::assertInstanceOf(\Closure::class, $upCmd1);
        self::assertSame('/', $up1->currentPath());

        [$up2, $upCmd2] = $at->update(new KeyMsg(KeyType::Left));
        self::assertNotNull($upCmd2, '← from the original screen still has its history');
        self::assertSame('/', $up2->currentPath());

        $loaded1 = $this->runCmd($upCmd1);
        self::assertInstanceOf(AdminFilesystemLoadedMsg::class, $loaded1);
        self::assertSame('/', $loaded1->currentPath);
        $loaded2 = $this->runCmd($upCmd2);
        self::assertInstanceOf(AdminFilesystemLoadedMsg::class, $loaded2);
        self::assertSame(4, $transport->requestCount(), 'both ← dispatches hit the wire once each');
    }

    /**
     * S-admin-11: `r` refetches the path already shown, so it stays live while
     * a navigation fetch is in flight — the operator can always re-drive the
     * visible view, and the answer carries that path so the supersede accepts it.
     */
    public function testRefreshStaysLiveWhileANavigationFetchIsInFlight(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->rootsBody())
            ->json(200, $this->dirBody());

        $screen = $this->screenWith($transport);
        $loaded = $this->runCmd($screen->init());
        [$screen] = $screen->update($loaded);

        [$nav, $enterCmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($nav->isBusy());
        unset($enterCmd);

        [$refreshed, $refreshCmd] = $nav->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertInstanceOf(\Closure::class, $refreshCmd, 'r is never gated by the busy flag');

        $loaded = $this->runCmd($refreshCmd);
        self::assertInstanceOf(AdminFilesystemLoadedMsg::class, $loaded);
        self::assertSame('/srv/media', $loaded->currentPath);
        [$applied] = $nav->update($loaded);
        self::assertTrue($applied->isLoaded());
        self::assertFalse($applied->isBusy());
        self::assertSame(2, $transport->requestCount(), 'init plus the refetch — the gated Enter sent nothing');
    }

    /**
     * S-admin-11: `r` from the error branch returns the view to the loading
     * state (error cleared, flag re-armed) and the successful retry restores
     * the loaded view with no residue of the failure.
     */
    public function testRefreshClearsTheErrorStateAndRetries(): void
    {
        $transport = (new FakeTransport())
            ->fail(new \RuntimeException('boom'))
            ->json(200, $this->rootsBody());

        $screen = $this->screenWith($transport);
        $failed = $this->runCmd($screen->init());
        [$errorState] = $screen->update($failed);
        self::assertFalse($errorState->isLoaded());

        [$retry, $cmd] = $errorState->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertInstanceOf(\Closure::class, $cmd);
        self::assertNull($retry->error(), 'the retry re-enters the loading state with the error cleared');
        self::assertFalse($retry->isLoaded());
        self::assertTrue($retry->isBusy());

        $loaded = $this->runCmd($cmd);
        self::assertInstanceOf(AdminFilesystemLoadedMsg::class, $loaded);
        [$recovered] = $retry->update($loaded);
        self::assertTrue($recovered->isLoaded());
        self::assertNull($recovered->error());
        self::assertFalse($recovered->isBusy());
    }

    /**
     * S-admin-11: Enter stays gated until the first list actually lands —
     * there is nothing to act on while the opening fetch is unanswered.
     */
    public function testEnterIsGatedUntilTheFirstLoadLands(): void
    {
        $transport = (new FakeTransport())->json(200, $this->rootsBody());

        $screen = $this->screenWith($transport);
        $cmd = $screen->init();

        [, $enterCmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertNull($enterCmd, 'Enter cannot act before the first list lands');
        self::assertSame(0, $transport->requestCount(), 'the gated Enter put nothing on the wire');

        $loaded = $this->runCmd($cmd);
        [$at] = $screen->update($loaded);
        [, $navCmd] = $at->update(new KeyMsg(KeyType::Enter));
        self::assertInstanceOf(\Closure::class, $navCmd, 'once the roots view is loaded the rail opens up');
    }

    /**
     * console-admin-053 / S-cadmin-038: the file branch is live. A row the
     * server labels a file renders its name with the byte size (no dir
     * slash, no accent) and Enter on it dispatches nothing — the dir-only
     * constants the client mapping used to hardcode made this arm
     * unreachable, so every row painted as a directory regardless.
     */
    public function testAFileRowRendersAsAFileAndCannotBeEntered(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'path' => '/srv/media',
                'parent' => null,
                'entries' => [
                    ['name' => 'movies', 'path' => '/srv/media/movies', 'type' => 'dir'],
                    ['name' => 'movie.mkv', 'path' => '/srv/media/movie.mkv', 'type' => 'file', 'size' => 1234567],
                ],
            ],
        ]);

        $screen = $this->screenWith($transport);
        $loaded = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminFilesystemLoadedMsg::class, $loaded);
        [$screen] = $screen->update($loaded);
        self::assertSame('file', $screen->entries()[1]['type'], 'the server type rides through to the screen');

        $view = $screen->view();
        self::assertStringContainsString('movie.mkv  1.2 MiB', $view, 'the unselected file row paints name + human size');
        self::assertStringNotContainsString('movie.mkv/', $view, 'a file row never gets the dir slash');

        // Select the file row: Enter must be a no-op, not a navigation.
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $screen->selectedIndex());
        [$at, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertNull($cmd, 'Enter on a file row dispatches nothing');
        self::assertSame('/', $at->currentPath(), 'the screen stays on the path it loaded');
        self::assertSame(1, $transport->requestCount(), 'no second request rode the wire');
    }

    // ---- helpers (mirrors the AdminLibrariesScreenTest idiom) ----------

    private function runCmd(?\Closure $cmd): ?Msg
    {
        if ($cmd === null) {
            return null;
        }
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

            return $msg instanceof Msg ? $msg : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null];
        $promise->then(function ($value) use (&$state): void {
            $state['value'] = $value;
            $state['done'] = true;
            Loop::stop();
        });

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        return $state['value'];
    }
}
