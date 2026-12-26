<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

/**
 * Wire contract for {@see ApiClient::downloadMedia()} — the media download
 * rail's request line, observed as the outgoing call through FakeTransport.
 *
 * This replaces the former source-scan arms (greps over ApiClient.php that
 * reddened on a comment reword and stayed green through any behavioural
 * change they did not spell out literally — including the section-comment
 * pin, deleted here per [review console-api-015]).
 *
 * Route contract (confirmed against MediaItemController::getDownload):
 *   GET /api/v1/media/{id}/download → returns {url, filename, size, content_type}
 *
 * [phlix-console-client__api::S-api-014] Mutation of the rail's request
 * line — method swap, path rewrite, dropped rawurlencode, lost bearer
 * header, or an added body — reddens an arm below.
 */
final class MediaDownloadRequestLineTest extends TestCase
{
    private const BASE = 'https://srv.example';

    public function testIssuesGetOnTheDownloadRouteWithBearerAuth(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'url' => 'https://cdn.example/signed/abc',
            'filename' => 'movie.mkv',
            'size' => 123,
            'content_type' => 'video/x-matroska',
        ]);
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('t', 'r'));

        $url = $this->await($client->downloadMedia('m1'));

        $this->assertSame(1, $transport->requestCount(), 'downloadMedia() must issue exactly one request');

        $request = $transport->requestAt(0);
        $this->assertSame(
            'GET',
            $request['method'],
            'the download rail must GET /download — a swap to another verb reddens this'
        );
        $this->assertSame(
            self::BASE . '/api/v1/media/m1/download',
            $request['url'],
            'the rail must call /api/v1/media/{id}/download on the configured base'
        );
        $this->assertSame(
            'Bearer t',
            $request['headers']['Authorization'],
            'the download rail must ride the current bearer token'
        );
        $this->assertSame(
            '',
            $request['body'],
            'a GET download lookup carries no request body'
        );

        $this->assertSame(
            'https://cdn.example/signed/abc',
            $url,
            'the rail must fulfill with the wire url field'
        );
    }

    public function testMediaIdIsPercentEncodedInThePath(): void
    {
        $transport = (new FakeTransport())->json(200, ['url' => 'https://cdn.example/signed/abc']);
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->await($client->downloadMedia('m 1/2'));

        $this->assertSame(
            self::BASE . '/api/v1/media/m%201%2F2/download',
            $transport->requestAt(0)['url'],
            'the id segment must be rawurlencoded — dropping the escape reddens this'
        );
    }

    /**
     * [phlix-console-client__api::S-api-026] A 200 reply whose body carries no
     * `url` is a server contract break: the rail must reject with the typed
     * ApiError (mirroring the createPlaylist `playlist_id_absent` precedent),
     * never fulfill with the empty string Coerce::str() used to fold it to —
     * that empty path was dialed downstream by DownloadService as a location.
     */
    public function testReplyWithoutUrlRejectsWithTypedApiError(): void
    {
        $transport = (new FakeTransport())->json(200, ['filename' => 'movie.mkv']);
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->downloadMedia('m1'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(500, $error->statusCode, 'the contract break surfaces as the 500-shaped ApiError');
        self::assertSame(Lang::t('api.download_url_absent'), $error->getMessage());
        self::assertSame(1, $transport->requestCount(), 'no retry, no empty-path dial — exactly the one GET');
    }

    /** A `url` of the wrong type (a JSON object/array) is the same contract break. */
    public function testWrongTypeUrlRejectsWithTypedApiError(): void
    {
        $transport = (new FakeTransport())->json(200, ['url' => ['https://cdn.example/signed/abc']]);
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->downloadMedia('m1'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(Lang::t('api.download_url_absent'), $error->getMessage());
    }

    /**
     * An empty-string url is absent text, not a location: it must reject too
     * (Coerce::nstr folds it to null), which is the literal empty-path dial
     * the old Coerce::str() fold handed downstream.
     */
    public function testEmptyUrlRejectsWithTypedApiError(): void
    {
        $transport = (new FakeTransport())->json(200, ['url' => '']);
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->downloadMedia('m1'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(Lang::t('api.download_url_absent'), $error->getMessage());
    }

    private function awaitError(PromiseInterface $promise): \Throwable
    {
        try {
            $this->await($promise);
        } catch (\Throwable $e) {
            return $e;
        }

        self::fail('Expected the promise to reject, but it resolved.');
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
}
