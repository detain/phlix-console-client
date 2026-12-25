<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminTranscodingClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\Admin\AcceleratorInfo;
use Phlix\Console\Api\Dto\Admin\ToneMappingSettings;
use Phlix\Console\Api\Dto\Admin\TranscodingAccelerators;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

/**
 * The mirror suite for the admin transcoding rail [console-admin-019] — the
 * one admin client that had no test of its own.
 *
 * What this pins is the shape that is easy to get wrong and silent when it is
 * wrong: `AdminTranscodingController` answers BOTH its rails at the TOP LEVEL
 * with no `{success, data}` envelope, unlike the server-settings family the
 * same screen reads beside it. An envelope strip added here would decode to an
 * empty DTO and the screen would render "unknown" FFmpeg forever without a
 * word. The PUT body keys are pinned too (the server validates
 * `tone_mapping_mode` against its own list and takes a real JSON bool, not the
 * string `"false"`), and every failure arm the client's docblock promises —
 * a 400 on an invalid mode, a 500 on detection failure, a spent session — is
 * exercised on the leg that carries it.
 */
final class AdminTranscodingClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    private const ACCELERATORS = '/api/v1/admin/transcoding/accelerators';

    private const TONE_MAPPING = '/api/v1/admin/transcoding/tone-mapping';

    // ---- accelerators ---------------------------------------------------

    public function testAcceleratorsReadsTheUnenvelopedTopLevelPayload(): void
    {
        // The controller's own shape: fields at the top level, NO {success,data}.
        $transport = (new FakeTransport())->json(200, [
            'accelerators' => [
                ['name' => 'vaapi', 'encoders' => ['h264_vaapi', 'hevc_vaapi'], 'isHardware' => true],
                ['name' => 'libx264', 'encoders' => ['libx264'], 'isHardware' => false],
            ],
            'ffmpeg_version' => '8.0.1',
            'preferred_accelerator' => 'vaapi',
        ]);

        $accelerators = $this->await($this->clientWith($transport)->transcodingAccelerators());

        self::assertInstanceOf(TranscodingAccelerators::class, $accelerators);
        self::assertSame('8.0.1', $accelerators->ffmpegVersion);
        self::assertSame('vaapi', $accelerators->preferredAccelerator);
        self::assertCount(2, $accelerators->accelerators);
        self::assertContainsOnlyInstancesOf(AcceleratorInfo::class, $accelerators->accelerators);
        self::assertSame('vaapi', $accelerators->accelerators[0]->name);
        self::assertSame(['h264_vaapi', 'hevc_vaapi'], $accelerators->accelerators[0]->encoders);
        self::assertTrue($accelerators->accelerators[0]->isHardware);
        self::assertFalse($accelerators->accelerators[1]->isHardware);

        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertSame(self::BASE . self::ACCELERATORS, $transport->requestAt(0)['url']);
        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testAcceleratorsAcceptsTheServersTinyintHardwareFlag(): void
    {
        // The server may shape isHardware as bool OR tinyint depending on the
        // code path; Coerce::bool normalises both at the DTO boundary.
        $transport = (new FakeTransport())->json(200, [
            'accelerators' => [
                ['name' => 'nvenc', 'encoders' => ['h264_nvenc'], 'isHardware' => 1],
            ],
            'ffmpeg_version' => '7.1',
        ]);

        $accelerators = $this->await($this->clientWith($transport)->transcodingAccelerators());

        self::assertTrue($accelerators->accelerators[0]->isHardware);
        self::assertNull($accelerators->preferredAccelerator, 'an absent preference stays null, not the empty string');
    }

    public function testAcceleratorsToleratesAnEmptyDetectionResult(): void
    {
        // A 500-less "nothing found" answer: every field falls back, the frame
        // still paints.
        $transport = (new FakeTransport())->json(200, []);

        $accelerators = $this->await($this->clientWith($transport)->transcodingAccelerators());

        self::assertSame([], $accelerators->accelerators);
        self::assertSame('unknown', $accelerators->ffmpegVersion);
        self::assertNull($accelerators->preferredAccelerator);
    }

    public function testAcceleratorsRejectsWithTheServerErrorOnADetectionFailure(): void
    {
        // The docblock's promised 500 arm: the reason is the server's prose.
        $transport = (new FakeTransport())->json(500, ['error' => 'FFprobe could not be run']);

        $error = $this->awaitError($this->clientWith($transport)->transcodingAccelerators());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('FFprobe could not be run', $error->getMessage());
        self::assertSame(500, $error->statusCode);
    }

    // ---- tone mapping ---------------------------------------------------

    public function testToneMappingReadsTheUnenvelopedTopLevelPayload(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'tone_mapping_mode' => 'libplacebo',
            'prefer_hdr_output' => true,
        ]);

        $settings = $this->await($this->clientWith($transport)->transcodingToneMapping());

        self::assertInstanceOf(ToneMappingSettings::class, $settings);
        self::assertSame('libplacebo', $settings->toneMappingMode);
        self::assertTrue($settings->preferHdrOutput);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertSame(self::BASE . self::TONE_MAPPING, $transport->requestAt(0)['url']);
    }

    public function testToneMappingFallsBackToTheServersDefaultMode(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $settings = $this->await($this->clientWith($transport)->transcodingToneMapping());

        self::assertSame(
            'zscale',
            $settings->toneMappingMode,
            'an absent mode is the server default, not an empty cell',
        );
        self::assertFalse($settings->preferHdrOutput);
    }

    public function testUpdateToneMappingPutsTheCuratedBodyAndResolvesTheNewState(): void
    {
        // The PUT answer carries the FULL shape, so the caller can trust it as
        // the new snapshot instead of refetching.
        $transport = (new FakeTransport())->json(200, [
            'tone_mapping_mode' => 'none',
            'prefer_hdr_output' => false,
        ]);

        $settings = $this->await($this->clientWith($transport)->updateToneMapping('none', false));

        self::assertSame('none', $settings->toneMappingMode);
        self::assertFalse($settings->preferHdrOutput);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertSame(self::BASE . self::TONE_MAPPING, $transport->requestAt(0)['url']);

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['tone_mapping_mode' => 'none', 'prefer_hdr_output' => false], $body);
        self::assertIsBool($body['prefer_hdr_output'], 'a real JSON bool is sent, not the string "false"');
    }

    public function testUpdateToneMappingSendsATrueFlagAsARealBool(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'tone_mapping_mode' => 'zscale',
            'prefer_hdr_output' => true,
        ]);

        $this->await($this->clientWith($transport)->updateToneMapping('zscale', true));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertTrue($body['prefer_hdr_output']);
        self::assertSame('zscale', $body['tone_mapping_mode']);
    }

    public function testUpdateToneMappingRejectsWithTheServersReasonOnAnInvalidMode(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'The selected tone mapping mode is invalid.']);

        $error = $this->awaitError($this->clientWith($transport)->updateToneMapping('bogus', false));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('The selected tone mapping mode is invalid.', $error->getMessage());
        self::assertSame(400, $error->statusCode);
    }

    // ---- shared failure arms --------------------------------------------

    public function testTheRailPropagatesAnAuthErrorUntouched(): void
    {
        // A spent session must reach the screen as an AuthError so it routes to
        // the login round-trip rather than a toast.
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->transcodingToneMapping());

        self::assertInstanceOf(AuthError::class, $error);
    }

    public function testTheRailRejectsWithATypedErrorOnATransportFailure(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('socket died'));

        $error = $this->awaitError($this->clientWith($transport)->transcodingAccelerators());

        self::assertInstanceOf(\Phlix\Console\Api\NetworkError::class, $error);
    }

    // ---- helpers -------------------------------------------------------

    private function clientWith(FakeTransport $transport): AdminTranscodingClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminTranscodingClient($api);
    }

    /**
     * A client whose token has NO refresh half: retryOnAuthError() skips the
     * refresh dance and re-surfaces the 401 as an AuthError immediately, so
     * the propagation leg exercises the real single-request path.
     */
    private function sessionExpiredClientWith(FakeTransport $transport): AdminTranscodingClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminTranscodingClient($api);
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
