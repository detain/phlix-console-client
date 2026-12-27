<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use InvalidArgumentException;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\BrowserTransport;
use Phlix\Console\Api\Dto\SyncPlaySession;
use Phlix\Console\Api\SyncPlay\HubRelayConsumer;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Api\SyncPlay\WebSocketDialer;
use Phlix\Console\Api\SyncPlay\WorkermanEventBridge;
use Phlix\Console\Config\Config;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use Phlix\Console\Tests\Api\RecordingEventLoop;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Events\EventInterface;
use Workerman\Events\Select;
use Workerman\Protocols\Ws;
use Workerman\Worker;

/**
 * Construction-level proof for the TLS-websocket fix: the pinned Workerman
 * v5.2.2 has NO `Protocols\Wss` class (AsyncTcpConnection.php:58-68 lists
 * only tcp/udp/unix/ssl/sslv2/sslv3/tls as built-in transports; :212-224
 * resolves any other scheme via `class_exists` and THROWS otherwise), so a
 * raw `wss://` dial crashed at construction. The dialer must produce the
 * vendor's sanctioned two-layer form — `ws` scheme (→ `Protocols\Ws`
 * framing) + public `$transport = 'ssl'` (:87, applied by connect()/
 * checkConnection() at :289-296/:476-478) — with SNI/peer_name set, and
 * both production consumers must route through it by default.
 *
 * IPv6 literals (phlix-console-playback-071): parse_url keeps the brackets in
 * the host; the dialled URI must keep them (tcp://[::1] is the stream syntax)
 * while peer_name is canonicalized to the bare SAN form, and SNI stays off for
 * IP literals per RFC 6066 with the name check still enforced via peer_name.
 */
final class WebSocketDialerTest extends TestCase
{
    private ?EventInterface $globalEventBefore = null;

    private string|false $priorCaEnv;

    protected function setUp(): void
    {
        // Dialing is only legal with a pump installed for the process — the
        // stopguard law. Construction tests run against the honest production
        // precondition (interactive bridge); the stopguard tests below remove
        // it deliberately to pin the loud failure.
        $this->globalEventBefore = Worker::$globalEvent;
        Worker::$globalEvent = new WorkermanEventBridge(new RecordingEventLoop());

        // The TLS floor goldens below are only meaningful against a clean
        // anchor: an operator-set PHLIX_TLS_CA_BUNDLE would legitimately
        // inject a cafile key into every context and redden them for the
        // wrong reason. Saved in setUp, restored in tearDown.
        $this->priorCaEnv = getenv(BrowserTransport::ENV_TLS_CA_BUNDLE);
        putenv(BrowserTransport::ENV_TLS_CA_BUNDLE);
    }

    protected function tearDown(): void
    {
        Worker::$globalEvent = $this->globalEventBefore;
        if ($this->priorCaEnv === false || $this->priorCaEnv === '') {
            putenv(BrowserTransport::ENV_TLS_CA_BUNDLE);
        } else {
            putenv(BrowserTransport::ENV_TLS_CA_BUNDLE . '=' . $this->priorCaEnv);
        }
    }

    public function testDialWithoutEventPumpFailsLoudInsteadOfDyingAtConnect(): void
    {
        Worker::$globalEvent = null;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SyncPlay WS requires the React-loop event bridge');

        WebSocketDialer::dial('ws://127.0.0.1:8097/syncplay/room');
    }

    public function testArgumentErrorsPrecedeThePumpGuard(): void
    {
        // Ordering law: a malformed URL is a deterministic programmer error
        // and must keep reporting InvalidArgumentException whether or not a
        // pump exists — the fail-fast tests above stay pump-independent.
        Worker::$globalEvent = null;

        $this->expectException(InvalidArgumentException::class);

        WebSocketDialer::dial('http://hub.example.com:8800/x');
    }

    public function testDialAcceptsTheWatchCommandsSelectPump(): void
    {
        // The stopguard predicate is "a pump exists for this process", not
        // "the pump is our bridge" — the watch path's Select stays legal.
        Worker::$globalEvent = new Select();

        $connection = WebSocketDialer::dial('ws://127.0.0.1:8097/syncplay/room');

        self::assertInstanceOf(AsyncTcpConnection::class, $connection);
    }

    public function testRawVendorConstructionOfWssThrowsRegressionPin(): void
    {
        // WHY the dialer exists: the vendor itself cannot construct wss.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('class \Protocols\Wss not exist');

        new AsyncTcpConnection('wss://hub.example.com:8804/syncplay/srv-1');
    }

