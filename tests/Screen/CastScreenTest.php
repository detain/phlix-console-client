<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Cast\CastBackend;
use Phlix\Console\Api\Cast\CastClient;
use Phlix\Console\Api\Dto\Cast\CastDevice;
use Phlix\Console\Api\Dto\Cast\CastStatus;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Transport;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\CastActionDoneMsg;
use Phlix\Console\Msg\CastActionFailedMsg;
use Phlix\Console\Msg\CastDevicesFailedMsg;
use Phlix\Console\Msg\CastDevicesLoadedMsg;
use Phlix\Console\Msg\CastFailedMsg;
use Phlix\Console\Msg\CastStartedMsg;
use Phlix\Console\Msg\CastStatusLoadedMsg;
use Phlix\Console\Msg\CastStatusTickMsg;
use Phlix\Console\Msg\CastStopDoneMsg;
use Phlix\Console\Msg\CastStopFailedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\CastScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\TickRequest;
use SugarCraft\Toast\ToastType;
use Phlix\Console\Tests\Support\PromiseHarness;

use function React\Promise\resolve;

final class CastScreenTest extends TestCase
{
    use PromiseHarness;

    private const BASE = 'https://srv.example';

    private function item(): MediaItem
    {
        return MediaItem::fromArray([
            'id' => 'm-7',
            'name' => 'The Matrix',
            'type' => 'movie',
            'poster_url' => 'https://srv.example/p/m-7.jpg',
            'runtime' => 136,
            'stream_url' => 'https://srv.example/media/m-7/stream?sig=x',
        ]);
    }

