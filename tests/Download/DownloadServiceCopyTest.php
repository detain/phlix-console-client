<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Download;

use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\NetworkError;
use Phlix\Console\Download\DownloadException;
use Phlix\Console\Download\DownloadService;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Tests\Api\FakeClockLoop;
use PHPUnit\Framework\TestCase;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use React\Stream\ThroughStream;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * The download service's refusal and failure copy is written for a human
 * [console-playback-023 / console-playback-024].
 *
 * Two laws, both pinned here against the real service and the real catalogs:
 *
 *  - a size reaches the row through the house byte formatter, so a GiB-class
 *    refusal reads "3.0 GiB" and never a raw ten-digit integer;
 *  - a transport Throwable reaches the row through
 *    {@see \Phlix\Console\I18n\ExceptionSentences::composed()}, so raw cURL /
 *    socket prose goes to the log and the user keeps the localized sentence
 *    (plus at most sanitized wire prose for a server-authored `ApiError`).
 *
 * Mutation teeth: passing `$this->maxBytes` / `$totalBytes` / `$receivedBytes`
 * raw into the interpolation reddens the size pins; interpolating
 * `$error->getMessage()` again reddens the transport pins.
 */
final class DownloadServiceCopyTest extends TestCase
{
    /** Signed URL every case downloads (no serverBase: authority gate off). */
    private const URL = 'https://srv.example/media/m1/show.mp4';

    private string $scratchDir;

    /** @var string|false */
    private $previousEnv = false;

    protected function setUp(): void
    {
        $this->scratchDir = sys_get_temp_dir() . '/phlix-console-dl-copy-' . getmypid();
        $this->previousEnv = getenv('PHLIX_DOWNLOAD_DIR');
        putenv('PHLIX_DOWNLOAD_DIR=' . $this->scratchDir);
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

    private function stubBrowser(PromiseInterface $promise): Browser
    {
        $browser = $this->createMock(Browser::class);
        $browser->method('requestStreaming')->willReturn($promise);

        return $browser;
    }

    /**
     * Duck-typed streaming response, as in the fail-closed suite.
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
     * Run a download to its single rejection and return the message.
     *
     * @param array<string, string> $headers
     */
    private function rejectionMessage(array $headers, int $maxBytes, ?ThroughStream $body = null): string
    {
        $body ??= new ThroughStream();
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($this->response($headers, $body))),
            maxBytes: $maxBytes,
            loop: new FakeClockLoop(),
        );

        $message = null;
        $service->download(self::URL, 'm1')->then(null, static function (\Throwable $e) use (&$message): void {
            $message = $e->getMessage();
        });

        self::assertIsString($message, 'the refusal must settle rejected');