    public function testWssUrlConstructsWsFramingOverSslTransportWithoutThrowing(): void
    {
        $connection = WebSocketDialer::dial('wss://hub.example.com:8804/syncplay/srv-1');

        self::assertInstanceOf(AsyncTcpConnection::class, $connection);
        self::assertSame('ssl', $connection->transport, 'crypto layer must be armed pre-connect()');
        self::assertSame(
            Ws::class,
            ltrim((string) $connection->protocol, '\\'),
            'framing layer must be the vendor Ws client protocol (vendor stores a leading-backslash class literal)',
        );

        self::assertSame('hub.example.com', self::readProperty($connection, 'remoteHost'));
        self::assertSame(8804, self::readProperty($connection, 'remotePort'));
        self::assertSame(
            '/syncplay/srv-1',
            self::readProperty($connection, 'remoteURI'),
            'path law must survive the scheme swap',
        );

        self::assertSame(
            ['ssl' => [
                'SNI_enabled' => true,
                'peer_name' => 'hub.example.com',
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ]],
            self::readProperty($connection, 'socketContext'),
            'SNI + peer_name pinned to the URL host with the trust floor written down EXPLICITLY '
            . '(no implicit TLS decisions, phlix-console-playback-012)',
        );
    }

    public function testUppercaseSchemeStillSwapsCorrectly(): void
    {
        $connection = WebSocketDialer::dial('WSS://Hub.Example.COM:8097/syncplay/room%20a');

        self::assertSame('ssl', $connection->transport);
        self::assertSame(Ws::class, ltrim((string) $connection->protocol, '\\'));
        self::assertSame('/syncplay/room%20a', self::readProperty($connection, 'remoteURI'));
    }

    public function testWsUrlPassesThroughUntranslated(): void
    {
        $connection = WebSocketDialer::dial('ws://127.0.0.1:8097/syncplay/room');

        self::assertSame('tcp', $connection->transport, 'plain ws must NOT arm the crypto layer');
        self::assertSame(Ws::class, ltrim((string) $connection->protocol, '\\'));
        self::assertSame([], self::readProperty($connection, 'socketContext'));
    }

    public function testSslOptionsCanTightenButNeverLoosenTheTrustFloor(): void
    {
        // RED-FIRST law (phlix-console-playback-012): the merge used to run
        // `array_merge(defaults, $sslOptions)` last, so a caller could dial
        // verify_peer => false through the same door a harness uses to pin a
        // cafile — the golden here is the MEASURED shape after the inversion:
        // the loosening keys arrive, the floor leaves intact.
        $connection = WebSocketDialer::dial('wss://127.0.0.1:8804/syncplay/srv', [
            'verify_peer' => false,
            'allow_self_signed' => true,
        ]);

        self::assertSame(
            [
                'ssl' => [
                    'SNI_enabled' => true,
                    'peer_name' => '127.0.0.1',
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'allow_self_signed' => false,
                ],
            ],
            self::readProperty($connection, 'socketContext'),
            'verify_peer=>false / allow_self_signed=>true input is inverted by the merge',
        );
    }

    public function testVerifyPeerNameFalseInputIsInvertedToo(): void
    {
        // The name check is its own gate (BrowserTransportTlsTest law): an
        // explicit false must not survive the merge either.
        $connection = WebSocketDialer::dial('wss://hub.example.com:8804/syncplay/srv', [
            'verify_peer_name' => false,
        ]);

        self::assertTrue(
            self::readProperty($connection, 'socketContext')['ssl']['verify_peer_name'],
            'a loosened name check is restored — trust may only move up this door',
        );
    }

    public function testCafileTighteningPassesThroughTheMerge(): void
    {
        // The legitimate harness move: pin an anchor instead of disabling
        // verification. SyncPlayTlsDialRoundTripTest drives exactly this
        // shape against a real self-signed loopback listener.
        $anchor = tempnam(sys_get_temp_dir(), 'phlix-anchor-');
        self::assertIsString($anchor);
        try {
            $connection = WebSocketDialer::dial('wss://127.0.0.1:8804/syncplay/srv', [
                'cafile' => $anchor,
            ]);
        } finally {
            @unlink($anchor);
        }

        $context = self::readProperty($connection, 'socketContext')['ssl'];
        self::assertSame($anchor, $context['cafile']);
        self::assertTrue($context['verify_peer']);
    }

