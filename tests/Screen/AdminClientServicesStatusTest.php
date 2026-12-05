<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

/**
 * Wire-contract specs for the admin services STATUS rails (finding
 * phlix-console-once-064 / step S-console-once-51).
 *
 * The server registers `GET /api/v1/admin/services/{trakt,lastfm}/status`
 * alongside the irreversible POST disconnects (phlix-server
 * src/Server/Core/Application.php:1137 GET /trakt/status ->
 * TraktOAuthController::status, :1142 GET /lastfm/status ->
 * LastfmController::status), each replying with a FLAT
 * `{connected: bool, username: string|null}` payload — no `{success,data}`
 * envelope. An admin must be able to render link state BEFORE offering the
 * disconnect; these rails are that read-before-mutate surface.
 */
final class AdminClientServicesStatusTest extends TestCase
{
    private const BASE = 'https://srv.example';

    public function testTraktStatusReadsTheStatusRouteWithGet(): void
    {
        $transport = (new FakeTransport())->json(200, ['connected' => true, 'username' => 'joe']);

        $status = $this->await($this->clientWith($transport)->traktStatus());

        $request = $transport->requestAt(0);
        self::assertSame('GET', $request['method']);
        self::assertStringContainsString('/api/v1/admin/services/trakt/status', $request['url']);
        self::assertSame(['connected' => true, 'username' => 'joe'], $status);
    }

    public function testLastfmStatusReadsTheStatusRouteWithGet(): void
    {
        $transport = (new FakeTransport())->json(200, ['connected' => true, 'username' => 'joe@lastfm']);

        $status = $this->await($this->clientWith($transport)->lastfmStatus());

        $request = $transport->requestAt(0);
        self::assertSame('GET', $request['method']);
        self::assertStringContainsString('/api/v1/admin/services/lastfm/status', $request['url']);
        self::assertSame(['connected' => true, 'username' => 'joe@lastfm'], $status);
    }

    public function testDisconnectedUsernameFoldsToNull(): void
    {
        $transport = (new FakeTransport())->json(200, ['connected' => false, 'username' => null]);

        $status = $this->await($this->clientWith($transport)->traktStatus());

        self::assertSame(['connected' => false, 'username' => null], $status);
    }

    public function testAbsentStatusKeysFoldToNotConnected(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $status = $this->await($this->clientWith($transport)->lastfmStatus());

        self::assertSame(['connected' => false, 'username' => null], $status);
    }

    public function testEnvelopeShapedBodyFoldsToNotConnected(): void
    {
        // Defensive: only the flat payload is a status. A `{data}` wrapper
        // (the server never sends one for these routes) must NOT be trusted
        // as a connected answer — it folds to not-connected.
        $transport = (new FakeTransport())->json(200, ['data' => ['connected' => true, 'username' => 'ghost']]);

        $status = $this->await($this->clientWith($transport)->traktStatus());

        self::assertSame(['connected' => false, 'username' => null], $status);
    }

    /**
     * The server's `connected` crosses JSON as a bool, but the rails coerce
     * tolerantly: numeric and the true-words read as connected, junk does not.
     */
    public function testConnectedFlagIsCoercedTolerantly(): void
    {
        $cases = [['1', true], ['true', true], ['yes', true], ['0', false], ['nope', false], [2, true]];

        foreach ($cases as [$raw, $want]) {
            $transport = (new FakeTransport())->json(200, ['connected' => $raw, 'username' => 'joe']);

            $status = $this->await($this->clientWith($transport)->traktStatus());

            self::assertSame($want, $status['connected'], 'raw value ' . var_export($raw, true));
            self::assertSame('joe', $status['username']);
        }
    }

    public function testUnauthorizedStatusRejectsWithAuthError(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->clientWith($transport)->lastfmStatus());

        self::assertInstanceOf(AuthError::class, $error);
    }

    /**
     * [S-admin-21 part 2] DISPOSITION PIN: the split deleted the one-way
     * disconnectTrakt/disconnectLastfm rails (and the never-wired media
     * match/poster rails) after the estate-wide zero-caller census; the two
     * GET status rails stay as the render-before-mutate read surface
     * (S-console-once-51). If a successor part re-homes these rails to a
     * sub-client, delete this pin with the move, do not restore them here.
     */
    public function testDisconnectRailsAreDeletedAndStatusRailsRemain(): void
    {
        foreach (['disconnectTrakt', 'disconnectLastfm', 'matchMetadata', 'alternatePosters', 'setPoster', 'setAlternatePoster'] as $gone) {
            self::assertFalse(
                method_exists(AdminClient::class, $gone),
                $gone . ' must stay deleted (unwired survivor, S-admin-21 disposition).'
            );
        }
        self::assertTrue(method_exists(AdminClient::class, 'traktStatus'));
        self::assertTrue(method_exists(AdminClient::class, 'lastfmStatus'));
    }

    private function clientWith(FakeTransport $transport): AdminClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminClient($api);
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