        return $message;
    }

    // ---------------------------------------------------------------- sizes

    public function testAGiBClassDeclarationIsRefusedWithFormattedSizes(): void
    {
        // 3 GiB declared against a 2 GiB ceiling: the row must read the two
        // sizes as sizes, not as 3221225472 / 2147483648.
        $message = $this->rejectionMessage(
            ['Content-Length' => '3221225472', 'Content-Type' => 'video/mp4'],
            2147483648,
        );

        self::assertStringContainsString('3.0 GiB', $message, 'the declared size is formatted');
        self::assertStringContainsString('2.0 GiB', $message, 'the limit is formatted');
        self::assertStringNotContainsString('3221225472', $message, 'no raw byte integer leaks into the row');
        self::assertStringNotContainsString('2147483648', $message, 'no raw limit integer leaks into the row');
    }

    public function testAGiBClassDeclaredTotalIsIncompleteWithFormattedSizes(): void
    {
        // A body that dies short of a GiB-class declaration: the received count
        // and the total both go through the formatter.
        $body = new ThroughStream();
        $message = '';
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($this->response(
                ['Content-Length' => '3221225472', 'Content-Type' => 'video/mp4'],
                $body,
            ))),
            loop: new FakeClockLoop(),
        );
        $service->download(self::URL, 'm1')->then(null, static function (\Throwable $e) use (&$message): void {
            $message = $e->getMessage();
        });

        $body->write('hello');
        $body->end();

        self::assertStringContainsString('5 B', $message, 'the small received count stays in its own unit');
        self::assertStringContainsString('3.0 GiB', $message, 'the declared total is formatted');
        self::assertStringNotContainsString('3221225472', $message, 'no raw byte integer leaks into the row');
    }

    public function testAStreamedBreachNamesItsLimitAsASize(): void
    {
        // The streamed guard reports the ceiling through the same formatter:
        // a 2000-byte cap reads "2.0 KiB", never "2000 byte limit".
        $body = new ThroughStream();
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($this->response(['Content-Type' => 'video/mp4'], $body))),
            maxBytes: 2000,
            loop: new FakeClockLoop(),
        );
        $rejected = null;
        $service->download(self::URL, 'm1')->then(null, static function (\Throwable $e) use (&$rejected): void {
            $rejected = $e->getMessage();
        });

        $body->write(str_repeat('x', 1500));
        self::assertNull($rejected, 'below the ceiling the download still lives');
        $body->write(str_repeat('x', 600));

        self::assertIsString($rejected);
        self::assertStringContainsString('2.0 KiB', $rejected, 'the breach limit is formatted');
        self::assertStringNotContainsString('2000', $rejected, 'no raw limit integer leaks into the row');
    }

    // ------------------------------------------------------------ transport

    public function testAStreamErrorHidesRawTransportProseBehindTheLocalizedContext(): void
    {
        $body = new ThroughStream();
        [$rejected, $message] = $this->streamErrorRejection(new \RuntimeException(
            'Connection to tcp://127.0.0.1:9 failed: Connection refused (ECONNREFUSED)',
        ), $body);

        self::assertNotNull($rejected, 'the error leg settles the download');
        self::assertStringContainsString('Download stream error', $message, 'the localized context stands');
        foreach (['ECONNREFUSED', 'Connection refused', 'tcp://'] as $internal) {
            self::assertStringNotContainsString($internal, $message, "raw transport prose '{$internal}' reached the row");
        }
    }

    public function testAStreamErrorKeepsSanitizedWireProseBesideTheContext(): void
    {
        $body = new ThroughStream();
        [, $message] = $this->streamErrorRejection(new ApiError('Media is not downloadable right now', 503), $body);

        self::assertStringContainsString('Download stream error', $message);
        self::assertStringContainsString('Media is not downloadable right now', $message, 'server prose is wire truth');
    }

    public function testARequestFailureWithATransportErrorGetsTheCuratedNetworkSentence(): void
    {
        $service = new DownloadService(
            browser: $this->stubBrowser(reject(new NetworkError(
                'Network request failed',
                0,
                null,
                new \RuntimeException('Connection to tcp://127.0.0.1:9 failed: Connection refused (ECONNREFUSED)'),
            ))),
            loop: new FakeClockLoop(),
        );

        $rejected = null;
        $service->download(self::URL, 'm1')->then(null, static function (\Throwable $e) use (&$rejected): void {
            $rejected = $e;
        });

        self::assertInstanceOf(DownloadException::class, $rejected);
        self::assertSame(
            Lang::t('errors.network'),
            $rejected->getMessage(),
            'the transport family renders the curated sentence, not the context plus raw prose',
        );
        self::assertStringNotContainsString('ECONNREFUSED', $rejected->getMessage());
        self::assertNotNull($rejected->getPrevious(), 'the transport chain still rides to the log');
    }

    /**
     * Drive one stream 'error' emission and report the settled message.
     *
     * @return array{0: ?\Throwable, 1: string}
     */
    private function streamErrorRejection(\Throwable $error, ThroughStream $body): array
    {
        $service = new DownloadService(
            browser: $this->stubBrowser(resolve($this->response(['Content-Type' => 'video/mp4'], $body))),
            loop: new FakeClockLoop(),
        );

        $rejected = null;
        $service->download(self::URL, 'm1')->then(null, static function (\Throwable $e) use (&$rejected): void {
            $rejected = $e;
        });

        $body->write('hel');
        $body->emit('error', [$error]);

        return [$rejected, $rejected instanceof \Throwable ? $rejected->getMessage() : ''];
    }
}
