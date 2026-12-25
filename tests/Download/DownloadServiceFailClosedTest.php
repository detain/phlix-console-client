<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Download;

use Phlix\Console\Download\DownloadException;
use Phlix\Console\Download\DownloadResult;
use Phlix\Console\Download\DownloadService;
use Phlix\Console\Tests\Api\FakeClockLoop;
use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use React\Stream\ThroughStream;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * The download sink fails CLOSED [CON-S9 / CON-9, CON-38]: a failed or short
 * write (disk full), a body that ends off its declared Content-Length, a
 * stream that closes without 'end', and a body that stalls past the idle
 * timeout each reject the download exactly once and leave nothing on disk.
 * Only a complete, fully written body is renamed into place.
 *
 * Disk-full is simulated with {@see DiskFullStreamWrapper}, a userspace
 * stream wrapper the download root is pointed at: its writes fail outright
 * (`false`) or stop short after a byte budget, exactly the two shapes a full
 * disk produces through fwrite().
 *
 * The publish half covers the no-clobber law [phlix-console-playback-024]:
 * an existing target is never renamed onto (POSIX rename() would silently
 * clobber it, Windows rename() would die EEXIST), and the boot sweep covers
 * the crash-fragment custody [phlix-console-playback-025]: only stale files
 * shaped like this client's own `<name>.tmp.<hex16>` fragments are removed.
 */
final class DownloadServiceFailClosedTest extends TestCase
{
    /** Signed URL every case downloads (no serverBase: authority gate off). */
    private const URL = 'https://srv.example/media/m1/show.mp4';

    private string $scratchDir;

    /** @var string|false */
    private $previousEnv = false;

    protected function setUp(): void
    {
        $this->scratchDir = sys_get_temp_dir() . '/phlix-console-dl-failclosed-' . getmypid();
        $this->previousEnv = getenv('PHLIX_DOWNLOAD_DIR');
        putenv('PHLIX_DOWNLOAD_DIR=' . $this->scratchDir);
        $this->clearScratch();
        DiskFullStreamWrapper::reset();
    }

