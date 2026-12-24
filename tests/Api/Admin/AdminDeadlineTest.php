<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminClientFactory;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\NetworkError;
use Phlix\Console\Api\Transport;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use React\EventLoop\Loop;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Promise\Timer\TimeoutException;

use function React\Promise\resolve;

/**
 * S-cadmin-032 / finding console-admin-042: an admin rail that stalled had no
 * client-side bound — only the loop-level watchdog ended a stalled spinner.
 * The ApiClient now carries a per-request deadline default (constructor
 * argument, {@see ApiClient::setDeadline()}, and the {@see AdminClientFactory}
 * default every admin surface is built with), and send() rejects the WHOLE
 * authed ladder inside that budget with a typed {@see NetworkError}. These
 * tests pin the behaviour with a hanging stub transport, the configurability
 * of the budget, and the no-false-cut rule: a request that settles inside the
 * deadline is untouched by it.
 */
final class AdminDeadlineTest extends TestCase
{
    private const BASE = 'https://srv.example';

    protected function tearDown(): void
    {
        putenv(AdminClientFactory::ENV_DEADLINE_SECONDS);

        parent::tearDown();
    }

    // ---- the hanging stub ---------------------------------------------------

    public function testStalledAdminRequestRejectsWithTypedTimeout(): void
    {
        // The hanging stub: a transport that never settles the request.
        $transport = (new FakeTransport())->pending();
        $api = new ApiClient(self::BASE, $transport, 0.05);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        $error = $this->awaitError(AdminClientFactory::client($api)->restartServer());

        self::assertInstanceOf(NetworkError::class, $error, 'a stalled rail must reject with the typed timeout error');
        self::assertSame(0, $error->statusCode);
        self::assertInstanceOf(
            TimeoutException::class,
            $error->getPrevious(),
            'the timer detail rides the previous chain, never the UI sentence',
        );
    }

    public function testDeadlineBoundsTheWholeLadderNotOneLeg(): void
    {
        // First leg 401s and the refresh hangs: the budget covers the retried
        // ladder too, so the stall surfaces as the typed timeout.
        $transport = new class () implements Transport {
            public int $calls = 0;

            public function send(string $method, string $url, array $headers, string $body): PromiseInterface
            {
                $this->calls++;
                if ($this->calls === 1) {
                    /** @var PromiseInterface<ResponseInterface> $unauthorized */
                    $unauthorized = resolve(new Response(401, [], ''));

                    return $unauthorized;
                }

                // Every later leg (the refresh and anything after it) hangs.
                return (new Deferred())->promise();
            }
        };

        $api = new ApiClient(self::BASE, $transport, 0.05);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        $error = $this->awaitError(AdminClientFactory::client($api)->restartServer());

        self::assertInstanceOf(NetworkError::class, $error);
        self::assertInstanceOf(TimeoutException::class, $error->getPrevious());
        self::assertSame(2, $transport->calls, 'the first leg and the hanging refresh were dispatched');
    }

    public function testNoDeadlineMeansNoClientSideBound(): void
    {
        // Default posture (plain member clients, bin/phlix): the promise
        // stays unresolved on a hanging stub — behaviour byte-identical to
        // pre-deadline send().
        $transport = (new FakeTransport())->pending();
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        $settled = false;
        $api->send('GET', '/api/v1/admin/anything')->then(
            static function () use (&$settled): void {
                $settled = true;
            },
            static function () use (&$settled): void {
                $settled = true;
            },
        );

        $this->runLoop(0.3);

        self::assertFalse($settled, 'an unbounded client must not invent a timeout');
    }

    // ---- healthy requests are never cut short ------------------------------

    public function testRequestInsideTheDeadlineResolves(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Restart signal sent']);
        $api = new ApiClient(self::BASE, $transport, 5.0);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        self::assertSame(
            'Restart signal sent',
            $this->await(AdminClientFactory::client($api)->restartServer()),
        );
        self::assertSame(1, $transport->requestCount());
    }

    public function testTypedErrorsPassThroughUnharmed(): void
    {
        // A 401 with no refresh half is an AuthError the screens route to
        // session expiry; the deadline wrapper must re-surface it verbatim.
        $transport = (new FakeTransport())->json(401, ['success' => false, 'error' => 'expired']);
        $api = new ApiClient(self::BASE, $transport, 5.0);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        $error = $this->awaitError(AdminClientFactory::client($api)->restartServer());

        self::assertInstanceOf(AuthError::class, $error);
    }

