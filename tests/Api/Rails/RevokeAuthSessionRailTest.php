<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Rails;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;

/**
 * Behavioural pin for the `revokeAuthSession` rail [finding console-api-012,
 * step phlix-console-client__api::S-api-012]: DELETE
 * /api/v1/auth/sessions/{id} answers a bodyless 204 that folds to `true`
 * (idempotent — revoking an already-revoked own-family session is a success),
 * while an unknown or foreign-owned id surfaces its 404 envelope as an
 * ApiError the caller renders verbatim [phlix-console-once-025,
 * S-console-once-18].
 */
final class RevokeAuthSessionRailTest extends TestCase
{
    use RailHarness;

    public function testRailDialsItsOwnRequestLine(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $this->hResolve($this->railClient($t)->revokeAuthSession('fam-1'));

        $this->assertRailRequestLine($t->requestAt(0), 'DELETE', '/api/v1/auth/sessions/fam-1');
        $this->assertSame('', $t->requestAt(0)['body'], 'the id rides the path, not a body');
        $this->assertSame(1, $t->requestCount(), 'one revocation per dial');
    }

    public function testRailUrlEncodesTheSessionId(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $this->hResolve($this->railClient($t)->revokeAuthSession('a/b c'));

        $this->assertSame(self::BASE . '/api/v1/auth/sessions/a%2Fb%20c', $t->requestAt(0)['url']);
    }

    public function testRailShapesABodylessAckAsTrue(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $result = $this->hResolve($this->railClient($t)->revokeAuthSession('fam-1'));

        $this->assertTrue($result, 'the idempotent 204 is an honest success ack');
    }

    public function testRailSurfacesAForeignIdAsATypedError(): void
    {
        $t = (new FakeTransport())->json(404, ['error' => 'session_not_found']);

        $error = $this->hReject($this->railClient($t)->revokeAuthSession('fam-x'));

        $this->assertInstanceOf(ApiError::class, $error);
        $this->assertSame(404, $error->statusCode, 'the 404 rides the promise — it is not laundered into an ack');
        $this->assertSame('session_not_found', $error->getMessage());
    }

    public function testRailRefreshesAndRetriesOnceOn401(): void
    {
        $t = new FakeTransport();

        $result = $this->fortyOneLadder(
            $t,
            'DELETE',
            '/api/v1/auth/sessions/fam-1',
            static fn (ApiClient $api): PromiseInterface => $api->revokeAuthSession('fam-1'),
        );

        $this->assertTrue($result, 'the healed leg answers the ack, not the 401');
    }
}