    protected function tearDown(): void
    {
        if ($this->previousEnv === false) {
            putenv('PHLIX_DOWNLOAD_DIR');
        } else {
            putenv('PHLIX_DOWNLOAD_DIR=' . $this->previousEnv);
        }
        $this->clearScratch();
        if (in_array(DiskFullStreamWrapper::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(DiskFullStreamWrapper::SCHEME);
        }
        DiskFullStreamWrapper::reset();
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

    /** Point the download root at the disk-full wrapper. */
    private function useDiskFullRoot(): void
    {
        stream_wrapper_register(DiskFullStreamWrapper::SCHEME, DiskFullStreamWrapper::class);
        putenv('PHLIX_DOWNLOAD_DIR=' . DiskFullStreamWrapper::SCHEME . '://dl');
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

    /**
     * Start a download and capture every settlement.
     *
     * @return array{0: \ArrayObject<int, mixed>, 1: \ArrayObject<int, mixed>}
     */
    private function start(DownloadService $service): array
    {
        $resolved = new \ArrayObject();
        $rejected = new \ArrayObject();
        $service->download(self::URL, 'm1')->then(
            static function (DownloadResult $r) use ($resolved): void {
                $resolved->append($r);
            },
            static function (\Throwable $e) use ($rejected): void {
                $rejected->append($e);
            },
        );

        return [$resolved, $rejected];
    }

    /**
     * @param array<string, string> $headers
     */
    private function service(
        ThroughStream $body,
        array $headers,
        ?FakeClockLoop $loop = null,
        float $idle = 60.0,
        ?\Closure $now = null,
    ): DownloadService {
        return new DownloadService(
            browser: $this->stubBrowser(resolve($this->response($headers, $body))),
            loop: $loop ?? new FakeClockLoop(),
            idleTimeout: $idle,
            now: $now,
        );
    }

    /**
     * @param \ArrayObject<int, mixed> $rejected
     */
    private function assertSingleRejection(\ArrayObject $rejected, string $needle): void
    {
        self::assertCount(1, $rejected, 'the download settles exactly once');
        $error = $rejected[0];
        self::assertInstanceOf(DownloadException::class, $error);
        self::assertStringContainsString($needle, $error->getMessage());
    }

    public function testAFailedWriteRejectsAndUnlinksTheTmpFile(): void
    {
        $this->useDiskFullRoot();
        DiskFullStreamWrapper::$writeReturnsFalse = true;
        $body = new ThroughStream();
        [$resolved, $rejected] = $this->start($this->service($body, ['Content-Type' => 'video/mp4']));

        $body->write('hello');
        $body->end(); // must not resurrect a resolve

        self::assertCount(0, $resolved, 'a write that failed never resolves');
        $this->assertSingleRejection($rejected, 'could not be written to disk');
        self::assertSame([], DiskFullStreamWrapper::$files, 'the tmp file is unlinked');
        self::assertFalse($body->isReadable(), 'the body is closed on failure');
    }

    public function testAShortWriteRejectsAndUnlinksTheTmpFile(): void
    {
        $this->useDiskFullRoot();
        DiskFullStreamWrapper::$byteBudget = 7; // the disk fills mid-chunk
        $body = new ThroughStream();
        [$resolved, $rejected] = $this->start($this->service($body, ['Content-Type' => 'video/mp4']));

        $body->write('12345');
        self::assertCount(0, $rejected, 'within the budget the download lives');
        $body->write('67890'); // only 2 of 5 bytes land
        $body->end();

        self::assertCount(0, $resolved, 'a truncated file never resolves');
        $this->assertSingleRejection($rejected, 'could not be written to disk');
        self::assertSame([], DiskFullStreamWrapper::$files, 'the tmp file is unlinked');
    }

    public function testABodyEndingShortOfItsDeclaredLengthIsRejected(): void
    {
        $body = new ThroughStream();
        $service = $this->service($body, ['Content-Length' => '10', 'Content-Type' => 'video/mp4']);
        [$resolved, $rejected] = $this->start($service);

        $body->write('hello');
        $body->end();

        self::assertCount(0, $resolved);
        $this->assertSingleRejection($rejected, 'received 5 of 10 bytes');
        self::assertSame([], $this->scratchFiles(), 'the partial file is unlinked');
    }

    public function testABodyRunningPastItsDeclaredLengthIsRejected(): void
    {
        $body = new ThroughStream();
        $service = $this->service($body, ['Content-Length' => '3', 'Content-Type' => 'video/mp4']);
        [$resolved, $rejected] = $this->start($service);

        $body->write('hello');
        $body->end();

        self::assertCount(0, $resolved);
        $this->assertSingleRejection($rejected, 'received 5 of 3 bytes');
        self::assertSame([], $this->scratchFiles());
    }

    public function testAMatchingDeclaredLengthResolvesAndDisarmsTheIdleTimer(): void
    {
        $loop = new FakeClockLoop();
        $body = new ThroughStream();
        $service = $this->service($body, ['Content-Length' => '5', 'Content-Type' => 'video/mp4'], $loop);
        [$resolved, $rejected] = $this->start($service);

        $body->write('hello');
        $body->end();

        self::assertCount(0, $rejected);
        self::assertCount(1, $resolved);
        $result = $resolved[0];
        self::assertInstanceOf(DownloadResult::class, $result);
        self::assertSame(5, $result->size);
        self::assertSame('hello', file_get_contents($result->path));
        self::assertSame(0, $loop->pendingOneShotCount(), 'success disarms the idle timer');
    }

    public function testAnUndeclaredLengthStillResolves(): void
    {
        $body = new ThroughStream();
        [$resolved, $rejected] = $this->start($this->service($body, ['Content-Type' => 'video/mp4']));

        $body->write('hello');
        $body->end();

        self::assertCount(0, $rejected, 'no declaration, nothing to keep (chunked transfer)');
        self::assertCount(1, $resolved);
    }

    public function testACloseWithoutEndSettlesTheDownload(): void
    {
        $loop = new FakeClockLoop();
        $body = new ThroughStream();
        [$resolved, $rejected] = $this->start($this->service($body, ['Content-Type' => 'video/mp4'], $loop));

        $body->write('hel');
        $body->close(); // connection dropped: no 'end', no 'error'

        self::assertCount(0, $resolved);
        $this->assertSingleRejection($rejected, 'connection closed before the file finished');
        self::assertSame([], $this->scratchFiles(), 'the partial file is unlinked');
        self::assertSame(0, $loop->pendingOneShotCount(), 'the idle timer is disarmed');
    }

    public function testAnErrorThenCloseSettlesOnceWithTheStreamError(): void
    {
        $body = new ThroughStream();
        [$resolved, $rejected] = $this->start($this->service($body, ['Content-Type' => 'video/mp4']));

        $body->write('hel');
        $body->emit('error', [new \RuntimeException('reset by peer')]);
        $body->close();

        self::assertCount(0, $resolved);
        $this->assertSingleRejection($rejected, 'Download stream error: reset by peer');
        self::assertSame([], $this->scratchFiles());
    }

    /**
     * [CON-9, phlix-console-playback-066] The idle law under the deadline
     * model: chunks refresh $deadline with zero timer operations; an armed
     * window that expires early (activity landed inside the budget) reschedules
     * with the remaining time; only genuine silence past the budget fails.
     * The frozen clock seam is what lets a test advance past the deadline.
     */
    public function testAStalledBodyTimesOutAndCleansUp(): void
    {
        $loop = new FakeClockLoop();
        $body = new ThroughStream();
        $now = 100.0;
        [$resolved, $rejected] = $this->start($this->service(
            $body,
            ['Content-Type' => 'video/mp4'],
            $loop,
            5.0,
            static function () use (&$now): float {
                return $now;
            },
        ));

        self::assertSame([5.0], $loop->oneShotDelays, 'the idle timer arms once the file is open');
        $now = 102.0;
        $body->write('hel'); // deadline -> 107.0, and no timer operation at all
        self::assertSame([5.0], $loop->oneShotDelays, 'a chunk arms no new timer');
        self::assertSame([], $loop->cancelledDelays, 'a chunk cancels no timer');
        self::assertSame(1, $loop->pendingOneShotCount(), 'the single armed window still stands');
        self::assertCount(0, $rejected);

        $now = 104.0;
        $loop->fireNextOneShot(); // the original window expires, but the chunk moved it
        self::assertCount(0, $rejected, 'activity inside the refreshed budget is not a stall');
        self::assertSame([5.0, 3.0], $loop->oneShotDelays, 'the tick reschedules the remaining budget');

        $now = 107.5;
        $loop->fireNextOneShot(); // and now the server has genuinely gone silent
        self::assertCount(0, $resolved);
        $this->assertSingleRejection($rejected, 'stalled');
        self::assertSame([], $this->scratchFiles(), 'the partial file is unlinked');
        self::assertFalse($body->isReadable(), 'the stalled body is closed');
    }

    public function testTheDefaultIdleTimeoutIsArmed(): void
    {
        $loop = new FakeClockLoop();
        $body = new ThroughStream();
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($this->response(['Content-Type' => 'video/mp4'], $body))),
            loop: $loop,
        );
        $this->start($service);

        self::assertSame([DownloadService::STREAM_IDLE_TIMEOUT_SECONDS], $loop->oneShotDelays);
        $body->end();
        self::assertSame(0, $loop->pendingOneShotCount());
    }

    public function testARequestFailureRejectsWithoutTouchingDisk(): void
    {
        $service = new DownloadService(
            browser: $this->stubBrowser(reject(new \RuntimeException('connection refused'))),
            loop: new FakeClockLoop(),
        );
        [$resolved, $rejected] = $this->start($service);

        self::assertCount(0, $resolved);
        $this->assertSingleRejection($rejected, 'Download request failed: connection refused');
        self::assertSame([], $this->scratchFiles(), 'no tmp file was ever minted');
    }

    public function testACapBreachClosesTheBodyAndWritesNothingPastTheCeiling(): void
    {
        $this->useDiskFullRoot();
        $body = new ThroughStream();
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($this->response(['Content-Type' => 'video/mp4'], $body))),
            maxBytes: 8,
            loop: new FakeClockLoop(),
        );
        [, $rejected] = $this->start($service);

