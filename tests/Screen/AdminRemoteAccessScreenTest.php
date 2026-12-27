<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminHubClient;
use Phlix\Console\Api\Admin\AdminRemoteAccessClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Route;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Support\VirtualTimeLoop;
use Phlix\Console\Api\Dto\Admin\PortForwardCandidate;
use Phlix\Console\Msg\AdminPortForwardCandidatesFailedMsg;
use Phlix\Console\Msg\AdminPortForwardCandidatesLoadedMsg;
use Phlix\Console\Msg\AdminRemoteActionDoneMsg;
use Phlix\Console\Msg\AdminRemoteActionFailedMsg;
use Phlix\Console\Msg\AdminRemoteFailedMsg;
use Phlix\Console\Msg\AdminRemoteStatusLoadedMsg;
use Phlix\Console\Msg\HubPairingDoneMsg;
use Phlix\Console\Msg\HubPairingExpiredMsg;
use Phlix\Console\Msg\HubPairingPollDoneMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Screen\AdminRemoteAccessScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Image\Mosaic;
use SugarCraft\Toast\ToastType;
use Phlix\Console\Tests\Support\PromiseHarness;

final class AdminRemoteAccessScreenTest extends TestCase
{
    use PromiseHarness;

    private const PANEL_HUB = 0;
    private const PANEL_SUBDOMAIN = 1;
    private const PANEL_RELAY = 2;
    private const PANEL_PORTFORWARD = 3;

    /** The four status payloads, all active (paired / claimed / connected / enabled). */
    private function activePayloads(): array
    {
        return [
            ['paired' => true, 'serverId' => 'srv-9', 'hubUrl' => 'https://hub.example', 'enrolledAt' => '2026-06-26T12:00:00+00:00'],
            ['claimed' => true, 'subdomain' => 'myserver', 'fqdn' => 'myserver.phlix.tv'],
            ['connected' => true, 'active' => true, 'establishedAt' => '2026-06-26T10:00:00+00:00'],
            ['enabled' => true, 'method' => 'upnp', 'externalIp' => '203.0.113.7', 'externalPort' => 32400, 'hostname' => 'home.example.com'],
        ];
    }

    /** The four status payloads, all inactive. */
    private function inactivePayloads(): array
    {
        return [
            ['paired' => false],
            ['claimed' => false],
            ['connected' => false, 'active' => false],
            ['enabled' => false],
        ];
    }

    /** Script a transport with the four status GETs (hub, subdomain, relay, portforward). */
    private function statusTransport(array $payloads): FakeTransport
    {
        $transport = new FakeTransport();
        foreach ($payloads as $payload) {
            $transport->json(200, $payload);
        }

        return $transport;
    }