    // ---- configurability ----------------------------------------------------

    public function testFactoryDefaultBudget(): void
    {
        self::assertSame(30.0, AdminClientFactory::deadlineSeconds());
        self::assertSame(30.0, AdminClientFactory::api(new ApiClient(self::BASE))->deadline());
    }

    public function testFactoryBudgetIsEnvConfigurable(): void
    {
        putenv(AdminClientFactory::ENV_DEADLINE_SECONDS . '=7.5');

        self::assertSame(7.5, AdminClientFactory::deadlineSeconds());
        self::assertSame(7.5, AdminClientFactory::api(new ApiClient(self::BASE))->deadline());

        // A non-positive override means "no client-side bound at all".
        putenv(AdminClientFactory::ENV_DEADLINE_SECONDS . '=0');
        self::assertNull(AdminClientFactory::api(new ApiClient(self::BASE))->deadline());

        // Junk is ignored, never guessed at.
        putenv(AdminClientFactory::ENV_DEADLINE_SECONDS . '=soon');
        self::assertSame(30.0, AdminClientFactory::api(new ApiClient(self::BASE))->deadline());
    }

    public function testAlreadyBoundedClientKeepsItsBudget(): void
    {
        $transport = (new FakeTransport())->pending();
        $bounded = new ApiClient(self::BASE, $transport, 2.0);

        self::assertSame($bounded, AdminClientFactory::api($bounded), 'deriving is idempotent');
        self::assertSame(2.0, AdminClientFactory::api($bounded)->deadline());
    }

    public function testSetDeadlineConfiguresTheLiveClientInPlace(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'ok']);
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        self::assertNull($api->deadline());
        $api->setDeadline(0.25);
        self::assertSame(0.25, $api->deadline());

        // The bearer the session carries still rides the request — the one
        // live client is configured, never replaced (a copy would fork the
        // token slot and strand the [S-api-17] refresh coalescing).
        $this->await($api->send('GET', '/api/v1/admin/anything'));
        $last = $transport->lastRequest();
        self::assertNotNull($last);
        self::assertSame('Bearer access-1', $last['headers']['Authorization']);

        // A non-positive budget means "no client-side bound at all".
        $api->setDeadline(0.0);
        self::assertNull($api->deadline());
    }

    // ---- the one construction seam -------------------------------------------

    public function testAppBuildsEveryAdminClientThroughTheFactory(): void
    {
        // Guard [console-admin-042]: App.php must not hand-spell admin client
        // constructors — the factory is where the deadline default is set, so
        // a `new Admin*Client(` that bypasses it silently opts out.
        $app = (string) file_get_contents(dirname(__DIR__, 3) . '/src/App.php');

        self::assertMatchesRegularExpression(
            '/AdminClientFactory::/',
            $app,
            'the factory must be wired into App.php',
        );
        self::assertDoesNotMatchRegularExpression(
            '/new\s+Admin(?:AuthProviders|Backups|Client|Dashboard|Dlna|Hub|Libraries|LiveTv|Metrics|Parental|Plugins|RemoteAccess|ServerSettings|Transcoding|UserProfiles|Users|WatchHistory|Webhooks)Client\s*\(/',
            $app,
            'every admin client in App.php must be minted through AdminClientFactory',
        );
    }

    // ---- harness -------------------------------------------------------------

    /** Drive the shared loop until $promise settles (or the guard trips). */
    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            static function ($value) use (&$state): void {
                $state['value'] = $value;
                $state['done'] = true;
                Loop::stop();
            },
            static function ($error) use (&$state): void {
                $state['error'] = $error;
                $state['done'] = true;
                Loop::stop();
            },
        );

        if (!$state['done']) {
            $this->runLoop($timeout);
        }

        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }

    private function runLoop(float $seconds): void
    {
        $timer = Loop::addTimer($seconds, static fn () => Loop::stop());
        Loop::run();
        Loop::cancelTimer($timer);
    }

    private function awaitError(PromiseInterface $promise): \Throwable
    {
        try {
            $this->await($promise);
        } catch (\Throwable $e) {
            return $e;
        }

        self::fail('expected the promise to reject');
    }
}
