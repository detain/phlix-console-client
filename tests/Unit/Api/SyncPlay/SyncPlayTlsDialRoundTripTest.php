<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Api\SyncPlay\WebSocketDialer;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Events\Select;
use Workerman\Worker;

/**
 * End-to-end TLS proof for {@see WebSocketDialer} (forked loopback harness,
 * phlix-server NatPmpClientTest idiom b620e4e1 / console 04a1590): the REAL
 * production dial path driven by `SyncPlayService::createRoom()` over a REAL
 * Workerman `AsyncTcpConnection` built from a `wss://` URL (https server
 * base) must complete a genuine TLS handshake with a self-signed listener,
 * then the HTTP upgrade, then replay the pre-101-buffered join frame through
 * the encrypted layer.
 *
 * Pre-fix this died before any packet left the process: Workerman v5.2.2 has
 * no `Protocols\Wss` class, so `new AsyncTcpConnection('wss://…')` throws
 * RuntimeException at construction. The dialer's two-layer form (`ws`
 * framing + `transport = 'ssl'`) is what is under test here — and since
 * [S-playback-011] the harness proves the NEVER-LOOSEN door end to end: the
 * self-signed listener is trusted by PINNING its certificate as the sole
 * `cafile` anchor with verification explicit-ON, not by switching trust off.
 *
 * Success is proven from BOTH sides: the parent (hand-rolled TLS WS
 * responder) asserts on the decrypted wire bytes (bearer offer header,
 * no query token, clean room path, masked join after the 101), and the
 * child's production message path fires `onGroupState` from a post-101
 * frame and writes the marker file before hard-SIGKILLing itself (so
 * inherited PHPUnit shutdown handlers never run twice).
 */
final class SyncPlayTlsDialRoundTripTest extends TestCase
{
    private const GROUP_ID = 'sp_tls_harness_1';

    private const JWT = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJoYXJuZXNzIn0.c3JjLWp3VA';

    private const WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    public function testProductionWssDialCompletesTlsHandshakeAndFrameRoundTrip(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('fork-based harness needs pcntl_fork + posix_kill.');
        }
        if (!extension_loaded('openssl')) {
            $this->markTestSkipped('TLS harness needs the openssl extension.');
        }

        $certFile = null;
        $keyFile = null;
        $this->createSelfSignedPair($certFile, $keyFile);

        // The accepted stream inherits the LISTENER's context: server crypto
        // material must live there for stream_socket_enable_crypto() to work.
        $listenerContext = stream_context_create(['ssl' => [
            'local_cert' => $certFile,
            'local_pk' => $keyFile,
        ]]);
        $server = @stream_socket_server(
            'tcp://127.0.0.1:0',
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $listenerContext,
        );
        $this->assertNotFalse($server, "loopback listener bind failed: [$errno] $errstr");
        $name = (string) stream_socket_get_name($server, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port, 'OS-assigned harness port');

        $marker = sys_get_temp_dir() . '/phlix-ws-tls-' . bin2hex(random_bytes(6)) . '.marker';

        // Built BEFORE the fork: the https base makes the production scheme
        // logic pick wss://; the seam TIGHTENS trust — the harness pins its
        // own self-signed certificate as the sole CA anchor (the dialer's
        // merge inverts any loosening keys, phlix-console-playback-012);
        // wsPort aims the real dial at the harness listener.
        $transport = (new FakeTransport())->json(200, $this->createEnvelope());
        $api = new ApiClient("https://127.0.0.1:$port", $transport);
        $api->setToken(new TokenBundle(self::JWT, 'r1'));
        $service = new SyncPlayService(
            $api,
            null,
            static fn (string $url): AsyncTcpConnection => WebSocketDialer::dial($url, [
                'cafile' => (string) $certFile,
            ]),
            $port,
        );
        $memberId = $service->getMemberId();

        $client = null;
        $pid = -1;
        $status = 0;
        try {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $this->runChild($service, $marker, $server);
                self::suicide();
            }

            $client = $this->acceptWithTimeout($server, 10.0);
            $this->assertNotFalse($client, 'the production client never dialled the harness listener');

            $this->completeServerTlsHandshake($client);

