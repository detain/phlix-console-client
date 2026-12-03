<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminAuthProvidersFailedMsg;
use Phlix\Console\Msg\AdminAuthProvidersLoadedMsg;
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

        return new AdminAuthProvidersScreen(new AdminClient($api), cols: 120, rows: 40);
    }

    /** A screen whose token has NO refresh token, so a 401 is not retried. */
    private function screenWithNoRefresh(FakeTransport $transport): AdminAuthProvidersScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminAuthProvidersScreen(new AdminClient($api), cols: 120, rows: 40);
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
        // Rows arrive as raw server data: pin each row's projection on its own.
        $screen = $this->loaded((new FakeTransport())->json(200, $this->providersPayload()));

        $oidc = $screen->update(new AdminAuthProvidersLoadedMsg([
            ['name' => 'oidc', 'supports_authentication' => true, 'live' => true, 'enabled' => true],
        ]))[0];
        self::assertStringContainsString('Yes', $oidc->view());

        $ldap = $screen->update(new AdminAuthProvidersLoadedMsg([
            ['name' => 'ldap', 'supports_authentication' => false, 'live' => false, 'enabled' => true],
        ]))[0];
        // Enabled Yes but Live No — the configured-but-unusable case the old
        // column could never show.
        self::assertSame('No', $this->liveCell($ldap->view()));

        // Pre-`live` server row: only the legacy key exists and must be read.
        $github = $screen->update(new AdminAuthProvidersLoadedMsg([
            ['name' => 'github', 'supports_authentication' => true, 'enabled' => false],
        ]))[0];
        self::assertSame('Yes', $this->liveCell($github->view()));
    }

    // ---- guarded row reads -------------------------------------------

    public function testARowWithoutEitherLiveIndicatorRendersNoWithoutAWarning(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->providersPayload()));

        // A raw row carrying neither name nor either live key: the fallback
        // chain must short-circuit to false and never read an undefined key.
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            [$bare] = $screen->update(new AdminAuthProvidersLoadedMsg([['enabled' => true]]));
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

        // Raw server row missing 'name': rendering must not dereference it hard.
        [$named] = $screen->update(new AdminAuthProvidersLoadedMsg([['enabled' => true, 'live' => true]]));
        $view = $named->view();
        self::assertStringContainsString('Yes', $view);
        self::assertCount(1, $named->providers());

        // An unaddressable row cannot toggle: no command, no second request.
        [$next, $cmd] = $named->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertSame($named, $next);
        self::assertNull($cmd);

        // A non-scalar name is likewise coerced, never cast hard.
        [$hostile, $hostileCmd] = $screen->update(new AdminAuthProvidersLoadedMsg([
            ['name' => ['nested'], 'enabled' => true, 'live' => true],
        ]));
        self::assertIsString($hostile->view());
        self::assertNull($hostileCmd);
    }

    // ---- toggle -------------------------------------------------------

    public function testToggleOnAnEnabledLiveRowPostsDisableAndResolvesLoaded(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->providersPayload())   // init
            ->json(200, ['success' => true]);        // disable
        $screen = $this->loaded($transport);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        self::assertNotNull($cmd);
        self::assertSame(0, $next->selectedIndex());

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminAuthProvidersLoadedMsg::class, $msg);

        self::assertSame('POST', $transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/admin/auth-providers/oidc/disable', $transport->requestAt(1)['url']);
    }

    public function testToggleOnADisabledRowPostsEnable(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->providersPayload())   // init
            ->json(200, ['success' => true]);        // enable
        $screen = $this->loaded($transport);

        // Move the cursor to the github row (index 2, enabled=false).
        [$atGithub] = $screen->update(new KeyMsg(KeyType::Down));
        [$atGithub] = $atGithub->update(new KeyMsg(KeyType::Down));
        self::assertSame(2, $atGithub->selectedIndex());

        [, $cmd] = $atGithub->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertNotNull($cmd);
        $this->runCmd($cmd);

        self::assertStringContainsString('/api/v1/admin/auth-providers/github/enable', $transport->requestAt(1)['url']);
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