        $body->write('1234567');
        $body->write('89');

        $this->assertSingleRejection($rejected, 'streamed past the 8 byte limit');
        self::assertSame(7, DiskFullStreamWrapper::$bytesWritten, 'the breaching chunk is never written');
        self::assertSame([], DiskFullStreamWrapper::$files);
        self::assertFalse($body->isReadable(), 'the body is closed at the breach');
    }
    public function testAnOversizeDeclaredLengthClosesTheBody(): void
    {
        $body = new ThroughStream();
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($this->response(
                ['Content-Type' => 'video/mp4', 'Content-Length' => '9999'],
                $body,
            ))),
            maxBytes: 8,
            loop: new FakeClockLoop(),
        );
        [, $rejected] = $this->start($service);

        $this->assertSingleRejection($rejected, 'declared 9999 bytes');
        self::assertFalse($body->isReadable(), 'the refused body is closed, not left streaming');
    }

    /**
     * Out-of-range numerics never reach the (int) cast [console-playback-059].
     * is_numeric admits '9.3e30' and friends, and the plain cast folds them to
     * garbage — on this build a NEGATIVE declared size, which slips past the
     * `> maxBytes` comparison and turns the cap arithmetic inside out. The
     * Coerce::nint idiom rejects them before the cast: a number too large to
     * fit an int is past every int ceiling by definition, so the download is
     * refused as an oversize declaration and no file is ever minted.
     *
     * @return array<string, array{0: string}>
     */
    public static function provideOutOfRangeContentLengths(): array
    {
        return [
            'scientific float past PHP_INT_MAX' => ['9.3e30'],
            'infinite' => ['1e400'],
            'integer literal past PHP_INT_MAX' => ['18446744073709551616'],
            'negative scientific notation' => ['-9.3e30'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideOutOfRangeContentLengths')]
    public function testAnOutOfRangeDeclaredLengthIsRefusedNotCast(string $contentLength): void
    {
        $body = new ThroughStream();
        $service = $this->service($body, [
            'Content-Length' => $contentLength,
            'Content-Type' => 'video/mp4',
        ]);
        [$resolved, $rejected] = $this->start($service);

        $this->assertSingleRejection($rejected, 'declared ' . $contentLength . ' bytes');
        self::assertCount(0, $resolved, 'an out-of-range declaration never resolves');
        self::assertFalse($body->isReadable(), 'the refused body is closed, not left streaming');
        self::assertSame([], $this->scratchFiles(), 'the refusal mints no file — the cap never went negative');
    }

    public function testATmpFopenFailureClosesTheBody(): void
    {
        $this->useDiskFullRoot();
        DiskFullStreamWrapper::$openFails = true;
        $body = new ThroughStream();
        $service = $this->service($body, ['Content-Type' => 'video/mp4']);
        [, $rejected] = $this->start($service);

        $this->assertSingleRejection($rejected, 'Cannot open temporary file');
        self::assertFalse($body->isReadable(), 'nowhere to write: the body is closed');
    }

    /**
     * [console-playback-010] The result of the top-level then() is discarded —
     * the caller holds the Deferred's promise — so a synchronous throw out of
     * that handler settled NOTHING: the derived promise was rejected unheld,
     * the Deferred stayed pending and the caller hung forever. getHeaderLine()
     * is the earliest throw-capable site and sits above the fail-closed funnel,
     * which is exactly why the funnel had to be hoisted over the body.
     */
    public function testAResponseThatThrowsOnItsFirstReadSettlesTheDownloadRejected(): void
    {
        $body = new ThroughStream();
        $response = new class ($body) {
            public function __construct(
                private readonly ThroughStream $body,
            ) {
            }

            public function getStatusCode(): int
            {
                return 200;
            }

            public function getHeaderLine(string $name): string
            {
                throw new \RuntimeException('malformed header block');
            }

            public function getBody(): ThroughStream
            {
                return $this->body;
            }
        };
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($response)),
            loop: new FakeClockLoop(),
        );
        [$resolved, $rejected] = $this->start($service);

        self::assertCount(0, $resolved, 'a response that cannot be read never resolves');
        $this->assertSingleRejection($rejected, 'Download aborted');
        self::assertSame([], $this->scratchFiles(), 'nothing was minted, so nothing is left behind');
    }

    /**
     * [console-playback-010] The other half of the stranding: a throw AFTER the
     * tmp file has been minted orphaned a '.tmp.<hex>' fragment on disk on top
     * of hanging the caller. The loop's addTimer() is the site the finding
     * names, and it runs last — handle open, tmp on disk, every listener
     * armed — so this arm convicts the funnel's whole release list, including
     * that the body's own 'close' listener (fired by the funnel's close()) must
     * not settle the download a second time.
     */
    public function testAThrowingTimerArmingUnlinksTheTmpAndSettlesExactlyOnce(): void
    {
        $body = new ThroughStream();
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($this->response(['Content-Type' => 'video/mp4'], $body))),
            loop: new ThrowingTimerLoop(),
        );
        [$resolved, $rejected] = $this->start($service);

        self::assertCount(0, $resolved, 'a handler that died arming its timer never resolves');
        $this->assertSingleRejection($rejected, 'Download aborted');
        self::assertSame([], $this->scratchFiles(), 'the minted tmp file is unlinked');
        self::assertFalse($body->isReadable(), 'the abandoned body is closed');
    }

    /** Create this suite's scratch download directory (download() does it otherwise). */
    private function makeScratchDir(): void
    {
        if (!is_dir($this->scratchDir)) {
            self::assertTrue(mkdir($this->scratchDir, 0o700, true));
        }
    }

    public function testARedownloadDoesNotClobberAnExistingTargetOnPosix(): void
    {
        // [phlix-console-playback-024, POSIX arm] rename() onto an existing
        // path silently REPLACES it — the prior completed download is lost.
        $this->makeScratchDir();
        self::assertNotFalse(file_put_contents($this->scratchDir . '/show.mp4', 'PRIOR'));

        $body = new ThroughStream();
        [$resolved, $rejected] = $this->start($this->service($body, ['Content-Type' => 'video/mp4']));

        $body->write('hello');
        $body->end();

        self::assertCount(0, $rejected, 'a re-download still succeeds — refusal is not the law, survival is');
        self::assertCount(1, $resolved);
        /** @var DownloadResult $result */
        $result = $resolved[0];
        self::assertSame('show (1).mp4', $result->filename, 'the fresh bytes take the next free version name');
        self::assertSame($this->scratchDir . '/show (1).mp4', $result->path);
        self::assertSame('hello', file_get_contents($result->path));
        self::assertSame(
            'PRIOR',
            file_get_contents($this->scratchDir . '/show.mp4'),
            'the already-downloaded file is never clobbered',
        );
        $files = $this->scratchFiles();
        sort($files);
        self::assertSame(
            [$this->scratchDir . '/show (1).mp4', $this->scratchDir . '/show.mp4'],
            $files,
            'the tmp is consumed; nothing else is left behind',
        );
    }

    public function testARedownloadIsNeverRenamedOntoAnExistingTargetUnderWindowsEexist(): void
    {
        // [phlix-console-playback-024, Windows arm] Windows rename() fails
        // with EEXIST when the destination exists, so every re-download died
        // there with the generic move-failure message. The no-clobber reserve
        // makes that rename never attempted.
        $this->useDiskFullRoot();
        DiskFullStreamWrapper::$renameFailsOnExisting = true;
        $prior = DiskFullStreamWrapper::SCHEME . '://dl/show.mp4';
        DiskFullStreamWrapper::$files[$prior] = 'PRIOR';

        $body = new ThroughStream();
        [$resolved, $rejected] = $this->start($this->service($body, ['Content-Type' => 'video/mp4']));

        $body->write('hello');
        $body->end();

        self::assertCount(0, $rejected, 'an existing target must not kill a re-download on Windows');
        self::assertCount(1, $resolved);
        /** @var DownloadResult $result */
        $result = $resolved[0];
        self::assertSame(DiskFullStreamWrapper::SCHEME . '://dl/show (1).mp4', $result->path);
        self::assertSame('show (1).mp4', $result->filename);
        self::assertSame(
            ['PRIOR', 'hello'],
            [DiskFullStreamWrapper::$files[$prior], DiskFullStreamWrapper::$files[$result->path]],
            'the prior file survives and the fresh bytes land beside it',
        );
    }

    public function testAVersionExhaustedNameIsRefusedWithNothingConsumed(): void
    {
        $this->useDiskFullRoot();
        $seed = [DiskFullStreamWrapper::SCHEME . '://dl/show.mp4' => 'PRIOR'];
        for ($n = 1; $n <= DownloadService::MAX_NAME_VERSIONS; $n++) {
            $seed[sprintf('%s://dl/show (%d).mp4', DiskFullStreamWrapper::SCHEME, $n)] = 'PRIOR';
        }
        DiskFullStreamWrapper::$files = $seed;

        $body = new ThroughStream();
        [$resolved, $rejected] = $this->start($this->service($body, ['Content-Type' => 'video/mp4']));

        $body->write('hello');
        $body->end();

        self::assertCount(0, $resolved);
        $this->assertSingleRejection($rejected, 'already exists');
        self::assertSame(
            $seed,
            DiskFullStreamWrapper::$files,
            'the refusal consumes no name and unlinks its tmp',
        );
        self::assertFalse($body->isReadable(), 'the refused body is closed');
    }

    public function testTheStartupSweepRemovesOnlyStaleOwnedFragments(): void
    {
        // [phlix-console-playback-025] age-boundary custody: only fragments
        // THIS client mints (name + '.tmp.' + 16 lowercase hex) that are older
        // than the floor may go; finals, young fragments, and look-alikes stay.
        $this->makeScratchDir();
        $stale = $this->scratchDir . '/show.mp4.tmp.0123456789abcdef';
        $fresh = $this->scratchDir . '/clip.mp4.tmp.fedcba9876543210';
        $final = $this->scratchDir . '/old-final.mp4';
        $lookalike = $this->scratchDir . '/notes.tmp.pdf';
        $upperHex = $this->scratchDir . '/caps.mp4.tmp.0123456789ABCDEF';
        foreach ([$stale, $fresh, $final, $lookalike, $upperHex] as $path) {
            self::assertNotFalse(file_put_contents($path, 'DATA'));
        }
        $now = time();
        touch($stale, $now - 3_700);
        touch($fresh, $now - 3_500);
        touch($final, $now - 9_999);
        touch($lookalike, $now - 9_999);
        touch($upperHex, $now - 9_999);

        self::assertSame(1, DownloadService::sweepInterruptedTemporaries($this->scratchDir, 3_600));
        self::assertFileDoesNotExist($stale, 'a stale crash fragment is swept');
        self::assertFileExists($fresh, 'a young fragment may belong to a live sibling process');
        self::assertFileExists($final, 'the sweep never touches the final file, however old');
        self::assertFileExists($lookalike, 'a user *.tmp.* file this client did not mint is not its custody');
        self::assertFileExists($upperHex, 'only the exact mint shape (.tmp. + lowercase hex run) is owned');
    }

    public function testTheStartupSweepDefaultsToTheConfiguredRootAndOneHour(): void
    {
        self::assertSame(3_600, DownloadService::STALE_TMP_MAX_AGE_SECONDS);

        // PHLIX_DOWNLOAD_DIR already points at the scratch dir (setUp).
        $this->makeScratchDir();
        $stale = $this->scratchDir . '/phlix_m1.mp4.tmp.deadbeefdeadbeef';
        self::assertNotFalse(file_put_contents($stale, 'DATA'));
        touch($stale, time() - DownloadService::STALE_TMP_MAX_AGE_SECONDS - 60);

        self::assertSame(
            1,
            DownloadService::sweepInterruptedTemporaries(),
            'no-argument sweep resolves the same download directory the service itself uses',
        );

        self::assertSame(
            0,
            DownloadService::sweepInterruptedTemporaries($this->scratchDir . '-absent'),
            'a download dir that was never created is a no-op, not an error',
        );
    }

    public function testTheBootPathSweepsTheDownloadDirectory(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/App.php');
        self::assertIsString($source);
        self::assertStringContainsString('use Phlix\Console\Download\DownloadService;', $source);
        self::assertStringContainsString(
            'DownloadService::sweepInterruptedTemporaries();',
            $source,
            'App::boot() must sweep crash fragments on every launch [phlix-console-playback-025]',
        );
    }
}