    private function screenWith(FakeTransport $transport): CastScreen
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new CastScreen(new CastClient($api), $this->item(), self::BASE, cols: 120, rows: 40);
    }

    /** A screen whose token has NO refresh token, so a 401 surfaces an AuthError (no refresh-retry). */
    private function screenNoRefresh(FakeTransport $transport): CastScreen
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new CastScreen(new CastClient($api), $this->item(), self::BASE, cols: 120, rows: 40);
    }

    /** All four discovery legs scripted with one device each (cc, roku, airplay, dlna order). */
    private function fullDiscovery(): FakeTransport
    {
        return (new FakeTransport())
            ->json(200, ['devices' => [['device_id' => 'cc-1', 'name' => 'Living Room TV', 'model' => 'Chromecast Ultra']]])
            ->json(200, ['devices' => [['device_id' => 'roku-1', 'name' => 'Bedroom Roku', 'model' => 'Roku Ultra']]])
            ->json(200, ['devices' => [['device_id' => 'ap-1', 'name' => 'Apple TV', 'supports_video' => true]]])
            ->json(200, ['renderers' => [['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV', 'manufacturer' => 'Samsung']]]);
    }

    /** Drive init → the loaded Msg → the picker. */
    private function picker(FakeTransport $transport): CastScreen
    {
        return $this->pickerOn($this->screenWith($transport));
    }

    private function pickerOn(CastScreen $screen): CastScreen
    {
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(CastDevicesLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    /** A device of each backend, for direct fabrication. */
    private function device(CastBackend $backend): CastDevice
    {
        return new CastDevice($backend, 'id-1', 'Test Device', 'Model X', 'detail', null);
    }

    // ---- discovery / init ----------------------------------------------

    public function testInitFansOutDiscovery(): void
    {
        $transport = $this->fullDiscovery();
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(CastDevicesLoadedMsg::class, $msg);
        self::assertCount(4, $msg->devices);
        self::assertSame(4, $transport->requestCount());
    }

    public function testDiscoveringStateBeforeDevices(): void
    {
        $screen = $this->screenWith($this->fullDiscovery());

        self::assertSame('discovering', $screen->mode());
        self::assertFalse($screen->isLoaded());
        self::assertStringContainsString('Searching for devices', $screen->view());
    }

    public function testCrumbAndHint(): void
    {
        $view = $this->screenWith($this->fullDiscovery())->view();

        self::assertStringContainsString('Cast', $view);
    }

    // ---- picker --------------------------------------------------------

    public function testPickerRendersTheDeviceTableWithEachBackend(): void
    {
        $screen = $this->picker($this->fullDiscovery());

        self::assertSame('picker', $screen->mode());
        self::assertTrue($screen->isLoaded());
        self::assertCount(4, $screen->deviceList());

        $view = $screen->view();
        self::assertStringContainsString('Living Room TV', $view);
        self::assertStringContainsString('Chromecast', $view);
        self::assertStringContainsString('Roku', $view);
        self::assertStringContainsString('AirPlay', $view);
        self::assertStringContainsString('DLNA', $view);
        self::assertStringContainsString('The Matrix', $view);
        self::assertStringContainsString('cast', $view);
    }

    public function testSelectionMovesAndClamps(): void
    {
        $screen = $this->picker($this->fullDiscovery());
        self::assertSame(0, $screen->selectedIndex());

        [$up] = $screen->update(new KeyMsg(KeyType::Up));
        self::assertSame($screen, $up, 'up at the top is a clamped no-op');

        [$down] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->selectedIndex());

        $bottom = $down;
        for ($i = 0; $i < 10; $i++) {
            [$bottom] = $bottom->update(new KeyMsg(KeyType::Down));
        }
        self::assertSame(3, $bottom->selectedIndex(), 'clamped at the last device');
    }

    public function testEmptyDevicesShowsThePlaceholder(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['devices' => []])
            ->json(200, ['devices' => []])
            ->json(200, ['devices' => []])
            ->json(200, ['renderers' => []]);

        $screen = $this->picker($transport);

        self::assertSame([], $screen->deviceList());
        self::assertStringContainsString('No cast devices found', $screen->view());
        // The empty placeholder adopts the house "Press k to X." voice — the
        // parenthetical '(r to rescan)' style is retired [review
        // console__writer #16 / CU-040].
        self::assertStringContainsString('Press r to rescan.', $screen->view());
    }

    public function testSelectionInAnEmptyPickerIsANoOp(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['devices' => []])
            ->json(200, ['devices' => []])
            ->json(200, ['devices' => []])
            ->json(200, ['renderers' => []]);
        $screen = $this->picker($transport);

        [$down] = $screen->update(new KeyMsg(KeyType::Down));
        [$up] = $screen->update(new KeyMsg(KeyType::Up));

        self::assertSame($screen, $down);
        self::assertSame($screen, $up);
    }

    public function testUnnamedDeviceRendersAPlaceholderName(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['devices' => [['device_id' => 'cc-1']]])
            ->json(200, ['devices' => []])
            ->json(200, ['devices' => []])
            ->json(200, ['renderers' => []]);

        $screen = $this->picker($transport);

        self::assertStringContainsString('(unnamed)', $screen->view());
    }

    public function testRescanReDiscovers(): void
    {
        $screen = $this->picker($this->fullDiscovery());

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertSame('discovering', $next->mode());
        self::assertSame([], $next->deviceList());
        self::assertInstanceOf(\Closure::class, $cmd);
    }

    public function testDiscoveryFailureShowsErrorAndRetry(): void
    {
        // A transport that is dead synchronously (a broken HTTP layer cannot even
        // hand back a promise): the fan-out explodes while the first leg is being
        // built, before any rejection handler could ride it. The command must
        // normalize that into a real {@see CastDevicesFailedMsg} — previously the
        // handler was vestigial because the per-backend legs only absorbed
        // ASYNC failures, and a total failure escaped as a raw throw.
        $transport = new class implements Transport {
            public function send(string $method, string $url, array $headers, string $body): PromiseInterface
            {
                throw new \RuntimeException('all cast backends unreachable');
            }
        };

        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = new CastScreen(new CastClient($api), $this->item(), self::BASE, cols: 120, rows: 40);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(
            CastDevicesFailedMsg::class,
            $msg,
            'total discovery failure must land as a Msg through the command, not leak an exception',
        );

        [$failed] = $screen->update($msg);
        // A dead HTTP layer is an OUTAGE, not an empty network: the screen hands
        // ExceptionSentences a curated fallback [phlix-console-playback-033] so the
        // line says "discovery failed" instead of the generic unexpected-error text.
        // The sync throw rides the auth ladder's handler and rejects with its raw
        // class, so the legs' rejection arms collect it into the failure-reason
        // channel [finding console-playback-080] and the row cites it.
        self::assertSame('Cast discovery failed — no device on the network answered. (RuntimeException)', $failed->error());
        self::assertStringNotContainsString('No cast devices found', $failed->view());
        self::assertStringContainsString('rescan', $failed->view());

        [$rescanning, $cmd] = $failed->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertSame('discovering', $rescanning->mode());
        self::assertInstanceOf(\Closure::class, $cmd);
    }

    public function testEveryLegRejectingFiresTheFailedMsgWithADistinctLine(): void
    {
        // [phlix-console-playback-033] Four ASYNC rejections (every backend down)
        // used to resolve as an empty list, so the picker silently lied: "No cast
        // devices found on the network." The fan-out now rejects on total failure
        // and the screen shows the curated outage line instead — with the
        // collected backend failure CLASSES cited beside it [finding
        // console-playback-080], so the row says which failure families killed the
        // network without ever quoting a message verbatim.
        $screen = $this->screenWith(
            (new FakeTransport())
                ->fail(new \RuntimeException('chromecast unreachable'))
                ->fail(new \RuntimeException('roku unreachable'))
                ->fail(new \RuntimeException('airplay unreachable'))
                ->fail(new \RuntimeException('dlna unreachable')),
        );

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(CastDevicesFailedMsg::class, $msg);

        [$failed] = $screen->update($msg);
        // FakeTransport rejections ride the transport promise, so ApiClient::exchange()
        // funnels them all into the NetworkError family — the channel's class list
        // is that honest taxonomy, de-duplicated.
        self::assertSame('Cast discovery failed — no device on the network answered. (Phlix\Console\Api\NetworkError)', $failed->error());
        self::assertStringNotContainsString('No cast devices found', $failed->view());
        self::assertStringContainsString('Press r to rescan.', $failed->view());
        foreach (['chromecast unreachable', 'roku unreachable', 'airplay unreachable', 'dlna unreachable'] as $prose) {
            self::assertStringNotContainsString($prose, $failed->error(), 'exception messages never reach the row');
        }
    }

    public function testTheDiscoveryErrorRowCitesEachDistinctBackendClass(): void
    {
        // [finding console-playback-080] The row names the failure families, in
        // leg order, de-duplicated — the detail the old code let evaporate in the
        // device-list leg's `[[], true]` map.
        $screen = $this->screenWith(
            (new FakeTransport())
                ->fail(new \RuntimeException('chromecast unreachable'))
                ->fail(new \LogicException('roku config broken'))
                ->json(404, ['error' => 'airplay manager not configured'])
                ->fail(new \DomainException('dlna socket poisoned')),
        );

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(CastDevicesFailedMsg::class, $msg);

        $error = $screen->update($msg)[0]->error();
        // Transport deaths collapse to NetworkError (the two families are the
        // de-duplicated row), the 404 stays ApiError — which failure families
        // killed the network, with no message quoted from any of them.
        self::assertStringContainsString(
            '(Phlix\Console\Api\NetworkError, Phlix\Console\Api\ApiError)',
            $error,
        );
        self::assertStringNotContainsString('airplay manager not configured', $error, 'wire prose stays out of the row');
    }

    // ---- the shared sync-throw wrap [finding console-playback-053] --------

    /**
     * A transport that answers the four discovery legs and then SYNC-THROWS on
     * every later request — the dead-HTTP-stack shape the wrap must normalize
     * into a rejection instead of letting escape the command. Safe today only
     * because ApiClient::send() never sync-throws; the wrap is what keeps the
     * next edit from being the one that does.
     */
    private function deadAfterDiscovery(): Transport
    {
        return new class implements Transport {
            /** @var list<array{method:string,url:string,headers:array<string,string>,body:string}> */
            public array $requests = [];

            public function send(string $method, string $url, array $headers, string $body): PromiseInterface
            {
                $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
                $leg = count($this->requests);
                if ($leg <= 4) {
                    $key = $leg === 4 ? 'renderers' : 'devices';
                    $row = $leg === 4
                        ? ['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']
                        : ['device_id' => 'dev-' . $leg, 'name' => 'Device ' . $leg];

                    return resolve(new Response(
                        200,
                        ['Content-Type' => 'application/json'],
                        (string) json_encode([$key => [$row]]),
                    ));
                }

                throw new \RuntimeException('the HTTP stack is dead');
            }
        };
    }

    public function testASyncThrowingCastSendLandsAsAFailedMsgNotARawThrow(): void
    {
        // discoverCmd's law, generalized [finding console-playback-053]: castCmd
        // used to build its promise verbatim inside the closure, so a transport
        // that throws before handing back a promise escaped the command without
        // ever becoming a Msg.
        $api = new ApiClient(self::BASE, $transport = $this->deadAfterDiscovery());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $this->item(), self::BASE, cols: 120, rows: 40));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(CastFailedMsg::class, $msg, 'a sync throw must land as the screen\'s own failure Msg');
        self::assertNotSame('', $msg->reason, 'the rejection never evaporates into an empty reason');
        self::assertStringNotContainsString('the HTTP stack is dead', $msg->reason, 'raw transport prose stays on the log');
        self::assertCount(5, $transport->requests);
    }

    public function testASyncThrowingStopLandsAsAStopFailedMsg(): void
    {
        $api = new ApiClient(self::BASE, $this->deadAfterDiscovery());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $this->item(), self::BASE, cols: 120, rows: 40));
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        [, $cmd] = $tp->update(new KeyMsg(KeyType::Char, 'x'));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(CastStopFailedMsg::class, $msg, 'the stop arm is guarded by the same wrap');
    }

    public function testASyncThrowingTransportActionLandsAsAnActionFailedMsg(): void
    {
        $api = new ApiClient(self::BASE, $this->deadAfterDiscovery());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $this->item(), self::BASE, cols: 120, rows: 40));
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        [, $cmd] = $tp->update(new KeyMsg(KeyType::Space));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(CastActionFailedMsg::class, $msg, 'pause/resume/seek share the one wrap');
    }

    public function testASyncThrowingStatusPollStaysBestEffort(): void
    {
        // The poll's reject arm maps to null (keep the last-known line). The wrap
        // is what lets that arm see a SYNC throw at all — before it, the throw
        // escaped the command and the null arm never ran.
        $api = new ApiClient(self::BASE, $this->deadAfterDiscovery());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $this->item(), self::BASE, cols: 120, rows: 40));
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        [, $cmd] = $tp->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($this->runCmd($cmd), 'a dead stack must not crash the poll');
    }

    public function testASyncThrowingReplacementStopStillCasts(): void
    {
        // stopThenCastCmd: the stop leg's sync throw is normalized into the
        // rejection the chain's other arm already handles, so the replacement
        // cast still goes out through the same command.
        $api = new ApiClient(self::BASE, $transport = $this->deadAfterDiscovery());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $this->item(), self::BASE, cols: 120, rows: 40));
        $cc = new CastDevice(CastBackend::Chromecast, 'dev-1', 'Device 1', null, null, null);
        [$tp] = $screen->update(new CastStartedMsg($cc));
        [$back] = $tp->update(new KeyMsg(KeyType::Escape));
        self::assertNotNull($back->liveDevice());

        [$onNext] = $back->update(new KeyMsg(KeyType::Down));
        self::assertSame('dev-2', $onNext->deviceList()[$onNext->selectedIndex()]->id);
        [, $cmd] = $onNext->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($cmd, 'Enter on a different device while one is live fires stop-then-cast');

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(CastFailedMsg::class, $msg, 'the chain settles as a Msg, never as a raw throw');
        self::assertCount(6, $transport->requests, 'the stop and the replacement cast were both attempted');
    }

    public function testCastCommandFiresOnePostPerExecutionAndNeverAtBuildTime(): void
    {
        // The deferred-invocation law [finding console-playback-076], pinned by
        // DOUBLE dispatch: castCmd used to build its POST eagerly inside
        // update(), deferring only the await — the wire was hit at build time,
        // the command was not replayable, and a builder that ever ran twice
        // double-fired. The call now sits inside the Cmd::promise closure body
        // (the discoverCmd idiom), and the honest proof counts BOTH halves:
        // zero POSTs for the update pass that only builds the command, and
        // exactly one fresh POST per execution of that same closure.
        $transport = $this->fullDiscovery()
            ->json(200, ['session_id' => 'sess-1'])
            ->json(200, ['session_id' => 'sess-2']);
        $screen = $this->picker($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($cmd, 'Enter builds the cast command');
        self::assertSame(
            4,
            $transport->requestCount(),
            'the update pass that only BUILDS the command touches the wire zero times',
        );

        $first = $this->runCmd($cmd);
        self::assertInstanceOf(CastStartedMsg::class, $first);
        self::assertSame(5, $transport->requestCount(), 'the first execution dispatches exactly one POST /cast');

        $second = $this->runCmd($cmd);
        self::assertInstanceOf(CastStartedMsg::class, $second, 'the command is replayable, not a one-shot side effect');
        self::assertSame(
            6,
            $transport->requestCount(),
            'a second execution of the SAME closure fires one fresh POST — once per execution, never at build time',
        );
    }

    public function testVideoIncapableDeviceIsBadgedAndRefusedWithoutAPost(): void
    {
        // [phlix-console-playback-034] An AirPlay renderer reporting
        // supports_video=false is an audio target: the picker badges it and Enter
        // refuses locally — no POST ever leaves the client.
        $transport = (new FakeTransport())
            ->json(200, ['devices' => [['device_id' => 'cc-1', 'name' => 'Living Room TV', 'model' => 'Chromecast Ultra']]])
            ->json(200, ['devices' => [['device_id' => 'roku-1', 'name' => 'Bedroom Roku', 'model' => 'Roku Ultra']]])
            ->json(200, ['devices' => [['device_id' => 'ap-1', 'name' => 'Kitchen HomePod', 'supports_video' => false]]])
            ->json(200, ['renderers' => [['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV', 'manufacturer' => 'Samsung']]]);
        $screen = $this->picker($transport);

        self::assertStringContainsString('no video', $screen->view());

        [$onHomePod] = $screen->update(new KeyMsg(KeyType::Down));
        [$onHomePod] = $onHomePod->update(new KeyMsg(KeyType::Down));
        self::assertSame(2, $onHomePod->selectedIndex());

        [, $cmd] = $onHomePod->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(CastFailedMsg::class, $msg);
        self::assertSame('That device does not support video playback.', $msg->reason);
        self::assertSame(4, $transport->requestCount(), 'a refused cast must never dispatch a POST');

        [$back] = $onHomePod->update($msg);
        self::assertSame('picker', $back->mode());
        self::assertStringContainsString('no video', $back->view());
    }

    public function testRefusesVideoOnlyOnAffirmativeFalse(): void
    {
        // Tri-state: unknown (null) and true never block — only an affirmative
        // false does. Backends other than AirPlay report no capability at all.
        self::assertFalse($this->device(CastBackend::Chromecast)->refusesVideo(), 'unknown capability never blocks');
        self::assertFalse((new CastDevice(CastBackend::AirPlay, 'id', 'n', null, null, true))->refusesVideo());
        self::assertTrue((new CastDevice(CastBackend::AirPlay, 'id', 'n', null, null, false))->refusesVideo());
    }

    public function testEscFromPickerNavigatesBack(): void
    {
        $screen = $this->picker($this->fullDiscovery());

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Escape));

        self::assertInstanceOf(NavigateBackMsg::class, $cmd?->__invoke());
    }

    public function testQFromPickerNavigatesBack(): void
    {
        $screen = $this->picker($this->fullDiscovery());

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'q'));

        self::assertInstanceOf(NavigateBackMsg::class, $cmd?->__invoke());
    }

    public function testUnhandledPickerKeyIsANoOp(): void
    {
        $screen = $this->picker($this->fullDiscovery());

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'z'));

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- cast send -----------------------------------------------------

    // ---- media authority (M-CONSOLE-55) ----------------------------------

    public function testAForeignStreamHostIsRefusedBeforeTheCastPost(): void
    {
        // The cast bridge makes a DEVICE fetch media_url — a hostile server must
        // not be able to point the living-room TV at an arbitrary host. The
        // refusal is local: CastFailedMsg, and no POST ever leaves.
        $item = MediaItem::fromArray([
            'id' => 'm-9',
            'name' => 'Hostile Stream',
            'type' => 'movie',
            'poster_url' => 'https://srv.example/p/m-9.jpg',
            'runtime' => 90,
            'stream_url' => 'https://evil.example.org/movie.mp4',
        ]);

        $transport = (new FakeTransport())
            ->json(200, ['devices' => [['device_id' => 'cc-1', 'name' => 'Living Room TV', 'model' => 'Chromecast Ultra']]]);
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        $screen = new CastScreen(new CastClient($api), $item, self::BASE, cols: 120, rows: 40);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(CastDevicesLoadedMsg::class, $msg);
        $picker = $screen->update($msg)[0];

        [, $cmd] = $picker->update(new KeyMsg(KeyType::Enter));
        $failed = $this->runCmd($cmd);

        self::assertInstanceOf(CastFailedMsg::class, $failed, 'the cast must fail locally on the authority gate');
        self::assertCount(4, $transport->requests, 'the four discovery legs ran; no cast POST left for a refused source');
    }

    public function testEnterCastsTheSelectedDeviceAndEntersTransport(): void
    {
        // A Chromecast send → {session_id, state}.
        $transport = $this->fullDiscovery()->json(200, ['session_id' => 'sess-1', 'state' => 'PLAYING']);
        $screen = $this->picker($transport);

        [$inFlight, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertSame('picker', $inFlight->mode(), 'the screen stays in the picker until the send resolves');
        self::assertTrue($inFlight->isCastInFlight(), 'the picker carries the round-trip lock while the send is unresolved [S-playback-31]');

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(CastStartedMsg::class, $msg);
        self::assertSame('cc-1', $msg->device->id);

        // The cast request shape: POST to the Chromecast cast endpoint with the
        // absolute stream URL, title, poster, and duration.
        $req = $transport->requests[4];
        self::assertSame('POST', $req['method']);
        self::assertStringContainsString('/api/v1/cast/devices/cc-1/cast', $req['url']);
        $body = json_decode($req['body'], true);
        self::assertSame('https://srv.example/media/m-7/stream?sig=x', $body['media_url']);
        self::assertSame('The Matrix', $body['title']);
        self::assertSame(136, $body['duration']);

        [$transport2, $tick] = $screen->update($msg);
        self::assertSame('transport', $transport2->mode());
        self::assertSame('cc-1', $transport2->activeDevice()?->id);
        self::assertInstanceOf(\Closure::class, $tick, 'the status poll is armed on entering transport');
    }

    /**
     * Empty string posterUrl must not crash the cast — it must be treated as
     * "no poster" and pass null to castTo, avoiding "URL scheme unknown" errors
     * when an empty string is passed to URL resolution.
     */
    public function testEmptyStringPosterUrlDoesNotCrashAndTreatsAsNoPoster(): void
    {
        // Create an item with empty string posterUrl.
        $itemEmptyPoster = MediaItem::fromArray([
            'id' => 'm-8',
            'name' => 'No Poster Movie',
            'type' => 'movie',
            'poster_url' => '', // empty string — the bug case
            'runtime' => 90,
            'stream_url' => 'https://srv.example/media/m-8/stream?sig=x',
        ]);

        // All four discovery legs plus the cast POST — the picker fans out to
        // roku/airplay/dlna after init, and the old two-leg transport let those
        // (and the cast itself) ride the silent-200 default [review
        // console-admin-007].
        $api = new ApiClient(
            self::BASE,
            $this->fullDiscovery()->json(200, ['session_id' => 'sess-2', 'state' => 'PLAYING']),
        );
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        $screen = new CastScreen(new CastClient($api), $itemEmptyPoster, self::BASE, cols: 120, rows: 40);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(CastDevicesLoadedMsg::class, $msg);
        $picker = $screen->update($msg)[0];

        // Enter should still work and cast with null poster.
        [, $cmd] = $picker->update(new KeyMsg(KeyType::Enter));
        $castMsg = $this->runCmd($cmd);
        self::assertInstanceOf(CastStartedMsg::class, $castMsg, 'cast with empty string posterUrl does not crash');
    }

    public function testDeviceForwardedPosterRidesTheMediaGate(): void
    {
        // [finding console-playback-062] The Roku `send` body carries the poster
        // to the DEVICE as a thumbnail the living-room box fetches — the same
        // trust boundary as media_url — so it must run through the gated arm,
        // not the bare join.
        $item = MediaItem::fromArray([
            'id' => 'm-7',
            'name' => 'The Matrix',
            'type' => 'movie',
            'poster_url' => '/p/m-7.jpg',
            'runtime' => 136,
            'stream_url' => 'https://srv.example/media/m-7/stream?sig=x',
        ]);
        $api = new ApiClient(self::BASE, $transport = $this->fullDiscovery()->json(200, ['session_id' => 'sess-1']));
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $item, self::BASE, cols: 120, rows: 40));

        // Down to roku-1 (the backend whose cast body carries the thumbnail).
        [$onRoku] = $screen->update(new KeyMsg(KeyType::Down));
        [, $cmd] = $onRoku->update(new KeyMsg(KeyType::Enter));
        self::assertInstanceOf(CastStartedMsg::class, $this->runCmd($cmd));

        $body = json_decode($transport->requestAt(4)['body'], true);
        self::assertStringContainsString('/roku/devices/roku-1/send', $transport->requestAt(4)['url']);
        self::assertSame(
            'https://srv.example/p/m-7.jpg',
            $body['thumbnail'],
            'a server-hosted relative poster is made absolute through the SAME gated arm as the stream',
        );
    }

    public function testAHostilePosterDegradesToNoPosterWithoutDisturbingTheCast(): void
    {
        // The gate's refusal on art is a degrade, not a cast failure: a
        // foreign-host or foreign-scheme poster never reaches the renderer
        // device (thumbnail ''), while the authority-pinned stream still
        // casts [finding console-playback-062].
        foreach (['https://evil.example.org/pwn.jpg', 'file:///etc/passwd'] as $hostilePoster) {
            $item = MediaItem::fromArray([
                'id' => 'm-7',
                'name' => 'The Matrix',
                'type' => 'movie',
                'poster_url' => $hostilePoster,
                'runtime' => 136,
                'stream_url' => 'https://srv.example/media/m-7/stream?sig=x',
            ]);
            $api = new ApiClient(self::BASE, $transport = $this->fullDiscovery()->json(200, ['session_id' => 'sess-1']));
            $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
            $screen = $this->pickerOn(new CastScreen(new CastClient($api), $item, self::BASE, cols: 120, rows: 40));

            [$onRoku] = $screen->update(new KeyMsg(KeyType::Down));
            [, $cmd] = $onRoku->update(new KeyMsg(KeyType::Enter));
            self::assertInstanceOf(
                CastStartedMsg::class,
                $this->runCmd($cmd),
                "the cast survives a refused poster ({$hostilePoster}) — art is optional, the stream is not",
            );

            $body = json_decode($transport->requestAt(4)['body'], true);
            self::assertSame('', $body['thumbnail'], "the refused poster never reaches the device ({$hostilePoster})");
            self::assertSame('https://srv.example/media/m-7/stream?sig=x', $body['media_url']);
        }
    }

    public function testEnterWithNoDevicesIsANoOp(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['devices' => []])
            ->json(200, ['devices' => []])
            ->json(200, ['devices' => []])
            ->json(200, ['renderers' => []]);
        $screen = $this->picker($transport);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testCastFailureToastsAndStaysInThePicker(): void
    {
        $screen = $this->picker($this->fullDiscovery());

        [$next, $cmd] = $screen->update(new CastFailedMsg('device offline'));

        self::assertSame('picker', $next->mode());
        $toast = $cmd?->__invoke();
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertSame('device offline', $toast->message);
    }

    public function testCastSendResolvesRelativeStreamAndPosterUrls(): void
    {
        // A relative stream/poster (not yet seen on prod, but the resolver handles
        // it) is made absolute against the server base before the send.
        $item = MediaItem::fromArray([
            'id' => 'm-7',
            'name' => 'The Matrix',
            'type' => 'movie',
            'poster_url' => '/p/m-7.jpg',
            'duration' => 7200,
            'stream_url' => '/media/m-7/stream?sig=x',
        ]);
        $api = new ApiClient(self::BASE, $transport = $this->fullDiscovery()->json(200, ['session_id' => 's']));
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $item, self::BASE, cols: 120, rows: 40));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $this->runCmd($cmd);

        $body = json_decode($transport->requests[4]['body'], true);
        self::assertSame('https://srv.example/media/m-7/stream?sig=x', $body['media_url']);
        // Chromecast has no duration fallback issue — 7200 from `duration`.
        self::assertSame(7200, $body['duration']);
    }

    public function testEnterWithoutAStreamUrlRefusesBeforeAnyRequest(): void
    {
        // [S-playback-29 / playback-048] an absent streamUrl must be refused locally.
        // The old gate `$rawStream !== '' && $mediaUrl === ''` never fired on the
        // empty side, so the console happily POSTed media_url:''.
        $item = MediaItem::fromArray([
            'id' => 'm-7',
            'name' => 'The Matrix',
            'type' => 'movie',
            'runtime' => 136,
        ]);

        $transport = $this->fullDiscovery()->json(200, ['session_id' => 'sess-1', 'state' => 'PLAYING']);
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $item, self::BASE, cols: 120, rows: 40));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(CastFailedMsg::class, $msg, 'no streamable source must fail locally');
        self::assertCount(4, $transport->requests, 'the refusal happens before the cast POST ever leaves');
    }

    public function testEnterWithAnEmptyStreamUrlRefusesBeforeAnyRequest(): void
    {
        // The ''-variant of the same gate: a present-but-empty stream_url is no
        // more castable than an absent one.
        $item = MediaItem::fromArray([
            'id' => 'm-7',
            'name' => 'The Matrix',
            'type' => 'movie',
            'runtime' => 136,
            'stream_url' => '',
        ]);

        $transport = $this->fullDiscovery()->json(200, ['session_id' => 'sess-1', 'state' => 'PLAYING']);
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $item, self::BASE, cols: 120, rows: 40));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(CastFailedMsg::class, $msg, 'an empty stream url must fail locally');
        self::assertCount(4, $transport->requests, 'the refusal happens before the cast POST ever leaves');
    }

    public function testEnterDerivesTheCastMimeFromItemPathMetadata(): void
    {
        // [S-playback-29 / playback-023] the item's real container (path metadata)
        // must ride the cast body — not a hardcoded video/mp4 — even though the
        // signed stream URL itself is extensionless.
        $item = MediaItem::fromArray([
            'id' => 'm-7',
            'name' => 'The Matrix',
            'type' => 'movie',
            'runtime' => 136,
            'path' => '/mnt/Movies/The Matrix.mkv',
            'stream_url' => 'https://srv.example/media/m-7/stream?sig=x',
        ]);

        $transport = $this->fullDiscovery()->json(200, ['session_id' => 'sess-1']);
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $item, self::BASE, cols: 120, rows: 40));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $this->runCmd($cmd);

        $body = json_decode($transport->requests[4]['body'], true);
        self::assertSame('video/x-matroska', $body['mime_type'], 'the mkv container is announced honestly');
    }

    public function testEnterWithNoProvableContainerOmitsTheMimeAnnouncement(): void
    {
        // Default item(): extensionless signed URL, no path metadata — there is
        // nothing honest to announce, so the body must not claim video/mp4.
        $transport = $this->fullDiscovery()->json(200, ['session_id' => 'sess-1']);
        $screen = $this->picker($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $this->runCmd($cmd);

        $body = json_decode($transport->requests[4]['body'], true);
        self::assertArrayNotHasKey('mime_type', $body, 'unknown container ships without a mime claim');
        self::assertSame('https://srv.example/media/m-7/stream?sig=x', $body['media_url']);
    }

    public function testCastSendAirPlayAbsoluteUrlAndPoster(): void
    {
        // Pick the AirPlay device (index 2) and assert the send goes to /stream.
        $transport = $this->fullDiscovery()->json(200, ['status' => 'streaming', 'session_id' => 'sess-ap']);
        $screen = $this->picker($transport);
        [$onAirplay] = $screen->update(new KeyMsg(KeyType::Down));
        [$onAirplay] = $onAirplay->update(new KeyMsg(KeyType::Down));

        [, $cmd] = $onAirplay->update(new KeyMsg(KeyType::Enter));
        $this->runCmd($cmd);

        $req = $transport->requests[4];
        self::assertStringContainsString('/api/v1/airplay/devices/ap-1/stream', $req['url']);
        $body = json_decode($req['body'], true);
        self::assertSame('https://srv.example/media/m-7/stream?sig=x', $body['audio_url']);
    }

    // ---- in-flight lock / live session [phlix-console-playback-035] ----

    public function testDoubleEnterDuringRoundTripPostsCastOnce(): void
    {
        // Enter re-firing POST /cast per keypress during the round-trip spawned
        // duplicate sessions and last-wins device thrash; the picker now carries
        // an in-flight lock until the send resolves either way.
        $transport = $this->fullDiscovery();
        $screen = $this->picker($transport);

        // Make every later request hang unresolved: this is what the round-trip
        // looks like from the picker between keypress and response.
        $transport->pending();

        [$onEnter, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($cmd, 'the first Enter must fire the cast');
        // The cast call is built when the COMMAND runs, not when the key is
        // handled [finding console-playback-053] — dispatching it is what hits
        // the wire, so the deferred arm is invoked here rather than awaited
        // (the transport hangs unresolved on purpose).
        self::assertInstanceOf(AsyncCmd::class, $cmd());
        self::assertSame(5, $transport->requestCount(), 'the first Enter POSTs /cast once');

        [$blocked, $secondCmd] = $onEnter->update(new KeyMsg(KeyType::Enter));
        self::assertNull($secondCmd, 'a second Enter during the round-trip must not re-fire the cast');
        self::assertSame(5, $transport->requestCount(), 'double-Enter during the round-trip POSTs /cast exactly once');
        self::assertSame('picker', $blocked->mode());
        self::assertTrue($blocked->isCastInFlight(), 'the lock is the screen state, not a side effect');
    }

    public function testThePickerRendersTheCastingLineWhileTheSendIsInFlight(): void
    {
        // [finding console-playback-041] The in-flight lock was tracked but
        // never surfaced: Enter looked dead for seconds while the POST
        // round-tripped. pickerBody now renders "Casting to X…" from the
        // tracked flag — which is what finally gives isCastInFlight() its
        // caller.
        $transport = $this->fullDiscovery();
        $screen = $this->picker($transport);
        $transport->pending();

        self::assertStringContainsString(
            'Cast "The Matrix" to:',
            $screen->view(),
            'an idle picker keeps the launch prompt',
        );

        [$onEnter] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($onEnter->isCastInFlight());
        self::assertStringContainsString(
            'Casting to Living Room TV · Chromecast…',
            $onEnter->view(),
            'the locked picker names the target',
        );
        self::assertStringNotContainsString(
            'Cast "The Matrix" to:',
            $onEnter->view(),
            'the head line swaps in place — the table never shifts',
        );
        self::assertSame('cc-1', $onEnter->castingDevice()?->id);

        // The row still renders the device table under the progress line.
        self::assertStringContainsString('Living Room TV', $onEnter->view());
    }

    public function testTheCastingLineClearsWhenTheSendResolvesFailed(): void
    {
        // The progress line rides the lock, not the mode: once the round-trip
        // fails the launch prompt returns with the retry affordance.
        $transport = $this->fullDiscovery()->fail(new \RuntimeException('device offline'));
        $screen = $this->picker($transport);

        [$onEnter, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertStringContainsString(
            'Casting to Living Room TV · Chromecast…',
            $onEnter->view(),
        );

        $failed = $this->runCmd($cmd);
        self::assertInstanceOf(CastFailedMsg::class, $failed);

        [$afterFail] = $onEnter->update($failed);
        self::assertFalse($afterFail->isCastInFlight());
        self::assertNull($afterFail->castingDevice(), 'the target stamp clears with the lock');
        self::assertStringNotContainsString(
            'Casting to Living Room TV · Chromecast…',
            $afterFail->view(),
            'the failed settle restores the launch prompt',
        );
        self::assertStringContainsString('Cast "The Matrix" to:', $afterFail->view());
    }

    public function testInFlightLockReleasesOnCastFailure(): void
    {
        // The lock is only lawful while the round-trip is unresolved: once the
        // send fails, Enter must work again (retry is the documented affordance).
        $transport = $this->fullDiscovery()->fail(new \RuntimeException('device offline'));
        $screen = $this->picker($transport);

        [$onEnter, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($cmd);
        $failed = $this->runCmd($cmd);
        self::assertInstanceOf(CastFailedMsg::class, $failed);

        [$afterFail] = $onEnter->update($failed);
        self::assertFalse($afterFail->isCastInFlight(), 'the failure clears the lock with the mode');

        [$second, $secondCmd] = $afterFail->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($secondCmd, 'Enter works again once the round-trip resolved failed');
        // Deferred dispatch [finding console-playback-053]: the retry POSTs only
        // when its command runs, which is what the assertion below counts.
        $this->runCmd($secondCmd);
        self::assertSame(6, $transport->requestCount(), 'the retry POSTs exactly one fresh cast');
    }

    public function testLeavingTransportBadgesTheLiveSessionAndEnterReEntersIt(): void
    {
        // Esc from transport deliberately leaves the device playing — so the
        // picker must badge that session, and Enter on it must re-enter the
        // transport instead of spawning a SECOND session [playback-035].
        $transport = $this->fullDiscovery()->json(200, ['session_id' => 'sess-1', 'state' => 'PLAYING']);
        $screen = $this->picker($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $started = $this->runCmd($cmd);
        self::assertInstanceOf(CastStartedMsg::class, $started);
        [$tp] = $screen->update($started);
        self::assertSame('transport', $tp->mode());

        [$back, $escCmd] = $tp->update(new KeyMsg(KeyType::Escape));
        self::assertSame('picker', $back->mode());
        self::assertNull($escCmd, 'Esc leaves the session playing');
        self::assertStringContainsString('· live', $back->view(), 'the picker badges the live session');
        self::assertSame('cc-1', $back->liveDevice()?->id);

        $castsSoFar = $transport->requestCount();
        [$reentered, $tick] = $back->update(new KeyMsg(KeyType::Enter));
        self::assertSame('transport', $reentered->mode(), 'Enter on the badged device re-enters transport');
        self::assertSame('cc-1', $reentered->activeDevice()?->id);
        self::assertInstanceOf(\Closure::class, $tick, 're-entry arms a fresh status poll');
        self::assertGreaterThan($back->pollEpoch(), $reentered->pollEpoch());
        $armed = $this->runCmd($tick);
        self::assertInstanceOf(TickRequest::class, $armed, 'the armed poll is a deferred tick, not a cast');
        self::assertSame(2.5, $armed->seconds);
        self::assertSame($castsSoFar, $transport->requestCount(), 're-entry spawns no second session');

        // A failed cast to ANOTHER device must not erase the live badge — the
        // first session is still playing.
        [, $toOther] = $reentered->update(new KeyMsg(KeyType::Escape));
        self::assertNull($toOther);
        self::assertNotNull($reentered->liveDevice());
    }

    public function testStopClearsTheLiveBadge(): void
    {
        // Stop is the one key that ends the session, so it is also the one that
        // retires the badge [phlix-console-playback-035] — but only once the
        // POST SETTLES successfully [finding console-playback-054]: the intent
        // alone shows the stopping badge and keeps the transport.
        $transport = $this->fullDiscovery()
            ->json(200, ['session_id' => 'sess-1'])
            ->json(200, ['state' => 'IDLE']); // the stop POST
        $screen = $this->picker($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $started = $this->runCmd($cmd);
        self::assertInstanceOf(CastStartedMsg::class, $started);
        [$tp] = $screen->update($started);

        [$stopping, $stopCmd] = $tp->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertSame('transport', $stopping->mode(), 'the stop POST is still in flight: no premature demotion');
        self::assertTrue($stopping->isStopping(), 'the round-trip carries a stopping stamp');
        self::assertStringContainsString('stopping…', $stopping->view(), 'the header wears the stopping badge');
        self::assertNotNull($stopping->liveDevice(), 'the live session survives until the settle');

        $done = $this->runCmd($stopCmd);
        self::assertInstanceOf(CastStopDoneMsg::class, $done);
        $afterStop = $stopping->update($done)[0];
        self::assertSame('picker', $afterStop->mode());
        self::assertNull($afterStop->liveDevice(), 'the settled stop retires the live session');
        self::assertFalse($afterStop->isStopping(), 'the stopping badge is gone with the round-trip');
        self::assertStringNotContainsString('· live', $afterStop->view(), 'the badge is gone with the session');
    }

    public function testAFailedStopKeepsTheTransportAndTheLiveAffordance(): void
    {
        // [finding console-playback-054] The old arm demoted to the picker and
        // cleared the badge BEFORE the POST settled, so a failed stop showed a
        // released device that was still streaming. The failure arm now stays
        // in Transport, keeps the live session, and toasts the reason.
        $transport = $this->fullDiscovery()
            ->json(200, ['session_id' => 'sess-1'])
            ->fail(new \RuntimeException('stop refused'));
        $screen = $this->picker($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $started = $this->runCmd($cmd);
        [$tp] = $screen->update($started);

        [$stopping, $stopCmd] = $tp->update(new KeyMsg(KeyType::Char, 'x'));
        $failed = $this->runCmd($stopCmd);
        self::assertInstanceOf(CastStopFailedMsg::class, $failed);

        [$afterFail, $toastCmd] = $stopping->update($failed);
        self::assertSame('transport', $afterFail->mode(), 'a failed stop never strands the control surface');
        self::assertNotNull($afterFail->liveDevice(), 'the live session keeps its badge — the device may still stream');
        self::assertFalse($afterFail->isStopping(), 'the stopping badge clears with the failed settle');
        self::assertStringNotContainsString('stopping…', $afterFail->view());
        $toast = $toastCmd?->__invoke();
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
    }

    public function testEnterOnADifferentDeviceStopsTheLiveSessionBeforeTheReplacementCast(): void
    {
        // Replacing a live session must not orphan the first stream: Enter on
        // a DIFFERENT device stops the old transport FIRST, and the
        // replacement cast is dispatched only once that stop settles
        // [phlix-console-playback-035 / finding console-playback-042].
        $transport = $this->fullDiscovery()
            ->json(200, ['session_id' => 'sess-1'])   // cast to cc-1
            ->json(200, ['state' => 'IDLE'])          // stop cc-1
            ->json(200, ['session_id' => 'sess-2']);  // cast to roku-1
        $screen = $this->picker($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $started = $this->runCmd($cmd);
        self::assertInstanceOf(CastStartedMsg::class, $started);
        [$tp] = $screen->update($started);
        [$back] = $tp->update(new KeyMsg(KeyType::Escape));
        self::assertSame('cc-1', $back->liveDevice()?->id, 'cc-1 left playing, badged live');

        [$onRoku] = $back->update(new KeyMsg(KeyType::Down));
        self::assertSame('roku-1', $onRoku->deviceList()[$onRoku->selectedIndex()]->id);

        $before = $transport->requestCount();
        [$locked, $replaceCmd] = $onRoku->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($replaceCmd, 'Enter on a different device while one is live fires the replacement');
        self::assertTrue($locked->isCastInFlight(), 'the round-trip lock spans the stop AND the cast');
        self::assertSame($before, $transport->requestCount(), 'nothing hits the wire until the command runs');

        $done = $this->runCmd($replaceCmd);
        self::assertInstanceOf(CastStartedMsg::class, $done);

        self::assertSame($before + 2, $transport->requestCount(), 'exactly one stop and one replacement cast hit the wire — no orphaned stream');
        self::assertStringContainsString('/api/v1/cast/devices/cc-1/stop', $transport->requestAt($before)['url'], 'the old session is stopped first');
        self::assertStringContainsString('/api/v1/roku/devices/roku-1/send', $transport->requestAt($before + 1)['url'], 'the replacement POST dispatches only after the stop settles');

        [$final, $tick] = $locked->update($done);
        self::assertSame('transport', $final->mode());
        self::assertSame('roku-1', $final->activeDevice()?->id);
        self::assertSame('roku-1', $final->liveDevice()?->id, 'the live stamp moves to the replacement device');
        self::assertFalse($final->isCastInFlight(), 'the started Msg releases the lock');
        self::assertInstanceOf(\Closure::class, $tick, 'the replacement arms its own status poll');
    }

    public function testAFailedStopStillProceedsWithTheReplacementCast(): void
    {
        // Best-effort stop: the old device may already be gone, so a stop
        // that FAILS is settled and the replacement cast still goes out —
        // the documented residual of the finding, mirroring the toast-only
        // failed `x` stop.
        $transport = $this->fullDiscovery()
            ->json(200, ['session_id' => 'sess-1'])           // cast to cc-1
            ->fail(new \RuntimeException('device unreachable')) // stop cc-1 fails
            ->json(200, ['session_id' => 'sess-2']);          // cast to roku-1
        $screen = $this->picker($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $started = $this->runCmd($cmd);
        [$tp] = $screen->update($started);
        [$back] = $tp->update(new KeyMsg(KeyType::Escape));

        [$onRoku] = $back->update(new KeyMsg(KeyType::Down));
        [, $replaceCmd] = $onRoku->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($replaceCmd);

        $done = $this->runCmd($replaceCmd);
        self::assertInstanceOf(CastStartedMsg::class, $done, 'a failed stop does not block the replacement');
        self::assertStringContainsString('/api/v1/cast/devices/cc-1/stop', $transport->requestAt(5)['url'], 'the stop was still issued first');
        self::assertStringContainsString('/api/v1/roku/devices/roku-1/send', $transport->requestAt(6)['url'], 'and the cast followed its settlement');
    }

    public function testARefusedReplacementNeverStopsTheLiveSession(): void
    {
        // The local refusal gate is consulted BEFORE the stop is built: a
        // replacement cast that cannot go out (no streamable source) must
        // leave the live session playing and badged, not stop it for a POST
        // that will never fire.
        $item = MediaItem::fromArray([
            'id' => 'm-7',
            'name' => 'The Matrix',
            'type' => 'movie',
            'runtime' => 136,
        ]);
        $transport = $this->fullDiscovery();
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $item, self::BASE, cols: 120, rows: 40));

        // Stamp cc-1 as the live session WITHOUT a cast POST — the item is
        // deliberately uncastable, so the badge is planted via the started
        // Msg the send would have produced (matched by backend + id).
        $cc1 = new CastDevice(CastBackend::Chromecast, 'cc-1', 'Living Room TV', 'Chromecast Ultra', null, null);
        [$tp] = $screen->update(new CastStartedMsg($cc1));
        [$back] = $tp->update(new KeyMsg(KeyType::Escape));
        self::assertStringContainsString('· live', $back->view());

        [$onRoku] = $back->update(new KeyMsg(KeyType::Down));
        [$refusing, $cmd] = $onRoku->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($cmd, 'the refusal rides the normal failed path');

        $failed = $this->runCmd($cmd);
        self::assertInstanceOf(CastFailedMsg::class, $failed);
        self::assertCount(4, $transport->requests, 'the refusal fires before ANY request — no stop, no cast');

        [$afterFail] = $refusing->update($failed);
        self::assertNotNull($afterFail->liveDevice(), 'the live session survives a refused replacement');
        self::assertStringContainsString('· live', $afterFail->view(), 'and the picker still badges it');
    }

    // ---- transport -----------------------------------------------------

    /** A screen already in Transport, bound to $backend, with the poll armed. */
    private function transport(CastBackend $backend): CastScreen
    {
        $screen = $this->picker($this->fullDiscovery());
        [$next] = $screen->update(new CastStartedMsg($this->device($backend)));

        return $next;
    }

    public function testTransportRendersTheHeader(): void
    {
        $screen = $this->transport(CastBackend::Chromecast);

        $view = $screen->view();
        self::assertStringContainsString('Casting to', $view);
        self::assertStringContainsString('The Matrix', $view);
        self::assertStringContainsString('pause/resume', $view);
    }

    public function testEnteringTransportBumpsThePollEpoch(): void
    {
        $screen = $this->picker($this->fullDiscovery());
        self::assertSame(0, $screen->pollEpoch());

        [$next] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        self::assertSame(1, $next->pollEpoch());
    }

    public function testSpacePausesThenResumes(): void
    {
        $transport = $this->fullDiscovery()
            ->json(200, ['state' => 'PAUSED'])   // pause
            ->json(200, ['state' => 'PLAYING']); // resume
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        [$paused, $pauseCmd] = $tp->update(new KeyMsg(KeyType::Space));
        self::assertTrue($paused->isPaused());
        $this->runCmd($pauseCmd);
        self::assertStringContainsString('/api/v1/cast/devices/id-1/pause', $transport->requests[4]['url']);

        [$resumed, $resumeCmd] = $paused->update(new KeyMsg(KeyType::Space));
        self::assertFalse($resumed->isPaused());
        $this->runCmd($resumeCmd);
        self::assertStringContainsString('/api/v1/cast/devices/id-1/play', $transport->requests[5]['url']);
    }

    public function testSpaceOnDlnaPausesButNeverResumes(): void
    {
        // DLNA has no resume — once paused, Space only ever pauses (no resume request).
        $transport = $this->fullDiscovery()->json(200, ['state' => 'PAUSED']); // the pause
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Dlna)));

        // The resume hint is absent for DLNA.
        self::assertStringNotContainsString('pause/resume', $tp->view());
        self::assertStringContainsString('Space  pause', $tp->view());

        [$paused, $pauseCmd] = $tp->update(new KeyMsg(KeyType::Space));
        self::assertTrue($paused->isPaused());
        $this->runCmd($pauseCmd);
        $countAfterPause = $transport->requestCount();

        // Space again while paused → no-op (no resume request issued).
        [$still, $cmd] = $paused->update(new KeyMsg(KeyType::Space));
        self::assertTrue($still->isPaused());
        self::assertNull($cmd);
        self::assertSame($countAfterPause, $transport->requestCount());
    }

    public function testStopOnlyWhenCanStop(): void
    {
        // Chromecast can stop → x starts the stop round-trip and the demotion
        // rides the settled success [finding console-playback-054].
        $transport = $this->fullDiscovery()->json(200, ['state' => 'IDLE']);
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));
        self::assertStringContainsString('x  stop', $tp->view());

        [$next, $cmd] = $tp->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertSame('transport', $next->mode(), 'the picker demotion waits for the settle');
        $this->runCmd($cmd);
        self::assertStringContainsString('/api/v1/cast/devices/id-1/stop', $transport->requests[4]['url']);
    }

    public function testStopIgnoredForRoku(): void
    {
        // Roku cannot stop — the key is ignored and the hint omits stop.
        $screen = $this->picker($this->fullDiscovery());
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Roku)));

        self::assertStringNotContainsString('x  stop', $tp->view());

        [$next, $cmd] = $tp->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertSame($tp, $next);
        self::assertNull($cmd);
    }

    public function testStatusTickFiresStatusAndReArms(): void
    {
        $transport = $this->fullDiscovery()->json(200, ['device_id' => 'id-1', 'active' => true, 'state' => 'PLAYING']);
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));
        $epoch = $tp->pollEpoch();

        [$same, $cmd] = $tp->update(new CastStatusTickMsg($epoch));
        self::assertSame($tp, $same);

        // The batch holds the status fetch (→ a loaded Msg) and a re-armed tick.
        $msgs = $this->collectCmd($cmd);
        $loaded = array_values(array_filter($msgs, static fn (Msg $m): bool => $m instanceof CastStatusLoadedMsg));
        self::assertCount(1, $loaded);
        self::assertStringContainsString('/api/v1/cast/devices/id-1/status', $transport->requests[4]['url']);
    }

    public function testStaleStatusTickIsDropped(): void
    {
        $screen = $this->picker($this->fullDiscovery());
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        // A tick from a superseded epoch (e.g. after a device switch) is ignored.
        [$same, $cmd] = $tp->update(new CastStatusTickMsg($tp->pollEpoch() - 1));

        self::assertSame($tp, $same);
        self::assertNull($cmd);
    }

    public function testStatusTickInPickerModeIsDropped(): void
    {
        $screen = $this->picker($this->fullDiscovery());

        [$same, $cmd] = $screen->update(new CastStatusTickMsg($screen->pollEpoch()));

        self::assertSame($screen, $same);
        self::assertNull($cmd);
    }

    public function testStatusLoadedUpdatesTheState(): void
    {
        $tp = $this->transport(CastBackend::Chromecast);

        [$next] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, 'BUFFERING')));

        self::assertSame('BUFFERING', $next->state());
        self::assertFalse($next->isPaused());
    }

    public function testStatusLoadedPausedFlag(): void
    {
        $tp = $this->transport(CastBackend::Chromecast);

        [$next] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, 'PAUSED')));

        self::assertTrue($next->isPaused());
    }

    public function testStatusLoadedWithoutStateDerivesFromActive(): void
    {
        $tp = $this->transport(CastBackend::Chromecast);

        [$active] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, null)));
        self::assertSame('playing', $active->state());

        [$idle] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(false, null)));
        self::assertSame('idle', $idle->state());
    }

    public function testStaleStatusLoadedIsDropped(): void
    {
        $tp = $this->transport(CastBackend::Chromecast);

        [$next] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch() - 1, new CastStatus(true, 'PLAYING')));

        self::assertSame($tp, $next, 'a status for a superseded epoch is ignored');
        self::assertNull($next->state());
    }

    public function testRefreshKeyFetchesStatusNow(): void
    {
        $transport = $this->fullDiscovery()->json(200, ['device_id' => 'id-1', 'active' => true, 'state' => 'PLAYING']);
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        [$same, $cmd] = $tp->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertSame($tp, $same);

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(CastStatusLoadedMsg::class, $msg);
    }

    public function testLeftArrowSeeksBackwardTenSeconds(): void
    {
        // Chromecast can seek — ← subtracts 10 s from the last-known position.
        // [phlix-console-playback-032] The last-known position arrives with the
        // status poll; the item's runtime never seeds it.
        $transport = $this->fullDiscovery()->json(200, ['state' => 'PLAYING']);
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));
        self::assertNull($tp->positionMs(), 'the item runtime must not seed the position');

        [$tp] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, 'PLAYING', 50000)));

        [$seeked, $cmd] = $tp->update(new KeyMsg(KeyType::Left));
        self::assertSame(40000, $seeked->positionMs(), '← seeks −10 s');
        $this->runCmd($cmd);
        self::assertStringContainsString('/api/v1/cast/devices/id-1/seek', $transport->requests[4]['url']);
        $body = json_decode($transport->requests[4]['body'], true);
        self::assertSame(40000, $body['position_ms']);
    }

    public function testRightArrowSeeksForwardTenSeconds(): void
    {
        $transport = $this->fullDiscovery()->json(200, ['state' => 'PLAYING']);
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));
        [$tp] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, 'PLAYING', 50000)));

        [$seeked, $cmd] = $tp->update(new KeyMsg(KeyType::Right));
        self::assertSame(60000, $seeked->positionMs(), '→ seeks +10 s');
        $this->runCmd($cmd);
        $body = json_decode($transport->requests[4]['body'], true);
        self::assertSame(60000, $body['position_ms']);
    }

    public function testShiftLeftSeeksBackwardSixtySeconds(): void
    {
        $transport = $this->fullDiscovery()->json(200, ['state' => 'PLAYING']);
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));
        [$tp] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, 'PLAYING', 200000)));

        [$seeked, $cmd] = $tp->update(new KeyMsg(KeyType::Left, shift: true));
        self::assertSame(140000, $seeked->positionMs(), 'Shift+← seeks −60 s');
        $this->runCmd($cmd);
        $body = json_decode($transport->requests[4]['body'], true);
        self::assertSame(140000, $body['position_ms']);
    }

    public function testShiftRightSeeksForwardSixtySeconds(): void
    {
        $transport = $this->fullDiscovery()->json(200, ['state' => 'PLAYING']);
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));
        [$tp] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, 'PLAYING', 50000)));

        [$seeked] = $tp->update(new KeyMsg(KeyType::Right, shift: true));
        self::assertSame(110000, $seeked->positionMs(), 'Shift+→ seeks +60 s');
    }

    public function testSeekClampsAtZero(): void
    {
        $transport = $this->fullDiscovery()->json(200, ['state' => 'PLAYING']);
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));
        [$tp] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, 'PLAYING', 30000)));

        // Seek −60 s twice from 30 s → clamped to 0.
        [$seeked] = $tp->update(new KeyMsg(KeyType::Left, shift: true));
        $seeked2 = $seeked->update(new KeyMsg(KeyType::Left, shift: true))[0];
        self::assertSame(0, $seeked2->positionMs(), 'position clamps at 0');
    }

    public function testSeekIgnoredForRoku(): void
    {
        $screen = $this->picker($this->fullDiscovery());
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Roku)));

        [$same, $cmd] = $tp->update(new KeyMsg(KeyType::Left));
        self::assertSame($tp, $same, '← is ignored when backend cannot seek');
        self::assertNull($cmd);

        [$same2, $cmd2] = $tp->update(new KeyMsg(KeyType::Right));
        self::assertSame($tp, $same2, '→ is ignored when backend cannot seek');
        self::assertNull($cmd2);
    }

    public function testSeekIgnoredForAirPlay(): void
    {
        $screen = $this->picker($this->fullDiscovery());
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::AirPlay)));

        [$same, $cmd] = $tp->update(new KeyMsg(KeyType::Left));
        self::assertSame($tp, $same, '← is ignored when backend cannot seek');
        self::assertNull($cmd);
    }

    public function testSeekKeyShownInHintForChromecast(): void
    {
        $screen = $this->picker($this->fullDiscovery());
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        self::assertStringContainsString('±10s', $tp->view());
        self::assertStringContainsString('±60s', $tp->view());
    }

    public function testSeekKeyAbsentFromHintForRoku(): void
    {
        $screen = $this->picker($this->fullDiscovery());
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Roku)));

        self::assertStringNotContainsString('±10s', $tp->view());
    }

    public function testPositionLoadedFromStatusPoll(): void
    {
        $transport = $this->fullDiscovery();
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        // Status poll returns position_ms → screen adopts it.
        [$next] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, 'PLAYING', 50000)));
        self::assertSame(50000, $next->positionMs());
    }

    public function testTransportClockSeedsFromResumeNotRuntime(): void
    {
        // [phlix-console-playback-031/032] Before the first status poll the
        // readout renders the resume seed (0 → '0:00' — the MediaItem DTO
        // carries no saved-progress field) over the item total, while the
        // position itself stays null so the pre-first-poll seek door holds.
        $tp = $this->transport(CastBackend::Chromecast);

        self::assertNull($tp->positionMs(), 'the device position is unknown until the first poll');
        self::assertStringContainsString('0:00 / 2:16', $tp->view(), 'the clock renders the resume seed over the item total');

        [$same, $cmd] = $tp->update(new KeyMsg(KeyType::Left));
        self::assertSame($tp, $same, 'a pre-first-poll seek stays blocked behind the null guard');
        self::assertNull($cmd);
    }

    public function testTransportClockFollowsPolledPosition(): void
    {
        // [phlix-console-playback-031] The polled positionMs drives the readout,
        // and a local seek moves it too.
        $tp = $this->transport(CastBackend::Chromecast);

        [$polled] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, 'PLAYING', 50000)));
        self::assertStringContainsString('0:50 / 2:16', $polled->view());

        [$moved] = $polled->update(new KeyMsg(KeyType::Right));
        self::assertStringContainsString('1:00 / 2:16', $moved->view(), 'the clock follows the seek');
    }

    public function testTransportClockClampsToItemEnd(): void
    {
        // A hostile poll far past the end must not render a position beyond
        // the item's total.
        $tp = $this->transport(CastBackend::Chromecast);

        [$polled] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, 'PLAYING', 999999000)));
        self::assertStringContainsString('2:16 / 2:16', $polled->view(), 'the readout clamps at the item end');
    }

    public function testTransportClockOmitsTotalWhenRuntimeUnknown(): void
    {
        // An item with neither runtime nor duration renders position only.
        $item = MediaItem::fromArray([
            'id' => 'm-8',
            'name' => 'Mystery Reel',
            'type' => 'movie',
            'poster_url' => 'https://srv.example/p/m-8.jpg',
            'stream_url' => 'https://srv.example/media/m-8/stream?sig=x',
        ]);
        $api = new ApiClient(self::BASE, $this->fullDiscovery());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $item, self::BASE, cols: 120, rows: 40));
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        [$polled] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, 'PLAYING', 25000)));
        self::assertStringContainsString('0:25', $polled->view());
        self::assertStringNotContainsString('0:25 /', $polled->view(), 'no total, no separator');
    }

    public function testSeekFromSaturatedPositionStaysIntAndNeverThrows(): void
    {
        // Acceptance pin [S-playback-27]: a hostile status that adopts
        // PHP_INT_MAX as its position must not turn → into a float TypeError;
        // the seek add saturates and the screen keeps a real int.
        $transport = $this->fullDiscovery()->json(200, ['state' => 'PLAYING']);
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        [$maxed] = $tp->update(new CastStatusLoadedMsg($tp->pollEpoch(), new CastStatus(true, 'PLAYING', PHP_INT_MAX)));
        self::assertSame(PHP_INT_MAX, $maxed->positionMs());

        [$seeked, $cmd] = $maxed->update(new KeyMsg(KeyType::Right));
        self::assertSame(PHP_INT_MAX, $seeked->positionMs(), '→ at the int ceiling saturates, never wraps');
        $this->runCmd($cmd);
        $body = json_decode($transport->requests[4]['body'], true);
        self::assertSame(PHP_INT_MAX, $body['position_ms'], 'the seek ships an int');

        [$back] = $maxed->update(new KeyMsg(KeyType::Left, shift: true));
        self::assertSame(PHP_INT_MAX - 60000, $back->positionMs(), '← still moves normally from the ceiling');
    }

    public function testHostileRuntimeNeverSeedsThePosition(): void
    {
        // Re-aimed by [phlix-console-playback-032]: the item runtime is no
        // longer the position seed at all, so a hostile PHP_INT_MAX runtime
        // cannot mis-anchor a pre-poll seek. It still must not TypeError the
        // clock render — the total label saturates inside int math.
        $item = MediaItem::fromArray([
            'id' => 'm-7',
            'name' => 'The Matrix',
            'type' => 'movie',
            'poster_url' => 'https://srv.example/p/m-7.jpg',
            'runtime' => PHP_INT_MAX,
            'stream_url' => 'https://srv.example/media/m-7/stream?sig=x',
        ]);
        $api = new ApiClient(self::BASE, $this->fullDiscovery());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = $this->pickerOn(new CastScreen(new CastClient($api), $item, self::BASE, cols: 120, rows: 40));

        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        self::assertNull($tp->positionMs(), 'no runtime value reaches the position any more');
        self::assertIsString($tp->view(), 'the huge total still renders as a bounded int label');

        [$same, $cmd] = $tp->update(new KeyMsg(KeyType::Right));
        self::assertSame($tp, $same, 'the pre-first-poll door stays the null guard');
        self::assertNull($cmd);
    }

    public function testActionDoneAdoptsTheNewState(): void
    {
        $tp = $this->transport(CastBackend::Chromecast);

        [$next] = $tp->update(new CastActionDoneMsg('PLAYING'));
        self::assertSame('PLAYING', $next->state());

        // An empty state is ignored (keeps the last-known line).
        [$kept] = $next->update(new CastActionDoneMsg(''));
        self::assertSame('PLAYING', $kept->state());
    }

    public function testActionFailureToastsAndStaysInTransport(): void
    {
        $tp = $this->transport(CastBackend::Chromecast);

        [$next, $cmd] = $tp->update(new CastActionFailedMsg('pause failed'));

        self::assertSame('transport', $next->mode());
        $toast = $cmd?->__invoke();
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame('pause failed', $toast->message);
    }

    public function testTransportActionAuthErrorSurfacesSessionExpiry(): void
    {
        // Discovery succeeds, then the pause POST 401s with no refresh token → the
        // action command maps the AuthError to a session expiry.
        $transport = $this->fullDiscovery()->json(401, ['error' => 'expired']);
        $screen = $this->pickerOn($this->screenNoRefresh($transport));
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        [, $cmd] = $tp->update(new KeyMsg(KeyType::Space));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    public function testEscFromTransportReturnsToPickerAndDropsThePoll(): void
    {
        $tp = $this->transport(CastBackend::Chromecast);
        $epoch = $tp->pollEpoch();

        [$next, $cmd] = $tp->update(new KeyMsg(KeyType::Escape));

        self::assertSame('picker', $next->mode());
        self::assertNull($next->activeDevice(), 'the session is left playing but unbound from transport');
        self::assertSame($epoch + 1, $next->pollEpoch(), 'the epoch bump strands the poll');
        self::assertNull($cmd, 'Esc does NOT stop the remote session');
    }

    public function testUnhandledTransportKeyIsANoOp(): void
    {
        $tp = $this->transport(CastBackend::Chromecast);

        [$next, $cmd] = $tp->update(new KeyMsg(KeyType::Char, 'z'));

        self::assertSame($tp, $next);
        self::assertNull($cmd);
    }

    public function testQFromTransportReturnsToPickerLikeEsc(): void
    {
        // The picker honors q and Esc; transport honoring only Esc was the
        // key-model inconsistency inside one screen [phlix-console-playback-058].
        $tp = $this->transport(CastBackend::Chromecast);

        [$next, $cmd] = $tp->update(new KeyMsg(KeyType::Char, 'q'));

        self::assertSame('picker', $next->mode());
        self::assertNull($next->activeDevice(), 'q unbinds transport exactly like Esc');
        self::assertNull($cmd, 'q does NOT stop the remote session, same as Esc');
        self::assertNotNull($next->liveDevice(), 'q leaves the session live and badged');
        self::assertSame($tp->pollEpoch() + 1, $next->pollEpoch(), 'the epoch bump strands the poll');
    }

    public function testTransportHintAdvertisesQ(): void
    {
        $tp = $this->transport(CastBackend::Chromecast);

        self::assertStringContainsString('q/Esc  back', $tp->view());
    }

    public function testStatusPollAuthErrorSurfacesSessionExpiry(): void
    {
        // Discovery succeeds (4 JSON legs), then the status GET 401s with no
        // refresh token → an AuthError surfaces as a session expiry.
        $transport = $this->fullDiscovery()->json(401, ['error' => 'expired']);
        $screen = $this->pickerOn($this->screenNoRefresh($transport));
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        $msg = $this->runCmd($tp->update(new KeyMsg(KeyType::Char, 'r'))[1]);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    public function testStatusPollNonAuthErrorIsSwallowed(): void
    {
        $transport = $this->fullDiscovery()->fail(new \RuntimeException('timeout'));
        $screen = $this->picker($transport);
        [$tp] = $screen->update(new CastStartedMsg($this->device(CastBackend::Chromecast)));

        $msg = $this->runCmd($tp->update(new KeyMsg(KeyType::Char, 'r'))[1]);

        self::assertNull($msg, 'a failed status poll keeps the last-known line, never crashes');
    }

    public function testCastSendAuthErrorSurfacesSessionExpiry(): void
    {
        // Discovery succeeds (4 JSON legs), then the cast POST 401s with no refresh
        // token → an AuthError surfaces as a session expiry.
        $transport = $this->fullDiscovery()->json(401, ['error' => 'expired']);
        $screen = $this->pickerOn($this->screenNoRefresh($transport));

        $msg = $this->runCmd($screen->update(new KeyMsg(KeyType::Enter))[1]);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    // ---- resize / immutability -----------------------------------------

    public function testResizeUpdatesDimensions(): void
    {
        $screen = $this->picker($this->fullDiscovery());

        [$next] = $screen->update(new WindowSizeMsg(60, 20));

        self::assertNotSame($screen, $next);
        self::assertIsString($next->view());
    }

    public function testWithThemeIsImmutable(): void
    {
        $screen = $this->picker($this->fullDiscovery());
        $themed = $screen->withTheme(Theme::midnight());

        self::assertNotSame($screen, $themed);
        self::assertSame('picker', $themed->mode());
    }

    public function testWithCrumbsIsImmutable(): void
    {
        $screen = $this->picker($this->fullDiscovery());
        $crumbed = $screen->withCrumbs(['Home', 'Detail']);

        self::assertNotSame($screen, $crumbed);
        self::assertSame('Cast', $crumbed->crumbLabel());
    }

    public function testUnhandledMsgIsANoOp(): void
    {
        $screen = $this->picker($this->fullDiscovery());

        [$next, $cmd] = $screen->update(new class implements Msg {
        });

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- harness -------------------------------------------------------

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
