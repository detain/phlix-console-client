<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminAuthProvidersClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\AuthProviderState;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminAuthProvidersFailedMsg;
use Phlix\Console\Msg\AdminAuthProvidersLoadedMsg;
use Phlix\Console\Msg\AdminAuthProvidersToggledMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\AdminAuthProvidersScreen;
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
 * Pins for AdminAuthProvidersScreen's wire truth: server rows carry
 * {name, enabled, supports_authentication, live} and NO 'configured' key, so
 * the table surfaces the LIVE state (with the legacy supports_authentication
 * fallback) — the old 'Configured' column was a permanent 'No'. Provider rows
 * are raw server data: every read is guarded, and a row missing its name
 * renders and toggles without a TypeError.
 *
 * Toggle law (S-admin-07): the enable/disable request is DEFERRED — it starts
 * when the returned Cmd runs, never during key handling; an enable fires
 * directly, a disable arms an inline (y/n) confirm (lockout-adjacent); the
 * busy gate lets a double-'e' send exactly one request; and a successful
 * toggle RE-FETCHES the list so the rows update in place instead of the table
 * blanking on an empty LoadedMsg.
 */
final class AdminAuthProvidersScreenTest extends TestCase
{
    /** The controller's real bare reply: three rows in server shapes. */
    private function providersPayload(): array
    {
        return [
            'providers' => [
                // oidc: live and enabled (new-server row: live == supports_authentication).
                ['name' => 'oidc', 'supports_authentication' => true, 'live' => true, 'enabled' => true],
                // ldap: persisted-enabled but not live (configured, unusable) — the honesty case.
                ['name' => 'ldap', 'supports_authentication' => false, 'live' => false, 'enabled' => true],
                // github: OLD-server row — no `live` key, only the legacy supports_authentication.
                ['name' => 'github', 'supports_authentication' => true, 'enabled' => false],
            ],
        ];
    }

