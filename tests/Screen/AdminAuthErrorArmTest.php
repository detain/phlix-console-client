<?php

/**
 * The AuthError → SessionExpired arm [phlix-console-admin-021].
 *
 * Every admin screen that touches the wire distinguishes an expired session
 * from a generic failure: the rejection arm reads `$e instanceof AuthError`
 * and yields a SessionExpiredMsg instead of its friendly failure message. The
 * friendly branch was tested on every screen; this arm was not — a regression
 * that folded session expiry back into a bare "Could not load …" line (which
 * sends the user to retry instead of re-authenticate) would have passed CI.
 *
 * Disk census at the split found seven admin screens whose per-screen tests
 * never asserted SessionExpiredMsg: metrics, watch-history, filesystem,
 * transcoding, plugin-update, duplicates (each its load arm; duplicates,
 * plugin-update and restart additionally their accepted-gate action arms),
 * and the server-restart gate. This file pins the arm uniformly: with a token
 * that has NO refresh secret, a 401 rejects as AuthError without a retry, so
 * exactly one rail call reaches the transport and the command must resolve to
 * SessionExpiredMsg. Each test also proves the request itself was made (the
 * arm fires on the real rail, not before it), and the contrast pins show a
 * non-auth failure keeps the friendly path — an unmoved error message on an
 * AuthError is what this class exists to catch.
 *
 * Helpers (await/runCmd/key) are the established screen-test idiom shared with
 * AdminDestructiveGateTest / AdminBackupScreenTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\Admin\AdminLibrariesClient;
use Phlix\Console\Api\Admin\AdminPluginsClient;
use Phlix\Console\Api\Admin\AdminTranscodingClient;
use Phlix\Console\Api\Admin\AdminMetricsClient;
use Phlix\Console\Api\Admin\AdminWatchHistoryClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminMetricsFailedMsg;
use Phlix\Console\Msg\AdminDuplicatesLoadedMsg;
use Phlix\Console\Msg\AdminMergeFailedMsg;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\DuplicateItem;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\AdminDuplicatesScreen;
use Phlix\Console\Screen\AdminFilesystemScreen;
use Phlix\Console\Screen\AdminMetricsScreen;
use Phlix\Console\Screen\AdminPluginUpdateScreen;
use Phlix\Console\Screen\AdminServerRestartScreen;
use Phlix\Console\Screen\AdminTranscodingScreen;
use Phlix\Console\Screen\AdminWatchHistoryScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Toast\ToastType;
use Phlix\Console\Tests\Support\PromiseHarness;

final class AdminAuthErrorArmTest extends TestCase
{
    use PromiseHarness;

    /**
     * An admin client whose token carries NO refresh secret: a 401 then rejects
     * as AuthError without a refresh retry, so the screen sees exactly one rail
     * call and one AuthError — the same no-refresh idiom the DLNA action test
     * uses.
     */
    private function adminWithNoRefresh(FakeTransport $transport): AdminClient
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminClient($api);
    }

    private function pluginsWithNoRefresh(FakeTransport $transport): AdminPluginsClient
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminPluginsClient($api);
    }

    private function transcodingWithNoRefresh(FakeTransport $transport): AdminTranscodingClient
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminTranscodingClient($api);
    }

    private function librariesWithNoRefresh(FakeTransport $transport): AdminLibrariesClient
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminLibrariesClient($api);
    }

    private function metricsWithNoRefresh(FakeTransport $transport): AdminMetricsClient
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminMetricsClient($api);
    }

    private function watchHistoryWithNoRefresh(FakeTransport $transport): AdminWatchHistoryClient
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminWatchHistoryClient($api);
    }

    private function key(string $rune): KeyMsg
    {
        return new KeyMsg(KeyType::Char, $rune);
    }

    /**
     * The expiry copy is the message every arm renders — pinned once here so a
     * Lang key rename cannot silently break every screen at once.
     */
    public function testTheSessionExpiryCopyResolvesThroughLang(): void
    {
        $copy = Lang::t('auth.session_expired');

        self::assertNotSame('auth.session_expired', $copy, 'Lang::t must resolve the key, not echo it');
        self::assertStringContainsStringIgnoringCase('expired', $copy);
    }

    // ---- load arms: init 401 → SessionExpired --------------------------

    public function testMetricsLoad401BecomesSessionExpiry(): void
    {
        // [finding console-admin-002] the load is a four-rail fan-out, so all
        // four legs are dispatched; the expiry is global and surfaces once
        // every leg has settled.
        $transport = (new FakeTransport())
            ->json(401, [])   // GET /metrics/snapshot
            ->json(401, [])   // GET /metrics/history
            ->json(401, [])   // GET /metrics/connections
            ->json(401, []);  // GET /metrics/routes
        $screen = new AdminMetricsScreen($this->metricsWithNoRefresh($transport), 120, 40);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(4, $transport->requestCount(), 'all four rails of the fan-out are dispatched');
        self::assertStringContainsString('/api/v1/admin/metrics/snapshot', $transport->requestAt(0)['url']);
    }

    public function testMetricsLoad500StaysTheFriendlyFailure(): void
    {
        // The snapshot leg (the fan-out's spine) 500s while the other three
        // answer; that is the load-failure path, not a half-rendered frame.
        $transport = (new FakeTransport())
            ->json(500, [])   // GET /metrics/snapshot (reject)
            ->json(200, ['success' => true, 'data' => []])
            ->json(200, ['success' => true, 'data' => []])
            ->json(200, ['success' => true, 'data' => []]);
        $screen = new AdminMetricsScreen($this->metricsWithNoRefresh($transport), 120, 40);

        $msg = $this->runCmd($screen->init());

        self::assertNotInstanceOf(SessionExpiredMsg::class, $msg, 'a server error must not masquerade as expiry');
        self::assertInstanceOf(AdminMetricsFailedMsg::class, $msg);
    }

    public function testWatchHistoryLoad401BecomesSessionExpiry(): void
    {
        $transport = (new FakeTransport())->json(401, []);
        $screen = new AdminWatchHistoryScreen($this->watchHistoryWithNoRefresh($transport), 120, 40);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(1, $transport->requestCount());
        self::assertStringContainsString('/api/v1/admin/watch-history', $transport->requestAt(0)['url']);
    }

    public function testFilesystemLoad401BecomesSessionExpiry(): void
    {
        $transport = (new FakeTransport())->json(401, []);
        $screen = new AdminFilesystemScreen($this->adminWithNoRefresh($transport), 120, 40);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(1, $transport->requestCount(), 'the roots view is the no-param browse request');
        self::assertStringContainsString('/api/v1/admin/fs/browse', $transport->requestAt(0)['url']);
    }

    public function testTranscodingLoad401BecomesSessionExpiry(): void
    {
        $transport = (new FakeTransport())
            ->json(401, [])   // GET /transcoding/accelerators
            ->json(401, []);  // GET /transcoding/tone-mapping
        $screen = new AdminTranscodingScreen($this->transcodingWithNoRefresh($transport), 120, 40);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(2, $transport->requestCount(), 'both halves of the fan-out are dispatched');
        self::assertStringContainsString('/api/v1/admin/transcoding/accelerators', $transport->requestAt(0)['url']);
        self::assertStringContainsString('/api/v1/admin/transcoding/tone-mapping', $transport->requestAt(1)['url']);
    }

    public function testPluginUpdateLoad401BecomesSessionExpiry(): void
    {
        $transport = (new FakeTransport())
            ->json(401, [])   // GET /plugins/updates
            ->json(401, [])   // GET /plugins/auto-update
            ->json(401, []);  // GET /plugins/catalog/channel
        $screen = new AdminPluginUpdateScreen($this->pluginsWithNoRefresh($transport), 120, 40);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(3, $transport->requestCount(), 'all three fan-out rails are dispatched');
        self::assertStringContainsString('/api/v1/admin/plugins/updates', $transport->requestAt(0)['url']);
    }

    public function testDuplicatesLoad401BecomesSessionExpiry(): void
    {
        $transport = (new FakeTransport())->json(401, []);
        $screen = new AdminDuplicatesScreen($this->librariesWithNoRefresh($transport), 'l1', 100, 30);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(1, $transport->requestCount());
        self::assertStringContainsString('/api/v1/admin/libraries/l1/duplicates', $transport->requestAt(0)['url']);
    }

    // ---- accepted-gate action arms: 401 after the mutation fires --------

    /** @param list<DuplicateGroup> $groups Load state injected without any request */
    private function duplicatesLoaded(FakeTransport $transport, array $groups): AdminDuplicatesScreen
    {
        $screen = new AdminDuplicatesScreen($this->librariesWithNoRefresh($transport), 'l1', 100, 30);
        /** @var AdminDuplicatesScreen $ready */
        [$ready] = $screen->update(new AdminDuplicatesLoadedMsg('l1', $groups));

        return $ready;
    }

    public function testMergeGateAcceptThen401BecomesSessionExpiry(): void
    {
        $transport = (new FakeTransport())->json(401, []); // POST /api/v1/admin/media/merge (reject)
        $group = new DuplicateGroup('k', 'movie', 'l1', new DuplicateItem('m1', 'Big'), [
            new DuplicateItem('m2', 'd1'),
            new DuplicateItem('m3', 'd2'),
        ]);
        $screen = $this->duplicatesLoaded($transport, [$group]);

        [$open] = $screen->update(new KeyMsg(KeyType::Enter));
        [$armed] = $open->update($this->key('m'));
        $typed = $armed;
        foreach (str_split('merg') as $rune) {
            [$typed, $cmd] = $typed->update($this->key($rune));
            self::assertNull($cmd, 'the gate stays silent until the word completes');
        }
        /** @var AdminDuplicatesScreen $busy */
        [$busy, $fire] = $typed->update($this->key('e'));
        self::assertNotNull($fire);

        $msg = $this->runCmd($fire);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(1, $transport->requestCount(), 'the accepted merge is exactly one POST, no retry');
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/media/merge', $transport->requestAt(0)['url']);
    }

    public function testMergeGateAcceptThen403StaysTheFriendlyToast(): void
    {
        $transport = (new FakeTransport())->json(403, ['error' => 'nope']);
        $group = new DuplicateGroup('k', 'movie', 'l1', new DuplicateItem('m1', 'Big'), [
            new DuplicateItem('m2', 'd1'),
        ]);
        $screen = $this->duplicatesLoaded($transport, [$group]);

        [$open] = $screen->update(new KeyMsg(KeyType::Enter));
        [$armed] = $open->update($this->key('m'));
        $typed = $armed;
        foreach (str_split('merg') as $rune) {
            [$typed] = $typed->update($this->key($rune));
        }
        [$busy, $fire] = $typed->update($this->key('e'));

        // [phlix-console-admin-008] the rail settles the merge through the
        // screen's own failure Msg; the handler keeps the toast AND records
        // the sentence in-panel, so the friendly disclosure did not move.
        $msg = $this->runCmd($fire);
        self::assertInstanceOf(AdminMergeFailedMsg::class, $msg, 'a forbidden merge settles as the screen failure Msg, not expiry');

        [$failed, $toastCmd] = $busy->update($msg);
        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsStringIgnoringCase('Merge failed', $toast->message);
        self::assertStringContainsStringIgnoringCase('Merge failed', $failed->view(), 'the failure is visible in-panel too');
    }

    public function testRestartGateAcceptThen401BecomesSessionExpiry(): void
    {
        $transport = (new FakeTransport())->json(401, []); // POST /api/v1/admin/restart (reject)
        $screen = new AdminServerRestartScreen($this->adminWithNoRefresh($transport));

        [$armed] = $screen->update($this->key('r'));
        $typed = $armed;
        foreach (str_split('restart') as $rune) {
            [$typed] = $typed->update($this->key($rune));
        }
        /** @var AdminServerRestartScreen $busy */
        [$busy, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($busy->isRestarting());

        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(1, $transport->requestCount(), 'the accepted restart is exactly one POST, no retry');
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/restart', $transport->requestAt(0)['url']);
    }

    public function testPluginAutoUpdateToggle401BecomesSessionExpiry(): void
    {
        $transport = (new FakeTransport())->json(401, []); // PUT /plugins/auto-update (reject)
        $screen = new AdminPluginUpdateScreen($this->pluginsWithNoRefresh($transport), 120, 40);

        // 'a' is ungated on this screen — it fires directly (only apply and the
        // channel picker are gated), so a no-refresh 401 must reach SessionExpired.
        [, $cmd] = $screen->update($this->key('a'));
        self::assertNotNull($cmd);

        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(1, $transport->requestCount());
        self::assertStringContainsString('/api/v1/admin/plugins/auto-update', $transport->requestAt(0)['url']);
    }

    public function testPluginApplyGateAcceptThen401BecomesSessionExpiry(): void
    {
        $transport = (new FakeTransport())->json(401, []); // POST /plugins/updates/apply (reject)
        $screen = new AdminPluginUpdateScreen($this->pluginsWithNoRefresh($transport), 120, 40);

        [$armed] = $screen->update($this->key('u'));
        $typed = $armed;
        foreach (str_split('update') as $rune) {
            [$typed] = $typed->update($this->key($rune));
        }
        /** @var AdminPluginUpdateScreen $busy */
        [$busy, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($cmd, 'Enter on the completed word dispatches the apply');

        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(1, $transport->requestCount());
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/updates/apply', $transport->requestAt(0)['url']);
    }

    public function testPluginChannelChoice401BecomesSessionExpiry(): void
    {
        $transport = (new FakeTransport())->json(401, []); // PUT /plugins/catalog/channel (reject)
        $screen = new AdminPluginUpdateScreen($this->pluginsWithNoRefresh($transport), 120, 40);

        // [S-admin-15b r1 carry] The channel picker's set-rail was the one arm
        // the split census left without SessionExpired conviction: 'c' arms the
        // two-option picker, a modifier-free rune dispatches the CHOSEN value,
        // and that rejection must read as expiry, not the friendly failure.
        [$armed] = $screen->update($this->key('c'));
        [, $cmd] = $armed->update($this->key('d'));
        self::assertNotNull($cmd, 'the dev choice dispatches the channel PUT');

        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(1, $transport->requestCount(), 'the accepted switch is exactly one PUT, no retry');
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/catalog/channel', $transport->requestAt(0)['url']);
    }

    // ---- command runners (AdminDestructiveGateTest idiom) ---------------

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
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof Msg ? $msg : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    /** @return list<Msg> */
    private function collectCmd(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            $out = [];
            foreach ($result->cmds as $child) {
                foreach ($this->collectCmd($child) as $msg) {
                    $out[] = $msg;
                }
            }

            return $out;
        }
        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof Msg ? [$msg] : [];
        }

        return $result instanceof Msg ? [$result] : [];
    }
}
