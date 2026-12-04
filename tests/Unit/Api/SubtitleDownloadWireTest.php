<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

/**
 * Wire contract for {@see ApiClient::downloadSubtitle()} — the download leg of
 * the S-console-once-15 subtitle-picker family (this spec is the deferred
 * tests/Unit/Api/ item of that step, landed by S-console-once-15b).
 *
 * Server-side authority (re-anchored at phlix-server origin/master):
 *   POST /api/v1/media/{id}/subtitles/download
 *     registered Application.php:883, handled by RemoteSubtitleController::download;
 *     required body vocabulary provider/downloadId/language, optional format
 *     (RemoteSubtitleController.php:84-92).
 *   Success envelope (RemoteSubtitleController::mapDownloadResult, RESULT_OK):
 *     {"track": {...}}  — the track is shaped by StreamTrackShaper::subtitleTracks,
 *     whose stream-row id key is `id` (StreamTrackShaper.php:152). The server does
 *     NOT emit a `stream_id` key on this endpoint (a repo-wide grep of the download
 *     path shows `stream_id` only in the admin now-playing, LiveTV tuner and HLS
 *     stream planes — none of them this response).
 *   GET /api/v1/media/{id}/subtitles/external/{streamId}
 *     registered Application.php:905 under SignedUrlMiddleware, which admits an
 *     existing session — the console fetches the assembled path with its bearer
 *     token, so the client returns the path form (not the minted signed `url`
 *     field, which expires).
 *
 * The client previously read only a top-level `stream_id` (and a nested
 * `track.stream_id`) — a dead read against the real envelope that always yielded
 * an empty serve path. This spec pins the true `track.id` extraction and keeps
 * the legacy `stream_id` fallbacks as explicit tolerance arms.
 *
 * [S-console-once-15b] Provenance stamp for landing 0b185123 (token-grammar repair).
 */
final class SubtitleDownloadWireTest extends TestCase
{
    private const BASE = 'https://srv.example';

    public function testPostsDownloadRouteWithRequiredProviderVocabulary(): void
    {
        $transport = (new FakeTransport())->json(200, ['track' => ['id' => 'ss-ext']]);
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->await($client->downloadSubtitle('m1', 'opensubtitles', 'abc123', 'eng'));

        $request = $transport->requestAt(0);
        $this->assertSame('POST', $request['method']);
        $this->assertSame(self::BASE . '/api/v1/media/m1/subtitles/download', $request['url']);
        $this->assertSame(
            ['provider' => 'opensubtitles', 'downloadId' => 'abc123', 'language' => 'eng'],
            json_decode($request['body'], true, 512, JSON_THROW_ON_ERROR),
            'downloadSubtitle() must send exactly the required provider vocabulary'
        );
    }

    public function testSendsFormatHintOnlyWhenProvided(): void
    {
        $withFormat = (new FakeTransport())->json(200, ['track' => ['id' => 'ss-ext']]);
        $client = new ApiClient(self::BASE, $withFormat);
        $client->setToken(new TokenBundle('t', 'r'));
        $this->await($client->downloadSubtitle('m1', 'opensubtitles', 'abc123', 'eng', 'srt'));

        $body = json_decode($withFormat->requestAt(0)['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('srt', $body['format'] ?? null, 'a non-null format must be sent as format');

        $withoutFormat = (new FakeTransport())->json(200, ['track' => ['id' => 'ss-ext']]);
        $client = new ApiClient(self::BASE, $withoutFormat);
        $client->setToken(new TokenBundle('t', 'r'));
        $this->await($client->downloadSubtitle('m1', 'opensubtitles', 'abc123', 'eng'));

        $body = json_decode($withoutFormat->requestAt(0)['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('format', $body, 'a null format must be omitted, never sent as null');
    }

    public function testServeUrlCarriesTheAttachedTrackId(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'track' => [
                'id' => 'ss-ext',
                'language' => 'eng',
                'codec' => 'webvtt',
                'delivery' => 'external',
            ],
        ]);
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('t', 'r'));

        $url = $this->await($client->downloadSubtitle('m1', 'opensubtitles', 'abc123', 'eng'));

        $this->assertSame(
            '/api/v1/media/m1/subtitles/external/ss-ext',
            $url,
            'the serve path must be assembled from track.id — the key the server actually emits'
        );
    }

    public function testTopLevelStreamIdIsToleratedAsLegacyFallback(): void
    {
        $transport = (new FakeTransport())->json(200, ['stream_id' => 's9']);
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('t', 'r'));

        $url = $this->await($client->downloadSubtitle('m1', 'opensubtitles', 'abc123', 'eng'));

        $this->assertSame('/api/v1/media/m1/subtitles/external/s9', $url);
    }

    public function testNestedTrackStreamIdIsToleratedAsLegacyFallback(): void
    {
        $transport = (new FakeTransport())->json(200, ['track' => ['stream_id' => 's8']]);
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('t', 'r'));

        $url = $this->await($client->downloadSubtitle('m1', 'opensubtitles', 'abc123', 'eng'));

        $this->assertSame('/api/v1/media/m1/subtitles/external/s8', $url);
    }

    public function testServeUrlPercentEncodesMediaAndStreamIds(): void
    {
        $transport = (new FakeTransport())->json(200, ['track' => ['id' => 's 3/4']]);
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('t', 'r'));

        $url = $this->await($client->downloadSubtitle('m 1/2', 'opensubtitles', 'abc123', 'eng'));

        $this->assertSame('/api/v1/media/m%201%2F2/subtitles/external/s%203%2F4', $url);
        $this->assertStringStartsWith(self::BASE . '/api/v1/media/m%201%2F2/subtitles/download', $transport->requestAt(0)['url']);
    }

    public function testDetailScreenWiresCandidateToDownloadSubtitle(): void
    {
        $source = file_get_contents(__DIR__ . '/../../../src/Screen/DetailScreen.php');

        // The once-021 fix law: the candidate picker must actually call the
        // download leg and map its fulfillment to SubtitleDownloadedMsg. A
        // picker stubbed without the download call reddens this pin (and the
        // behavioral pin in DetailScreenSubtitlePickerTest).
        $this->assertStringContainsString(
            '$this->media->api()->downloadSubtitle(',
            $source,
            'the candidate picker must call ApiClient::downloadSubtitle()'
        );
        $this->assertStringContainsString(
            'new SubtitleDownloadedMsg($mediaId)',
            $source,
            'the download fulfillment must dispatch SubtitleDownloadedMsg'
        );
    }

    public function testTracklessEnvelopeCoercesToEmptyStreamSegment(): void
    {
        $transport = (new FakeTransport())->json(200, ['track' => []]);
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('t', 'r'));

        $url = $this->await($client->downloadSubtitle('m1', 'opensubtitles', 'abc123', 'eng'));

        // Degenerate-envelope tolerance: the coercion never throws, it yields the
        // trailing-slash path (a 404 against the server, not a client crash).
        $this->assertSame('/api/v1/media/m1/subtitles/external/', $url);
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
