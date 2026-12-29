<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Cast;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Cast\CastBackend;
use Phlix\Console\Api\Cast\CastClient;
use Phlix\Console\Api\Dto\Cast\CastDevice;
use Phlix\Console\Api\Dto\Cast\CastStatus;
use Phlix\Console\Api\NetworkError;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use Phlix\Console\Tests\Support\PromiseHarness;

final class CastClientTest extends TestCase
{
    use PromiseHarness;

    private const BASE = 'https://srv.example';

    private function clientWith(FakeTransport $transport): CastClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new CastClient($api);
    }

    /** All four discovery legs scripted with non-empty lists (cc, roku, airplay, dlna order). */
    private function fullDiscoveryTransport(): FakeTransport
    {
        return (new FakeTransport())
            ->json(200, ['devices' => [['device_id' => 'cc-1', 'name' => 'Chromecast TV']], 'count' => 1])
            ->json(200, ['devices' => [['device_id' => 'roku-1', 'name' => 'Roku']], 'count' => 1])
            ->json(200, ['devices' => [['device_id' => 'ap-1', 'name' => 'Apple TV', 'supports_video' => true]], 'count' => 1])
            ->json(200, ['renderers' => [['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']], 'count' => 1]);
    }

    // ---- discover ------------------------------------------------------

    public function testDiscoverFansOutToAllFourBackends(): void
    {
        $transport = $this->fullDiscoveryTransport();

        $devices = $this->hResolve($this->clientWith($transport)->discover());

        self::assertContainsOnlyInstancesOf(CastDevice::class, $devices);
        self::assertSame(4, $transport->requestCount());

        $urls = array_map(static fn (array $r): string => $r['url'], $transport->requests);
        self::assertStringContainsString('/api/v1/cast/devices', $urls[0]);
        self::assertStringContainsString('/api/v1/roku/devices', $urls[1]);
        self::assertStringContainsString('/api/v1/airplay/devices', $urls[2]);
        self::assertStringContainsString('/api/v1/dlna/renderers', $urls[3]);
    }

    public function testDiscoverFlattensInBackendOrder(): void
    {
        $devices = $this->hResolve($this->clientWith($this->fullDiscoveryTransport())->discover());

        self::assertCount(4, $devices);
        self::assertSame(CastBackend::Chromecast, $devices[0]->backend);
        self::assertSame('cc-1', $devices[0]->id);
        self::assertSame(CastBackend::Roku, $devices[1]->backend);
        self::assertSame(CastBackend::AirPlay, $devices[2]->backend);
        self::assertTrue($devices[2]->supportsVideo);
        self::assertSame(CastBackend::Dlna, $devices[3]->backend);
        self::assertSame('uuid:1', $devices[3]->id);
        self::assertSame('Samsung TV', $devices[3]->name);
    }

    public function testDiscoverReadsTopLevelDevicesAndRenderers(): void
    {
        // The DLNA list lives under `renderers`, the rest under `devices`. A `data`
        // wrapper must NOT be read (cast routes are top-level, never enveloped).
        $devices = $this->hResolve($this->clientWith($this->fullDiscoveryTransport())->discover());

        self::assertCount(4, $devices);
    }

    public function testDiscoverIsFaultTolerantWhenOneBackendRejects(): void
    {
        // The Roku leg (2nd) is a transport failure; the others still resolve —
        // a PARTIAL outage degrades to the surviving slices, never rejects.
        $transport = (new FakeTransport())
            ->json(200, ['devices' => [['device_id' => 'cc-1', 'name' => 'Chromecast TV']]])
            ->fail(new \RuntimeException('roku unreachable'))
            ->json(200, ['devices' => [['device_id' => 'ap-1', 'name' => 'Apple TV']]])
            ->json(200, ['renderers' => [['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']]]);

        $devices = $this->hResolve($this->clientWith($transport)->discover());

        self::assertCount(3, $devices, 'the failing Roku slice is empty, the rest survive');
        self::assertSame(CastBackend::Chromecast, $devices[0]->backend);
        self::assertSame(CastBackend::AirPlay, $devices[1]->backend);
        self::assertSame(CastBackend::Dlna, $devices[2]->backend);
    }

    public function testDiscoverRejectsWhenEveryBackendFails(): void
    {
        // [phlix-console-playback-033] The old law was "the aggregate NEVER
        // rejects" — which meant a TOTAL outage resolved as an empty list and the
        // picker claimed "no devices found" over a dead network. Total failure
        // must reject so the caller can say "failed" instead of "nobody's home".
        $transport = (new FakeTransport())
            ->fail(new \RuntimeException('chromecast unreachable'))
            ->fail(new \RuntimeException('roku unreachable'))
            ->fail(new \RuntimeException('airplay unreachable'))
            ->fail(new \RuntimeException('dlna unreachable'));

        $error = $this->hReject($this->clientWith($transport)->discover());

        self::assertInstanceOf(\RuntimeException::class, $error);
    }

    public function testDiscoverIsFaultTolerantWhenABackend404s(): void
    {
        // A 404 (manager not configured) rejects via ApiError → that slice is empty.
        $transport = (new FakeTransport())
            ->json(404, ['error' => 'not found'])
            ->json(404, ['error' => 'not found'])
            ->json(404, ['error' => 'not found'])
            ->json(200, ['renderers' => [['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']]]);

        $devices = $this->hResolve($this->clientWith($transport)->discover());

        self::assertCount(1, $devices);
        self::assertSame(CastBackend::Dlna, $devices[0]->backend);
    }

    // ---- the failure-reason channel [finding console-playback-080] ------

    public function testTotalFailureCollectsEveryBackendClassNotItsProse(): void
    {
        // The device-list leg maps a rejection to an empty slice — the Throwable
        // used to evaporate right there. Its CLASS now joins a detail channel
        // the error row can cite; its MESSAGE never does. ApiClient::exchange()
        // funnels every transport-level death into the NetworkError family and
        // every bad status into ApiError, so the channel reads as the honest
        // failure taxonomy of the outage — which families killed the network.
        $transport = (new FakeTransport())
            ->fail(new \RuntimeException('chromecast unreachable'))
            ->fail(new \LogicException('roku config broken'))
            ->json(404, ['error' => 'airplay not found'])
            ->fail(new \DomainException('dlna socket poisoned'));

        $client = $this->clientWith($transport);
        $error = $this->hReject($client->discover());

        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertSame(
            [NetworkError::class, ApiError::class],
            $client->lastDiscoveryFailureClasses(),
            'the failure families in leg order — the reason a total outage was a total outage',
        );
        $flat = implode('|', $client->lastDiscoveryFailureClasses());
        foreach (['chromecast unreachable', 'roku config broken', 'airplay not found', 'dlna socket poisoned'] as $prose) {
            self::assertStringNotContainsString($prose, $flat, 'exception MESSAGES never enter the channel');
        }
    }

    public function testTheChannelDeDuplicatesRepeatedClasses(): void
    {
        $transport = (new FakeTransport())
            ->fail(new \RuntimeException('chromecast unreachable'))
            ->fail(new \RuntimeException('roku unreachable'))
            ->fail(new \RuntimeException('airplay unreachable'))
            ->fail(new \RuntimeException('dlna unreachable'));

        $client = $this->clientWith($transport);
        $this->hReject($client->discover());

        self::assertSame([NetworkError::class], $client->lastDiscoveryFailureClasses(), 'one row per class');
    }

    public function testAPartialOutageStillLeavesItsTraceInTheChannel(): void
    {
        // The surviving-slice path resolves, but the dead leg's class is kept —
        // an evaporated rejection is evaporating whether or not the whole call
        // failed.
        $transport = (new FakeTransport())
            ->json(200, ['devices' => [['device_id' => 'cc-1', 'name' => 'Chromecast TV']]])
            ->fail(new \UnexpectedValueException('roku answered garbage'))
            ->json(200, ['devices' => [['device_id' => 'ap-1', 'name' => 'Apple TV']]])
            ->json(200, ['renderers' => []]);

        $client = $this->clientWith($transport);
        $devices = $this->hResolve($client->discover());

        self::assertCount(2, $devices);
        self::assertSame([NetworkError::class], $client->lastDiscoveryFailureClasses());
    }

    public function testEachDiscoverResetsTheChannel(): void
    {
        // The channel describes THIS fan-out, never a stale earlier one: four
        // dead legs, then a healthy re-discovery on the SAME client.
        $transport = (new FakeTransport())
            ->fail(new \RuntimeException('chromecast unreachable'))
            ->fail(new \RuntimeException('roku unreachable'))
            ->fail(new \RuntimeException('airplay unreachable'))
            ->fail(new \RuntimeException('dlna unreachable'))
            ->json(200, ['devices' => [['device_id' => 'cc-1', 'name' => 'Chromecast TV']]])
            ->json(200, ['devices' => [['device_id' => 'roku-1', 'name' => 'Roku']]])
            ->json(200, ['devices' => [['device_id' => 'ap-1', 'name' => 'Apple TV']]])
            ->json(200, ['renderers' => [['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']]]);

        $client = $this->clientWith($transport);
        $this->hReject($client->discover());
        self::assertNotSame([], $client->lastDiscoveryFailureClasses());

        $devices = $this->hResolve($client->discover());
        self::assertCount(4, $devices);
        self::assertSame([], $client->lastDiscoveryFailureClasses(), 'a healthy discovery leaves no residue');
    }

    public function testDiscoverYieldsAnEmptySliceForANonArrayList(): void
    {
        // A backend whose `devices` is a non-array (or missing) contributes nothing.
        $transport = (new FakeTransport())
            ->json(200, ['devices' => 'oops'])
            ->json(200, [])
            ->json(200, ['devices' => [['device_id' => 'ap-1', 'name' => 'Apple TV']]])
            ->json(200, ['renderers' => 'nope']);

        $devices = $this->hResolve($this->clientWith($transport)->discover());

        self::assertCount(1, $devices);
        self::assertSame(CastBackend::AirPlay, $devices[0]->backend);
    }

    public function testDiscoverSkipsNonArrayRows(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['devices' => [['device_id' => 'cc-1', 'name' => 'TV'], 'junk', 42]])
            ->json(200, ['devices' => []])
            ->json(200, ['devices' => []])
            ->json(200, ['renderers' => []]);

        $devices = $this->hResolve($this->clientWith($transport)->discover());

        self::assertCount(1, $devices);
        self::assertSame('cc-1', $devices[0]->id);
    }

    public function testDiscoverIgnoresAnEnvelopeDataWrapper(): void
    {
        // Regression guard (mirroring the admin surfaces): a dashboard-style
        // `{data:{devices}}` wrapper must yield `[]` for that backend — the list is
        // read top-level, NOT from `data`.
        $transport = (new FakeTransport())
            ->json(200, ['data' => ['devices' => [['device_id' => 'ghost', 'name' => 'Ghost']]]])
            ->json(200, ['devices' => []])
            ->json(200, ['devices' => []])
            ->json(200, ['data' => ['renderers' => [['udn' => 'ghost', 'friendly_name' => 'Ghost']]]]);

        $devices = $this->hResolve($this->clientWith($transport)->discover());

        self::assertSame([], $devices, 'an enveloped data wrapper contributes no devices');
    }

    public function testDiscoverAttachesTheBearerToken(): void
    {
        $transport = $this->fullDiscoveryTransport();

        $this->hResolve($this->clientWith($transport)->discover());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    // ---- castTo --------------------------------------------------------

    public function testCastToChromecastPostsTheCastBodyWithDuration(): void
    {
        $transport = (new FakeTransport())->json(200, ['session_id' => 'sess-1', 'device_id' => 'cc-1', 'state' => 'PLAYING']);
        $device = CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']);

        $sessionId = $this->hResolve($this->clientWith($transport)->castTo($device, 'item-9', 'http://x/stream.mp4', 'Heat', 'http://x/poster.jpg', 7200));

        self::assertSame('sess-1', $sessionId);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/cast/devices/cc-1/cast', $transport->requestAt(0)['url']);
        $body = $this->body($transport, 0);
        self::assertSame('http://x/stream.mp4', $body['media_url']);
        self::assertSame('video/mp4', $body['mime_type']);
        self::assertSame('Heat', $body['title']);
        self::assertSame(7200, $body['duration']);
    }

    public function testCastToChromecastDefaultsDurationToZero(): void
    {
        $transport = (new FakeTransport())->json(200, ['session_id' => 'sess-1']);
        $device = CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']);

        $this->hResolve($this->clientWith($transport)->castTo($device, 'item-9', 'http://x/s.mp4', 'Heat', null, null));

        self::assertSame(0, $this->body($transport, 0)['duration']);
    }

    public function testCastToRokuPostsSendWithThumbnail(): void
    {
        $transport = (new FakeTransport())->json(200, ['session_id' => 'sess-r', 'state' => 'play']);
        $device = CastDevice::fromRoku(['device_id' => 'roku-1', 'name' => 'Roku']);

        $sessionId = $this->hResolve($this->clientWith($transport)->castTo($device, 'item-9', 'http://x/s.mp4', 'Heat', 'http://x/poster.jpg', 120));

        self::assertSame('sess-r', $sessionId);
        self::assertStringContainsString('/api/v1/roku/devices/roku-1/send', $transport->requestAt(0)['url']);
        $body = $this->body($transport, 0);
        self::assertSame('http://x/s.mp4', $body['media_url']);
        self::assertSame('video/mp4', $body['mime_type']);
        self::assertSame('Heat', $body['title']);
        self::assertSame('http://x/poster.jpg', $body['thumbnail']);
    }

    public function testCastToRokuDefaultsThumbnailToEmpty(): void
    {
        $transport = (new FakeTransport())->json(200, ['session_id' => 'sess-r']);
        $device = CastDevice::fromRoku(['device_id' => 'roku-1', 'name' => 'Roku']);

        $this->hResolve($this->clientWith($transport)->castTo($device, 'item-9', 'http://x/s.mp4', 'Heat', null, 120));

        self::assertSame('', $this->body($transport, 0)['thumbnail']);
    }

    public function testCastToAirPlayUsesAudioUrlAndContentType(): void
    {
        $transport = (new FakeTransport())->json(200, ['status' => 'streaming', 'session_id' => 'sess-a', 'state' => 'streaming']);
        $device = CastDevice::fromAirPlay(['device_id' => 'ap-1', 'name' => 'Apple TV']);

        $sessionId = $this->hResolve($this->clientWith($transport)->castTo($device, 'item-9', 'http://x/s.mp4', 'Heat', null, 90));

        self::assertSame('sess-a', $sessionId);
        self::assertStringContainsString('/api/v1/airplay/devices/ap-1/stream', $transport->requestAt(0)['url']);
        $body = $this->body($transport, 0);
        self::assertSame('http://x/s.mp4', $body['audio_url'], 'AirPlay uses audio_url, not media_url');
        self::assertSame('video/mp4', $body['content_type'], 'AirPlay uses content_type, not mime_type');
        self::assertSame(90, $body['duration']);
        self::assertArrayNotHasKey('media_url', $body);
        self::assertArrayNotHasKey('mime_type', $body);
    }

    public function testCastToDlnaSendsMediaItemIdAndUri(): void
    {
        $transport = (new FakeTransport())->json(200, ['session_id' => 'sess-d', 'state' => 'PLAYING']);
        $device = CastDevice::fromDlna(['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']);

        $sessionId = $this->hResolve($this->clientWith($transport)->castTo($device, 'item-9', 'http://x/s.mp4', 'Heat', null, 90));

        self::assertSame('sess-d', $sessionId);
        self::assertStringContainsString('/api/v1/dlna/renderers/uuid%3A1/play', $transport->requestAt(0)['url']);
        $body = $this->body($transport, 0);
        self::assertSame('item-9', $body['media_item_id'], 'DLNA needs the media item id, not the device id');
        self::assertSame('http://x/s.mp4', $body['uri']);
    }

    public function testCastToFallsBackToStateWhenNoSessionId(): void
    {
        $transport = (new FakeTransport())->json(200, ['state' => 'PLAYING']);
        $device = CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']);

        $result = $this->hResolve($this->clientWith($transport)->castTo($device, 'item-9', 'http://x/s.mp4', 'Heat', null, 0));

        self::assertSame('PLAYING', $result);
    }

    public function testCastToRejectsWithTheServerErrorOnNon2xx(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'media_url is required']);
        $device = CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']);

        $error = $this->hReject($this->clientWith($transport)->castTo($device, 'item-9', '', 'Heat', null, 0));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertStringContainsString('media_url is required', $error->getMessage());
    }

    public function testCastToAnnouncesTheRealMimeForANonMp4Source(): void
    {
        // [S-playback-29 / playback-023] an mkv source must NOT announce video/mp4 —
        // the device would try to demux a container it was promised it holds.
        $transport = (new FakeTransport())->json(200, ['session_id' => 'sess-1']);
        $device = CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']);

        $this->hResolve($this->clientWith($transport)->castTo($device, 'item-9', 'http://x/movie.mkv', 'Heat', null, 0));

        self::assertSame('video/x-matroska', $this->body($transport, 0)['mime_type']);
    }

    public function testCastToUsesTheExplicitMimeTypeOverride(): void
    {
        // Caller metadata (the item's real container) outranks any URL guess —
        // the screen knows the path even when the signed stream URL is extensionless.
        $transport = (new FakeTransport())->json(200, ['session_id' => 'sess-r'])->json(200, ['session_id' => 'sess-a']);
        $roku = CastDevice::fromRoku(['device_id' => 'roku-1', 'name' => 'Roku']);
        $airplay = CastDevice::fromAirPlay(['device_id' => 'ap-1', 'name' => 'Apple TV']);

        $this->hResolve($this->clientWith($transport)->castTo($roku, 'item-9', 'http://x/stream.mp4', 'Heat', null, 0, 'video/webm'));
        $this->hResolve($this->clientWith($transport)->castTo($airplay, 'item-9', 'http://x/stream.mp4', 'Heat', null, 0, 'video/x-matroska'));

        self::assertSame('video/webm', $this->body($transport, 0)['mime_type'], 'the explicit mime lands on the Roku body');
        self::assertSame('video/x-matroska', $this->body($transport, 1)['content_type'], 'the explicit mime lands on the AirPlay body');
    }

    public function testCastToOmitsTheMimeAnnouncementForAnUnknownSource(): void
    {
        // An extensionless signed stream URL carries no provable container —
        // saying nothing is honest; the server applies its own declared default.
        $transport = (new FakeTransport())
            ->json(200, ['session_id' => 'sess-1'])
            ->json(200, ['session_id' => 'sess-a']);
        $cc = CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']);
        $ap = CastDevice::fromAirPlay(['device_id' => 'ap-1', 'name' => 'Apple TV']);

        $this->hResolve($this->clientWith($transport)->castTo($cc, 'item-9', 'https://srv.example/media/m-7/stream?sig=x', 'Heat', null, 0));
        $this->hResolve($this->clientWith($transport)->castTo($ap, 'item-9', 'https://srv.example/media/m-7/stream?sig=x', 'Heat', null, 0));

        self::assertArrayNotHasKey('mime_type', $this->body($transport, 0));
        self::assertArrayNotHasKey('content_type', $this->body($transport, 1));
        self::assertSame(
            'https://srv.example/media/m-7/stream?sig=x',
            $this->body($transport, 0)['media_url'],
            'the url still ships — only the false mime is dropped',
        );
    }

    public function testCastToSendBodiesCarryNoStartPositionOnAnyBackend(): void
    {
        // [finding console-playback-068 / S-playback-052] the wire check: the
        // server cast bridge reads a whitelist on every send route and none of
        // them is a start position (CastClient class header carries the full
        // refusal). This pins the four bodies' EXACT key sets so the console
        // cannot start shipping a position key the server would silently
        // drop, and so the documented refusal cannot drift from the wire.
        $transport = (new FakeTransport())
            ->json(200, ['session_id' => 'sess-1'])
            ->json(200, ['session_id' => 'sess-r'])
            ->json(200, ['session_id' => 'sess-a'])
            ->json(200, ['session_id' => 'sess-d']);

        $this->hResolve($this->clientWith($transport)->castTo(
            CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']),
            'item-9',
            'http://x/stream.mp4',
            'Heat',
            'http://x/poster.jpg',
            7200,
        ));
        $this->hResolve($this->clientWith($transport)->castTo(
            CastDevice::fromRoku(['device_id' => 'roku-1', 'name' => 'Roku']),
            'item-9',
            'http://x/stream.mp4',
            'Heat',
            'http://x/poster.jpg',
            7200,
        ));
        $this->hResolve($this->clientWith($transport)->castTo(
            CastDevice::fromAirPlay(['device_id' => 'ap-1', 'name' => 'Apple TV']),
            'item-9',
            'http://x/stream.mp4',
            'Heat',
            'http://x/poster.jpg',
            7200,
        ));
        $this->hResolve($this->clientWith($transport)->castTo(
            CastDevice::fromDlna(['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']),
            'item-9',
            'http://x/stream.mp4',
            'Heat',
            'http://x/poster.jpg',
            7200,
        ));

        self::assertSame(
            ['duration', 'media_url', 'mime_type', 'title'],
            self::sortedBodyKeys($this->body($transport, 0)),
            'the Chromecast /cast body is exactly media_url + mime_type + title + duration',
        );
        self::assertSame(
            ['media_url', 'mime_type', 'thumbnail', 'title'],
            self::sortedBodyKeys($this->body($transport, 1)),
            'the Roku /send body is exactly media_url + mime_type + title + thumbnail',
        );
        self::assertSame(
            ['audio_url', 'content_type', 'duration'],
            self::sortedBodyKeys($this->body($transport, 2)),
            'the AirPlay /stream body is exactly audio_url + content_type + duration',
        );
        self::assertSame(
            ['media_item_id', 'uri'],
            self::sortedBodyKeys($this->body($transport, 3)),
            'the DLNA /play body is exactly media_item_id + uri — the item id is session identity, not a resume key',
        );

        foreach (range(0, 3) as $i) {
            foreach (array_keys($this->body($transport, $i)) as $key) {
                self::assertStringNotContainsStringIgnoringCase('position', (string) $key);
                self::assertStringNotContainsStringIgnoringCase('start', (string) $key);
                self::assertStringNotContainsStringIgnoringCase('resume', (string) $key);
                self::assertStringNotContainsStringIgnoringCase('offset', (string) $key);
            }
        }
    }

    public function testCastToSignatureCarriesNoStartPositionParameter(): void
    {
        // The refusal is structural, not merely "we choose not to send it":
        // castTo() has no position-shaped parameter to thread a resume into,
        // which is what keeps the gate honest — adding the argument is a
        // deliberate API change, not a forgotten pass-through.
        $names = array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionMethod(CastClient::class, 'castTo'))->getParameters(),
        );

        foreach ($names as $name) {
            self::assertStringNotContainsStringIgnoringCase('position', $name);
            self::assertStringNotContainsStringIgnoringCase('start', $name);
            self::assertStringNotContainsStringIgnoringCase('resume', $name);
            self::assertStringNotContainsStringIgnoringCase('offset', $name);
        }
    }

    // ---- pause ---------------------------------------------------------

    public function testPauseChromecastPostsPause(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'state' => 'PAUSED']);
        $device = CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']);

        $state = $this->hResolve($this->clientWith($transport)->pause($device));

        self::assertSame('PAUSED', $state);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/cast/devices/cc-1/pause', $transport->requestAt(0)['url']);
    }

    public function testPauseRokuPostsPlayKeyToggle(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'state' => 'paused']);
        $device = CastDevice::fromRoku(['device_id' => 'roku-1', 'name' => 'Roku']);

        $state = $this->hResolve($this->clientWith($transport)->pause($device));

        self::assertSame('paused', $state);
        self::assertStringContainsString('/api/v1/roku/devices/roku-1/key/Play', $transport->requestAt(0)['url']);
    }

    public function testPauseAirPlayPostsPause(): void
    {
        $transport = (new FakeTransport())->json(200, ['status' => 'paused']);
        $device = CastDevice::fromAirPlay(['device_id' => 'ap-1', 'name' => 'Apple TV']);

        $this->hResolve($this->clientWith($transport)->pause($device));

        self::assertStringContainsString('/api/v1/airplay/devices/ap-1/pause', $transport->requestAt(0)['url']);
    }

    public function testPauseDlnaPostsPause(): void
    {
        $transport = (new FakeTransport())->json(200, ['state' => 'PAUSED_PLAYBACK']);
        $device = CastDevice::fromDlna(['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']);

        $state = $this->hResolve($this->clientWith($transport)->pause($device));

        self::assertSame('PAUSED_PLAYBACK', $state);
        self::assertStringContainsString('/api/v1/dlna/renderers/uuid%3A1/pause', $transport->requestAt(0)['url']);
    }

    // ---- resume --------------------------------------------------------

    public function testResumeChromecastPostsPlay(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'state' => 'PLAYING']);
        $device = CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']);

        $state = $this->hResolve($this->clientWith($transport)->resume($device));

        self::assertSame('PLAYING', $state);
        self::assertStringContainsString('/api/v1/cast/devices/cc-1/play', $transport->requestAt(0)['url']);
    }

    public function testResumeRokuPostsPlayKeyToggle(): void
    {
        $transport = (new FakeTransport())->json(200, ['state' => 'play']);
        $device = CastDevice::fromRoku(['device_id' => 'roku-1', 'name' => 'Roku']);

        $this->hResolve($this->clientWith($transport)->resume($device));

        self::assertStringContainsString('/api/v1/roku/devices/roku-1/key/Play', $transport->requestAt(0)['url']);
    }

    public function testResumeAirPlayPostsResume(): void
    {
        $transport = (new FakeTransport())->json(200, ['status' => 'streaming', 'state' => 'streaming']);
        $device = CastDevice::fromAirPlay(['device_id' => 'ap-1', 'name' => 'Apple TV']);

        $state = $this->hResolve($this->clientWith($transport)->resume($device));

        self::assertSame('streaming', $state);
        self::assertStringContainsString('/api/v1/airplay/devices/ap-1/resume', $transport->requestAt(0)['url']);
    }

    public function testResumeDlnaResolvesEmptyWithoutARequest(): void
    {
        $transport = new FakeTransport();
        $device = CastDevice::fromDlna(['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']);

        $state = $this->hResolve($this->clientWith($transport)->resume($device));

        self::assertSame('', $state);
        self::assertSame(0, $transport->requestCount(), 'DLNA has no resume endpoint — no request issued');
    }

    // ---- stop ----------------------------------------------------------

    public function testStopChromecastPostsStop(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'stopped', 'state' => 'IDLE']);
        $device = CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']);

        $state = $this->hResolve($this->clientWith($transport)->stop($device));

        self::assertSame('IDLE', $state);
        self::assertStringContainsString('/api/v1/cast/devices/cc-1/stop', $transport->requestAt(0)['url']);
    }

    public function testStopAirPlayPostsStop(): void
    {
        $transport = (new FakeTransport())->json(200, ['status' => 'stopped']);
        $device = CastDevice::fromAirPlay(['device_id' => 'ap-1', 'name' => 'Apple TV']);

        $this->hResolve($this->clientWith($transport)->stop($device));

        self::assertStringContainsString('/api/v1/airplay/devices/ap-1/stop', $transport->requestAt(0)['url']);
    }

    public function testStopDlnaPostsStop(): void
    {
        $transport = (new FakeTransport())->json(200, ['state' => 'STOPPED']);
        $device = CastDevice::fromDlna(['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']);

        $state = $this->hResolve($this->clientWith($transport)->stop($device));

        self::assertSame('STOPPED', $state);
        self::assertStringContainsString('/api/v1/dlna/renderers/uuid%3A1/stop', $transport->requestAt(0)['url']);
    }

    public function testStopRokuResolvesEmptyWithoutARequest(): void
    {
        $transport = new FakeTransport();
        $device = CastDevice::fromRoku(['device_id' => 'roku-1', 'name' => 'Roku']);

        $state = $this->hResolve($this->clientWith($transport)->stop($device));

        self::assertSame('', $state);
        self::assertSame(0, $transport->requestCount(), 'Roku has no reliable Stop — no request issued');
    }

    // ---- seek ----------------------------------------------------------

    public function testSeekChromecastSendsPositionMs(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'position_ms' => 5000, 'state' => 'PLAYING']);
        $device = CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']);

        $state = $this->hResolve($this->clientWith($transport)->seek($device, 5000));

        self::assertSame('PLAYING', $state);
        self::assertStringContainsString('/api/v1/cast/devices/cc-1/seek', $transport->requestAt(0)['url']);
        self::assertSame(5000, $this->body($transport, 0)['position_ms']);
    }

    public function testSeekDlnaConvertsMsToTicks(): void
    {
        $transport = (new FakeTransport())->json(200, ['position' => '00:00:05']);
        $device = CastDevice::fromDlna(['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']);

        $this->hResolve($this->clientWith($transport)->seek($device, 5000));

        self::assertStringContainsString('/api/v1/dlna/renderers/uuid%3A1/seek', $transport->requestAt(0)['url']);
        self::assertSame(50000000, $this->body($transport, 0)['position_ticks'], 'ticks = ms * 10000');
    }

    public function testSeekDlnaSaturatesTicksWithoutScientificNotation(): void
    {
        // Acceptance pin [S-playback-27]: a max-range seek must stay int-formatted
        // on the wire — plain `* 10000` would promote to float and json_encode
        // scientific notation the device cannot parse.
        $transport = (new FakeTransport())->json(200, ['position' => '00:00:05']);
        $device = CastDevice::fromDlna(['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']);

        $this->hResolve($this->clientWith($transport)->seek($device, PHP_INT_MAX));

        $raw = $transport->requestAt(0)['body'];
        self::assertStringNotContainsString('E+', $raw, 'ticks must never land in scientific notation');
        self::assertStringNotContainsString('e+', $raw, 'ticks must never land in scientific notation');
        $ticks = json_decode($raw, true)['position_ticks'];
        self::assertIsInt($ticks);
        self::assertSame(PHP_INT_MAX, $ticks, 'the product saturates at the int ceiling');
    }

    public function testSeekRokuResolvesEmptyWithoutARequest(): void
    {
        $transport = new FakeTransport();
        $device = CastDevice::fromRoku(['device_id' => 'roku-1', 'name' => 'Roku']);

        $state = $this->hResolve($this->clientWith($transport)->seek($device, 5000));

        self::assertSame('', $state);
        self::assertSame(0, $transport->requestCount(), 'Roku cannot seek — no request issued');
    }

    public function testSeekAirPlayResolvesEmptyWithoutARequest(): void
    {
        $transport = new FakeTransport();
        $device = CastDevice::fromAirPlay(['device_id' => 'ap-1', 'name' => 'Apple TV']);

        $state = $this->hResolve($this->clientWith($transport)->seek($device, 5000));

        self::assertSame('', $state);
        self::assertSame(0, $transport->requestCount(), 'AirPlay cannot seek — no request issued');
    }

    // ---- status --------------------------------------------------------

    public function testStatusMapsAnActiveShape(): void
    {
        $transport = (new FakeTransport())->json(200, ['device_id' => 'cc-1', 'active' => true, 'session_id' => 's', 'state' => 'PLAYING']);
        $device = CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']);

        $status = $this->hResolve($this->clientWith($transport)->status($device));

        self::assertInstanceOf(CastStatus::class, $status);
        self::assertTrue($status->active);
        self::assertSame('PLAYING', $status->state);
        self::assertStringContainsString('/api/v1/cast/devices/cc-1/status', $transport->requestAt(0)['url']);
        self::assertSame('GET', $transport->requestAt(0)['method']);
    }

    public function testStatusMapsAnInactiveDlnaShape(): void
    {
        $transport = (new FakeTransport())->json(200, ['renderer_id' => 'uuid:1', 'has_active_session' => false]);
        $device = CastDevice::fromDlna(['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']);

        $status = $this->hResolve($this->clientWith($transport)->status($device));

        self::assertFalse($status->active);
        self::assertNull($status->state);
        self::assertStringContainsString('/api/v1/dlna/renderers/uuid%3A1/status', $transport->requestAt(0)['url']);
    }

    public function testStatusRejectsWithTheServerErrorOnNon2xx(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'device not found']);
        $device = CastDevice::fromChromecast(['device_id' => 'cc-1', 'name' => 'TV']);

        $error = $this->hReject($this->clientWith($transport)->status($device));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertStringContainsString('device not found', $error->getMessage());
    }

    // ---- helpers -------------------------------------------------------

    /** @param array<string,mixed> $body @return list<string> */
    private static function sortedBodyKeys(array $body): array
    {
        $keys = array_keys($body);
        sort($keys);

        return $keys;
    }

    /** @return array<string,mixed> */
    private function body(FakeTransport $transport, int $index): array
    {
        /** @var array<string,mixed> $decoded */
        $decoded = json_decode($transport->requestAt($index)['body'], true);

        return $decoded;
    }
}
