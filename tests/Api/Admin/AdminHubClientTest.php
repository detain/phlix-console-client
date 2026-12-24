<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminHubClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminHubClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */

    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminHubClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminHubClient($api);
    }

    public function testHubUnenrollPostsAndResolvesTheConfirmation(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->hubUnenroll());

        self::assertSame('Unenrolled from the hub', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/remote/hub/unenroll', $transport->requestAt(0)['url']);
    }

    public function testHubUnenrollSurfacesTheBodyMessageOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'message' => 'Failed to unenroll.']);

        $error = $this->awaitError($this->clientWith($transport)->hubUnenroll());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Failed to unenroll.', $error->getMessage());
        self::assertSame(500, $error->statusCode);
    }

    // ---- admin rails coverage fill (S-admin-15 / phlix-console-admin-021) ----

    /**
     * A client whose token has NO refresh half: retryOnAuthError() skips the
     * refresh dance and re-surfaces the 401 as an AuthError immediately, so
     * the propagation legs below exercise the real single-request path
     * (same shape as the 401 propagation legs below).
     */

    private function sessionExpiredClientWith(FakeTransport $transport): AdminHubClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminHubClient($api);
    }

    public function testHubPairPostsTheDraftIdentityAndResolvesTheClaimTuple(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'claimCode' => '492-117',
            'claimId' => 'cl-1',
            'expiresIn' => 300,
        ]);

        $claim = $this->await($this->clientWith($transport)->hubPair('https://hub.example', 'living-room'));

        self::assertSame(['claimCode' => '492-117', 'claimId' => 'cl-1', 'expiresIn' => 300], $claim);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/remote/hub/pair', $transport->requestAt(0)['url']);
        self::assertSame(
            ['hubUrl' => 'https://hub.example', 'serverName' => 'living-room'],
            json_decode($transport->requestAt(0)['body'], true),
        );
    }

    public function testHubPairDefaultsTheServerNameWhenTheScreenOmitsIt(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'claimCode' => '111-111']);

        $claim = $this->await($this->clientWith($transport)->hubPair('https://hub.example'));

        self::assertSame(['claimCode' => '111-111', 'claimId' => '', 'expiresIn' => 600], $claim, 'missing fields coerce, never crash');
        self::assertSame(
            ['hubUrl' => 'https://hub.example', 'serverName' => 'Phlix Server'],
            json_decode($transport->requestAt(0)['body'], true),
        );
    }

    public function testHubPairSendsAPlaintextHubUrlForTheServerToJudge(): void
    {
        // S-cadmin-011 fix round: the server's pairing policy is transport-only
        // (HubUrlPolicy::isHttpScheme accepts http://; the hub README's default
        // is http://localhost:<port>), so the client belt must NOT refuse a
        // plaintext hub target — the wizard warns and ships it, and the server
        // stays the authority for everything that is actually sent.
        $transport = (new FakeTransport())->json(200, ['success' => true, 'claimCode' => '111-111']);

        $claim = $this->await($this->clientWith($transport)->hubPair('http://localhost:8800'));

        self::assertSame(['claimCode' => '111-111', 'claimId' => '', 'expiresIn' => 600], $claim);
        self::assertSame(
            ['hubUrl' => 'http://localhost:8800', 'serverName' => 'Phlix Server'],
            json_decode($transport->requestAt(0)['body'], true),
            'a plaintext hub target rides the wire — the server judges it',
        );
    }

    public function testHubPairRefusesASchemelessUrlLocallyWithoutARequest(): void
    {
        $transport = new FakeTransport();

        $error = $this->awaitError($this->clientWith($transport)->hubPair('hub.example'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(AdminHubClient::INVALID_URL_WARNING, $error->getMessage(), 'not a web transport at all — the belt refuses with the transport sentence');
        self::assertSame(0, $transport->requestCount());
    }

    public function testHubPairTrimsTheHubUrlBeforeSendingIt(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'claimCode' => '111-111']);

        $this->await($this->clientWith($transport)->hubPair('  https://hub.example  '));

        self::assertSame(
            ['hubUrl' => 'https://hub.example', 'serverName' => 'Phlix Server'],
            json_decode($transport->requestAt(0)['body'], true),
            'the shared validator trims on the submit path',
        );
    }

    public function testHubPairSurfacesTheFriendlyBodyMessageOnA502NotTheGenericHttpText(): void
    {
        // LANDMINE: remote failure bodies ride `message`; without the friendly
        // re-throw binder decode() would surface "Request failed (HTTP 502)".
        $transport = (new FakeTransport())->json(502, ['success' => false, 'message' => 'Hub rejected the pairing request']);

        $error = $this->awaitError($this->clientWith($transport)->hubPair('https://hub.example'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Hub rejected the pairing request', $error->getMessage());
        self::assertSame(502, $error->statusCode);
    }

    public function testHubPairFallsBackToTheErrorKeyOnA403(): void
    {
        $transport = (new FakeTransport())->json(403, ['success' => false, 'error' => 'Remote access is disabled on this server']);

        $error = $this->awaitError($this->clientWith($transport)->hubPair('https://hub.example'));

        self::assertSame('Remote access is disabled on this server', $error->getMessage());
    }

    public function testHubPairPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->hubPair('https://hub.example'));

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error, 'session expiry stays distinguishable from a pairing failure');
    }

    public function testHubPollResolvesThePairedTuple(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'paired' => true,
            'serverId' => 'srv-9',
            'token' => 'jwt-1',
        ]);

        $result = $this->await($this->clientWith($transport)->hubPoll('cl-1', 'https://hub.example'));

        self::assertSame(['paired' => true, 'serverId' => 'srv-9'], $result);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/remote/hub/poll', $transport->requestAt(0)['url']);
        self::assertSame(
            ['claimId' => 'cl-1', 'hubUrl' => 'https://hub.example'],
            json_decode($transport->requestAt(0)['body'], true),
        );
    }

    public function testHubPollSurfacesThePendingClaimAsAFriendlyApiError(): void
    {
        // A still-pending claim answers HTTP 200 with {success:false,message};
        // decode() throws at the SAME status and the binder keeps the prose.
        $transport = (new FakeTransport())->json(200, ['success' => false, 'message' => 'Claim is still pending.']);

        $error = $this->awaitError($this->clientWith($transport)->hubPoll('cl-1', 'https://hub.example'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Claim is still pending.', $error->getMessage());
        self::assertSame(200, $error->statusCode);
    }

    public function testHubPollCoercesTheStringFalsePairedFlag(): void
    {
        // [phlix-console-admin-039] a real server answers `paired` as the STRING
        // 'false'; a (bool) cast would call that truthy and report a phantom
        // pairing. Coerce::bool is the SSOT: 'false'/0/'' are false, 'true'/'1'
        // are true, and the optional serverId is omitted when absent-or-empty.
        $transport = (new FakeTransport())->json(200, ['success' => true, 'paired' => 'false']);

        $result = $this->await($this->clientWith($transport)->hubPoll('cl-1', 'https://hub.example'));

        self::assertFalse($result['paired'], "the string 'false' must not cast to true");
        self::assertArrayNotHasKey('serverId', $result, 'an absent serverId is not advertised as present-and-empty');
    }

    public function testHubPollCoercesTruthyPairedFlags(): void
    {
        // The both-directions belt: 'true' and numeric 1 read as paired.
        foreach (['true', 1, '1'] as $truthy) {
            $transport = (new FakeTransport())->json(200, [
                'success' => true,
                'paired' => $truthy,
                'serverId' => 'srv-9',
            ]);

            $result = $this->await($this->clientWith($transport)->hubPoll('cl-1', 'https://hub.example'));

            self::assertTrue($result['paired'], 'paired=' . var_export($truthy, true) . ' must read as paired');
            self::assertSame('srv-9', $result['serverId']);
        }
    }

    public function testHubPollOmitsServerIdWhenEmpty(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'paired' => true, 'serverId' => '']);

        $result = $this->await($this->clientWith($transport)->hubPoll('cl-1', 'https://hub.example'));

        self::assertTrue($result['paired']);
        self::assertArrayNotHasKey('serverId', $result, 'an empty serverId keeps the key genuinely optional');
    }


    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            function ($value) use (&$state): void {
                $state['value'] = $value;
                $state['done'] = true;
                Loop::stop();
            },
            function ($error) use (&$state): void {
                $state['error'] = $error;
                $state['done'] = true;
                Loop::stop();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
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