    private function screenWith(FakeTransport $transport): AdminRemoteAccessScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminRemoteAccessScreen(new AdminRemoteAccessClient($api), new AdminHubClient($api), cols: 120, rows: 44);
    }

    private function screenWithNoRefresh(FakeTransport $transport): AdminRemoteAccessScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminRemoteAccessScreen(new AdminRemoteAccessClient($api), new AdminHubClient($api), cols: 120, rows: 44);
    }

    /** Drive init → loaded Msg, then apply it. */
    private function loaded(FakeTransport $transport): AdminRemoteAccessScreen
    {
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminRemoteStatusLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    /** A screen loaded with the active payloads and the panel moved to $panel. */
    private function loadedActiveOn(int $panel): AdminRemoteAccessScreen
    {
        $screen = $this->loaded($this->statusTransport($this->activePayloads()));
        for ($i = 0; $i < $panel; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        }
        self::assertSame($panel, $screen->selectedPanel());

        return $screen;
    }

    // ---- init / loading / error ----------------------------------------

    public function testInitFetchesTheFourStatuses(): void
    {
        $transport = $this->statusTransport($this->activePayloads());
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(AdminRemoteStatusLoadedMsg::class, $msg);
        self::assertTrue($msg->status->hub->paired);
        self::assertSame(4, $transport->requestCount());
    }

    public function testLoadingStateBeforeStatus(): void
    {
        $screen = $this->screenWith($this->statusTransport($this->activePayloads()));

        self::assertFalse($screen->isLoaded());
        self::assertStringContainsString('Loading remote-access status', $screen->view());
    }

    public function testSingleDeadSubAreaStillRefreshesTheRestOfTheStatus(): void
    {
        // [phlix-console-admin-044] a lone failed leg no longer produces the
        // error screen: the refresh resolves, the surviving sub-areas keep
        // their values, and the dead one shows its tolerant default.
        $inactive = $this->inactivePayloads();
        $transport = $this->statusTransport($inactive);
        $transport->json(200, $inactive[0])
            ->json(200, $inactive[1])
            ->json(500, ['success' => false, 'message' => 'boom'])
            ->json(200, $inactive[3]);
        $screen = $this->loaded($transport);

        [, $refetch] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        $msg = $this->runCmd($refetch);

        self::assertInstanceOf(AdminRemoteStatusLoadedMsg::class, $msg);
        [$refreshed] = $screen->update($msg);
        self::assertStringNotContainsString('Press r to retry', $refreshed->view(), 'no error state behind a partial refresh');
    }

    public function testFetchFailureShowsAnErrorAndRetryHint(): void
    {
        // [phlix-console-admin-044] the error path is now the TOTAL-wipeout
        // case — a single dead sub-area falls back to its tolerant default.
        $transport = (new FakeTransport())
            ->json(500, ['success' => false, 'message' => 'boom'])
            ->json(500, ['success' => false, 'message' => 'boom'])
            ->json(500, ['success' => false, 'message' => 'boom'])
            ->json(500, ['success' => false, 'message' => 'boom']);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminRemoteFailedMsg::class, $msg);

        [$next] = $screen->update($msg);
        self::assertFalse($next->isLoaded());
        self::assertNotNull($next->error());
        self::assertStringContainsString('Could not load', $next->view());
        self::assertStringContainsString('Press r to retry', $next->view());
    }

    public function testFetchAuthErrorSurfacesASessionExpiry(): void
    {
        // The four status legs all fire; the hub leg 401s and the sibling legs
        // answer normally — the aggregate is still a session expiry. Scripting
        // all four keeps the belt honest [review console-admin-007].
        $payloads = $this->activePayloads();
        $transport = (new FakeTransport())
            ->json(401, ['error' => 'Unauthorized'])
            ->json(200, $payloads[1])
            ->json(200, $payloads[2])
            ->json(200, $payloads[3]);
        $screen = $this->screenWithNoRefresh($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(4, $transport->requestCount());
    }

    // ---- panel render --------------------------------------------------

    public function testRendersAllFourPanelsActive(): void
    {
        $screen = $this->loaded($this->statusTransport($this->activePayloads()));

        self::assertTrue($screen->isLoaded());
        $view = $screen->view();
        self::assertStringContainsString('Hub Pairing', $view);
        self::assertStringContainsString('Paired', $view);
        self::assertStringContainsString('https://hub.example', $view);
        self::assertStringContainsString('Subdomain', $view);
        self::assertStringContainsString('myserver.phlix.tv', $view);
        self::assertStringContainsString('Relay Tunnel', $view);
        self::assertStringContainsString('Connected', $view);
        self::assertStringContainsString('Port Forward', $view);
        self::assertStringContainsString('203.0.113.7', $view);
        self::assertStringContainsString('32400', $view);
    }

    public function testRendersAllFourPanelsInactive(): void
    {
        $screen = $this->loaded($this->statusTransport($this->inactivePayloads()));

        $view = $screen->view();
        self::assertStringContainsString('Not paired', $view);
        self::assertStringContainsString('Press p to pair with a hub', $view, 'the pairing wizard is in the console');
        self::assertStringContainsString('No subdomain claimed', $view);
        self::assertStringContainsString('Disconnected', $view);
        self::assertStringContainsString('Port forwarding disabled', $view);
    }

    // ---- panel selection -----------------------------------------------

    public function testDownAndUpMoveTheSelectedPanelAndClamp(): void
    {
        $screen = $this->loaded($this->statusTransport($this->activePayloads()));
        self::assertSame(self::PANEL_HUB, $screen->selectedPanel());

        // Up at the top is a clamped no-op (same instance).
        [$atTop] = $screen->update(new KeyMsg(KeyType::Up));
        self::assertSame($screen, $atTop);

        [$s1] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(self::PANEL_SUBDOMAIN, $s1->selectedPanel());
        [$s2] = $s1->update(new KeyMsg(KeyType::Down));
        [$s3] = $s2->update(new KeyMsg(KeyType::Down));
        self::assertSame(self::PANEL_PORTFORWARD, $s3->selectedPanel());

        // Down at the bottom is a clamped no-op.
        [$atBottom] = $s3->update(new KeyMsg(KeyType::Down));
        self::assertSame($s3, $atBottom);

        [$back] = $s3->update(new KeyMsg(KeyType::Up));
        self::assertSame(self::PANEL_RELAY, $back->selectedPanel());
    }

    public function testTheHintReflectsTheSelectedPanelActions(): void
    {
        $screen = $this->loaded($this->statusTransport($this->activePayloads()));

        // Hub (paired) → unenroll.
        self::assertStringContainsString('u  unenroll', $screen->view());

        [$sub] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertStringContainsString('x  release', $sub->view());

        [$relay] = $sub->update(new KeyMsg(KeyType::Down));
        $relayView = $relay->view();
        self::assertStringContainsString('e  enable', $relayView);
        self::assertStringContainsString('p  ping', $relayView);

        [$pf] = $relay->update(new KeyMsg(KeyType::Down));
        $pfView = $pf->view();
        self::assertStringContainsString('e  enable', $pfView);
        self::assertStringContainsString('d  disable', $pfView);
    }

    public function testHintForAnUnpairedHubNotesTheWebAdmin(): void
    {
        $screen = $this->loaded($this->statusTransport($this->inactivePayloads()));

        // Hub panel selected, unpaired → no unenroll, points at the web admin.
        self::assertStringContainsString('Press p to pair with a hub', $screen->view());
        self::assertStringNotContainsString('u  unenroll', $screen->view());

        // Subdomain (unclaimed) → claim.
        [$sub] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertStringContainsString('c  claim', $sub->view());
    }

    // ---- relay actions -------------------------------------------------

    public function testRelayEnablePostsToastsAndRefetches(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());   // init (relay disconnected)
        $transport->json(200, ['success' => true]);                       // relay/enable
        foreach ($this->activePayloads() as $p) {                         // refetch (now active)
            $transport->json(200, $p);
        }
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_RELAY);

        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertTrue($busy->isBusy());

        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminRemoteActionDoneMsg::class, $done);
        self::assertSame('Relay enabled', $done->message);
        self::assertStringContainsString('/api/v1/admin/remote/relay/enable', $transport->requestAt(4)['url']);

        [$working, $batch] = $busy->update($done);
        self::assertTrue($working->isBusy());
        $msgs = $this->collectCmd($batch);

        $toast = $this->firstOf($msgs, ShowToastMsg::class);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Success, $toast->type);
        self::assertStringContainsString('Relay enabled', $toast->message);

        $loaded = $this->firstOf($msgs, AdminRemoteStatusLoadedMsg::class);
        self::assertInstanceOf(AdminRemoteStatusLoadedMsg::class, $loaded);
        [$after] = $working->update($loaded);
        self::assertNotNull($after->status());
        self::assertTrue($after->status()->relay->connected);
    }

    public function testRelayDisableArmsAGateThenPerformsOnY(): void
    {
        // [review phlix-console-admin-015] `d` severs the tunnel the operator
        // is looking at — it arms the same y/n posture as unenroll/release
        // instead of firing on the keypress.
        $transport = $this->statusTransport($this->activePayloads());
        // relay/disable [console-admin-007: was riding the silent-200 default]
        $transport->json(200, ['success' => true]);
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_RELAY);

        [$armed, $armCmd] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertNull($armCmd, 'arming fires no command');
        self::assertSame('relay-disable', $armed->pendingConfirm());
        self::assertStringContainsString('Disable the relay tunnel?', $armed->view(), 'the arm names what stops');
        self::assertStringContainsString('(y/n)', $armed->view());
        self::assertSame(4, $transport->requestCount(), 'no disable request while merely armed');

        [, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        $done = $this->runCmd($cmd);

        self::assertInstanceOf(AdminRemoteActionDoneMsg::class, $done);
        self::assertSame('Relay disabled', $done->message);
        self::assertStringContainsString('/api/v1/admin/remote/relay/disable', $transport->requestAt(4)['url']);
    }

    public function testRelayDisableConfirmIgnoresStrayKey(): void
    {
        // [S-cadmin-009] one stray policy for every (y/n) gate: a key that is
        // neither y nor n/Esc is ignored — the gate stays armed and no request
        // is issued. The remote-access cancelOnStray dial is gone.
        $transport = $this->statusTransport($this->activePayloads());
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_RELAY);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        [$still, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'z'));

        self::assertSame($armed, $still, 'a stray key leaves the gate armed');
        self::assertSame('relay-disable', $still->pendingConfirm());
        self::assertNull($cmd, 'and issues no request');
        self::assertSame(4, $transport->requestCount());

        // …and the gate still answers y afterwards.
        [, $fireCmd] = $still->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertInstanceOf(\Closure::class, $fireCmd, 'the gate still fires once the operator confirms');
    }

    public function testRelayPingToastsTheLatency(): void
    {
        $transport = $this->statusTransport($this->activePayloads());
        $transport->json(200, ['success' => true, 'latencyMs' => 42]);
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_RELAY);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        $done = $this->runCmd($cmd);

        self::assertInstanceOf(AdminRemoteActionDoneMsg::class, $done);
        self::assertStringContainsString('42ms', $done->message);
        self::assertStringContainsString('/api/v1/admin/remote/relay/ping', $transport->requestAt(4)['url']);
    }

    public function testRelayKeysAreNoOpsOnOtherPanels(): void
    {
        // `e` on the Hub panel does nothing (relay-only key).
        $screen = $this->loadedActiveOn(self::PANEL_HUB);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testRelayUnknownKeyIsANoOp(): void
    {
        // A key that is not e/d/p on the Relay panel falls through to a no-op.
        $screen = $this->loadedActiveOn(self::PANEL_RELAY);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- port-forward actions ------------------------------------------

    public function testPortForwardEnablePostsTheRightPath(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['success' => true]);
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_PORTFORWARD);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        $done = $this->runCmd($cmd);

        self::assertInstanceOf(AdminRemoteActionDoneMsg::class, $done);
        self::assertSame('Port forwarding enabled', $done->message);
        self::assertStringContainsString('/api/v1/admin/remote/portforward/enable', $transport->requestAt(4)['url']);
    }

    public function testPortForwardDisableArmsAGateThenPerformsOnY(): void
    {
        // [review phlix-console-admin-015] the port-forward severing rail joins
        // the confirmed family; `y` performs, and the right path posts.
        $transport = $this->statusTransport($this->activePayloads());
        // portforward/disable [console-admin-007: was riding the silent-200 default]
        $transport->json(200, ['success' => true]);
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_PORTFORWARD);

        [$armed, $armCmd] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertNull($armCmd, 'arming fires no command');
        self::assertSame('portforward-disable', $armed->pendingConfirm());
        self::assertSame(4, $transport->requestCount(), 'no disable request while merely armed');

        [, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        $done = $this->runCmd($cmd);

        self::assertInstanceOf(AdminRemoteActionDoneMsg::class, $done);
        self::assertSame('Port forwarding disabled', $done->message);
        self::assertStringContainsString('/api/v1/admin/remote/portforward/disable', $transport->requestAt(4)['url']);
    }

    public function testPortForwardDisableConfirmCancelsOnN(): void
    {
        $transport = $this->statusTransport($this->activePayloads());
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_PORTFORWARD);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertSame('portforward-disable', $armed->pendingConfirm());

        [$cancelled, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'n'));
        self::assertNull($cancelled->pendingConfirm());
        self::assertNull($cmd, 'cancelling fires no request');
        self::assertSame(
            4,
            $transport->requestCount(),
            'the n-cancel issued no request beyond the four status legs [console-admin-007]',
        );
    }

    public function testPortForwardUnknownKeyIsANoOp(): void
    {
        $screen = $this->loadedActiveOn(self::PANEL_PORTFORWARD);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- port-forward candidates sub-view ------------------------------

    /** Two discovered candidates (the `{candidates:[…]}` top-level shape). */
    private function candidatesPayload(): array
    {
        return [
            'candidates' => [
                ['hostname' => 'http://192.168.1.100:32400', 'externalIp' => '203.0.113.7', 'port' => 32400],
                ['hostname' => 'http://10.0.0.5:8096', 'externalIp' => '198.51.100.4', 'port' => 8096],
            ],
        ];
    }

    public function testCOnThePortForwardPanelOpensTheCandidatesSubViewAndFetches(): void
    {
        $transport = $this->statusTransport($this->activePayloads());
        $transport->json(200, $this->candidatesPayload());
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_PORTFORWARD);

        // `c` opens the sub-view (loading) and fires the candidates GET.
        [$opening, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        self::assertTrue($opening->isCandidatesOpen());
        self::assertFalse($opening->isCandidatesLoaded());
        self::assertStringContainsString('Loading port-forward candidates', $opening->view());
        self::assertNotNull($cmd);

        $loaded = $this->runCmd($cmd);
        self::assertInstanceOf(AdminPortForwardCandidatesLoadedMsg::class, $loaded);
        self::assertStringContainsString('/api/v1/admin/remote/portforward/candidates', $transport->requestAt(4)['url']);
        self::assertSame('GET', $transport->requestAt(4)['method']);

        // The panel selection is untouched — the status underneath is unchanged.
        [$ready] = $opening->update($loaded);
        self::assertTrue($ready->isCandidatesLoaded());
        self::assertSame(self::PANEL_PORTFORWARD, $ready->selectedPanel());
        self::assertNotNull($ready->status(), 'the four-panel status is untouched by the sub-view');
        self::assertCount(2, $ready->candidatesList());
    }

    public function testTheCandidatesSubViewRendersTheDiscoveredRows(): void
    {
        $ready = $this->openedCandidates($this->candidatesPayload());

        $view = $ready->view();
        self::assertStringContainsString('Port-forward candidates', $view, 'the sub-view has its own title');
        self::assertStringContainsString('Discovered: 2 candidates', $view);
        self::assertStringContainsString('192.168.1.100', $view);
        self::assertStringContainsString('203.0.113.7', $view);
        self::assertStringContainsString('32400', $view);
        self::assertStringContainsString('c/Esc  close', $view);
    }

    public function testTheCandidatesSubViewShowsTheEmptyPlaceholder(): void
    {
        $ready = $this->openedCandidates(['candidates' => []]);

        self::assertTrue($ready->isCandidatesLoaded());
        self::assertSame([], $ready->candidatesList());
        self::assertStringContainsString('No candidates discovered.', $ready->view());
    }

    public function testCClosesTheCandidatesSubViewWithoutPoppingOrChangingPanel(): void
    {
        $ready = $this->openedCandidates($this->candidatesPayload());

        [$closed, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'c'));
        self::assertFalse($closed->isCandidatesOpen());
        self::assertNull($cmd, 'closing the sub-view fires no command (no NavigateBack)');
        self::assertSame(self::PANEL_PORTFORWARD, $closed->selectedPanel());
        self::assertStringContainsString('Port Forward', $closed->view());
    }

    public function testEscapeClosesTheCandidatesSubViewWithoutPopping(): void
    {
        $ready = $this->openedCandidates($this->candidatesPayload());

        [$closed, $cmd] = $ready->update(new KeyMsg(KeyType::Escape));
        self::assertFalse($closed->isCandidatesOpen());
        self::assertNull($cmd, 'Esc closes the sub-view rather than navigating back');
        self::assertSame(self::PANEL_PORTFORWARD, $closed->selectedPanel());
    }

    public function testTheCandidatesSubViewScrollsAndClamps(): void
    {
        $ready = $this->openedCandidates($this->candidatesPayload());
        self::assertSame(0, $ready->candidatesSelectedIndex());

        // Up at the top is a clamped no-op (same instance).
        [$atTop] = $ready->update(new KeyMsg(KeyType::Up));
        self::assertSame($ready, $atTop);

        [$down] = $ready->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->candidatesSelectedIndex());

        // Down at the bottom is a clamped no-op.
        [$atBottom] = $down->update(new KeyMsg(KeyType::Down));
        self::assertSame($down, $atBottom);
    }

    public function testScrollingAnEmptyCandidatesListIsANoOp(): void
    {
        $ready = $this->openedCandidates(['candidates' => []]);
        self::assertSame([], $ready->candidatesList());

        [$down] = $ready->update(new KeyMsg(KeyType::Down));
        self::assertSame($ready, $down, 'scrolling an empty list is a no-op');
        [$up] = $ready->update(new KeyMsg(KeyType::Up));
        self::assertSame($ready, $up);
    }

    public function testRRefetchesTheCandidatesWhileTheSubViewIsOpen(): void
    {
        $transport = $this->statusTransport($this->activePayloads());
        $transport->json(200, $this->candidatesPayload());   // first open
        $transport->json(200, ['candidates' => []]);          // `r` refetch
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_PORTFORWARD);

        [$opening, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        $ready = $opening->update($this->runCmd($cmd))[0];
        self::assertCount(2, $ready->candidatesList());

        // `r` re-opens in the loading state and refetches.
        [$reloading, $rCmd] = $ready->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertTrue($reloading->isCandidatesOpen());
        self::assertFalse($reloading->isCandidatesLoaded());

        $reloaded = $this->runCmd($rCmd);
        self::assertInstanceOf(AdminPortForwardCandidatesLoadedMsg::class, $reloaded);
        [$after] = $reloading->update($reloaded);
        self::assertSame([], $after->candidatesList());
    }

    public function testAnUnrelatedKeyInTheCandidatesSubViewIsANoOp(): void
    {
        $ready = $this->openedCandidates($this->candidatesPayload());

        [$next, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'z'));
        self::assertSame($ready, $next);
        self::assertNull($cmd);
    }

    public function testCandidatesFetchFailureShowsAnError(): void
    {
        $transport = $this->statusTransport($this->activePayloads());
        $transport->json(500, ['success' => false, 'message' => 'Failed to discover candidates.']);
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_PORTFORWARD);

        [$opening, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminPortForwardCandidatesFailedMsg::class, $msg);

        [$failed] = $opening->update($msg);
        self::assertTrue($failed->isCandidatesOpen());
        self::assertFalse($failed->isCandidatesLoaded());
        self::assertNotNull($failed->candidatesError());
        self::assertStringContainsString('Could not load the port-forward candidates', $failed->view());
        self::assertStringContainsString('Press r to retry', $failed->view());
    }

    public function testCandidatesFetchAuthErrorSurfacesASessionExpiry(): void
    {
        $transport = $this->statusTransport($this->activePayloads());
        $transport->json(401, ['error' => 'Unauthorized']);   // candidates, no refresh
        $screen = $this->screenWithNoRefresh($transport);
        $loaded = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminRemoteStatusLoadedMsg::class, $loaded);
        $screen = $screen->update($loaded)[0];
        for ($i = 0; $i < self::PANEL_PORTFORWARD; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        }

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    public function testCandidatesLoadedIsDroppedWhenTheSubViewIsClosed(): void
    {
        // A candidates fetch resolving after the sub-view closed must be ignored.
        $screen = $this->loadedActiveOn(self::PANEL_PORTFORWARD);

        [$ignored, $cmd] = $screen->update(new AdminPortForwardCandidatesLoadedMsg([
            new PortForwardCandidate('http://h:1', 'ip', 1),
        ]));
        self::assertSame($screen, $ignored, 'a late candidates load is dropped when the sub-view is closed');
        self::assertNull($cmd);
        self::assertFalse($ignored->isCandidatesOpen());
    }

    public function testCIsTheClaimKeyOnTheSubdomainPanelNotCandidates(): void
    {
        // Panel-scoped keys: `c` on the SUBDOMAIN panel still claims (it does NOT
        // open the candidates sub-view, which is Port-Forward-only).
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['success' => true, 'fqdn' => 'myserver.phlix.tv']);
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_SUBDOMAIN);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        self::assertFalse($next->isCandidatesOpen(), '`c` here claims, it does not open candidates');
        self::assertTrue($next->isBusy());

        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminRemoteActionDoneMsg::class, $done);
        self::assertStringContainsString('/api/v1/admin/remote/subdomain/claim', $transport->requestAt(4)['url']);
    }

    public function testCIsANoOpOnTheRelayPanelWhereNothingIsBound(): void
    {
        // `c` is not bound on the Relay panel — a plain no-op, no sub-view.
        $screen = $this->loadedActiveOn(self::PANEL_RELAY);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
        self::assertFalse($next->isCandidatesOpen());
    }

    public function testCDoesNotOpenCandidatesWhileBusy(): void
    {
        // The candidates `c` runs through the action path, which is gated on `busy`.
        $screen = $this->loadedActiveOn(self::PANEL_PORTFORWARD);

        [$busy] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertTrue($busy->isBusy());

        [$same, $cmd] = $busy->update(new KeyMsg(KeyType::Char, 'c'));
        self::assertSame($busy, $same);
        self::assertNull($cmd);
        self::assertFalse($same->isCandidatesOpen());
    }

    // ---- subdomain claim / release -------------------------------------

    public function testSubdomainClaimWhenUnclaimedPosts(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['success' => true, 'fqdn' => 'myserver.phlix.tv']);
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_SUBDOMAIN);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        $done = $this->runCmd($cmd);

        self::assertInstanceOf(AdminRemoteActionDoneMsg::class, $done);
        self::assertStringContainsString('myserver.phlix.tv', $done->message);
        self::assertStringContainsString('/api/v1/admin/remote/subdomain/claim', $transport->requestAt(4)['url']);
    }

    public function testSubdomainClaimIsANoOpWhenAlreadyClaimed(): void
    {
        // Active payload = claimed → `c` does nothing.
        $screen = $this->loadedActiveOn(self::PANEL_SUBDOMAIN);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testSubdomainReleaseArmsAConfirmThenPerformsOnY(): void
    {
        $transport = $this->statusTransport($this->activePayloads());   // init (claimed)
        $transport->json(200, ['success' => true]);                     // release
        foreach ($this->inactivePayloads() as $p) {                     // refetch
            $transport->json(200, $p);
        }
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_SUBDOMAIN);

        // `x` arms the confirm — NO request fired yet.
        [$armed, $armCmd] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertNull($armCmd, 'arming fires no command');
        self::assertSame('release', $armed->pendingConfirm());
        self::assertStringContainsString('Release the subdomain?', $armed->view());
        self::assertSame(4, $transport->requestCount(), 'no release request while merely armed');

        // `y` performs.
        [$busy, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertNull($busy->pendingConfirm());
        self::assertTrue($busy->isBusy());

        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminRemoteActionDoneMsg::class, $done);
        self::assertSame('Subdomain released', $done->message);
        self::assertStringContainsString('/api/v1/admin/remote/subdomain/release', $transport->requestAt(4)['url']);
    }

    public function testSubdomainReleaseConfirmCancelsOnN(): void
    {
        $transport = $this->statusTransport($this->activePayloads());
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_SUBDOMAIN);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertSame('release', $armed->pendingConfirm());

        [$cancelled, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'n'));
        self::assertNull($cancelled->pendingConfirm());
        self::assertNull($cmd, 'cancelling fires no request');
        self::assertSame(
            4,
            $transport->requestCount(),
            'the n-cancel issued no request beyond the four status legs [console-admin-007]',
        );
    }

    public function testReleaseConfirmIsCancelledByEscape(): void
    {
        $transport = $this->statusTransport($this->activePayloads());
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_SUBDOMAIN);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        [$cancelled, $cmd] = $armed->update(new KeyMsg(KeyType::Escape));

        self::assertNull($cancelled->pendingConfirm());
        self::assertNull($cmd, 'Esc during a confirm cancels rather than navigating back');
        self::assertSame(
            4,
            $transport->requestCount(),
            'the Esc-cancel issued no request beyond the four status legs [console-admin-007]',
        );
    }

    // ---- hub pairing wizard --------------------------------------------

    /** Type $text into the wizard's hub URL buffer, one key at a time. */
    private function typedHubUrl(AdminRemoteAccessScreen $screen, string $text): AdminRemoteAccessScreen
    {
        foreach (str_split($text) as $char) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $char));
        }

        return $screen;
    }

    public function testPairingRendersTheClaimCodeOnTheLiveScreen(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        $typing = $this->typedHubUrl($waiting, 'https://hub.example');
        [$working, $cmd] = $typing->update(new KeyMsg(KeyType::Enter));

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(HubPairingDoneMsg::class, $msg);
        self::assertSame('ABCD-1234', $msg->claimCode);

        // The screen the program holds after the claim arrives is the one that shows the code.
        [$live, $pollCmd] = $working->update($msg);
        self::assertStringContainsString('Claim code: ABCD-1234', $live->view());
        self::assertStringNotContainsString('Hub URL:', $live->view());
        self::assertNotNull($pollCmd);
    }

    public function testPKeyDoesNotOpenThePairingWizardBehindAFailedRefresh(): void
    {
        // The failed refetch keeps the unpaired status, so `p` would pass the status guard
        // while the error block hides the wizard prompt. The wizard must not start.
        $inactive = $this->inactivePayloads();
        $transport = $this->statusTransport($inactive);
        $transport->json(500, ['success' => false, 'message' => 'boom'])
            ->json(500, ['success' => false, 'message' => 'boom'])
            ->json(500, ['success' => false, 'message' => 'boom'])
            ->json(500, ['success' => false, 'message' => 'boom']);
        $transport->json(200, $inactive[0])
            ->json(200, $inactive[1])
            ->json(200, $inactive[2])
            ->json(200, $inactive[3]);
        $screen = $this->loaded($transport);

        [$refreshing, $refetch] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        $failed = $this->runCmd($refetch);
        self::assertInstanceOf(AdminRemoteFailedMsg::class, $failed);
        [$errored] = $refreshing->update($failed);
        self::assertStringContainsString('Press r to retry', $errored->view());

        [$stillErrored, $cmd] = $errored->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertNull($cmd);
        self::assertStringContainsString('Press r to retry', $stillErrored->view());
        self::assertStringNotContainsString('Hub URL:', $stillErrored->view());

        // No wizard is capturing keys, so `r` still refreshes the statuses.
        [$retrying, $retry] = $stillErrored->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertTrue($retrying->isBusy());
        self::assertInstanceOf(AdminRemoteStatusLoadedMsg::class, $this->runCmd($retry));
    }

    public function testAPairingRequestErrorToastsTheRealServerMessage(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(409, ['success' => false, 'message' => 'Hub refused the pairing request: URL not allowed.']);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        $typing = $this->typedHubUrl($waiting, 'https://hub.example');
        [$working, $cmd] = $typing->update(new KeyMsg(KeyType::Enter));

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(HubPairingExpiredMsg::class, $msg);
        self::assertSame('Hub refused the pairing request: URL not allowed.', $msg->reason);

        [$after, $toastCmd] = $working->update($msg);
        self::assertFalse($after->isBusy(), 'the request busy state is cleared on failure');
        self::assertStringNotContainsString('Hub URL:', $after->view(), 'the wizard closes');

        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsString('URL not allowed', $toast->message);
        self::assertStringNotContainsString('Pairing failed.', $toast->message);
    }

    public function testEscDuringThePairingPollLeavesTheScreenIdle(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling] = $working->update($this->runCmd($cmd));
        self::assertFalse($polling->isBusy(), 'the claim clears the request busy flag');

        [$cancelled] = $polling->update(new KeyMsg(KeyType::Escape));
        self::assertFalse($cancelled->isBusy(), 'Esc during POLLING leaves the screen idle');
        self::assertStringNotContainsString('Working', $cancelled->view());

        // The panel actions are live again, so `p` reopens the wizard instead of being dropped.
        [$reopened] = $cancelled->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertStringContainsString('Hub URL:', $reopened->view());
    }

    public function testThePollExpiryReasonReachesTheToast(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $transport->json(410, ['error' => 'Claim has expired.']);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        $expired = $this->runCmd($pollCmd);
        self::assertInstanceOf(HubPairingExpiredMsg::class, $expired);
        self::assertSame('Claim has expired.', $expired->reason);

        [$after, $toastCmd] = $polling->update($expired);
        self::assertStringNotContainsString('Claim code', $after->view(), 'the wizard closes');

        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsString('Claim has expired.', $toast->message);
        self::assertStringNotContainsString('Pairing failed.', $toast->message);
    }

    public function testAPollFailureClosesTheWizardOnAScreenThatWasResizedMidPoll(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        $claim = $this->runCmd($cmd);
        self::assertInstanceOf(HubPairingDoneMsg::class, $claim);
        [$polling] = $working->update($claim);
        [$resized] = $polling->update(new WindowSizeMsg(100, 30));
        self::assertStringContainsString('Claim code: ABCD-1234', $resized->view());

        // The poll's terminal outcome (timeout or final network failure) arrives as this message.
        [$after, $toastCmd] = $resized->update(new HubPairingExpiredMsg($claim->attempt, 'Pairing timed out.'));
        self::assertStringNotContainsString('Claim code', $after->view(), 'the live wizard closes');
        self::assertFalse($after->isBusy());

        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('Pairing timed out.', $toast->message);
    }

    public function testEscDuringTheRequestDropsTheClaimWhenItArrives(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($working->isBusy(), 'the request is in flight');

        // Esc lands before the hub answers: the wizard closes and the request is abandoned.
        [$cancelled] = $working->update(new KeyMsg(KeyType::Escape));
        self::assertStringNotContainsString('Hub URL:', $cancelled->view());

        // The claim arrives late. It must not reopen the wizard or start a poll.
        $claim = $this->runCmd($cmd);
        self::assertInstanceOf(HubPairingDoneMsg::class, $claim);
        [$after, $pollCmd] = $cancelled->update($claim);
        self::assertNull($pollCmd, 'no poll runs for a cancelled attempt');
        self::assertStringNotContainsString('Claim code', $after->view());
        self::assertStringNotContainsString('Hub URL:', $after->view());
        self::assertFalse($after->isBusy(), 'the cancelled request does not leave the screen busy');
    }

    public function testASecondEnterWhileTheRequestIsInFlightDispatchesNoSecondClaim(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($cmd, 'the first Enter dispatches the claim request');
        self::assertTrue($working->isBusy(), 'the request is in flight');

        // The wizard stays on the URL prompt while the request runs, so a second Enter
        // must be swallowed rather than dispatched under the same attempt.
        [$again, $secondCmd] = $working->update(new KeyMsg(KeyType::Enter));
        self::assertSame($working, $again);
        self::assertNull($secondCmd, 'a second Enter while in flight dispatches no second request');

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(HubPairingDoneMsg::class, $msg);
        [$live, $pollCmd] = $working->update($msg);
        self::assertStringContainsString('Claim code: ABCD-1234', $live->view());
        self::assertNotNull($pollCmd);
    }

    public function testTheWizardViewShowsTheWorkingNoteWhileTheClaimRequestIsInFlight(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($cmd);
        self::assertTrue($working->isBusy(), 'the claim request is in flight');

        // The URL prompt stays on screen, and the in-flight state must show beside it.
        $view = $working->view();
        self::assertStringContainsString('Hub URL: https://hub.example_', $view);
        self::assertStringContainsString('Working…', $view, 'the wizard view shows the in-flight request');

        // Once the claim arrives the request is done, so the Working note leaves the view.
        [$live] = $working->update($this->runCmd($cmd));
        self::assertStringNotContainsString('Working…', $live->view());
    }

    public function testAPlaintextHubUrlWarnsAndStillPairs(): void
    {
        // S-cadmin-011 fix round: the server's pairing policy is transport-only
        // (HubUrlPolicy::isHttpScheme; the hub's documented default is
        // http://localhost:<port>), so the wizard warns about cleartext and
        // ships the request — the https-only arm used to block the estate's
        // default local hub URL outright.
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'http://localhost:8800')->update(new KeyMsg(KeyType::Enter));

        self::assertStringContainsString('Working…', $working->view(), 'the submit goes through — http is warned about, not refused');

        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch, 'the warning toast rides beside the pair command');
        $toast = $this->runCmd($batch->cmds[0]);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Warning, $toast->type);
        self::assertSame(AdminHubClient::PLAINTEXT_URL_WARNING, $toast->message);

        $msg = $this->runCmd($batch->cmds[1]);
        self::assertInstanceOf(HubPairingDoneMsg::class, $msg);
        self::assertSame(
            ['hubUrl' => 'http://localhost:8800', 'serverName' => 'Phlix Server'],
            json_decode($transport->requestAt(4)['body'], true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testASchemelessHubUrlIsRefusedByTheBeltWithoutARequest(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$after, $toastCmd] = $this->typedHubUrl($waiting, 'hub.example')->update(new KeyMsg(KeyType::Enter));

        // S-cadmin-011 fix round: the refusal keeps the wizard open on its URL
        // prompt with the typed buffer intact — the plugins/webhook recovery
        // shape — instead of discarding the operator's input.
        self::assertStringContainsString('Hub URL:', $after->view(), 'the refusal stays in the wizard');
        self::assertStringContainsString('hub.example', $after->view(), 'the typed buffer survives the refusal');

        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertSame(AdminHubClient::INVALID_URL_WARNING, $toast->message);
        self::assertSame(4, $transport->requestCount());
    }

    public function testTheWizardTrimsTheTypedHubUrlBeforePairing(): void
    {
        // Submit-time trim (console-admin-010): whitespace around the typed
        // buffer never rides the POST body.
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, ' https://hub.example ')->update(new KeyMsg(KeyType::Enter));

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(HubPairingDoneMsg::class, $msg);
        self::assertSame(
            ['hubUrl' => 'https://hub.example', 'serverName' => 'Phlix Server'],
            json_decode($transport->requestAt(4)['body'], true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testAPollOutcomeFromACancelledAttemptDoesNotTouchTheReopenedWizard(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $transport->json(410, ['error' => 'Claim has expired.']);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        // Esc during POLLING, then `p` opens a second wizard while poll A is still running.
        [$cancelled] = $polling->update(new KeyMsg(KeyType::Escape));
        [$reopened] = $cancelled->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertStringContainsString('Hub URL:', $reopened->view());

        // Poll A ends now; its expiry must neither close wizard B nor toast over it.
        $stale = $this->runCmd($pollCmd);
        self::assertInstanceOf(HubPairingExpiredMsg::class, $stale);
        [$after, $toastCmd] = $reopened->update($stale);
        self::assertNull($toastCmd, 'a stale outcome shows no toast');
        self::assertStringContainsString('Hub URL:', $after->view(), 'the live wizard stays open');
    }

    public function testAPollRejectionKeepsTheServersOwnMessage(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        // The poll answers non-2xx with the friendly text in `message`, not `error`.
        $transport->json(410, ['success' => false, 'message' => 'Claim expired at 13:00 UTC']);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        // The expiry is recognised on the first poll, so there is no retry and no 'Request failed (HTTP 410)'.
        $expired = $this->runCmd($pollCmd);
        self::assertInstanceOf(HubPairingExpiredMsg::class, $expired);
        self::assertSame('Claim expired at 13:00 UTC.', $expired->reason);

        [, $toastCmd] = $polling->update($expired);
        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('Claim expired at 13:00 UTC', $toast->message);
        self::assertStringNotContainsString('HTTP 410', $toast->message);
    }

    public function testASuccessFromACancelledAttemptStillRefetchesTheStatusesButKeepsTheReopenedWizard(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $transport->json(200, ['paired' => true, 'serverId' => 'srv-9']);
        foreach ($this->activePayloads() as $payload) {                 // refetch after the pairing
            $transport->json(200, $payload);
        }
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        // Esc during POLLING, then `p` reopens the wizard while poll A is still running.
        [$cancelled] = $polling->update(new KeyMsg(KeyType::Escape));
        [$reopened] = $cancelled->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertStringContainsString('Hub URL:', $reopened->view());

        // Poll A finds the hub paired. The attempt is stale, but the statuses must still refetch.
        $paired = $this->runCmd($pollCmd);
        self::assertInstanceOf(HubPairingPollDoneMsg::class, $paired);
        [$after, $fetchCmd] = $reopened->update($paired);
        self::assertNotNull($fetchCmd, 'a stale success still refetches the statuses');
        self::assertStringContainsString('Hub URL:', $after->view(), 'the live wizard stays open');

        $status = $this->runCmd($fetchCmd);
        self::assertInstanceOf(AdminRemoteStatusLoadedMsg::class, $status);
        self::assertTrue($status->status->hub->paired);
    }

    /** Queue a status refetch whose relay leg fails, so the whole fan-out rejects. */
    private function queueFailingRefetch(FakeTransport $transport): void
    {
        // [phlix-console-admin-044] per-leg tolerance means a single failed leg
        // RESOLVES; to exercise the screen's failure path the whole fan-out
        // must be down.
        $transport->json(500, ['success' => false, 'message' => 'boom'])
            ->json(500, ['success' => false, 'message' => 'boom'])
            ->json(500, ['success' => false, 'message' => 'boom'])
            ->json(500, ['success' => false, 'message' => 'boom']);
    }

    public function testAFailedRefetchFromACancelledAttemptKeepsTheReopenedWizardOnScreen(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $transport->json(200, ['paired' => true, 'serverId' => 'srv-9']);
        $this->queueFailingRefetch($transport);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        // Esc during POLLING, then `p` reopens the wizard while poll A is still running.
        [$cancelled] = $polling->update(new KeyMsg(KeyType::Escape));
        [$reopened] = $cancelled->update(new KeyMsg(KeyType::Char, 'p'));

        // Poll A finds the hub paired; its refetch then fails.
        [$afterPoll, $fetchCmd] = $reopened->update($this->runCmd($pollCmd));
        $failed = $this->runCmd($fetchCmd);
        self::assertInstanceOf(AdminRemoteFailedMsg::class, $failed);
        [$after, $toastCmd] = $afterPoll->update($failed);

        self::assertStringContainsString('Hub URL:', $after->view(), 'the reopened wizard stays on screen');
        self::assertStringNotContainsString('Press r to retry', $after->view(), 'the error screen does not replace it');

        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsString('Could not load', $toast->message);

        // The wizard keeps capturing keys, so typing still lands in the URL buffer.
        [$typed] = $after->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertStringContainsString('Hub URL: x_', $typed->view());
    }

    public function testAFailedRefetchFromACancelledAttemptKeepsTheClaimCodeOnTheLiveScreen(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $transport->json(200, ['claimCode' => 'EFGH-5678', 'claimId' => 'claim-8', 'expiresIn' => 600]);
        $transport->json(200, ['paired' => true, 'serverId' => 'srv-9']);
        $this->queueFailingRefetch($transport);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        // Esc, then `p` and a second claim for attempt C, which is now POLLING.
        [$cancelled] = $polling->update(new KeyMsg(KeyType::Escape));
        [$reopened] = $cancelled->update(new KeyMsg(KeyType::Char, 'p'));
        [$claiming, $secondCmd] = $this->typedHubUrl($reopened, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$live] = $claiming->update($this->runCmd($secondCmd));
        self::assertStringContainsString('Claim code: EFGH-5678', $live->view());

        // Poll A (stale) reports paired, and its refetch fails while attempt C polls.
        [$afterPoll, $fetchCmd] = $live->update($this->runCmd($pollCmd));
        [$after] = $afterPoll->update($this->runCmd($fetchCmd));

        self::assertStringContainsString('Claim code: EFGH-5678', $after->view(), 'the live claim code stays visible');
        self::assertStringNotContainsString('Press r to retry', $after->view());
    }

    public function testAStaleSuccessRefetchDoesNotReleaseTheBusyFlagOfTheReopenedRequest(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $transport->json(200, ['paired' => true, 'serverId' => 'srv-9']);
        foreach ($this->activePayloads() as $payload) {                 // refetch after the pairing
            $transport->json(200, $payload);
        }
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        // Esc during POLLING, `p` reopens, and Enter sends a second claim that is still in flight.
        [$cancelled] = $polling->update(new KeyMsg(KeyType::Escape));
        [$reopened] = $cancelled->update(new KeyMsg(KeyType::Char, 'p'));
        [$inFlight, $secondCmd] = $this->typedHubUrl($reopened, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($secondCmd, 'the reopened wizard sends its own claim');
        self::assertTrue($inFlight->isBusy(), 'the reopened claim is in flight');

        // Poll A reports paired, and its refetch settles while the reopened claim is still out.
        [$afterPaired, $fetchCmd] = $inFlight->update($this->runCmd($pollCmd));
        [$afterStatus] = $afterPaired->update($this->runCmd($fetchCmd));
        self::assertTrue($afterStatus->isBusy(), 'the refetch does not release the reopened claim');
        self::assertStringContainsString('Hub URL:', $afterStatus->view(), 'the live wizard stays open');

        [, $duplicateCmd] = $afterStatus->update(new KeyMsg(KeyType::Enter));
        self::assertNull($duplicateCmd, 'a second Enter while the reopened claim is in flight dispatches nothing');
    }

    public function testAClaimFromAnEarlierScreenInstanceDoesNotMatchThisScreensAttempt(): void
    {
        // Two screens are loaded in turn, so the status payloads are queued for both.
        $transport = $this->statusTransport(array_merge($this->inactivePayloads(), $this->inactivePayloads()));
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $earlier = $this->loaded($transport);
        $current = $this->loaded($transport);

        [$earlierWaiting] = $earlier->update(new KeyMsg(KeyType::Char, 'p'));
        [, $earlierCmd] = $this->typedHubUrl($earlierWaiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));

        [$currentWaiting] = $current->update(new KeyMsg(KeyType::Char, 'p'));
        [$currentWorking, $currentCmd] = $this->typedHubUrl($currentWaiting, 'https://hub.example')
            ->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($currentCmd, 'the current screen sends its own claim');

        // The earlier screen's claim lands on the current screen. Each screen starts its
        // attempts from zero, so the number alone must not let it through.
        $earlierClaim = $this->runCmd($earlierCmd);
        self::assertInstanceOf(HubPairingDoneMsg::class, $earlierClaim);
        [$after, $pollCmd] = $currentWorking->update($earlierClaim);
        self::assertNull($pollCmd, 'a claim from another screen starts no poll here');
        self::assertStringNotContainsString('Claim code', $after->view());
        self::assertStringContainsString('Hub URL:', $after->view(), 'the current wizard stays on its URL prompt');
    }

    public function testABare410IsTheExpiryOnTheFirstPollWithTheLiteralReason(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $transport->json(410, []);                                      // no body: only the HTTP status
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        $expired = $this->runCmd($pollCmd);
        self::assertInstanceOf(HubPairingExpiredMsg::class, $expired);
        self::assertSame('Claim has expired.', $expired->reason);
        self::assertSame(6, $transport->requestCount(), 'a bare 410 is not retried: four statuses, the claim, one poll');

        [, $toastCmd] = $polling->update($expired);
        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('Claim has expired.', $toast->message);
        self::assertStringNotContainsString('HTTP 410', $toast->message);
    }

    public function testAPollThatKeepsFailingRetriesTenTimesThenToastsTheServersMessage(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        for ($i = 0; $i < 10; $i++) {
            $transport->json(500, ['success' => false, 'message' => 'Hub down']);
        }
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        $expired = $this->drivePoll($polling, $pollCmd);
        self::assertInstanceOf(HubPairingExpiredMsg::class, $expired);
        self::assertSame('Hub down.', $expired->reason);
        self::assertSame(15, $transport->requestCount(), 'four statuses, the claim, then all ten polls');

        [$after, $toastCmd] = $polling->update($expired);
        self::assertStringNotContainsString('Claim code', $after->view(), 'the wizard closes');

        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsString('Hub down', $toast->message);
        self::assertStringNotContainsString('Pairing failed.', $toast->message);
    }

    public function testAPollThatNeverSeesPairingTimesOutAfterTenPolls(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        for ($i = 0; $i < 10; $i++) {
            $transport->json(200, ['paired' => false]);
        }
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        $expired = $this->drivePoll($polling, $pollCmd);
        self::assertInstanceOf(HubPairingExpiredMsg::class, $expired);
        self::assertSame('Pairing timed out.', $expired->reason);
        self::assertSame(15, $transport->requestCount(), 'ten pending answers, then the timeout without an eleventh request');

        [$after, $toastCmd] = $polling->update($expired);
        self::assertStringNotContainsString('Claim code', $after->view(), 'the wizard closes');
        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('Pairing timed out.', $toast->message);
    }

    public function testTheRealPendingEnvelopeRidesTheTransientPathAndSurfacesTheServersSentence(): void
    {
        // [review console-admin-049 fix r1] The server's real pending answer is
        // 200 {success:false,'Claim is still pending.'} with NO machine `status`
        // member. Guessing pending for a bare envelope is what turned an expired
        // claim into a "Pairing timed out." misdiagnosis, so an envelope without
        // a positive pending verdict rides the transient path instead: all ten
        // polls are spent, and the final attempt surfaces the server's own
        // sentence — a true statement, not the console's guess.
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        for ($i = 0; $i < 10; $i++) {
            $transport->json(200, ['success' => false, 'message' => 'Claim is still pending.']);
        }
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        $expired = $this->drivePoll($polling, $pollCmd);
        self::assertInstanceOf(HubPairingExpiredMsg::class, $expired);
        self::assertSame('Claim is still pending.', $expired->reason, 'the server sentence, not a guessed timeout');
        self::assertSame(15, $transport->requestCount(), 'four statuses, the claim, then ten polls');

        [$after, $toastCmd] = $polling->update($expired);
        self::assertStringNotContainsString('Claim code', $after->view(), 'the wizard closes');
        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('Claim is still pending.', $toast->message);
    }

    public function testTheRealExpiredEnvelopeSurfacesTheServersSentenceNotATimeoutDiagnosis(): void
    {
        // [review console-admin-049 fix r1, critical] The server's expired answer
        // on the wire today is 200 {success:false,'Claim has expired.'} with no
        // `status` member (AdminHubController::hubPoll drops the hub's verdict
        // when it re-emits). It must never be read as pending: with no positive
        // machine verdict it rides the transient path, and the last attempt
        // surfaces the server's sentence, so the operator learns the claim
        // lapsed instead of being told a pairing timed out.
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        for ($i = 0; $i < 10; $i++) {
            $transport->json(200, ['success' => false, 'message' => 'Claim has expired.']);
        }
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        $expired = $this->drivePoll($polling, $pollCmd);
        self::assertInstanceOf(HubPairingExpiredMsg::class, $expired);
        self::assertSame(
            'Claim has expired.',
            $expired->reason,
            'the lapsed claim is diagnosed, not guessed as a timeout',
        );
        self::assertSame(15, $transport->requestCount(), 'four statuses, the claim, then ten polls');

        [$after, $toastCmd] = $polling->update($expired);
        self::assertStringNotContainsString('Claim code', $after->view(), 'the wizard closes');
        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('Claim has expired.', $toast->message);
        self::assertStringNotContainsString('timed out', $toast->message);
    }

    public function testAStatusPendingEnvelopeIsAPendingPollWithoutAProseSniff(): void
    {
        // [review console-admin-049 fix r1] Pending is a POSITIVE machine
        // verdict: the 200 {success:false} envelope naming status:'pending'.
        // The message is prose and says nothing here — a reworded (or
        // non-English) sentence carrying the machine verdict still spends all
        // ten polls and reaches the timeout, and one without it never does.
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        for ($i = 0; $i < 10; $i++) {
            $transport->json(200, ['success' => false, 'message' => 'Awaiting the operator', 'status' => 'pending']);
        }
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        $expired = $this->drivePoll($polling, $pollCmd);
        self::assertInstanceOf(HubPairingExpiredMsg::class, $expired);
        self::assertSame('Pairing timed out.', $expired->reason, 'the prose-less machine verdict is a pending poll');
        self::assertSame(15, $transport->requestCount(), 'four statuses, the claim, then ten pending polls');

        [$after, $toastCmd] = $polling->update($expired);
        self::assertStringNotContainsString('Claim code', $after->view(), 'the wizard closes');
    }

    public function testABodyStatusExpiredIsTheExpiryWithoutAProseSniff(): void
    {
        // [review console-admin-049 fix r1] Forward-looking machine arm: a poll
        // body naming the `status:'expired'` verdict is an expiry, not a pending
        // poll — it short-circuits on the first poll (no retry) and surfaces the
        // server's own sentence. The server does not emit the member yet (see
        // CLAIM_VERDICT_EXPIRED); the pin holds the arm honest for the day it
        // does, and the real prose-only expired shape is pinned by
        // testTheRealExpiredEnvelopeSurfacesTheServersSentenceNotATimeoutDiagnosis.
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $transport->json(200, ['success' => false, 'message' => 'The claim lapsed', 'status' => 'expired']);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        $expired = $this->runCmd($pollCmd);
        self::assertInstanceOf(HubPairingExpiredMsg::class, $expired);
        self::assertSame('The claim lapsed.', $expired->reason);
        self::assertSame(6, $transport->requestCount(), 'the expired verdict is terminal on the first poll');

        [, $toastCmd] = $polling->update($expired);
        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('The claim lapsed', $toast->message);
    }

    public function testTheClaimBranchPredicatesReadMachineFieldsNotMessageProse(): void
    {
        // [review console-admin-049] Structural pin: the two predicates that
        // decide a poll's expiry vs pending outcome must classify on the HTTP
        // status and the body's structured verdicts only. A prose sniff
        // (str_contains / stripos / getMessage) reintroduced here would let a
        // locale change or a reworded server sentence flip the branch, so this
        // test reddens if one ever returns. Fix r1 note: the pin is honest
        // because the pending arm now demands a POSITIVE machine verdict — it
        // no longer locks in a guess that misdiagnosed the prose-only expired
        // answer as a timeout (see testTheRealExpiredEnvelope… pins).
        $lines = file(__DIR__ . '/../../src/Screen/AdminRemoteAccessScreen.php');
        foreach (['isClaimExpiry', 'isPendingAnswer'] as $method) {
            $ref = new \ReflectionMethod(AdminRemoteAccessScreen::class, $method);
            $src = implode(
                "\n",
                array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1),
            );
            self::assertStringNotContainsString('str_contains', $src, $method . ' must not sniff prose');
            self::assertStringNotContainsString('stripos', $src, $method . ' must not sniff prose');
            self::assertStringNotContainsString('getMessage', $src, $method . ' must not read message text');
        }
    }

    public function testAPollAuthErrorSurfacesASessionExpiryWithoutRetrying(): void
    {
        // A token with no refresh half, so the 401 is not retried through a refresh.
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $transport->json(401, ['error' => 'Unauthorized']);
        $screen = $this->screenWithNoRefresh($transport);
        $screen = $screen->update($this->runCmd($screen->init()))[0];

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        $expired = $this->drivePoll($polling, $pollCmd);
        self::assertInstanceOf(SessionExpiredMsg::class, $expired);
        self::assertSame(6, $transport->requestCount(), 'four statuses, the claim, then one poll with no retry');
    }

    public function testThePollSuccessDoesNotCloseTheLiveWizardBeforeItsMessageIsDispatched(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $transport->json(200, ['paired' => true, 'serverId' => 'srv-9']);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        $paired = $this->drivePoll($polling, $pollCmd);
        self::assertInstanceOf(HubPairingPollDoneMsg::class, $paired);
        self::assertStringContainsString(
            'Claim code: ABCD-1234',
            $polling->view(),
            'the poll callback must not move the wizard; only the dispatched message does',
        );

        [$after] = $polling->update($paired);
        self::assertStringNotContainsString('Claim code', $after->view(), 'the message closes the wizard');
    }

    // ---- [review console-admin-030] the poll is a cancellable subscription --

    public function testThePollIsDeclaredAsASubscriptionOnlyWhileTheWizardPolls(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $screen = $this->loaded($transport);

        self::assertNull($screen->subscriptions(), 'an idle screen arms nothing');

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertNull($waiting->subscriptions(), 'the URL prompt arms no poll yet');

        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling] = $working->update($this->runCmd($cmd));

        $subs = $polling->subscriptions();
        self::assertNotNull($subs, 'the polling wizard arms exactly one subscription');
        self::assertCount(1, $subs->all());
        self::assertTrue($subs->has('hub-pairing-poll'));
    }

    public function testCancellingTheWizardDropsTheArmedPollSoTheProgramCancelsItsTimer(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling] = $working->update($this->runCmd($cmd));
        self::assertNotNull($polling->pairingPoll());

        [$cancelled] = $polling->update(new KeyMsg(KeyType::Escape));

        // The screen stops declaring the subscription; the Program's reconcile
        // cancels the live timer. This is what the old recursive chain could
        // not do — its armed sleep had no handle to drop.
        self::assertNull($cancelled->pairingPoll(), 'the poll VO is dropped on cancel');
        self::assertNull($cancelled->subscriptions(), 'a cancelled screen arms nothing');
    }

    public function testReopeningTheWizardReplacesThePollRatherThanStackingASecondChain(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $transport->json(200, ['claimCode' => 'EFGH-5678', 'claimId' => 'claim-8', 'expiresIn' => 600]);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$first] = $working->update($this->runCmd($cmd));
        $firstPoll = $first->pairingPoll();

        [$cancelled] = $first->update(new KeyMsg(KeyType::Escape));
        [$reopened] = $cancelled->update(new KeyMsg(KeyType::Char, 'p'));
        [$reclaiming, $secondCmd] = $this->typedHubUrl($reopened, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$second] = $reclaiming->update($this->runCmd($secondCmd));

        self::assertNotSame($firstPoll, $second->pairingPoll(), 'a fresh poll replaces the cancelled one');
        // Both live under the one id, so the reconcile keeps a single arm: there
        // is no second chain stacked on the first.
        $subs = $second->subscriptions();
        self::assertNotNull($subs);
        self::assertCount(1, $subs->all(), 're-entry arms one subscription, never two');
    }

    public function testThePollCountdownIsLiveAndDecrementsWithEachAttempt(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        // Ten pending answers so the chain runs the full budget.
        for ($i = 0; $i < 10; $i++) {
            $transport->json(200, ['paired' => false]);
        }
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));
        [$polling, $pollCmd] = $working->update($this->runCmd($cmd));

        $poll = $polling->pairingPoll();
        self::assertNotNull($poll);
        self::assertSame(10, $poll->remaining(), 'the budget is the declared MAX_POLLS, not a TTL-derived figure');

        $this->runCmd($pollCmd);
        self::assertSame(9, $poll->remaining(), 'the first attempt decrements the live countdown');

        $this->runCmd($poll->first());
        self::assertSame(8, $poll->remaining(), 'each retry spends the same budget');
    }

    public function testTheWizardCarriesNoPrivatePollMathAndTheDoneMessageNoLongerRidesIt(): void
    {
        // Structural pin [review console-admin-030]: the pollLeft countdown and
        // its ceil-derived cap lived on the wizard and were never decremented.
        // The budget now belongs to the screen's Poll, so the wizard exposes
        // no poll accessor and the claim message no longer carries the TTL.
        self::assertFalse(
            method_exists(\Phlix\Console\Screen\PairingWizard::class, 'pollLeft'),
            'the wizard must not expose a poll countdown any more',
        );
        $done = new \ReflectionClass(HubPairingDoneMsg::class);
        self::assertFalse($done->hasProperty('expiresIn'), 'the claim message carries no TTL');
        self::assertFalse($done->hasProperty('pollLeft'), 'the claim message carries no poll budget');
    }

    // ---- [r1 critical + major] the arm reaches a real Program -------------

    public function testTheArmedPollTicksUnderARealProgramOverTheAppRoot(): void
    {
        // The screen's declarations are consulted only through the Program's
        // reconcile of the ACTIVE model, and this app's active model is always
        // the App root: Program::activeModel() unwraps a ScreenStackCapable
        // root and collectSubscriptions() descends only into Composite, Panes
        // and RootModelWithScreenStack children — App is none of those. Until
        // the root relayed its top frame's declarations the poll was
        // structurally dead: the one-shot first attempt was the only driver
        // that ever ran, so pairing died the moment the claim landed [review
        // console-admin-030, r1 critical]. This rail runs the REAL Program over
        // an App-shaped root and the test never touches the poll: every retry
        // below is the armed timer's own doing.
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        // Exactly two pending answers for the two periodic ticks (3 s and 6 s
        // on the virtual clock). A third tick would over-drain the transport
        // and fail loud, so the budget cannot quietly run past the window.
        $transport->json(200, ['paired' => false]);
        $transport->json(200, ['paired' => false]);

        $polling = $this->pollingScreen($transport);
        self::assertSame(5, $transport->requestCount(), 'four statuses + the claim; no attempt dispatched yet');

        $top = $this->runAppRoot($polling, 7.0);
        self::assertInstanceOf(AdminRemoteAccessScreen::class, $top);

        self::assertSame(7, $transport->requestCount(), 'the armed subscription fired twice on its own cadence');
        self::assertStringContainsString('/api/v1/admin/remote/hub/poll', $transport->requestAt(5)['url']);
        self::assertStringContainsString('/api/v1/admin/remote/hub/poll', $transport->requestAt(6)['url']);
        // The first attempt was never dispatched here (only the claim landed),
        // so the whole budget was live at arm time and two timer ticks spent
        // two of the ten — the countdown the Poll owns, decremented by the
        // Program's timer rather than by this test.
        self::assertSame(8, $top->pairingPoll()?->remaining(), 'two ticks spent two of the ten attempts');
    }

    public function testCancellingUnderARealProgramStopsTheArmedTimer(): void
    {
        // The acceptance's first bullet, measured rather than vacuous: leaving
        // the wizard kills the ARMED timer. The Esc lands mid-run through the
        // Program, so the reconcile is the thing that drops the arm; the ticks
        // due at 6 s and 9 s must never reach the transport.
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        for ($i = 0; $i < 4; $i++) {
            $transport->json(200, ['paired' => false]);
        }

        $polling = $this->pollingScreen($transport);
        $top = $this->runAppRoot($polling, 10.0, static function (Program $program, VirtualTimeLoop $loop): void {
            $loop->addTimer(4.0, static fn () => $program->send(new KeyMsg(KeyType::Escape)));
        });
        self::assertInstanceOf(AdminRemoteAccessScreen::class, $top);

        // 4 statuses + claim + the single tick that fired at 3 s, before the
        // cancel at 4 s. The two answers left queued are proof the chain — not
        // the budget — ended the run.
        self::assertSame(6, $transport->requestCount(), 'the cancel cancelled the live timer: no tick after it');
        self::assertNull($top->pairingPoll(), 'the live model holds no poll after the cancel');
        self::assertNull($top->subscriptions(), 'and declares nothing for the reconcile to keep');
    }

    /**
     * Drive the screen to PHASE_POLLING without dispatching the poll's first
     * attempt, so every later request can only be the armed subscription's.
     */
    private function pollingScreen(FakeTransport $transport): AdminRemoteAccessScreen
    {
        $screen = $this->loaded($transport);
        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$working, $cmd] = $this->typedHubUrl($waiting, 'https://hub.example')->update(new KeyMsg(KeyType::Enter));

        [$polling] = $working->update($this->runCmd($cmd));
        self::assertNotNull($polling->pairingPoll(), 'the claim arms the poll');

        return $polling;
    }

    /**
     * Run a real Program over an App-shaped root carrying $screen as its top
     * frame — the wiring bin/phlix installs (no ProgramOptions::$subscriptions
     * override, so the model route is the only one). The virtual clock
     * jump-clocks to each armed due instant, so a 3-second cadence costs no
     * wall time; $script may drop a key mid-run.
     */
    private function runAppRoot(AdminRemoteAccessScreen $screen, float $runSeconds, ?\Closure $script = null): Model
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $app = new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [['route' => Route::AdminRemote, 'screen' => $screen]],
            cols: 120,
            rows: 44,
        );

        $loop = new VirtualTimeLoop();
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP)
            ?: throw new \RuntimeException('socket pair unavailable');
        $program = new Program($app, new ProgramOptions(
            input: $pair[0],
            output: fopen('php://memory', 'r+') ?: throw new \RuntimeException('memory stream unavailable'),
            loop: $loop,
            windowSize: ['cols' => 120, 'rows' => 44],
        ));

        $loop->addTimer($runSeconds, static fn () => $program->quit());
        if ($script !== null) {
            $script($program, $loop);
        }

        try {
            return $program->run()->screen() ?? $app;
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    /**
     * Run a pairing poll to its terminal outcome. The first attempt rides the
     * command update() returned; each retry is the periodic subscription's
     * tick, which the Poll exposes as a drive seam so the chain can be pumped
     * without a wall clock or a Program. A retry resolves to null (skip the
     * dispatch); the budget-spending attempt is always terminal.
     */
    private function drivePoll(AdminRemoteAccessScreen $polling, ?\Closure $pollCmd): Msg
    {
        self::assertNotNull($pollCmd);
        $poll = $polling->pairingPoll();
        self::assertNotNull($poll, 'the polling wizard arms a pairing poll');

        $settled = $this->runCmd($pollCmd);
        while ($settled === null) {
            self::assertFalse($poll->isSpent(), 'the poll spent its budget without a terminal outcome');
            $settled = $this->runCmd($poll->first());
        }

        return $settled;
    }

    // ---- hub unenroll --------------------------------------------------

    public function testHubUnenrollArmsAConfirmThenPerformsOnY(): void
    {
        $transport = $this->statusTransport($this->activePayloads());   // init (paired)
        $transport->json(200, ['success' => true]);                     // unenroll
        foreach ($this->inactivePayloads() as $p) {                     // refetch
            $transport->json(200, $p);
        }
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_HUB);

        [$armed, $armCmd] = $screen->update(new KeyMsg(KeyType::Char, 'u'));
        self::assertNull($armCmd);
        self::assertSame('unenroll', $armed->pendingConfirm());
        self::assertStringContainsString('Unenroll from the hub?', $armed->view());

        [$busy, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertTrue($busy->isBusy());
        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminRemoteActionDoneMsg::class, $done);
        self::assertStringContainsString('Unenrolled', $done->message);
        self::assertStringContainsString('/api/v1/admin/remote/hub/unenroll', $transport->requestAt(4)['url']);
    }

    public function testHubUnenrollIsANoOpWhenUnpaired(): void
    {
        // Inactive payload = unpaired → `u` does nothing (pairing wizard deferred).
        $screen = $this->loaded($this->statusTransport($this->inactivePayloads()));
        self::assertSame(self::PANEL_HUB, $screen->selectedPanel());

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'u'));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- [phlix-console-admin-006] the armed question rides the status slot --

    public function testAtATwentyFourRowViewportTheArmedQuestionIsVisibleWhileKeysAreCaptured(): void
    {
        // The four-panel body stacks ~22 lines, so at a 24-row viewport the old
        // in-body status line — and the gate question appended to it — fell
        // below the fold while the gate still captured every key. The question
        // now renders through the frame's status slot, the one row Chrome
        // guarantees inside the viewport.
        $transport = $this->statusTransport($this->activePayloads());   // init (paired)
        $transport->json(200, ['success' => true]);                     // unenroll
        foreach ($this->inactivePayloads() as $p) {                     // refetch
            $transport->json(200, $p);
        }
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_HUB);
        [$small] = $screen->update(new WindowSizeMsg(100, 24));

        [$armed, $armCmd] = $small->update(new KeyMsg(KeyType::Char, 'u'));
        self::assertNull($armCmd);
        self::assertSame('unenroll', $armed->pendingConfirm(), 'the gate is armed and capturing keys');

        $view = $armed->view();
        self::assertStringContainsString('Unenroll from the hub?', $view, 'the question is visible at the fake height');
        self::assertStringContainsString('(y/n)', $view, 'the suffix travels with the question');

        // And the captured keys act — the visible question is the live gate.
        [$busy, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertTrue($busy->isBusy());
        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminRemoteActionDoneMsg::class, $done);
        self::assertSame('POST', $transport->requestAt(4)['method']);
    }

    public function testAnUnrelatedKeyDuringAConfirmIsIgnored(): void
    {
        // [S-cadmin-009] the single stray policy: the remote-access family
        // used to cancel on any non-y key; now a stray is ignored — the gate
        // stays armed and no request is issued.
        $transport = $this->statusTransport($this->activePayloads());
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_HUB);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'u'));
        self::assertSame('unenroll', $armed->pendingConfirm());

        // A stray key (not `y`) lingers the gate without acting.
        [$still, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'z'));
        self::assertSame('unenroll', $still->pendingConfirm());
        self::assertNull($cmd);
        self::assertSame(
            4,
            $transport->requestCount(),
            'the ignored stray issued no request beyond the four status legs [console-admin-007]',
        );
    }

    // ---- failure / auth ------------------------------------------------

    public function testActionFailureToastsTheFriendlyMessageAndLeavesStatusUnchanged(): void
    {
        // LANDMINE: the 409 body uses `message`, NOT `error` — the toast shows the
        // friendly text, not "HTTP 409".
        $transport = $this->statusTransport($this->activePayloads());   // init (connected)
        $transport->json(409, ['success' => false, 'message' => 'Relay not connected.']); // ping
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_RELAY);

        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(AdminRemoteActionFailedMsg::class, $msg);
        self::assertSame('Relay not connected.', $msg->message);

        [$after, $toastCmd] = $busy->update($msg);
        self::assertFalse($after->isBusy());
        self::assertNotNull($after->status());
        self::assertTrue($after->status()->relay->connected, 'the status is unchanged on failure');

        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsString('Relay not connected.', $toast->message);
        self::assertStringNotContainsString('HTTP 409', $toast->message);
    }

    public function testActionAuthErrorSurfacesASessionExpiry(): void
    {
        $transport = $this->statusTransport($this->activePayloads());
        $transport->json(401, ['error' => 'Unauthorized']);   // relay enable, no refresh
        $screen = $this->screenWithNoRefresh($transport);
        $loaded = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminRemoteStatusLoadedMsg::class, $loaded);
        $screen = $screen->update($loaded)[0];
        for ($i = 0; $i < self::PANEL_RELAY; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        }

        // The severing rail now arms; `y` fires it and the 401 surfaces.
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        [, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    // ---- refresh / busy / nav / misc -----------------------------------

    public function testRRefetchesAllFourStatuses(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());
        foreach ($this->activePayloads() as $p) {
            $transport->json(200, $p);
        }
        $screen = $this->loaded($transport);

        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertTrue($busy->isBusy());
        self::assertFalse($busy->isLoaded());

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminRemoteStatusLoadedMsg::class, $msg);
        self::assertTrue($msg->status->hub->paired);
    }

    public function testActionsAreIgnoredWhileBusy(): void
    {
        $screen = $this->loadedActiveOn(self::PANEL_RELAY);

        // `e` fires immediately (enabling is not severing); `d` arms a gate.
        [$busy] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertTrue($busy->isBusy());

        // A second key while busy is a no-op.
        [$same, $cmd] = $busy->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertSame($busy, $same);
        self::assertNull($cmd);
    }

    public function testActionKeysAreNoOpsBeforeTheStatusLoads(): void
    {
        $screen = $this->screenWith($this->statusTransport($this->activePayloads()));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testTheBusyStateRendersAWorkingNote(): void
    {
        $transport = $this->statusTransport($this->activePayloads());
        $transport->json(200, ['success' => true]);
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_RELAY);

        [$busy] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        self::assertTrue($busy->isBusy());
        self::assertStringContainsString('Working…', $busy->view());
    }

    public function testEscapeAndQGoBack(): void
    {
        $screen = $this->loaded($this->statusTransport($this->activePayloads()));

        [, $escCmd] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($escCmd));

        [, $qCmd] = $screen->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($qCmd));
    }

    public function testAnUnhandledKeyIsANoOp(): void
    {
        $screen = $this->loaded($this->statusTransport($this->activePayloads()));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'z'));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testANonHandledKeyTypeIsANoOp(): void
    {
        $screen = $this->loaded($this->statusTransport($this->activePayloads()));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testAnUnhandledMsgIsANoOp(): void
    {
        $screen = $this->loaded($this->statusTransport($this->activePayloads()));

        [$next, $cmd] = $screen->update(new class implements Msg {
        });
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testResizeAdjustsTheFrame(): void
    {
        $screen = $this->loaded($this->statusTransport($this->activePayloads()));

        [$resized] = $screen->update(new WindowSizeMsg(60, 20));
        self::assertNotSame($screen, $resized);
        self::assertStringContainsString('Hub Pairing', $resized->view());
    }

    public function testRefreshIsAllowedDuringBusy(): void
    {
        $transport = $this->statusTransport($this->activePayloads());
        $transport->json(200, ['success' => true]);
        foreach ($this->activePayloads() as $p) {
            $transport->json(200, $p);
        }
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_RELAY);

        // `e` fires immediately and is in flight; `d` would merely arm a gate.
        [$busy] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertTrue($busy->isBusy());

        // `r` refreshes even while busy (a harmless re-fetch).
        [$refreshing, $cmd] = $busy->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertTrue($refreshing->isBusy());
        self::assertNotNull($cmd);
    }

    public function testCrumbLabelAndWithCrumbsAreImmutable(): void
    {
        $screen = $this->loaded($this->statusTransport($this->activePayloads()));

        self::assertSame('Remote Access', $screen->crumbLabel());

        $withCrumbs = $screen->withCrumbs(['Admin', 'Remote Access']);
        self::assertNotSame($screen, $withCrumbs);
        self::assertSame('Remote Access', $withCrumbs->crumbLabel());
    }

    public function testThemeIsAppliedImmutably(): void
    {
        $screen = $this->loaded($this->statusTransport($this->activePayloads()));

        $themed = $screen->withTheme(Theme::midnight());
        self::assertNotSame($screen, $themed);
        self::assertStringContainsString('Hub Pairing', $themed->view());
    }

    // ---- harness -------------------------------------------------------

    /** A screen loaded with whatever the transport's first 4 GETs yield, panel moved to $panel. */
    private function loadedActiveOnTransport(FakeTransport $transport, int $panel): AdminRemoteAccessScreen
    {
        $screen = $this->loaded($transport);
        for ($i = 0; $i < $panel; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        }
        self::assertSame($panel, $screen->selectedPanel());

        return $screen;
    }

    /**
     * A Port-Forward-panel screen with the candidates sub-view opened AND its fetch
     * (yielding $payload) resolved — ready to render / scroll.
     */
    private function openedCandidates(array $payload): AdminRemoteAccessScreen
    {
        $transport = $this->statusTransport($this->activePayloads());
        $transport->json(200, $payload);
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_PORTFORWARD);

        [$opening, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminPortForwardCandidatesLoadedMsg::class, $msg);

        return $opening->update($msg)[0];
    }

    /**
     * @param list<Msg>    $msgs
     * @param class-string $class
     */
    private function firstOf(array $msgs, string $class): ?Msg
    {
        foreach ($msgs as $msg) {
            if ($msg instanceof $class) {
                return $msg;
            }
        }

        return null;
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
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof Msg ? $msg : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    /**
     * @return list<Msg>
     */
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

    // ---- [review phlix-console-admin-013] action-busy vs fetch-busy ----

    public function testRefreshDuringInFlightActionKeepsActionBusy(): void
    {
        $transport = $this->statusTransport($this->inactivePayloads());  // init (4 statuses)
        $transport->json(200, ['success' => true]);                      // relay/enable
        foreach ($this->activePayloads() as $p) {                       // 'r' refresh (4)
            $transport->json(200, $p);
        }
        foreach ($this->activePayloads() as $p) {                       // done refetch (4)
            $transport->json(200, $p);
        }
        $screen = $this->loadedActiveOnTransport($transport, self::PANEL_RELAY);

        [$busy, $enableCmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertTrue($busy->isBusy());
        $done = $this->runCmd($enableCmd);
        self::assertInstanceOf(AdminRemoteActionDoneMsg::class, $done);

        [$refreshing, $refreshCmd] = $busy->update(new KeyMsg(KeyType::Char, 'r'));
        $refreshed = $this->runCmd($refreshCmd);
        self::assertInstanceOf(AdminRemoteStatusLoadedMsg::class, $refreshed);
        [$gated] = $refreshing->update($refreshed);

        // The landed statuses are a FETCH completion — enable is still in flight.
        self::assertStringContainsString('Working…', $gated->view());
        self::assertSame(9, $transport->requestCount());
        [$same, $cmd] = $gated->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertSame($gated, $same, 'a second relay action is ignored while one is in flight');
        self::assertNull($cmd);
        self::assertSame(9, $transport->requestCount(), 'the blocked action issued no request');

        [$landed, $batch] = $gated->update($done);
        self::assertTrue($landed->isBusy(), 'the refetch keeps the screen busy');
        $refetched = null;
        foreach ($this->collectCmd($batch) as $m) {
            if ($m instanceof AdminRemoteStatusLoadedMsg) {
                $refetched = $m;
            }
        }
        self::assertInstanceOf(AdminRemoteStatusLoadedMsg::class, $refetched);
        [$settled] = $landed->update($refetched);
        self::assertFalse($settled->isBusy());
        self::assertStringNotContainsString('Working…', $settled->view());

        [, $again] = $settled->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertNotNull($again, 'the screen accepts new actions once settled');
    }

    public function testTheHubUrlBufferClampsAnOversizedPasteAtTheDeclaredBound(): void
    {
        // [review console-admin-051] the wizard's hand-rolled URL buffer is
        // bounded like the sugar-forms fields: runes past the cap are refused,
        // so an oversized paste can never round-trip into the claim body.
        $transport = $this->statusTransport($this->inactivePayloads());
        $transport->json(200, ['claimCode' => 'ABCD-1234', 'claimId' => 'claim-7', 'expiresIn' => 600]);
        $screen = $this->loaded($transport);

        [$waiting] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        $typing = $this->typedHubUrl($waiting, 'https://hub.example/' . str_repeat('a', 2100));
        [, $cmd] = $typing->update(new KeyMsg(KeyType::Enter));

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(HubPairingDoneMsg::class, $msg);
        $body = json_decode($transport->requestAt(4)['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(
            'https://hub.example/' . str_repeat('a', 2048 - strlen('https://hub.example/')),
            $body['hubUrl'],
            'the URL buffer clamps at the declared bound',
        );
    }
}