/**
 * Loop double whose timer arming throws — the [console-playback-010] arm the
 * download body runs LAST, after the tmp file has been minted. Every other
 * LoopInterface member is the same out-of-scope LogicException FakeClockLoop
 * uses; only addTimer() carries the fault this test plants.
 */
final class ThrowingTimerLoop implements LoopInterface
{
    public function addTimer($interval, $callback): TimerInterface
    {
        throw new \RuntimeException('event loop cannot arm a timer');
    }

    public function addPeriodicTimer($interval, $callback): TimerInterface
    {
        throw new \LogicException('ThrowingTimerLoop: periodic timers are outside unit-test scope.');
    }

    public function cancelTimer(TimerInterface $timer): void
    {
        // Never reached: arming threw. Kept as a no-op so the funnel's release
        // leg cannot fault on a timer it never got back.
    }

    public function futureTick($listener)
    {
        throw new \LogicException('ThrowingTimerLoop: tick queueing is outside unit-test scope.');
    }

    public function addReadStream($stream, $listener)
    {
        throw new \LogicException('ThrowingTimerLoop: stream scheduling is outside unit-test scope.');
    }

    public function addWriteStream($stream, $listener)
    {
        throw new \LogicException('ThrowingTimerLoop: stream scheduling is outside unit-test scope.');
    }

