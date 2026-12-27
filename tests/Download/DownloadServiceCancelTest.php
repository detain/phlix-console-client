<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Download;

use Phlix\Console\Download\DownloadException;
use Phlix\Console\Download\DownloadResult;
use Phlix\Console\Download\DownloadService;
use PHPUnit\Framework\TestCase;
use React\Http\Browser;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Stream\ThroughStream;

use function React\Promise\resolve;

/**
 * [step S-playback-009 / finding console-playback-009] download() returns a
 * cancel handle: cancel() while the transfer is in flight rejects the caller
 * through the fail-closed funnel — the response stream is destroyed, the
 * '.tmp.<hex>' unlinked, the settlement happens exactly once — and bytes
 * arriving after the cancel write nothing. A cancel before the response lands
 * mints no temp file and blinds the late handler; a cancel after settlement
 * is inert. The App's exit path drains the in-flight registry through
 * {@see DownloadService::cancelInFlightDownloads()}, which leaves completed
 * files untouched.
 */
final class DownloadServiceCancelTest extends TestCase
{
    /** Signed URL every case downloads (no serverBase: authority gate off). */
    private const URL = 'https://srv.example/media/m1/show.mp4';

    /** Second URL, so a sweep case can tell its two downloads apart by name. */
    private const URL2 = 'https://srv.example/media/m2/clip.mp4';

    private string $scratchDir;

    /** @var string|false */
    private $previousEnv = false;

    protected function setUp(): void
    {
        $this->scratchDir = sys_get_temp_dir() . '/phlix-console-dl-cancel-' . getmypid();
        $this->previousEnv = getenv('PHLIX_DOWNLOAD_DIR');
        putenv('PHLIX_DOWNLOAD_DIR=' . $this->scratchDir);
        $this->clearScratch();
        // The in-flight registry is static across services: no case may
        // inherit another's unsettled download.
        DownloadService::cancelInFlightDownloads();
    }

    protected function tearDown(): void
    {
        DownloadService::cancelInFlightDownloads();
        if ($this->previousEnv === false) {
            putenv('PHLIX_DOWNLOAD_DIR');
        } else {
            putenv('PHLIX_DOWNLOAD_DIR=' . $this->previousEnv);
        }
        $this->clearScratch();
    }

    /** Remove this suite's scratch directory (never recursive, files first). */
    private function clearScratch(): void
    {
        if (!is_dir($this->scratchDir)) {
            return;
        }
        foreach (scandir($this->scratchDir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink($this->scratchDir . '/' . $entry);
            }
        }
        @rmdir($this->scratchDir);
    }

    /** @return list<string> */
    private function scratchFiles(): array
    {
        return glob($this->scratchDir . '/*') ?: [];
    }

    private function stubBrowser(PromiseInterface $promise): Browser
    {
        // PHPUnit-generated: Browser is phpdoc-@final (see the hardening suite).
        $browser = $this->createMock(Browser::class);
        $browser->method('requestStreaming')->willReturn($promise);

        return $browser;
    }

    /**
     * Duck-typed streaming response: the service only ever asks the response
     * for `getHeaderLine` and a React-stream `getBody`.
     *
     * @param array<string, string> $headers
     */
    private function response(array $headers, ThroughStream $body): object
    {
        return new class ($headers, $body) {
            /** @param array<string, string> $headers */
            public function __construct(
                private readonly array $headers,
                private readonly ThroughStream $body,
            ) {
            }

            public function getStatusCode(): int
            {
                return 200;
            }

            public function getHeaderLine(string $name): string
            {
                return $this->headers[$name] ?? '';
            }

            public function getBody(): ThroughStream
            {
                return $this->body;
            }
        };
    }

    /** @param array<string, string> $headers */
    private function service(
        PromiseInterface $request,
        ThroughStream $body,
        array $headers = ['Content-Type' => 'video/mp4'],
    ): DownloadService {
        return new DownloadService(
            browser: $this->stubBrowser(resolve($this->response($headers, $body))),
        );
    }

    /**
     * @param \ArrayObject<int, mixed> $settled
     */
    private function assertSingleSettlement(\ArrayObject $settled, string $needle): void
    {
        self::assertCount(1, $settled, 'the download settles exactly once');
        $error = $settled[0];
        self::assertInstanceOf(DownloadException::class, $error);
        self::assertStringContainsString($needle, strtolower($error->getMessage()));
    }

