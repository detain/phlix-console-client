<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Download;

use Phlix\Console\Download\DownloadException;
use Phlix\Console\Download\DownloadResult;
use Phlix\Console\Download\DownloadService;
use Phlix\Console\Tests\Api\FakeClockLoop;
use PHPUnit\Framework\TestCase;
use React\Http\Browser;
use React\Stream\ThroughStream;

use function React\Promise\resolve;

/**
 * Per-hop media authority [review CON-4]: a redirect Location is re-checked
 * with ServerAuthority::trusted() before it is requested.
 *
 * Also the transfer-path arms [phlix-console-playback-052, -053, -054, -066]:
 * a refused response body is closed rather than left to GC, a 3xx with no
 * Location is a failure instead of a final response, the chunk loop refreshes
 * one deadline instead of churning timers, and the filename docblock claims
 * only what the code reads.
 */
final class DownloadServiceRedirectTest extends TestCase
{
    /** @var string|false */
    private $previousEnv = false;

    private string $downloadRoot;

    protected function setUp(): void
    {
        $this->previousEnv = getenv('PHLIX_DOWNLOAD_DIR');
        $this->downloadRoot = '/tmp/opencode/phlix-exec-1124/scratch/S-playback-39/dl-' . getmypid();
        if (!is_dir($this->downloadRoot)) {
            self::assertTrue(mkdir($this->downloadRoot, 0o700, true));
        }
        putenv('PHLIX_DOWNLOAD_DIR=' . $this->downloadRoot);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->downloadRoot)) {
            foreach (scandir($this->downloadRoot) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    @unlink($this->downloadRoot . '/' . $entry);
                }
            }
            @rmdir($this->downloadRoot);
        }
        if ($this->previousEnv === false) {
            putenv('PHLIX_DOWNLOAD_DIR');
        } else {
            putenv('PHLIX_DOWNLOAD_DIR=' . $this->previousEnv);
        }
    }

    /** @return list<string> Everything the download root holds. */
    private function downloadRootFiles(): array
    {
        return glob($this->downloadRoot . '/*') ?: [];
    }

    private function redirect(string $location): object
    {
        return new class ($location) {
            public function __construct(private readonly string $location)
            {
            }

            public function getStatusCode(): int
            {
                return 302;
            }

            public function getHeaderLine(string $name): string
            {
                return $name === 'Location' ? $this->location : '';
            }

            public function getBody(): object
            {
                return new class () {
                    public function close(): void
                    {
                    }
                };
            }
        };
    }

    /**
     * Response stub over an arbitrary body double: the service only ever asks
     * for getStatusCode/getHeaderLine/getBody.
     */
    private function response(int $status, array $headers, object $body): object
    {
        return new class ($status, $headers, $body) {
            /** @param array<string, string> $headers */
            public function __construct(
                private readonly int $status,
                private readonly array $headers,
                private readonly object $body,
            ) {
            }

            public function getStatusCode(): int
            {
                return $this->status;
            }

            public function getHeaderLine(string $name): string
            {
                return $this->headers[$name] ?? '';
            }

            public function getBody(): object
            {
                return $this->body;
            }
        };
    }

    /** @return array{0: \ArrayObject<int, DownloadResult>, 1: \ArrayObject<int, \Throwable>} */
    private function start(DownloadService $service, string $url): array
    {
        $resolved = new \ArrayObject();
        $rejected = new \ArrayObject();
        $service->download($url, 'm1')->then(
            static function (DownloadResult $r) use ($resolved): void {
                $resolved->append($r);
            },
            static function (\Throwable $e) use ($rejected): void {
                $rejected->append($e);
            },
        );

        return [$resolved, $rejected];
    }

    private function serviceFor(object $response): DownloadService
    {
        // PHPUnit-generated: Browser is phpdoc-@final (see the hardening suite).
        $browser = $this->createMock(Browser::class);
        $browser->method('requestStreaming')->willReturn(resolve($response));

        return new DownloadService(browser: $browser, loop: new FakeClockLoop());
    }

    public function testHopToAForeignHostIsRefusedAndNeverRequested(): void
    {
        $requested = [];
        $browser = $this->createMock(Browser::class);
        $browser->method('requestStreaming')->willReturnCallback(
            function (string $method, string $url) use (&$requested) {
                $requested[] = $url;

                return resolve($this->redirect('https://evil.tld/payload.mp4'));
            },
        );
        $service = new DownloadService(browser: $browser, serverBase: 'https://phlix.example.com');

        $error = null;
        $service->download('https://cdn.phlix.example.com/f.mp4', 'm1')
            ->then(null, static function (\Throwable $e) use (&$error): void {
                $error = $e;
            });

        self::assertSame(['https://cdn.phlix.example.com/f.mp4'], $requested);
        self::assertInstanceOf(DownloadException::class, $error);
        self::assertStringContainsString('redirected outside', $error->getMessage());
    }

    public function testSecondHopIsAlsoRechecked(): void
    {
        $requested = [];
        $browser = $this->createMock(Browser::class);
        $browser->method('requestStreaming')->willReturnCallback(
            function (string $method, string $url) use (&$requested) {
                $requested[] = $url;

                return resolve($this->redirect(
                    count($requested) === 1 ? 'https://phlix.example.com/b' : 'https://evil.tld/c',
                ));
            },
        );
        $service = new DownloadService(browser: $browser, serverBase: 'https://phlix.example.com');

        $error = null;
        $service->download('https://phlix.example.com/a', 'm1')
            ->then(null, static function (\Throwable $e) use (&$error): void {
                $error = $e;
            });

        self::assertSame(['https://phlix.example.com/a', 'https://phlix.example.com/b'], $requested);
        self::assertInstanceOf(DownloadException::class, $error);
    }

    /**
     * [phlix-console-playback-053] A 302 lacking Location used to pass as the
     * final response, streaming the stub HTML page into the download file.
     * It is a failure now, and the body is closed rather than left readable.
     */
    public function testAThreeOhTwoWithoutLocationFailsAndWritesNothing(): void
    {
        $body = new ThroughStream();
        $service = $this->serviceFor($this->response(302, ['Content-Type' => 'text/html'], $body));

        [$resolved, $rejected] = $this->start($service, 'https://cdn.example/stub.html');

        self::assertCount(0, $resolved, 'a redirect with nowhere to go never resolves');
        self::assertCount(1, $rejected);
        self::assertInstanceOf(DownloadException::class, $rejected[0]);
        self::assertStringContainsString('without a location', $rejected[0]->getMessage());
        self::assertFalse($body->isReadable(), 'the refused redirect body is closed');
        self::assertSame([], $this->downloadRootFiles(), 'no HTML body reached the download directory');
    }

    /**
     * [phlix-console-playback-052] The cannot-be-streamed rejection is the one
     * early-exit arm that did not close its body; every refused response
     * releases the stream, the recording body double proves the call.
     */
    public function testANonStreamableResponseBodyIsClosedWhenRefused(): void
    {
        $body = new class () {
            public bool $closed = false;

            public function close(): void
            {
                $this->closed = true;
            }
        };
        $service = $this->serviceFor($this->response(200, [], $body));

        [$resolved, $rejected] = $this->start($service, 'https://cdn.example/f.mp4');

        self::assertCount(0, $resolved);
        self::assertCount(1, $rejected);
        self::assertStringContainsString('cannot be streamed', $rejected[0]->getMessage());
        self::assertTrue($body->closed, 'the refused body is closed, not left to GC');
        self::assertSame([], $this->downloadRootFiles(), 'the refusal opens no file');
    }

    /**
     * [phlix-console-playback-066] The chunk loop must not churn the loop:
     * one timer armed for the whole transfer, refreshed by a deadline scalar.
     * The fake loop's operation census (every add / cancel is recorded) is
     * the counter; pre-fix, eight chunks meant eight cancel+add pairs.
     */
    public function testStreamingChunksRefreshTheDeadlineWithoutTimerChurn(): void
    {
        $loop = new FakeClockLoop();
        $body = new ThroughStream();
        // PHPUnit-generated: Browser is phpdoc-@final (see the hardening suite).
        $browser = $this->createMock(Browser::class);
        $browser->method('requestStreaming')->willReturn(resolve(
            $this->response(200, ['Content-Type' => 'video/mp4'], $body),
        ));
        $service = new DownloadService(browser: $browser, loop: $loop);

        [$resolved, $rejected] = $this->start($service, 'https://cdn.example/media/m1/show.mp4');

        self::assertSame([DownloadService::STREAM_IDLE_TIMEOUT_SECONDS], $loop->oneShotDelays, 'one window opens');
        for ($chunk = 0; $chunk < 8; $chunk++) {
            $body->write('payload');
        }
        self::assertSame(
            [DownloadService::STREAM_IDLE_TIMEOUT_SECONDS],
            $loop->oneShotDelays,
            'eight chunks armed no extra timer',
        );
        self::assertSame([], $loop->cancelledDelays, 'eight chunks cancelled no timer');
        self::assertSame(1, $loop->pendingOneShotCount(), 'the single armed window still stands');

        $body->end();

        self::assertCount(0, $rejected, 'a deadline-refreshed transfer still succeeds');
        self::assertCount(1, $resolved);
        self::assertSame(
            [DownloadService::STREAM_IDLE_TIMEOUT_SECONDS],
            $loop->cancelledDelays,
            'completion disarms the one window that was ever armed',
        );
        self::assertSame(
            str_repeat('payload', 8),
            file_get_contents($this->downloadRoot . '/show.mp4'),
        );
    }

    /**
     * [phlix-console-playback-054] extractFilename runs before any request:
     * no response header — Content-Disposition included — exists to read,
     * so no prose in the service may claim one. Source-level absence is the
     * pin (boot-path-sweep precedent in the fail-closed suite).
     */
    public function testTheFilenameExtractorClaimsNoResponseHeaderSource(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Download/DownloadService.php');
        self::assertIsString($source);
        self::assertStringNotContainsString(
            'Content-Disposition',
            $source,
            'nothing reads the header, so nothing may advertise it',
        );
    }
}
