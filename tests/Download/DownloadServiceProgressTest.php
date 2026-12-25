<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Download;

use Phlix\Console\Download\DownloadException;
use Phlix\Console\Download\DownloadResult;
use Phlix\Console\Download\DownloadService;
use PHPUnit\Framework\TestCase;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use React\Stream\ThroughStream;

use function React\Promise\resolve;

/**
 * [step S-console-once-16] The progress seam is no longer inert. The download
 * observer passed at the call site is invoked after every successful disk
 * write with (receivedBytes, totalBytes-or-null), the received counts are
 * monotonically increasing, and a throwing observer must never abort a
 * healthy transfer — the UI watches along; the transfer's own safety laws
 * (cleanup on failure, durability without an observer) stay untouched.
 */
final class DownloadServiceProgressTest extends TestCase
{
    /** Scratch download root this suite owns. */
    private const SCRATCH_DIR = '/tmp/opencode/s-console-once-16/dl-progress';

    /** @var string|false */
    private $previousEnv = false;

    protected function setUp(): void
    {
        $this->previousEnv = getenv('PHLIX_DOWNLOAD_DIR');
        putenv('PHLIX_DOWNLOAD_DIR=' . self::SCRATCH_DIR);
        $this->clearScratch();
    }

    protected function tearDown(): void
    {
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
        if (!is_dir(self::SCRATCH_DIR)) {
            return;
        }
        foreach (scandir(self::SCRATCH_DIR) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink(self::SCRATCH_DIR . '/' . $entry);
            }
        }
        @rmdir(self::SCRATCH_DIR);
    }

    /**
     * A stub browser whose streaming request answers with a canned promise —
     * `requestStreaming` is the single seam the service uses.
     */
    private function stubBrowser(PromiseInterface $promise): Browser
    {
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

    /** @param list<array{0:int,1:?int}> $observed */
    private function assertMonotonic(array $observed): void
    {
        $last = 0;
        foreach ($observed as [$bytes, $total]) {
            self::assertGreaterThanOrEqual($last, $bytes, 'received bytes must never rewind');
            $last = $bytes;
        }
    }

    public function testTheObserverSeesEveryWriteWithMonotonicBytesAndTheDeclaredTotal(): void
    {
        $body = new ThroughStream();
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($this->response(
                ['Content-Length' => '9', 'Content-Type' => 'video/mp4'],
                $body,
            ))),
        );

        /** @var list<array{0:int,1:?int}> $observed */
        $observed = [];
        $result = null;
        $service->download(
            'https://srv.example/media/m1/show.mp4',
            'm1',
            static function (int $bytes, ?int $total) use (&$observed): void {
                $observed[] = [$bytes, $total];
            },
        )->then(static function (DownloadResult $r) use (&$result): void {
            $result = $r;
        });

        $body->write('abc');
        $body->write('def');
        $body->write('ghi');
        $body->end();

        self::assertNotCount(0, $observed, 'the seam fires as bytes land [S-console-once-16]');
        self::assertMonotonic($observed);
        self::assertSame(3, $observed[0][0], 'the first write is reported at its own size');
        self::assertSame(9, $observed[0][1], 'the declared Content-Length rides along');
        self::assertSame([9, 9], $observed[2], 'the final write reports the full transfer');
        self::assertInstanceOf(DownloadResult::class, $result, 'wiring the observer changed nothing about the terminal');
    }

    public function testTheObserverSeesNullTotalWhenTheServerDeclaresNoSize(): void
    {
        $body = new ThroughStream();
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($this->response(
                ['Content-Type' => 'video/mp4'],
                $body,
            ))),
        );

        /** @var list<array{0:int,1:?int}> $observed */
        $observed = [];
        $service->download(
            'https://srv.example/media/m1/show.mp4',
            'm1',
            static function (int $bytes, ?int $total) use (&$observed): void {
                $observed[] = [$bytes, $total];
            },
        );

        $body->write('hello');
        $body->end();

        self::assertCount(1, $observed);
        self::assertSame(5, $observed[0][0]);
        self::assertNull($observed[0][1], 'an undeclared length is honest null, not a zero promise');
    }

    public function testAThrowingObserverNeverAbortsAHealthyTransfer(): void
    {
        $body = new ThroughStream();
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($this->response(
                ['Content-Length' => '5', 'Content-Type' => 'video/mp4'],
                $body,
            ))),
        );

        $result = null;
        $service->download(
            'https://srv.example/media/m1/show.mp4',
            'm1',
            static function (): never {
                throw new \RuntimeException('the UI observer is broken');
            },
        )->then(static function (DownloadResult $r) use (&$result): void {
            $result = $r;
        });

        $body->write('hello');
        $body->end();

        self::assertInstanceOf(
            DownloadResult::class,
            $result,
            "a throwing observer is the observer's bug, not the transfer's [S-console-once-16]",
        );
        /** @var string $path */
        $path = (string) $result->path;
        self::assertSame('hello', file_get_contents($path), 'the file is complete despite the broken watcher');
    }

    public function testAFailedMidStreamDownloadStillCleansUpItsTemporaryFile(): void
    {
        $body = new ThroughStream();
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($this->response(
                ['Content-Length' => '9', 'Content-Type' => 'video/mp4'],
                $body,
            ))),
        );

        /** @var list<array{0:int,1:?int}> $observed */
        $observed = [];
        $reason = null;
        $service->download(
            'https://srv.example/media/m1/show.mp4',
            'm1',
            static function (int $bytes, ?int $total) use (&$observed): void {
                $observed[] = [$bytes, $total];
            },
        )->then(null, static function (\Throwable $e) use (&$reason): void {
            $reason = $e;
        });

        // First chunk lands (and is reported), then the source stream dies
        // short of its declared length: the end handler must reject.
        $body->write('abc');
        $body->close();
        $this->expectExceptionOnEarlyEnd($reason);

        self::assertNotCount(0, $observed, 'bytes that landed before the failure were reported');
        self::assertSame(
            [],
            glob(self::SCRATCH_DIR . '/*') ?: [],
            'a failed download leaves no temporary file behind [S-console-once-16]',
        );
    }

    /**
     * The short-body end leg rejects with a DownloadException — assert that
     * shape here so the cleanup pin above can never pass vacuously.
     */
    private function expectExceptionOnEarlyEnd(mixed $reason): void
    {
        self::assertInstanceOf(DownloadException::class, $reason, 'the early end is a failure, not a success');
    }
}