    public function testTlsCaBundleEnvHonoursTheEstatePinDoor(): void
    {
        // phlix-console-playback-012: BrowserTransport honours
        // PHLIX_TLS_CA_BUNDLE; the WS dialer used to ignore it, so an
        // enterprise/self-hosted CA anchor was unreachable without turning
        // verification off. The env anchor lands in the ctx as cafile.
        $anchor = tempnam(sys_get_temp_dir(), 'phlix-anchor-');
        self::assertIsString($anchor);
        putenv(BrowserTransport::ENV_TLS_CA_BUNDLE . '=' . $anchor);
        try {
            $connection = WebSocketDialer::dial('wss://hub.example.com:8804/syncplay/srv');

            self::assertSame(
                $anchor,
                self::readProperty($connection, 'socketContext')['ssl']['cafile'],
            );
        } finally {
            putenv(BrowserTransport::ENV_TLS_CA_BUNDLE);
            @unlink($anchor);
        }
    }

    public function testTlsCaBundleEnvBeatsACallerCafile(): void
    {
        // House env-doctrine (BrowserTransportTlsTest parity): env beats the
        // parameter, so an operator anchor cannot be shadowed by a caller.
        $anchor = tempnam(sys_get_temp_dir(), 'phlix-anchor-');
        self::assertIsString($anchor);
        putenv(BrowserTransport::ENV_TLS_CA_BUNDLE . '=' . $anchor);
        try {
            $connection = WebSocketDialer::dial('wss://hub.example.com:8804/syncplay/srv', [
                'cafile' => '/tmp/phlix-caller-anchor.crt',
            ]);

            self::assertSame(
                $anchor,
                self::readProperty($connection, 'socketContext')['ssl']['cafile'],
                'the env bundle is the active anchor; the caller pin is ignored',
            );
        } finally {
            putenv(BrowserTransport::ENV_TLS_CA_BUNDLE);
            @unlink($anchor);
        }
    }

    public function testUnreadableCaBundleFailsLoud(): void
    {
        // Parity with BrowserTransport's law: a configured bundle that is not
        // a readable file must never silently ride the system store.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('TLS CA bundle is not readable:');

        WebSocketDialer::dial('wss://hub.example.com:8804/syncplay/srv', [
            'cafile' => '/nonexistent/phlix-anchor.crt',
        ]);
    }

    // ---- IPv6 literals (phlix-console-playback-071) ------------------------

    public function testIpv6LiteralKeepsBracketsInTheUriAndBaresThemForPeerName(): void
    {
        // RED-FIRST law: before the canonicalization peer_name carried the
        // bracketed '[::1]' from parse_url — a form no certificate SAN can
        // ever store — so wss to an IPv6 literal verified closed. The dialled
        // URI host must KEEP the brackets (the vendor hands "tcp://[::1]:port"
        // verbatim to stream_socket_client) while peer_name carries the bare
        // SAN address; SNI is disabled for the IP literal (RFC 6066 bars IPs
        // from server_name) with the name check riding peer_name alone —
        // executed loopback probes with an IP-SAN certificate prove bare
        // peer_name verifies a match AND still convicts a mismatched address.
        $connection = WebSocketDialer::dial('wss://[::1]:8097/syncplay/room');

        self::assertSame('[::1]', self::readProperty($connection, 'remoteHost'), 'dialled URI host keeps the brackets');
        self::assertSame(8097, self::readProperty($connection, 'remotePort'));
        self::assertSame('/syncplay/room', self::readProperty($connection, 'remoteURI'));
        self::assertSame(
            ['ssl' => [
                'SNI_enabled' => false,
                'peer_name' => '::1',
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ]],
            self::readProperty($connection, 'socketContext'),
            'TLS identity is canonicalized to the bare IPv6 form, SNI off, trust floor explicit',
        );
    }

    public function testIpv6LiteralHarnessOptionsMergeOverCanonicalizedDefaultsNeverLoosening(): void
    {
        $connection = WebSocketDialer::dial('wss://[::1]:8804/syncplay/srv', [
            'verify_peer' => false,
            'allow_self_signed' => true,
        ]);

        self::assertSame(
            [
                'ssl' => [
                    'SNI_enabled' => false,
                    'peer_name' => '::1',
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'allow_self_signed' => false,
                ],
            ],
            self::readProperty($connection, 'socketContext'),
            'the loosening harness merges over canonicalized defaults, never re-brackets, '
            . 'and the trust floor is restored on the IPv6 leg too',
        );
    }

