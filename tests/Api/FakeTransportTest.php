<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Tests\Support\PromiseHarness;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Pins on the shared scripted transport [review console-api-013, console-api-043].
 *
 * Two laws the whole ApiClient suite leans on: an un-queued dial must fail
 * loud (the pre-fix silent 200 '{}' let a forgotten queue "pass" against an
 * empty object), and every response header a rail reads — Location,
 * WWW-Authenticate, Retry-After — must be scriptable on the shared fake, so
 * per-test doubles grown around its header-less shape can be ported back.
 */
final class FakeTransportTest extends TestCase
{
    use PromiseHarness;

    // ---- console-api-013: un-queued dial throws --------------------------

    public function testAnUnqueuedDialRejectsLoudlyAndStillRecordsTheRequest(): void
    {
        $transport = new FakeTransport();

        $settled = $this->hAwait($transport->send('GET', 'https://srv/api/v1/never-scripted', [], ''));

        self::assertInstanceOf(\LogicException::class, $settled, 'an over-drained dial is a loud rejection, never a silent {}');
        self::assertStringContainsString('GET', $settled->getMessage());
        self::assertStringContainsString('https://srv/api/v1/never-scripted', $settled->getMessage(), 'the failure names the unexpected call');
        self::assertSame(1, $transport->requestCount(), 'the unexpected request is recorded before the rejection');
    }

    public function testAQueuedResponseIsHandedOutAndTheNextDialStillFailsLoud(): void
    {
        $transport = (new FakeTransport())->json(200, ['ok' => true]);

        $first = $this->hAwait($transport->send('GET', 'https://srv/a', [], ''));
        self::assertInstanceOf(ResponseInterface::class, $first);
        self::assertSame(200, $first->getStatusCode());

        $second = $this->hAwait($transport->send('GET', 'https://srv/b', [], ''));
        self::assertInstanceOf(\LogicException::class, $second, 'the queue drains one-for-one; nothing is silently invented');
    }

    // ---- console-api-043: scriptable headers ------------------------------

    public function testRawCarriesCustomResponseHeaders(): void
    {
        $transport = (new FakeTransport())
            ->raw(302, '', ['Location' => 'https://cdn.example/f.mp4'])
            ->raw(401, '', ['WWW-Authenticate' => 'Bearer realm="phlix"']);

        $redirect = $this->hAwait($transport->send('GET', 'https://srv/go', [], ''));
        self::assertInstanceOf(ResponseInterface::class, $redirect);
        self::assertSame('https://cdn.example/f.mp4', $redirect->getHeaderLine('Location'));

        $challenge = $this->hAwait($transport->send('GET', 'https://srv/auth', [], ''));
        self::assertInstanceOf(ResponseInterface::class, $challenge);
        self::assertSame('Bearer realm="phlix"', $challenge->getHeaderLine('WWW-Authenticate'));
    }

    public function testJsonHeadersMergeOverTheDefaultContentType(): void
    {
        $transport = (new FakeTransport())->json(429, ['error' => 'slow down'], ['Retry-After' => '7']);

        $response = $this->hAwait($transport->send('GET', 'https://srv/limited', [], ''));

        self::assertInstanceOf(ResponseInterface::class, $response);
        self::assertSame('7', $response->getHeaderLine('Retry-After'), 'the custom header rides the scripted response');
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'), 'the JSON default survives the merge');
    }

    public function testHeaderlessScriptingKeepsItsOldShape(): void
    {
        $transport = (new FakeTransport())->json(200, ['ok' => true])->raw(204, '');

        $json = $this->hAwait($transport->send('GET', 'https://srv/a', [], ''));
        self::assertInstanceOf(ResponseInterface::class, $json);
        self::assertSame('application/json', $json->getHeaderLine('Content-Type'));

        $noContent = $this->hAwait($transport->send('GET', 'https://srv/b', [], ''));
        self::assertInstanceOf(ResponseInterface::class, $noContent);
        self::assertSame('', $noContent->getHeaderLine('Location'), 'no headers, no surprises — the old raw() shape');
    }
}