    public function testACancelMidStreamRejectsOnceDestroysTheStreamAndLeavesNoTmp(): void
    {
        $body = new ThroughStream();
        $service = $this->service(
            resolve($this->response(['Content-Length' => '9', 'Content-Type' => 'video/mp4'], $body)),
            $body,
        );

        $resolved = new \ArrayObject();
        $rejected = new \ArrayObject();
        $handle = $service->download(self::URL, 'm1');
        $handle->then(
            static function (DownloadResult $r) use ($resolved): void {
                $resolved->append($r);
            },
            static function (\Throwable $e) use ($rejected): void {
                $rejected->append($e);
            },
        );

        $body->write('abc');
        self::assertCount(
            1,
            glob($this->scratchDir . '/show.mp4.tmp.*') ?: [],
            'the mid-stream fragment is on disk before the cancel',
        );

        $handle->cancel();

        self::assertCount(0, $resolved, 'a cancelled download never resolves');
        $this->assertSingleSettlement($rejected, 'cancel');
        self::assertFalse($body->isReadable(), 'cancel() destroys the response stream through the fail funnel');
        self::assertSame([], $this->scratchFiles(), 'cancel mid-stream leaves no .tmp [console-playback-009]');

        // No resumed writes: bytes the wire keeps emitting after the cancel
        // must not re-mint the fragment nor re-settle the caller.
        $body->write('def');
        $body->end();
        self::assertCount(0, $resolved);
        self::assertCount(1, $rejected, 'the cancel is the one and only settlement');
        self::assertSame([], $this->scratchFiles(), 'post-cancel bytes write nothing');
    }

    public function testACancelBeforeTheResponseLandsMintsNoFileAndBlindsTheLateResponse(): void
    {
        $fetch = new Deferred();
        $service = new DownloadService(browser: $this->stubBrowser($fetch->promise()));

        $resolved = new \ArrayObject();
        $rejected = new \ArrayObject();
        $handle = $service->download(self::URL, 'm1');
        $handle->then(
            static function (DownloadResult $r) use ($resolved): void {
                $resolved->append($r);
            },
            static function (\Throwable $e) use ($rejected): void {
                $rejected->append($e);
            },
        );

        $handle->cancel();

        $this->assertSingleSettlement($rejected, 'cancel');
        self::assertSame([], $this->scratchFiles(), 'a cancel before headers touches no disk');

        // The response the caller no longer wants lands late: it is destroyed
        // unread and cannot re-settle the already-rejected chain.
        $body = new ThroughStream();
        $fetch->resolve($this->response(['Content-Length' => '9', 'Content-Type' => 'video/mp4'], $body));

        self::assertFalse($body->isReadable(), 'a response landing after the cancel is closed, not streamed');
        self::assertCount(0, $resolved);
        self::assertCount(1, $rejected, 'the late response never re-settles the caller');
        self::assertSame([], $this->scratchFiles());
    }

    public function testACancelAfterSettlementIsInert(): void
    {
        $body = new ThroughStream();
        $service = $this->service(
            resolve($this->response(['Content-Length' => '5', 'Content-Type' => 'video/mp4'], $body)),
            $body,
        );

        $resolved = new \ArrayObject();
        $rejected = new \ArrayObject();
        $handle = $service->download(self::URL, 'm1');
        $handle->then(
            static function (DownloadResult $r) use ($resolved): void {
                $resolved->append($r);
            },
            static function (\Throwable $e) use ($rejected): void {
                $rejected->append($e);
            },
        );

        $body->write('hello');
        $body->end();

        self::assertCount(1, $resolved, 'the healthy download completes');
        /** @var DownloadResult $result */
        $result = $resolved[0];

        $handle->cancel();

        self::assertCount(0, $rejected, 'cancel after settlement is inert [console-playback-009]');
        self::assertSame('hello', file_get_contents($result->path));
    }

    public function testTheExitSweepCancelsInFlightDownloadsAndLeavesCompletedFilesAlone(): void
    {
        $doneBody = new ThroughStream();
        $liveBody = new ThroughStream();
        $doneService = $this->service(
            resolve($this->response(['Content-Length' => '5', 'Content-Type' => 'video/mp4'], $doneBody)),
            $doneBody,
        );
        $liveService = $this->service(
            resolve($this->response(['Content-Length' => '9', 'Content-Type' => 'video/mp4'], $liveBody)),
            $liveBody,
        );

        $doneResult = new \ArrayObject();
        $liveRejected = new \ArrayObject();
        $doneService->download(self::URL, 'm1')->then(
            static function (DownloadResult $r) use ($doneResult): void {
                $doneResult->append($r);
            },
        );
        $liveService->download(self::URL2, 'm2')->then(
            null,
            static function (\Throwable $e) use ($liveRejected): void {
                $liveRejected->append($e);
            },
        );

        $doneBody->write('hello');
        $doneBody->end();
        self::assertCount(1, $doneResult, 'the first download published');

        $liveBody->write('abc');
        self::assertCount(
            1,
            glob($this->scratchDir . '/clip.mp4.tmp.*') ?: [],
            'the second download is in flight with a live fragment',
        );

        DownloadService::cancelInFlightDownloads();

        $this->assertSingleSettlement($liveRejected, 'cancel');
        self::assertFalse($liveBody->isReadable(), 'the sweep destroys the in-flight stream');
        self::assertCount(0, glob($this->scratchDir . '/clip.mp4.tmp.*') ?: [], 'the sweep unlinks the fragment');

        /** @var DownloadResult $published */
        $published = $doneResult[0];
        self::assertSame(
            [$published->path],
            $this->scratchFiles(),
            'the sweep disturbs nothing already completed [console-playback-009]',
        );
    }
}