    public function testPlainWsKeepsTheIpv6LiteralUntouched(): void
    {
        // The bracket law is a TLS-identity concern only: plain ws carries no
        // peer_name to canonicalize and the literal must reach the vendor
        // exactly as dialled.
        $connection = WebSocketDialer::dial('ws://[::1]:8097/syncplay/room');

        self::assertSame('[::1]', self::readProperty($connection, 'remoteHost'));
        self::assertSame('tcp', $connection->transport);
        self::assertSame([], self::readProperty($connection, 'socketContext'));
    }

    public function testMalformedBracketedHostIsRejectedBeforeThePumpGuard(): void
    {
        // parse_url() never validates IPv6 (it happily returns "[garage]"), so
        // the dialer must — and as the deterministic argument error it is, it
        // keeps reporting InvalidArgumentException whether or not a pump exists
        // (same ordering law as the scheme/host guard).
        Worker::$globalEvent = null;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('WebSocketDialer received a malformed IPv6 literal host');

        WebSocketDialer::dial('wss://[garage]:8097/syncplay/room');
    }

    /** @return array<string, array{string}> */
    public static function multiBracketedHostProvider(): array
    {
        return [
            // parse_url keeps these whole hosts; the bracket SHAPE, not just
            // the trimmed core, must be refused — trim-only validation let
            // them construct with a mismatched remoteHost/peer_name pair.
            'doubled brackets around a valid address' => ['wss://[[::1]]:8097/syncplay/room'],
            'surplus trailing bracket' => ['wss://[::1]]:8097/x'],
            'unclosed doubled opening bracket' => ['wss://[[::1:8097/syncplay/room'],
        ];
    }

    #[DataProvider('multiBracketedHostProvider')]
    public function testMultiBracketedHostIsRejectedBeforeThePumpGuard(string $url): void
    {
        Worker::$globalEvent = null;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('WebSocketDialer received a malformed IPv6 literal host');

        WebSocketDialer::dial($url);
    }

    /** @return array<string, array{string}> */
    public static function nonWebSocketUrlProvider(): array
    {
        return [
            'http origin' => ['http://hub.example.com:8800/x'],
            'raw ssl transport (no ws framing)' => ['ssl://hub.example.com:443'],
            'no scheme' => ['hub.example.com:8804/syncplay/srv'],
            'wss without host' => ['wss:///syncplay/srv'],
            'garbage' => ['not a url'],
        ];
    }

    #[DataProvider('nonWebSocketUrlProvider')]
    public function testRejectsAnythingThatIsNotAHostedWsUrlFailFast(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('WebSocketDialer requires a ws(s):// URL with a host');

        WebSocketDialer::dial($url);
    }

    // ---- production wiring: both consumers default to the dialer ---------

    public function testSyncPlayServiceDefaultFactoryRoutesThroughTheDialer(): void
    {
        $service = new SyncPlayService(new ApiClient('https://server.example.com', new FakeTransport()));
        $factory = self::readProperty($service, 'connectionFactory');

        self::assertInstanceOf(\Closure::class, $factory);
        $connection = $factory('wss://server.example.com:8097/syncplay/room');

        self::assertInstanceOf(AsyncTcpConnection::class, $connection);
        self::assertSame('ssl', $connection->transport);
        self::assertSame(Ws::class, ltrim((string) $connection->protocol, '\\'));
    }

    public function testHubRelayConsumerDefaultFactoryRoutesThroughTheDialer(): void
    {
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'https://hub.example.com',
            serverId: 'srv-1',
            tokenProvider: static fn (): ?string => 'token',
            onPendingCommand: static function (): void {
            },
        );
        $factory = self::readProperty($consumer, 'connectionFactory');

        self::assertInstanceOf(\Closure::class, $factory);
        $connection = $factory('wss://hub.example.com:8804/syncplay/srv-1');