    private function screenWith(FakeTransport $transport): AdminAuthProvidersScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminAuthProvidersScreen(new AdminAuthProvidersClient($api), cols: 120, rows: 40);
    }

    /** A screen whose token has NO refresh token, so a 401 is not retried. */
    private function screenWithNoRefresh(FakeTransport $transport): AdminAuthProvidersScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminAuthProvidersScreen(new AdminAuthProvidersClient($api), cols: 120, rows: 40);
    }

    /** Drive init → the loaded Msg, then apply it. */
    private function loaded(FakeTransport $transport): AdminAuthProvidersScreen
    {
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminAuthProvidersLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    // ---- init / loading / error ----------------------------------------

    public function testInitFetchesTheProviderList(): void
    {
        $transport = (new FakeTransport())->json(200, $this->providersPayload());
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(AdminAuthProvidersLoadedMsg::class, $msg);
        self::assertCount(3, $msg->providers);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/auth-providers', $transport->requestAt(0)['url']);
    }

    public function testLoadingStateBeforeTheList(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->providersPayload()));

        self::assertTrue($screen->isLoading());
        self::assertStringContainsString('Loading auth providers', $screen->view());
    }

    public function testFetchFailureShowsAnErrorAndRetryHint(): void
    {
        $transport = (new FakeTransport())->json(500, ['error' => 'boom']);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminAuthProvidersFailedMsg::class, $msg);

        [$next] = $screen->update($msg);
        self::assertFalse($next->isLoading());
        self::assertNotNull($next->error());
        self::assertStringContainsString('Could not load', $next->view());
        self::assertStringContainsString('Press r to retry', $next->view());
    }

    public function testFetchAuthErrorSurfacesASessionExpiry(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);
        $screen = $this->screenWithNoRefresh($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    public function testEmptyListRendersTheEmptyNotice(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, ['providers' => []]));

        self::assertStringContainsString('No auth providers registered', $screen->view());
    }

    // ---- the Live column (wire truth) ----------------------------------

    public function testRendersTheLiveColumnNotThePhantomConfiguredOne(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->providersPayload()));

        $view = $screen->view();
        self::assertStringContainsString('Provider', $view);
        self::assertStringContainsString('Enabled', $view);
        self::assertStringContainsString('Live', $view);
        // The server never emits a `configured` key — the old column lied.
        self::assertStringNotContainsString('Configured', $view);

        self::assertStringContainsString('Oidc', $view);
        self::assertStringContainsString('Ldap', $view);
        self::assertStringContainsString('Github', $view);
    }

    public function testLiveCellReadsLiveAndFallsBackToTheLegacySupportsAuthenticationKey(): void
    {
        // The rail now hands typed rows; construct them the way the rail
        // parses server data so each row's projection is pinned on its own.
        $screen = $this->loaded((new FakeTransport())->json(200, $this->providersPayload()));

        $oidc = $screen->update(new AdminAuthProvidersLoadedMsg(AuthProviderState::listFromArray([
            ['name' => 'oidc', 'supports_authentication' => true, 'live' => true, 'enabled' => true],
        ])))[0];
        self::assertStringContainsString('Yes', $oidc->view());

        $ldap = $screen->update(new AdminAuthProvidersLoadedMsg(AuthProviderState::listFromArray([
            ['name' => 'ldap', 'supports_authentication' => false, 'live' => false, 'enabled' => true],
        ])))[0];
        // Enabled Yes but Live No — the configured-but-unusable case the old
        // column could never show.
        self::assertSame('No', $this->liveCell($ldap->view()));

        // Pre-`live` server row: only the legacy key exists and must be read.
        $github = $screen->update(new AdminAuthProvidersLoadedMsg(AuthProviderState::listFromArray([
            ['name' => 'github', 'supports_authentication' => true, 'enabled' => false],
        ])))[0];
        self::assertSame('Yes', $this->liveCell($github->view()));
    }

    // ---- guarded row reads -------------------------------------------

    public function testARowWithoutEitherLiveIndicatorRendersNoWithoutAWarning(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->providersPayload()));

        // A hostile-ish server row carrying neither name nor either live key:
        // the DTO fallback chain short-circuits to false and the typed screen
        // read never warns. Rows are parsed through listFromArray (the rail's
        // exact path) so the boundary itself is under test here.
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            [$bare] = $screen->update(new AdminAuthProvidersLoadedMsg(
                AuthProviderState::listFromArray([['enabled' => true]]),
            ));
            $view = $bare->view();
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings, 'the live fallback chain stays warning-free on bare rows');
        self::assertSame('No', $this->liveCell($view));
    }

    public function testARowWithoutANameRendersAndTogglesWithoutATypeError(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->providersPayload()));

        // A server row missing 'name': the boundary coerces it to '', the
        // screen renders the empty label without dereferencing anything hard.
        [$named] = $screen->update(new AdminAuthProvidersLoadedMsg(
            AuthProviderState::listFromArray([['enabled' => true, 'live' => true]]),
        ));
        $view = $named->view();
        self::assertStringContainsString('Yes', $view);
        self::assertCount(1, $named->providers());

        // An unaddressable row cannot toggle: no command, no second request.
        [$next, $cmd] = $named->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertSame($named, $next);
        self::assertNull($cmd);

        // A non-scalar name is likewise coerced at the boundary, never cast hard.
        [$hostile, $hostileCmd] = $screen->update(new AdminAuthProvidersLoadedMsg(
            AuthProviderState::listFromArray([
                ['name' => ['nested'], 'enabled' => true, 'live' => true],
            ]),
        ));
        self::assertIsString($hostile->view());
        self::assertNull($hostileCmd);
    }

    // ---- toggle -------------------------------------------------------

    public function testDisablingArmsAnInlineConfirmAndSendsNoRequestYet(): void
    {
        $transport = (new FakeTransport())->json(200, $this->providersPayload()); // init only
        $screen = $this->loaded($transport);

        // oidc (index 0) is enabled: 'e' arms the question, it does not fire.
        [$armed, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        self::assertNull($cmd);
        self::assertSame('oidc', $armed->pendingDisable());
        self::assertFalse($armed->isToggling());
        self::assertSame(1, $transport->requestCount(), 'arming sends nothing');
        self::assertStringContainsString("Disable 'oidc'?", $armed->view());
        self::assertStringContainsString('(y/n)', $armed->view());

        // A second 'e' while armed is swallowed — still no request.
        [$still, $again] = $armed->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertNull($again);
        self::assertSame(1, $transport->requestCount());

        // Esc dismisses the question; it does not navigate away.
        [$dismissed, $navCmd] = $armed->update(new KeyMsg(KeyType::Escape));
        self::assertNull($dismissed->pendingDisable());
        self::assertNull($navCmd);

        // 'q' while armed is captured by the confirm too (no back nav).
        [$afterQ, $qCmd] = $armed->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertNull($qCmd);
        self::assertSame('oidc', $afterQ->pendingDisable());
    }

    public function testConfirmYPostsDisableThenRefetchesKeepingRowsVisible(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->providersPayload())   // init
            ->json(200, ['success' => true])         // disable
            ->json(200, $this->providersPayload());  // authoritative refetch
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        [$busy, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));

        self::assertNotNull($cmd);
        self::assertTrue($busy->isToggling());
        self::assertNull($busy->pendingDisable());
        self::assertSame(1, $transport->requestCount(), 'the request is deferred until the Cmd runs');

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminAuthProvidersToggledMsg::class, $msg);
        self::assertSame('POST', $transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/admin/auth-providers/oidc/disable', $transport->requestAt(1)['url']);

        // Success re-issues the list GET instead of blanking the table.
        [$refetching, $fetchCmd] = $busy->update($msg);
        self::assertNotNull($fetchCmd);
        self::assertFalse($refetching->isLoading(), 'rows stay visible while the refetch is in flight');
        self::assertTrue($refetching->isToggling());
        $view = $refetching->view();
        self::assertStringContainsString('Oidc', $view);
        self::assertStringContainsString('Ldap', $view);
        self::assertStringNotContainsString('No auth providers registered', $view);
        self::assertStringContainsString('Toggling provider', $view);

        // Still in flight on the refetch leg: 'e' stays gated.
        [$during, $stray] = $refetching->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertSame($refetching, $during);
        self::assertNull($stray);

        $loadedMsg = $this->runCmd($fetchCmd);
        self::assertInstanceOf(AdminAuthProvidersLoadedMsg::class, $loadedMsg);
        self::assertSame('GET', $transport->requestAt(2)['method']);
        self::assertStringContainsString('/api/v1/admin/auth-providers', $transport->requestAt(2)['url']);

        [$settled] = $refetching->update($loadedMsg);
        self::assertCount(3, $settled->providers(), 'the refetched rows land');
        self::assertFalse($settled->isToggling());
        self::assertSame(3, $transport->requestCount());
    }

    public function testEnablingFiresWithoutAConfirmAndIsDeferredToTheCmd(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->providersPayload())   // init
            ->json(200, ['success' => true]);        // enable
        $screen = $this->loaded($transport);

        // Move the cursor to the github row (index 2, enabled=false).
        [$atGithub] = $screen->update(new KeyMsg(KeyType::Down));
        [$atGithub] = $atGithub->update(new KeyMsg(KeyType::Down));
        self::assertSame(2, $atGithub->selectedIndex());

        // Enabling is not lockout-adjacent: no y/n round, the Cmd comes back directly.
        [$busy, $cmd] = $atGithub->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertNotNull($cmd);
        self::assertNull($busy->pendingDisable());
        self::assertSame(1, $transport->requestCount(), 'the enable fires when the Cmd runs, not during key handling');

        $this->runCmd($cmd);
        self::assertStringContainsString('/api/v1/admin/auth-providers/github/enable', $transport->requestAt(1)['url']);
    }

    public function testDoublePressOfESendsOneRequest(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->providersPayload())   // init
            ->json(200, ['success' => true]);        // enable (the only toggle)
        $screen = $this->loaded($transport);

        [$atGithub] = $screen->update(new KeyMsg(KeyType::Down));
        [$atGithub] = $atGithub->update(new KeyMsg(KeyType::Down));

        [$busy, $first] = $atGithub->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertNotNull($first);

        // While the toggle is in flight (its Cmd armed but not even run yet),
        // a second 'e' is ignored outright — it must neither start a request
        // nor arm a stray confirm against the re-indexed row.
        [$during, $second] = $busy->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertSame($busy, $during, 'the busy gate returns the screen untouched');
        self::assertNull($second);
        self::assertNull($during->pendingDisable());

        $this->runCmd($first);
        $this->runCmd($second);
        self::assertSame(2, $transport->requestCount(), 'init GET + exactly one enable POST');
    }

    public function testTogglingIsReleasedByAFailedToggle(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->providersPayload())   // init
            ->json(500, ['error' => 'boom']);        // enable fails
        $screen = $this->loaded($transport);

        [$atGithub] = $screen->update(new KeyMsg(KeyType::Down));
        [$atGithub] = $atGithub->update(new KeyMsg(KeyType::Down));

        [$busy, $cmd] = $atGithub->update(new KeyMsg(KeyType::Char, 'e'));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminAuthProvidersFailedMsg::class, $msg);

        [$failed] = $busy->update($msg);
        self::assertFalse($failed->isToggling(), 'a dead toggle cannot wedge the busy gate');
    }

    public function testTogglingIsGatedWhileTheListIsStillLoading(): void
    {
        // Transport held pending: the init GET never resolves, so the screen
        // is still loading and the snapshot is empty when 'e' arrives.
        $transport = (new FakeTransport())->pending();
        $screen = $this->screenWith($transport);
        self::assertTrue($screen->isLoading());

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        self::assertSame($screen, $next);
        self::assertNull($cmd);
        self::assertSame(0, $transport->requestCount(), 'no toggle rides a stale pre-load snapshot');
    }

    public function testToggleIsANoOpWithNoProviders(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, ['providers' => []]));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- refresh / nav -------------------------------------------------

    public function testRRefetchesTheList(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->providersPayload())   // init
            ->json(200, $this->providersPayload());  // refresh
        $screen = $this->loaded($transport);

        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertTrue($busy->isLoading());

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminAuthProvidersLoadedMsg::class, $msg);
        self::assertSame(2, $transport->requestCount());
    }

    public function testEscapeAndQGoBack(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->providersPayload()));

        [, $escCmd] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($escCmd));

        [, $qCmd] = $screen->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($qCmd));
    }

    public function testAnUnhandledKeyIsANoOp(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->providersPayload()));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'z'));

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- harness -------------------------------------------------------

    /**
     * The Live cell of a single-row view: the row's last two Yes/No tokens are
     * [Enabled, Live] in declaration order.
     */
    private function liveCell(string $view): string
    {
        preg_match_all('/\b(Yes|No)\b/', $view, $matches);
        $cells = $matches[1];
        self::assertGreaterThanOrEqual(2, count($cells), 'a rendered row carries an Enabled and a Live cell');

        return $cells[count($cells) - 1];
    }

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