    public function removeReadStream($stream)
    {
        throw new \LogicException('ThrowingTimerLoop: stream scheduling is outside unit-test scope.');
    }

    public function removeWriteStream($stream)
    {
        throw new \LogicException('ThrowingTimerLoop: stream scheduling is outside unit-test scope.');
    }

    public function addSignal($signal, $listener)
    {
        throw new \LogicException('ThrowingTimerLoop: signal handling is outside unit-test scope.');
    }

    public function removeSignal($signal, $listener)
    {
        throw new \LogicException('ThrowingTimerLoop: signal handling is outside unit-test scope.');
    }

    public function run()
    {
        throw new \LogicException('ThrowingTimerLoop: the test drives nothing; run() must not be reached.');
    }

    public function stop()
    {
        throw new \LogicException('ThrowingTimerLoop: the test drives nothing; stop() must not be reached.');
    }
}

/**
 * In-memory userspace stream wrapper standing in for a filesystem that fills
 * up: writes fail outright ({@see $writeReturnsFalse}) or stop short once
 * {@see $byteBudget} bytes have landed — the two shapes fwrite() reports for a
 * full disk. Supports exactly the calls DownloadService makes on its root.
 */
final class DiskFullStreamWrapper
{
    public const SCHEME = 'phlixdiskfull';

