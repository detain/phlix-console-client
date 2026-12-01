<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\BrowserTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use React\Socket\SocketServer;

/**
 * S-api-04 / finding api-041: the transport used to ride PHP's implicit TLS
 * defaults (a bare `new Browser()` builds a connector with an EMPTY stream
 * context; verify_peer defaults to false under CLI, and react/socket never
 * opted in). The default browser is now built on an explicit ssl context —
 * verify_peer, verify_peer_name and capture_peer_cert all true — with a CA
 * override honoured from PHLIX_TLS_CA_BUNDLE (env) or the $caBundle ctor
 * parameter, failing loud on an unreadable bundle.
 *
 * The matrix below runs REAL loopback TLS: a self-signed certificate with
 * SAN IP:127.0.0.1 served over tls://127.0.0.1:0, dialed through the pinned
 * connector.
 */
final class BrowserTransportTlsTest extends TestCase
{
    /** @var list<SocketServer> */
    private array $sockets = [];

    /** @var list<string> */
    private array $artifacts = [];

    private string|false $priorCaEnv;

    protected function setUp(): void
    {
        if (!extension_loaded('openssl')) {
            self::markTestSkipped('openssl extension required for TLS pinning checks');
        }
        $this->priorCaEnv = getenv(BrowserTransport::ENV_TLS_CA_BUNDLE);
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            $socket->close();
        }
        $this->sockets = [];
        foreach ($this->artifacts as $path) {
            @unlink($path);
        }
        $this->artifacts = [];
        if ($this->priorCaEnv === false || $this->priorCaEnv === '') {
            putenv(BrowserTransport::ENV_TLS_CA_BUNDLE);
        } else {
            putenv(BrowserTransport::ENV_TLS_CA_BUNDLE . '=' . $this->priorCaEnv);
        }
    }

    /** A mismatched self-signed cert must be REJECTED by the default pin (not silently trusted). */
    public function testSelfSignedCertificateRejectedWithoutCaOverride(): void
    {
        [$port] = $this->serveTls('127.0.0.1', 'IP:127.0.0.1');

        [$value, $error] = $this->awaitSettled(
            (new BrowserTransport())->send('GET', "https://127.0.0.1:{$port}/secure", [], '')
        );

        self::assertNull($value, 'implicit trust of a stranger certificate is the api-041 bug');
        self::assertInstanceOf(\Throwable::class, $error);
        self::assertStringContainsString('certificate verify failed', $this->reasonChain($error));
    }

    /** The CA override is an ANCHOR selection: pinning the self-signed cert as its own CA accepts it. */
    public function testCaBundleParameterAcceptsPinnedSelfSignedCertificate(): void
    {
        [$port, $cert] = $this->serveTls('127.0.0.1', 'IP:127.0.0.1');

        $res = $this->awaitValue(
            (new BrowserTransport(null, 15.0, $cert))->send('GET', "https://127.0.0.1:{$port}/secure", [], '')
        );

        self::assertSame(200, $res->getStatusCode());
        self::assertSame('ok', (string) $res->getBody());
    }

    /** A trusted issuer must not rescue a certificate whose SAN does not match the dialed host. */
    public function testWrongHostNameRejectedEvenWhenIssuerTrusted(): void
    {
        [$port, $cert] = $this->serveTls('not-the-server.invalid', 'DNS:wrong.invalid');

        [$value, $error] = $this->awaitSettled(
            (new BrowserTransport(null, 15.0, $cert))->send('GET', "https://127.0.0.1:{$port}/secure", [], '')
        );

        self::assertNull($value, 'verify_peer_name must stay on: the name check is its own gate');
        self::assertInstanceOf(\Throwable::class, $error);
        self::assertStringContainsString('did not match', $this->reasonChain($error));
    }

    /** The override REPLACES the trust anchors — an unrelated CA bundle still rejects. */
    public function testForeignCaBundleStillRejectsServerCertificate(): void
    {
        [$port] = $this->serveTls('127.0.0.1', 'IP:127.0.0.1');
        [$otherCert] = $this->makeCert('other-ca.invalid', 'DNS:other-ca.invalid');

        [$value, $error] = $this->awaitSettled(
            (new BrowserTransport(null, 15.0, $otherCert))->send('GET', "https://127.0.0.1:{$port}/secure", [], '')
        );

        self::assertNull($value);
        self::assertInstanceOf(\Throwable::class, $error);
        self::assertStringContainsString('certificate verify failed', $this->reasonChain($error));
    }

    /** PHLIX_TLS_CA_BUNDLE beats the constructor parameter (env-beats-param estate doctrine). */
    public function testEnvironmentCaBundleBeatsConstructorParameter(): void
    {
        [$port, $goodCert] = $this->serveTls('127.0.0.1', 'IP:127.0.0.1');
        [$decoyCert] = $this->makeCert('decoy.invalid', 'DNS:decoy.invalid');

        putenv(BrowserTransport::ENV_TLS_CA_BUNDLE . '=' . $goodCert);

        $res = $this->awaitValue(
            (new BrowserTransport(null, 15.0, $decoyCert))->send('GET', "https://127.0.0.1:{$port}/secure", [], '')
        );

        self::assertSame(200, $res->getStatusCode(), 'env bundle is the active anchor; decoy param is ignored');
    }

    /** An unreadable CA from the parameter must fail loud at construction, never ride defaults. */
    public function testUnreadableCaBundleParameterFailsLoud(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not readable');

        new BrowserTransport(null, 15.0, '/nonexistent/phlix-tls-anchor.pem');
    }

    /** An unreadable CA from the environment must fail loud too (validation runs before use). */
    public function testUnreadableCaBundleEnvironmentFailsLoud(): void
    {
        putenv(BrowserTransport::ENV_TLS_CA_BUNDLE . '=/nope/missing-anchor.pem');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not readable');

        new BrowserTransport();
    }

    /**
     * @return array{0: int, 1: string, 2: string} [port, certPath, keyPath]
     */
    private function serveTls(string $cn, string $sanLine): array
    {
        [$cert, $key] = $this->makeCert($cn, $sanLine);

        $server = new HttpServer(fn (): Response => new Response(200, [], 'ok'));
        $socket = new SocketServer('tls://127.0.0.1:0', ['tls' => [
            'local_cert' => $cert,
            'local_pk' => $key,
        ]]);
        $this->sockets[] = $socket;
        $server->listen($socket);

        $addr = (string) $socket->getAddress();
        $parts = explode(':', $addr);
        $port = (int) end($parts);
        self::assertGreaterThan(0, $port, 'tls listener must report its ephemeral port');

        return [$port, $cert, $key];
    }

    /**
     * Self-signed X.509 with SAN, per the empirically proven recipe:
     * a config file carrying [req] + [v3_req] sections drives both the CSR
     * extension request and the signing copy.
     *
     * @return array{0: string, 1: string} [certPath, keyPath]
     */
    private function makeCert(string $cn, string $sanLine): array
    {
        $cnf = (string) tempnam(sys_get_temp_dir(), 'phlixapi04');
        $this->artifacts[] = $cnf;
        file_put_contents($cnf, implode("\n", [
            '[req]',
            'distinguished_name = dn',
            'req_extensions = v3_req',
            'prompt = no',
            '[dn]',
            'CN = ' . $cn,
            '[v3_req]',
            'subjectAltName = ' . $sanLine,
        ]));

        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertIsObject($key, 'RSA key generation must succeed under the openssl guard');

        $csr = openssl_csr_new(['commonName' => $cn], $key, [
            'digest_alg' => 'sha256',
            'config' => $cnf,
            'req_extensions' => 'v3_req',
        ]);
        self::assertIsObject($csr);

        $crt = openssl_csr_sign($csr, null, $key, 365, [
            'digest_alg' => 'sha256',
            'config' => $cnf,
            'x509_extensions' => 'v3_req',
        ]);
        self::assertIsObject($crt);

        self::assertTrue(openssl_x509_export($crt, $certPem));
        self::assertTrue(openssl_pkey_export($key, $keyPem));

        $certPath = (string) tempnam(sys_get_temp_dir(), 'phlixapi04c') . '.crt';
        $keyPath = (string) tempnam(sys_get_temp_dir(), 'phlixapi04k') . '.key';
        $this->artifacts[] = $certPath;
        $this->artifacts[] = $keyPath;
        file_put_contents($certPath, $certPem);
        file_put_contents($keyPath, $keyPem);

        return [$certPath, $keyPath];
    }

    /**
     * @return array{0: mixed, 1: ?\Throwable}
     */
    private function awaitSettled(PromiseInterface $promise): array
    {
        $value = null;
        $error = null;
        $settled = false;

        $promise->then(
            static function ($result) use (&$value, &$settled): void {
                $value = $result;
                $settled = true;
                Loop::stop();
            },
            static function (?\Throwable $reason) use (&$error, &$settled): void {
                $error = $reason;
                $settled = true;
                Loop::stop();
            }
        );

        $guard = Loop::addTimer(10.0, static function () use (&$settled): void {
            $settled = true;
            Loop::stop();
        });
        Loop::run();
        Loop::cancelTimer($guard);

        self::assertTrue($settled, 'promise never settled inside the harness window');

        return [$value, $error];
    }

    private function awaitValue(PromiseInterface $promise): mixed
    {
        [$value, $error] = $this->awaitSettled($promise);
        self::assertNull($error, 'expected resolution, got: ' . ($error?->getMessage() ?? '?'));

        return $value;
    }

    /** react/socket wraps cause chains; match against the full flattened text. */
    private function reasonChain(\Throwable $error): string
    {
        $text = '';
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            $text .= $e->getMessage() . "\n";
        }

        return $text;
    }
}