            // The HTTP upgrade travels INSIDE the encrypted layer: reading it
            // back successfully proves stream_socket_enable_crypto completed
            // on the vendor client socket (transport='ssl' mechanism).
            $request = $this->readHttpRequest($client);
            $this->assertStringStartsWith(
                'GET /api/v1/syncplay/ws HTTP/1.1',
                $request,
                "SPEC §8.4 convention path unchanged over TLS: /api/v1/syncplay/ws:\n$request",
            );
            $this->assertStringNotContainsString(
                self::GROUP_ID,
                $request,
                "access-log hygiene over TLS: the group id rides the join frame, never the dial path:\n$request",
            );
            $this->assertStringNotContainsString('token=', $request, 'the retired query carrier must stay gone');
            $this->assertMatchesRegularExpression(
                '/^Sec-WebSocket-Protocol: bearer, ' . preg_quote(self::JWT, '/') . '\r?$/mi',
                $request,
                "the bearer offer must survive the TLS layer:\n$request",
            );
            $this->assertSame(
                1,
                preg_match('/^Sec-WebSocket-Key: (\S+)\r?$/mi', $request, $m),
                'client must send a Sec-WebSocket-Key',
            );

            $accept = base64_encode(sha1($m[1] . self::WS_GUID, true));
            $written = @fwrite(
                $client,
                "HTTP/1.1 101 Switching Protocols\r\n"
                . "Upgrade: websocket\r\n"
                . "Connection: Upgrade\r\n"
                . "Sec-WebSocket-Accept: $accept\r\n\r\n",
            );
            $this->assertIsInt($written, 'failed to write the 101');