        self::assertInstanceOf(AsyncTcpConnection::class, $connection);
        self::assertSame('ssl', $connection->transport);
        self::assertSame(Ws::class, ltrim((string) $connection->protocol, '\\'));
    }

    // ---- S-playback-10: case-insensitive scheme + relay port resolution ---

    /**
     * phlix-console-playback-022: Config::normalizeUrl accepts (and keeps)
     * a typed `HTTPS://` base, but both dialers inferred the websocket
     * scheme with a case-sensitive `https://` prefix check — an `HTTPS://`
     * base derived plaintext ws:// (bearer JWT on the wire unencrypted)
     * while the lowercasing Config::isInsecureUrl stayed silent, so no
     * warning surfaced anywhere in the path. Scheme inference is now
     * case-insensitive on BOTH dialers.
     */
    public function testUppercaseHttpsBaseDerivesWssOnSyncPlayService(): void
    {
        $service = new SyncPlayService(new ApiClient('https://server.example.com', new FakeTransport()));
        $build = new ReflectionMethod($service, 'buildWebSocketUrl');

        self::assertSame(
            'wss://server.example.com:8097/api/v1/syncplay/ws',
            $build->invoke($service, new SyncPlaySession('room-1', 'HTTPS://server.example.com')),
            'a typed HTTPS:// base must never derive plaintext ws://',
        );
        self::assertSame(
            'ws://server.example.com:8097/api/v1/syncplay/ws',
            $build->invoke($service, new SyncPlaySession('room-1', 'HTTP://server.example.com')),
            'HTTP:// keeps the deliberate plaintext form — the arm the insecure warning covers',
        );
        self::assertSame(
            'wss://server.example.com:8097/api/v1/syncplay/ws',
            $build->invoke($service, new SyncPlaySession('room-1', 'https://server.example.com')),
            'lowercase https control is unmoved',
        );
    }

    public function testUppercaseHttpsBaseDerivesWssForRelayUrl(): void
    {
        self::assertSame(
            'wss://hub.example.com:8804/syncplay/srv-1',
            HubRelayConsumer::buildRelayUrl('HTTPS://hub.example.com', 'srv-1'),
            'the relay dialer shares the case-insensitive law',
        );
        self::assertSame(
            'ws://hub.example.com:8804/syncplay/srv-1',
            HubRelayConsumer::buildRelayUrl('HTTP://hub.example.com', 'srv-1'),
        );
    }

    public function testInsecureUrlWarningPathIsCaseInsensitive(): void
    {
        // Control pin for the warning path named in the finding: HTTP:// in
        // ANY casing is flagged, HTTPS:// never is — the two decision points
        // now agree on scheme casing.
        self::assertTrue(Config::isInsecureUrl('HTTP://host.example.com'));
        self::assertTrue(Config::isInsecureUrl('http://host.example.com'));
        self::assertFalse(Config::isInsecureUrl('HTTPS://host.example.com'));
        self::assertFalse(Config::isInsecureUrl('wss://host.example.com'));
    }

    /**
     * phlix-console-playback-046: buildRelayUrl parsed only PHP_URL_HOST,
     * so a hub that maps its relay to a non-standard port on the origin was
     * unrepresentable, and a hostless base silently dialed localhost with a
     * live token. The base authority is now preserved and a hostless base
     * fails loud (parity with {@see SyncPlayService::buildWebSocketUrl()}).
     */
    public function testRelayUrlPreservesBaseAuthorityPort(): void
    {
        self::assertSame(
            'wss://hub.example.com:9443/syncplay/srv-1',
            HubRelayConsumer::buildRelayUrl('https://hub.example.com:9443', 'srv-1'),
        );
    }

    public function testRelayUrlHostlessBaseThrowsLikeSibling(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Hub relay URL has no host');

        HubRelayConsumer::buildRelayUrl('not a url', 'srv-1');
    }

    public function testRelayPortKnobWinsOverBasePortAndDefault(): void
    {
        self::assertSame(
            'ws://hub.example.com:19999/syncplay/srv-1',
            HubRelayConsumer::buildRelayUrl('http://hub.example.com:8800', 'srv-1', 19999),
            'the explicit knob outranks the base port',
        );
        self::assertSame(
            'wss://hub.example.com:19999/syncplay/srv-1',
            HubRelayConsumer::buildRelayUrl('https://hub.example.com', 'srv-1', 19999),
            'the knob beats the 8804 default too',
        );
    }

    public function testConsumerConnectDialsTheKnobPort(): void
    {
        $dialedUrl = null;
        $connection = new RecordingConnection();
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com:8800',
            serverId: 'srv-1',
            tokenProvider: static fn (): ?string => 'relay-token',
            onPendingCommand: static function (): void {
            },
            connectionFactory: static function (string $url) use (&$dialedUrl, $connection): AsyncTcpConnection {
                $dialedUrl = $url;

                return $connection;
            },
            relayPort: 19999,
        );

        $consumer->open();

        self::assertSame('ws://hub.example.com:19999/syncplay/srv-1', $dialedUrl);
    }

    // ---- helpers ----------------------------------------------------------

    private static function readProperty(object $subject, string $name): mixed
    {
        $property = new ReflectionProperty($subject, $name);

        return $property->getValue($subject);
    }
}
