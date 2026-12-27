<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Rails;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\PromiseHarness;
use PHPUnit\Framework\Assert;
use React\Promise\PromiseInterface;

/**
 * The legs every one of the thirteen per-rail pin files shares [finding
 * console-api-012, step phlix-console-client__api::S-api-012].
 *
 * Each of those rails reaches the server through {@see ApiClient::authed()}, so
 * each owes the same three observations: the request line it puts on the
 * transport (verb + absolute URL + bearer), the typed shape it hands its
 * caller, and one leg through the 401 refresh-and-retry ladder it inherits from
 * the client kernel. The two mechanical legs live here so the thirteen files
 * differ only in the part that actually differs — their result shape, which
 * each file asserts itself against its own DTO.
 *
 * The client is always built on a bearer with NO recorded expiry
 * (`expiresAt: null`): the proactive expiry gate [finding console-api-029]
 * stays inert on that bundle, so the dial really goes out and a scripted 401
 * observes the classic ladder instead of a refresh the client performed before
 * it ever reached the server.
 */
trait RailHarness
{
    use PromiseHarness;

    public const BASE = 'https://srv.example';

    /** A client signed in with a stale bearer whose expiry the client cannot see. */
    private function railClient(FakeTransport $transport): ApiClient
    {
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('stale', 'refresh-1', 'Bearer', null));

        return $client;
    }

    /**
     * The rail's wire line, read off the transport's recording of the outgoing
     * request — verb, absolute URL, bearer and JSON content negotiation.
     *
     * @param array{method:string,url:string,headers:array<string,string>,body:string} $req
     */
    private function assertRailRequestLine(array $req, string $method, string $path, string $bearer = 'stale'): void
    {
        Assert::assertSame($method, $req['method'], 'the rail dials its own verb');
        Assert::assertSame(self::BASE . $path, $req['url'], 'the rail dials its own path against the connection base URL');
        Assert::assertSame('Bearer ' . $bearer, $req['headers']['Authorization'], 'the rail rides the bearer token');
        Assert::assertSame('application/json', $req['headers']['Accept'], 'the rail asks the server for JSON');
    }

    /**
     * Drive one rail through the 401 ladder: the stale bearer is refused, the
     * client heals through POST /api/v1/auth/refresh, and the retried leg goes
     * out on the fresh bearer. The caller scripts only the rail's healthy
     * answer and gets the retried leg's value back, so it can pin its typed
     * shape on the healed leg rather than only on a first-attempt dial.
     *
     * @param \Closure(ApiClient): PromiseInterface<mixed> $dial
     */
    private function fortyOneLadder(
        FakeTransport $transport,
        string $method,
        string $path,
        \Closure $dial,
        int $status = 204,
        ?array $body = null,
    ): mixed {
        $client = $this->railClient($transport);
        $transport
            ->json(401, ['error' => 'Unauthorized'])
            ->json(200, [
                'access_token' => 'access-2',
                'refresh_token' => 'refresh-2',
                'token_type' => 'Bearer',
                'expires_in' => 3600,
            ]);

        if ($body === null) {
            // A real 204 carries no body at all — the ack rails must not be
            // pinned against a fake that hands them a JSON empty object.
            $transport->raw($status, '');
        } else {
            $transport->json($status, $body);
        }

        $answer = $this->hResolve($dial($client));

        Assert::assertSame(3, $transport->requestCount(), '401 → refresh → retry: one ladder, and no third dial');
        Assert::assertSame(self::BASE . '/api/v1/auth/refresh', $transport->requestAt(1)['url'], 'the 401 is healed by the refresh rail');
        Assert::assertSame(
            ['refresh_token' => 'refresh-1'],
            json_decode($transport->requestAt(1)['body'], true),
            'the refresh is unauthenticated and spends the stored refresh token',
        );
        $this->assertRailRequestLine($transport->requestAt(2), $method, $path, 'access-2');

        return $answer;
    }
}