            // Buffered join replays ONLY after the client accepted the 101 —
            // through the encrypted layer.
            $joinPayload = $this->readClientFrame($client);
            $join = json_decode($joinPayload, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(SyncPlayDialect::TYPE_GROUP_JOIN, $join['type'] ?? null);
            $this->assertSame(self::GROUP_ID, $join['group_id'] ?? null);
            $this->assertSame($memberId, $join['member_id'] ?? null);

            $state = json_encode([
                'type' => SyncPlayDialect::TYPE_GROUP_STATE,
                'group' => [
                    'group_id' => self::GROUP_ID,
                    'host_id' => $memberId,
                    'members' => [],
                    'playback_state' => 'playing',
                ],
            ], JSON_THROW_ON_ERROR);
            $this->writeServerTextFrame($client, $state);

            $this->assertSame($pid, pcntl_waitpid($pid, $status), 'child did not exit');
            $this->assertTrue(
                file_exists($marker),
                'child never observed the post-handshake group_state over the TLS socket',
            );
            $this->assertSame('OK', (string) file_get_contents($marker));
            $pid = -1;
        } finally {
            if (is_resource($client)) {
                fclose($client);
            }
            if (is_resource($server)) {
                fclose($server);
            }
            if ($pid > 0) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
            @unlink($marker);
            if ($certFile !== null) {
                @unlink($certFile);
            }
            if ($keyFile !== null) {
                @unlink($keyFile);
            }
        }
    }

    /**
     * The executed negative leg [finding phlix-console-playback-012]: the
     * default-secure ctx (verification explicit-ON, allow_self_signed false,
     * a foreign cafile anchor) must CONVICT a chain it does not trust — over
     * a real handshake through the real dialer, not as a golden array. The
     * child (forked client) reports what the socket decided; the parent runs
     * the self-signed listener and never asserts on its own side of the
     * doomed handshake.
     */
    public function testDefaultSecureContextConvictsAnUntrustedChainOverTheRealDialPath(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('fork-based harness needs pcntl_fork + posix_kill.');
        }
        if (!extension_loaded('openssl')) {
            $this->markTestSkipped('TLS harness needs the openssl extension.');
        }

        $serverCert = null;
        $serverKey = null;
        $this->createSelfSignedPair($serverCert, $serverKey);
        $foreignCert = null;
        $foreignKey = null;
        $this->createSelfSignedPair($foreignCert, $foreignKey);

        $listenerContext = stream_context_create(['ssl' => [
            'local_cert' => $serverCert,
            'local_pk' => $serverKey,
        ]]);
        $server = @stream_socket_server(
            'tcp://127.0.0.1:0',
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $listenerContext,
        );
        $this->assertNotFalse($server, "loopback listener bind failed: [$errno] $errstr");
        $name = (string) stream_socket_get_name($server, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $marker = sys_get_temp_dir() . '/phlix-ws-tls-neg-' . bin2hex(random_bytes(6)) . '.marker';

        $pid = -1;
        $status = 0;
        try {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $this->runRejectionChild($marker, (int) $port, (string) $foreignCert);
                self::suicide();
            }

            $client = $this->acceptWithTimeout($server, 10.0);
            $this->assertNotFalse($client, 'the production client never dialled the harness listener');

            // The server drives its half and lets it die: a refused chain
            // closes here, and WHO closes first is not the assertion.
            $deadline = microtime(true) + 8.0;
            while (microtime(true) < $deadline) {
                $result = @stream_socket_enable_crypto(
                    $client,
                    true,
                    STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
                );
                if ($result === true || $result === false) {
                    break;
                }
                usleep(10_000);
            }

            $this->assertSame($pid, pcntl_waitpid($pid, $status), 'child did not exit');
            $pid = -1;
            $this->assertFileExists($marker, 'the client never reported its TLS verdict');

            $verdict = (string) file_get_contents($marker);
            $this->assertStringStartsWith(
                'ERROR ',
                $verdict,
                'an untrusted chain must convict the socket — the default-secure ctx dialed it anyway',
            );
            $this->assertStringContainsString(
                'certificate verify failed',
                $verdict,
                'the refusal must be the CA verdict, not an unrelated transport accident',
            );
        } finally {
            if (is_resource($client ?? null)) {
                fclose($client);
            }
            if (is_resource($server)) {
                fclose($server);
            }
            if ($pid > 0) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
            @unlink($marker);
            foreach ([$serverCert, $serverKey, $foreignCert, $foreignKey] as $artifact) {
                if ($artifact !== null) {
                    @unlink($artifact);
                }
            }
        }
    }

    /**
     * Forked client: the honest production dial form (no loosening keys —
     * verification stays explicit-ON) with a foreign cafile anchor. Writes
     * the socket's verdict and SIGKILLs itself so inherited PHPUnit shutdown
     * handlers never run twice.
     */
    private function runRejectionChild(string $marker, int $port, string $foreignCert): never
    {
        $loop = new Select();
        Worker::$globalEvent = $loop;

        $finish = static function (string $result) use ($marker, $loop): void {
            file_put_contents($marker, $result);
            $loop->stop();
        };

        $loop->repeat(12.0, static function () use ($finish): void {
            $finish('TIMEOUT');
        });

        $connection = WebSocketDialer::dial("wss://127.0.0.1:$port/syncplay/room", ['cafile' => $foreignCert]);
        $connection->onConnect = static function () use ($finish): void {
            $finish('CONNECTED');
        };
        $connection->onError = static function ($_connection, $_code, $message) use ($finish): void {
            $finish('ERROR ' . (is_string($message) ? $message : var_export($message, true)));
        };
        $connection->connect();

        $loop->run();
        self::suicide();
    }

    // ---- cert material ------------------------------------------------------

    private function createSelfSignedPair(?string &$certFile, ?string &$keyFile): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key, 'openssl key generation failed: ' . (string) openssl_error_string());

        $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, ['digest_alg' => 'sha256']);
        $this->assertNotFalse($csr, 'openssl CSR failed: ' . (string) openssl_error_string());

        $cert = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        $this->assertNotFalse($cert, 'openssl self-sign failed: ' . (string) openssl_error_string());

        $this->assertTrue(openssl_x509_export($cert, $certPem));
        $this->assertTrue(openssl_pkey_export($key, $keyPem));

        $certFile = sys_get_temp_dir() . '/phlix-ws-tls-' . bin2hex(random_bytes(6)) . '.crt';
        $keyFile = sys_get_temp_dir() . '/phlix-ws-tls-' . bin2hex(random_bytes(6)) . '.key';
        $this->assertIsInt(file_put_contents($certFile, $certPem));
        $this->assertIsInt(file_put_contents($keyFile, $keyPem));
    }

    /**
     * Server-side crypto accept on the blocking accepted stream. The client
     * (vendor doSslHandshake, TcpConnection.php:912-924) drives a flexible
     * client method; we pin modern TLS server methods. 0 means "need more
     * data" — poll with a wall deadline so a stalled client fails the test
     * instead of hanging the suite.
     *
     * @param resource $client
     */
    private function completeServerTlsHandshake($client): void
    {
        $methods = STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
        $deadline = microtime(true) + 10.0;
        stream_set_timeout($client, 5);

        while (true) {
            $result = @stream_socket_enable_crypto($client, true, $methods);
            if ($result === true) {
                return;
            }
            if ($result === false || microtime(true) > $deadline) {
                $this->fail('TLS server handshake failed/stalled: ' . (string) openssl_error_string());
            }
            usleep(10_000);
        }
    }

    // ---- child side ---------------------------------------------------------

    /**
     * Hard suicide: SIGKILL is unmaskable; declare `never` defensively so a
     * forked child can never fall through into parent assertions.
     */
    private static function suicide(): never
    {
        posix_kill(posix_getpid(), SIGKILL);
        throw new \LogicException('SIGKILL did not terminate this process');
    }

    /**
     * Never returns: the child either proves the TLS round-trip (marker +
     * SIGKILL) or the watchdog SIGKILLs it.
     *
     * @param resource $server
     */
    private function runChild(SyncPlayService $service, string $marker, $server): never
    {
        fclose($server);

        $loop = new Select();
        Worker::$globalEvent = $loop;

        $loop->repeat(12.0, static function (): never {
            self::suicide();
        });

        $service->onGroupState(static function () use ($marker): never {
            file_put_contents($marker, 'OK');
            self::suicide();
        });

        // Production dial path, REAL AsyncTcpConnection via the dialer seam.
        $service->createRoom('TLS Harness');

        $loop->run();
        self::suicide();
    }

    // ---- parent-side wire helpers (same idiom as SyncPlayBearerCarrierHandshakeTest) ----

    /**
     * @param resource $server
     * @return resource|false
     */
    private function acceptWithTimeout($server, float $timeout)
    {
        $read = [$server];
        $write = null;
        $except = null;
        $sec = (int) $timeout;
        if (stream_select($read, $write, $except, $sec, (int) (($timeout - $sec) * 1_000_000)) < 1) {
            return false;
        }

        return @stream_socket_accept($server, 5);
    }

    /**
     * @param resource $client
     */
    private function readHttpRequest($client): string
    {
        stream_set_timeout($client, 10);
        $request = '';
        while (!str_contains($request, "\r\n\r\n")) {
            $line = fgets($client, 8192);
            if ($line === false) {
                $this->fail(
                    'handshake request stream ended before headers were complete: '
                    . var_export($request, true),
                );
            }
            $request .= $line;
        }

        return $request;
    }

    /**
     * @param resource $client
     */
    private function readClientFrame($client): string
    {
        $header = $this->readBytes($client, 2);
        $this->assertSame(0x81, ord($header[0]), 'fin+text opcode expected on the flushed frame');
        $b1 = ord($header[1]);
        $this->assertSame(1, ($b1 >> 7) & 1, 'client frames MUST be masked (RFC 6455)');
        $len = $b1 & 0x7F;
        if ($len === 126) {
            $len = unpack('n', $this->readBytes($client, 2))[1];
        } elseif ($len === 127) {
            $len = unpack('J', $this->readBytes($client, 8))[1];
        }
        $mask = $this->readBytes($client, 4);
        $payload = $this->readBytes($client, $len);
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $out .= $payload[$i] ^ $mask[$i % 4];
        }

        return $out;
    }

    /**
     * @param resource $client
     */
    private function readBytes($client, int $n): string
    {
        stream_set_timeout($client, 10);
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($client, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($client);
                $this->fail(
                    'client stream closed/timed out after ' . strlen($buf) . "/$n bytes"
                    . (($meta['timed_out'] ?? false) ? ' (timed out)' : ''),
                );
            }
            $buf .= $chunk;
        }

        return $buf;
    }

    /**
     * @param resource $client
     */
    private function writeServerTextFrame($client, string $payload): void
    {
        $frame = chr(0x81);
        $len = strlen($payload);
        if ($len < 126) {
            $frame .= chr($len);
        } elseif ($len < 65536) {
            $frame .= chr(126) . pack('n', $len);
        } else {
            $frame .= chr(127) . pack('J', $len);
        }
        $this->assertIsInt(@fwrite($client, $frame . $payload), 'failed to write the group_state frame');
    }

    /**
     * Same envelope shape as SyncPlayBearerCarrierHandshakeTest::createEnvelope(),
     * written as an array literal to stay under the line-length sniff.
     *
     * @return array<string,mixed>
     */
    private function createEnvelope(): array
    {
        return [
            'success' => true,
            'group' => [
                'group_id' => self::GROUP_ID,
                'group_name' => 'TLS Harness',
                'member_count' => 1,
                'members' => [
                    'member_host' => [
                        'id' => 'member_host',
                        'name' => 'Host One',
                        'is_host' => true,
                        'joined_at' => 1788300111,
                    ],
                ],
                'host_id' => 'member_host',
                'current_media_id' => null,
                'current_media_duration' => 0,
                'playback_position' => 0,
                'playback_state' => 'stopped',
                'queue' => [],
                'created_at' => 1788300111,
                'last_activity_at' => 1788300111,
            ],
        ];
    }

    // ---- ws/wss escape hatch (S-playback-11) --------------------------------
    //
    // The forked proof above shows the happy wss path; these pins cover the
    // escape hatch for servers whose :8097 worker never terminates TLS: an
    // explicit scheme (constructor param or the documented env var) forces the
    // dial, malformed values fail loudly at construction, and an INFERRED wss
    // failure whose detail smells like a TLS mismatch surfaces exactly ONE
    // honest error naming the hatch instead of a silent fail-closed ladder.

    public function testExplicitWsOverrideDialsPlaintextOnHttpsBase(): void
    {
        $harness = $this->schemeHarness('https://srv', 'ws');
        $harness['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);

        $this->assertSame(
            'ws://srv:8097/api/v1/syncplay/ws',
            $harness['urls'][0] ?? 'no dial',
            'an explicit ws override must force plaintext even on an https base',
        );
    }

    public function testExplicitWssOverrideDialsTlsOnHttpBase(): void
    {
        $harness = $this->schemeHarness('http://srv', 'WSS://');
        $harness['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);

        $this->assertSame(
            'wss://srv:8097/api/v1/syncplay/ws',
            $harness['urls'][0] ?? 'no dial',
            'an explicit wss override must force TLS even on an http base (value is normalised)',
        );
    }

    public function testInferredSchemesUnchangedWithoutOverride(): void
    {
        $secure = $this->schemeHarness('https://srv');
        $secure['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);
        $plain = $this->schemeHarness('http://srv');
        $plain['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);

        $this->assertSame('wss://srv:8097/api/v1/syncplay/ws', $secure['urls'][0] ?? 'no dial');
        $this->assertSame('ws://srv:8097/api/v1/syncplay/ws', $plain['urls'][0] ?? 'no dial');
    }

    public function testEnvironmentEscapeHatchOverridesConstructorParam(): void
    {
        $priorScheme = getenv(SyncPlayService::ENV_WS_SCHEME);
        putenv(SyncPlayService::ENV_WS_SCHEME . '=ws');
        try {
            $harness = $this->schemeHarness('https://srv', 'wss');
            $harness['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);

            $this->assertSame(
                'ws://srv:8097/api/v1/syncplay/ws',
                $harness['urls'][0] ?? 'no dial',
                'documented doctrine: the env var takes precedence over the stored/param value',
            );
        } finally {
            // Unset, not set-empty: getenv() reads an unset var as false and a
            // set-empty var as '', and an env-read path may distinguish the
            // two — restoring '' would leave the var defined and bleed into
            // later tests order-dependently (console-playback-064).
            if ($priorScheme === false) {
                putenv(SyncPlayService::ENV_WS_SCHEME);
            } else {
                putenv(SyncPlayService::ENV_WS_SCHEME . '=' . $priorScheme);
            }
        }
    }

    public function testMalformedOverrideFailsLoudAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be "ws" or "wss"');

        new SyncPlayService(new ApiClient('https://srv', new FakeTransport()), wsSchemeOverride: 'tls');

        self::fail('a malformed scheme override must reject at construction');
    }

    public function testMalformedEnvironmentFailsLoudAtConstruction(): void
    {
        $priorScheme = getenv(SyncPlayService::ENV_WS_SCHEME);
        putenv(SyncPlayService::ENV_WS_SCHEME . '=tls');
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('must be "ws" or "wss"');

            new SyncPlayService(new ApiClient('https://srv', new FakeTransport()));

            self::fail('a malformed env scheme must reject at construction');
        } finally {
            if ($priorScheme === false) {
                putenv(SyncPlayService::ENV_WS_SCHEME);
            } else {
                putenv(SyncPlayService::ENV_WS_SCHEME . '=' . $priorScheme);
            }
        }
    }

    public function testInferredWssTlsFailureSurfacesOneHonestEscapeHatchError(): void
    {
        $harness = $this->schemeHarness('https://srv');
        $harness['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);
        $this->assertSame('wss://srv:8097/api/v1/syncplay/ws', $harness['urls'][0] ?? 'no dial');

        $tlsDetail = 'SSL routines::read bytes wrong version number';
        $this->fireDialFailure($harness, 0, $tlsDetail);

        $this->assertSame(
            ['websocket_error'],
            $harness['codes'],
            'the honest arm rides the existing websocket_error channel',
        );
        $this->assertSame(
            SyncPlayService::TLS_ESCAPE_HATCH_HINT,
            $harness['messages'][0] ?? 'none',
            'one honest curated sentence, naming both spellings of the escape hatch',
        );
        $this->assertStringContainsString('syncplay_ws_scheme', SyncPlayService::TLS_ESCAPE_HATCH_HINT);
        $this->assertStringContainsString('PHLIX_SYNCPLAY_WS_SCHEME', SyncPlayService::TLS_ESCAPE_HATCH_HINT);

        $harness['clock']->fireNextOneShot();
        $this->assertCount(2, $harness['urls'], 'the ladder must still climb after the honest error');

        $this->fireDialFailure($harness, 1, $tlsDetail);
        $this->assertSame(
            'connect failed: ' . $tlsDetail,
            $harness['messages'][1] ?? 'none',
            'the curated sentence fires exactly once per chain — later rungs keep the raw detail',
        );
        $this->assertCount(2, $harness['codes']);
    }

    public function testExplicitOverrideTlsFailureKeepsRawDetail(): void
    {
        $harness = $this->schemeHarness('https://srv', 'wss');
        $harness['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);

        $this->fireDialFailure($harness, 0, 'SSL routines::read bytes wrong version number');

        $this->assertSame(
            'connect failed: SSL routines::read bytes wrong version number',
            $harness['messages'][0] ?? 'none',
            'an explicitly chosen scheme carries the operator\'s own decision — raw detail, no curated hatch',
        );
    }

    public function testPlainConnectFailureOnInferredWssKeepsRawDetail(): void
    {
        $harness = $this->schemeHarness('https://srv');
        $harness['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);

        $this->fireDialFailure($harness, 0, 'Connection refused');

        $this->assertSame('connect failed: Connection refused', $harness['messages'][0] ?? 'none');
    }

    // ---- cleartext exposure warnings (S-playback-011, finding
    // phlix-console-playback-011) --------------------------------------------
    //
    // The bearer JWT rides the handshake and the join frame carries the
    // credential digest, so a plaintext ws:// dial must never be silent:
    // warn-once for a credentialed cleartext dial to a non-loopback host
    // (loopback is exempt — the bytes never leave the machine), and a
    // separate honest line when the https-base hatch forces the downgrade.

    public function testCleartextDialWithCredentialsToNonLoopbackHostWarnsOnce(): void
    {
        $log = $this->logCapture();
        try {
            $harness = $this->schemeHarness('http://srv');
            $harness['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);
            $this->assertSame('ws://srv:8097/api/v1/syncplay/ws', $harness['urls'][0] ?? 'no dial');

            // Climb the ladder: the reconnect rung dials the SAME exposure —
            // the warning must stay a single line, not a per-rung shout.
            $this->fireDialFailure($harness, 0, 'Connection refused');
            $harness['clock']->fireNextOneShot();
            $this->assertCount(2, $harness['urls']);
        } finally {
            $contents = $this->endLogCapture($log);
        }

        $this->assertSame(
            1,
            substr_count($contents, 'SyncPlay cleartext warning:'),
            "exactly one honest cleartext line for the instance:\n$contents",
        );
        $this->assertStringContainsString('bearer token to srv', $contents);
    }

    public function testCleartextDialToLoopbackHostStaysSilent(): void
    {
        // LAN/localhost posture: the bytes never leave the machine, and the
        // estate's own http://-on-loopback usage must not drown in warnings.
        $log = $this->logCapture();
        try {
            $harness = $this->schemeHarness('http://127.0.0.1');
            $harness['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);
            $this->assertSame('ws://127.0.0.1:8097/api/v1/syncplay/ws', $harness['urls'][0] ?? 'no dial');
        } finally {
            $contents = $this->endLogCapture($log);
        }

        $this->assertStringNotContainsString('SyncPlay cleartext warning:', $contents);
    }

    public function testCleartextDialWithoutCredentialsStaysSilent(): void
    {
        $log = $this->logCapture();
        try {
            $harness = $this->schemeHarness('http://srv', withToken: false);
            $harness['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);
            $this->assertSame('ws://srv:8097/api/v1/syncplay/ws', $harness['urls'][0] ?? 'no dial');
        } finally {
            $contents = $this->endLogCapture($log);
        }

        $this->assertStringNotContainsString('SyncPlay cleartext warning:', $contents);
    }

    public function testHatchDowngradeFromHttpsBaseWarnsOnce(): void
    {
        // The deliberate escape hatch stays deliberate-in-the-log: an https
        // base forced to ws:// by the scheme override names the downgrade.
        $log = $this->logCapture();
        try {
            $harness = $this->schemeHarness('https://srv', 'ws');
            $harness['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);
            $this->assertSame('ws://srv:8097/api/v1/syncplay/ws', $harness['urls'][0] ?? 'no dial');
        } finally {
            $contents = $this->endLogCapture($log);
        }

        $this->assertSame(
            1,
            substr_count($contents, 'SyncPlay TLS downgrade:'),
            "one downgrade line naming the hatch:\n$contents",
        );
        $this->assertStringContainsString('PHLIX_SYNCPLAY_WS_SCHEME', $contents);
    }

    public function testInferredPlaintextOnHttpBaseDoesNotClaimATLSDowngrade(): void
    {
        // No override, no https base: nothing was downgraded — only the
        // cleartext exposure line may fire.
        $log = $this->logCapture();
        try {
            $harness = $this->schemeHarness('http://srv');
            $harness['service']->joinRoom(self::GROUP_ID)->then(null, static fn (): mixed => null);
        } finally {
            $contents = $this->endLogCapture($log);
        }

        $this->assertStringNotContainsString('SyncPlay TLS downgrade:', $contents);
    }

    /** @return array{file: string, previous: string|false} */
    private function logCapture(): array
    {
        $file = tempnam(sys_get_temp_dir(), 'phlix-warnlog-');
        $this->assertIsString($file);
        $previous = ini_get('error_log');
        ini_set('error_log', $file);

        return ['file' => $file, 'previous' => $previous === false ? '' : (string) $previous];
    }

    /** @param array{file: string, previous: string|false} $capture */
    private function endLogCapture(array $capture): string
    {
        ini_set('error_log', (string) $capture['previous']);
        $contents = (string) file_get_contents($capture['file']);
        @unlink($capture['file']);

        return $contents;
    }

    /**
     * Records every production-seam dial URL and error surface without
     * touching the network (RecordingConnection + FakeClockLoop idiom from
     * SyncPlayServiceTest::createLadderHarness).
     *
     * @return array{service: SyncPlayService, urls: list<string>,
     *     connections: list<RecordingConnection>, codes: list<string>,
     *     messages: list<string>, clock: FakeClockLoop}
     */
    private function schemeHarness(string $base, ?string $override = null, bool $withToken = true): array
    {
        $urls = [];
        $connections = [];
        $codes = [];
        $messages = [];
        $clock = new FakeClockLoop();
        $transport = (new FakeTransport())->json(200, $this->createEnvelope());
        $api = new ApiClient($base, $transport);
        if ($withToken) {
            $api->setToken(new TokenBundle(self::JWT, 'r1'));
        }

        $service = new SyncPlayService(
            $api,
            $clock,
            static function (string $url) use (&$urls, &$connections): AsyncTcpConnection {
                $urls[] = $url;
                $connection = new RecordingConnection();
                $connections[] = $connection;

                return $connection;
            },
            wsSchemeOverride: $override,
        );
        $service->onError(static function (string $code, string $message) use (&$codes, &$messages): void {
            $codes[] = $code;
            $messages[] = $message;
        });

        return [
            'service' => $service,
            'urls' => &$urls,
            'connections' => &$connections,
            'codes' => &$codes,
            'messages' => &$messages,
            'clock' => $clock,
        ];
    }

    /**
     * @param array<string,mixed> $harness
     */
    private function fireDialFailure(array $harness, int $rung, string $message): void
    {
        /** @var RecordingConnection $connection */
        $connection = $harness['connections'][$rung];
        $this->assertArrayHasKey('onError', get_object_vars($connection), 'the service must arm an error handler');

        ($connection->onError)($connection, AsyncTcpConnection::CONNECT_FAIL, $message);
    }
}