    /** @var array<string, string> Live files: path => contents. */
    public static array $files = [];

    public static bool $writeReturnsFalse = false;

    /** Make fopen() of any path through the wrapper fail (unwritable root). */
    public static bool $openFails = false;

    /** Windows EEXIST semantics: rename() onto an existing destination fails. */
    public static bool $renameFailsOnExisting = false;

    public static ?int $byteBudget = null;

    public static int $bytesWritten = 0;

    /** @var resource|null */
    public $context;

    private string $path = '';

    public static function reset(): void
    {
        self::$files = [];
        self::$writeReturnsFalse = false;
        self::$openFails = false;
        self::$renameFailsOnExisting = false;
        self::$byteBudget = null;
        self::$bytesWritten = 0;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool // phpcs:ignore
    {
        if (self::$openFails) {
            return false;
        }
        $this->path = $path;
        self::$files[$path] = '';

        return true;
    }

    public function stream_write(string $data): int|false // phpcs:ignore
    {
        if (self::$writeReturnsFalse) {
            return false;
        }
        $room = self::$byteBudget === null ? strlen($data) : max(0, self::$byteBudget - self::$bytesWritten);
        $n = min(strlen($data), $room);
        if (isset(self::$files[$this->path])) {
            self::$files[$this->path] .= substr($data, 0, $n);
        }
        self::$bytesWritten += $n;

        return $n;
    }

    public function stream_close(): void // phpcs:ignore
    {
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool // phpcs:ignore
    {
        return true;
    }

    public function unlink(string $path): bool
    {
        unset(self::$files[$path]);

        return true;
    }

    public function rename(string $from, string $to): bool
    {
        if (!isset(self::$files[$from])) {
            return false;
        }
        if (self::$renameFailsOnExisting && isset(self::$files[$to])) {
            return false; // Windows EEXIST: a destination that exists blocks the move.
        }
        self::$files[$to] = self::$files[$from];
        unset(self::$files[$from]);

        return true;
    }

    /** @return array<string, int>|false */
    public function url_stat(string $path, int $flags): array|false // phpcs:ignore
    {
        if ($path === self::SCHEME . '://dl') {
            return ['mode' => 0o040700];
        }
        if (isset(self::$files[$path])) {
            return ['mode' => 0o100600, 'size' => strlen(self::$files[$path])];
        }

        return false;
    }
}
