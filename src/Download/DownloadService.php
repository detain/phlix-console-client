<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Download;

use Phlix\Console\Api\BrowserTransport;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\Api\ServerAuthority;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Ui\Bytes;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use React\Promise\Deferred;
use React\Socket\Connector;
use React\Stream\ReadableStreamInterface;
use Psr\Http\Message\StreamInterface;

use function React\Promise\reject;

/**
 * Service for downloading media files from signed URLs.
 *
 * Honours the PHLIX_DOWNLOAD_DIR environment variable, defaulting to ~/Downloads.
 * Fails closed [CON-9]: a failed or short write, a body that ends off its
 * declared Content-Length, a stream that errors, closes early or stalls past
 * the idle timeout all reject the download and unlink the partial file — only
 * a complete, fully written body is renamed into place. A synchronous throw
 * out of the response handler is a failure leg too [console-playback-010]:
 * the handler runs inside a try/catch that routes to the same funnel, so the
 * caller's promise always settles and no '.tmp.<hex>' survives the throw.
 *
 * Publishes never clobber [phlix-console-playback-024]: the destination is
 * reserved as the first free version of the name (an already-downloaded file
 * survives; Windows rename()-onto-existing never fires), and a body that was
 * interrupted before its rename can be reclaimed at the next boot by
 * {@see sweepInterruptedTemporaries()} [phlix-console-playback-025].
 *
 * The promise {@see download()} returns is a cancel handle
 * [console-playback-009]: cancel() while the transfer is in flight rejects it
 * through the same fail-closed funnel every transport failure uses — the
 * response stream is destroyed and the '.tmp.<hex>' unlinked — and is inert
 * once the download has settled. The App's exit path cancels everything still
 * in flight through {@see cancelInFlightDownloads()} before teardown, so a
 * quit mid-transfer never dies with the fragment open.
 */
final class DownloadService
{
    /** Environment variable name for the download directory. */
    public const ENV_DOWNLOAD_DIR = 'PHLIX_DOWNLOAD_DIR';

    /** Default download directory name when env var is not set. */
    private const DEFAULT_DOWNLOAD_DIR = 'Downloads';

    /**
     * Hard ceiling on a single download [review console__secaudit m5,
     * M-CONSOLE-54]. Without it a hostile (or merely broken) server can stream
     * unbounded bytes into the user's home directory. 64 GiB is far above any
     * realistic Phlix asset — the limit only ever fires on something that has
     * no business being that large — while still bounding the damage a
     * misbehaving response can do. Callers with a different budget pass
     * {@see $maxBytes}.
     */
    public const MAX_DOWNLOAD_BYTES = 68_719_476_736; // 64 GiB

    /** @var Browser */
    private readonly Browser $browser;

    /** @var string */
    private readonly string $downloadDir;

    /** Per-download byte ceiling enforced on the declared and streamed size. */
    private readonly int $maxBytes;

    /**
     * Seconds a streaming body may stay silent before the download is failed
     * [CON-9]. The Browser's own timeout only covers the response headers; a
     * server that stalls mid-body would otherwise hold the download open
     * forever. Callers with a different budget pass {@see $idleTimeout}.
     */
    public const STREAM_IDLE_TIMEOUT_SECONDS = 60.0;

    /** Inactivity budget for the streaming body, in seconds. */
    private readonly float $idleTimeout;

    /** Loop the idle timer arms on; null = the global {@see Loop::get()} (resolved lazily). */
    private readonly ?LoopInterface $loop;

    /**
     * Monotonic-ish wall clock (seconds) the idle deadline is measured with.
     * Tests freeze time through this seam; production reads microtime.
     */
    private readonly \Closure $now;

    /**
     * The mode the service gives the download directory WHEN IT CREATES IT, and
     * the mode every file it downloads gets. 0700/0600 keeps the user's media —
     * and the signed-URL filenames that ship alongside — private to the account
     * instead of world-readable [review console__secaudit m5, M-CONSOLE-54].
     * A directory that already exists (e.g. the desktop ~/Downloads) belongs to
     * the user and is deliberately NOT re-chmodded; the files this client writes
     * still land 0600.
     *
     * NTFS caveat [phlix-console-playback-074]: the 0700/0600 privacy is a
     * POSIX permission law, not a cross-platform guarantee. On NTFS mounts
     * PHP chmod is advisory — it maps only the read-only bit and cannot
     * express owner-only access — so on Windows the real privacy comes from
     * the filesystem ACLs of the chosen directory: a per-account profile dir
     * (the ~/Downloads default, %USERPROFILE%-rooted) is private by its
     * inherited ACLs, a shared or FAT-formatted volume is not. Users who
     * point PHLIX_DOWNLOAD_DIR at such a volume should expect the media —
     * including the signed-URL filenames written beside it — to be readable
     * by everyone who can read that volume.
     */
    private const PRIVATE_DIR_MODE = 0o700;
    private const PRIVATE_FILE_MODE = 0o600;

    /**
     * The filename shape this client will write: word chars, dots, spaces,
     * parentheses, square brackets and hyphens, at most 120 bytes, and never a
     * leading dot (dotfiles hide themselves from the user's own file picker).
     * Anything else — path separators, traversal fragments, control bytes,
     * absurd lengths — falls back to the media-id name.
     *
     * The review's literal `/^[\w. ()\[-]{1,120}$/` shipped broken: the
     * unescaped `]` terminated the class early (measured: it matches only one
     * class character plus a run of hyphens). Both brackets are escaped here —
     * the intent the review spelled out in prose.
     */
    private const FILENAME_PATTERN = '/^[\w. ()\[\]-]{1,120}$/';

    /**
     * Windows reserved device names [phlix-console-playback-072]. CON, PRN,
     * AUX, NUL, CLOCK$ and the COM/LPT ports (any single-digit suffix) name
     * the Win32 device namespace whatever extension follows — 'CON.mkv' is
     * 'CON' to CreateFile — so such a "file" cannot be written plainly: the
     * fopen either fails or talks to a device. The stem of a server-supplied
     * name (everything before the first dot, case-insensitive) that matches
     * forfeits it to the media-id fallback. COM10/LPT10 are outside the
     * documented set and survive, as does any longer lookalike ('CONNECT').
     */
    private const RESERVED_DEVICE_NAME_PATTERN = '/^(CON|PRN|AUX|NUL|CLOCK\$|COM[0-9]|LPT[0-9])$/i';

    /** Redirect hops followed before the download is refused. */
    private const MAX_REDIRECTS = 5;

    /** The media-id shape the fallback name trusts. */
    private const MEDIA_ID_PATTERN = '/^[\w-]{1,64}$/';

    /**
     * How many versioned names ('stem (1).ext' … 'stem (N).ext') the
     * no-clobber publish will try before refusing [phlix-console-playback-024].
     */
    public const MAX_NAME_VERSIONS = 100;

    /**
     * Age floor for the boot sweep [phlix-console-playback-025]: a crash
     * fragment only becomes reclaimable once no realistic live download could
     * still own it. One hour sits far past the idle-stall ceiling.
     */
    public const STALE_TMP_MAX_AGE_SECONDS = 3_600;

    /**
     * The exact mint shape of an interrupted temp file —
     * `<anything>.tmp.` plus 16 lowercase hex chars. The sweep claims only
     * what this client could have written: a user's 'notes.tmp.pdf', a final
     * media file, or a foreign uppercase-hex lookalike stays untouched.
     */
    private const TMP_FRAGMENT_PATTERN = '/^.+\.tmp\.[0-9a-f]{16}$/';

    /**
     * Host authority for media URLs this service may fetch [M-CONSOLE-55];
     * null = unconstrained (construction without a server base — tests and
     * any future non-server flows). The production wiring passes the server
     * base and every signed download URL is checked against it.
     */
    private readonly ?string $serverBase;

    /**
     * Live download handles [console-playback-009]: one entry per
     * {@see download()} whose promise has not settled, keyed by the object id
     * of the Deferred's source promise. Callers chain onto the promise and
     * discard it, so this registry is what survives to be cancelled at quit;
     * the settle observer removes the entry, keeping the map bounded by the
     * downloads actually in flight.
     *
     * @var array<int, PromiseInterface<DownloadResult>>
     */
    private static array $inFlight = [];

    /**
     * @param Browser|null    $browser     injected HTTP client (tests)
     * @param string|null     $serverBase  host authority media URLs may come from
     * @param int             $maxBytes    per-download ceiling, see {@see MAX_DOWNLOAD_BYTES}
     * @param LoopInterface|null $loop     loop for the stream idle timer (tests); null = global loop
     * @param float           $idleTimeout body inactivity budget, see {@see STREAM_IDLE_TIMEOUT_SECONDS}
     * @param \Closure|null   $now         clock returning seconds (tests); null = microtime(true)
     */
    public function __construct(
        ?Browser $browser = null,
        ?string $serverBase = null,
        int $maxBytes = self::MAX_DOWNLOAD_BYTES,
        ?LoopInterface $loop = null,
        float $idleTimeout = self::STREAM_IDLE_TIMEOUT_SECONDS,
        ?\Closure $now = null,
    ) {
        // Redirects are followed by hand (see fetch()) so every hop re-runs the
        // media-authority law [CON-4]; an injected Browser is the test seam.
        // [finding phlix-console-playback-012] The default Browser carries the
        // SAME pinned TLS context as BrowserTransport (explicit verification +
        // the PHLIX_TLS_CA_BUNDLE anchor) — a bare Browser left downloads on
        // PHP's implicit defaults and outside the estate's CA-pin door.
        $this->browser = $browser
            ?? (new Browser(new Connector(['tls' => BrowserTransport::pinnedTlsContext()])))
                ->withFollowRedirects(false);
        $this->downloadDir = self::resolveDownloadDir();
        $this->serverBase = $serverBase;
        $this->maxBytes = max(1, $maxBytes);
        $this->loop = $loop;
        $this->idleTimeout = $idleTimeout > 0 ? $idleTimeout : self::STREAM_IDLE_TIMEOUT_SECONDS;
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    /**
     * Streaming GET that follows redirects per hop [review CON-4]: every
     * Location is resolved and re-checked with {@see ServerAuthority::trusted()}
     * before it is requested, so an authorised host cannot bounce the client to
     * an arbitrary one. No Authorization header is ever sent (signed URLs).
     *
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    private function fetch(string $url, int $hop): PromiseInterface
    {
        return $this->browser->requestStreaming('GET', $url)->then(
            function ($response) use ($url, $hop) {
                $status = $response->getStatusCode();
                if ($status < 300 || $status >= 400) {
                    return $response;
                }
                $location = $response->getHeaderLine('Location');
                if ($location === '') {
                    // A redirect with nowhere to redirect is not a final
                    // response [phlix-console-playback-053]: passing it on
                    // would stream the stub HTML page into the download file.
                    $response->getBody()->close();
                    throw new DownloadException(
                        Lang::t('download.redirect_no_location'),
                        0,
                    );
                }
                $response->getBody()->close();
                $next = BrowserTransport::resolveLocation($url, $location);
                $untrusted = $next === null
                    || ($this->serverBase !== null && !ServerAuthority::trusted($this->serverBase, $next));
                if ($next === null || $untrusted) {
                    throw new DownloadException(
                        Lang::t('download.redirect_untrusted'),
                        0,
                    );
                }
                if ($hop >= self::MAX_REDIRECTS) {
                    throw new DownloadException(Lang::t('download.too_many_redirects'), 0);
                }

                return $this->fetch($next, $hop + 1);
            },
        );
    }

    /**
     * Get the configured download directory.
     */
    public function downloadDir(): string
    {
        return $this->downloadDir;
    }

    /**
     * Download a file from a signed URL.
     *
     * @param string $signedUrl The signed download URL
     * @param string $mediaId The media item ID (used for filename if not provided)
     * @param callable|null $onProgress Optional live observer, invoked after every
     *        successful write with (receivedBytes, declaredTotalBytes-or-null)
     *        [step S-console-once-16]. An observer that throws is ignored: the
     *        transfer's outcome never depends on a UI callback. Unwatched runs
     *        keep their fire-and-forget durability [step S-playback-37].
     * @return PromiseInterface<DownloadResult> Resolves with download result on
     *        success. The promise doubles as a cancel handle
     *        [console-playback-009]: cancel() mid-flight rejects through the
     *        fail-closed funnel (stream destroyed, '.tmp.<hex>' unlinked);
     *        after settlement it is inert.
     */
    /**
     * @return PromiseInterface<DownloadResult>
     */
    public function download(
        string $signedUrl,
        string $mediaId,
        ?callable $onProgress = null,
    ): PromiseInterface {
        // Media-authority gate [review console__secaudit m4, M-CONSOLE-55]:
        // a signed URL from a compromised server must not turn this client
        // into a fetcher for an arbitrary host. Checked before any filesystem
        // work so a refused URL never touches disk.
        if ($this->serverBase !== null && !ServerAuthority::trusted($this->serverBase, $signedUrl)) {
            /** @var PromiseInterface<DownloadResult> */
            return reject(new DownloadException(
                Lang::t('download.signed_url_untrusted'),
                0,
            ));
        }

        // Ensure download directory exists — created PRIVATE (0700, chmod
        // defeats the process umask so the mode is the declared one; advisory
        // on NTFS — see the PRIVATE modes note [phlix-console-playback-074]).
        if (!is_dir($this->downloadDir)) {
            $created = @mkdir($this->downloadDir, self::PRIVATE_DIR_MODE, true);
            if (!$created && !is_dir($this->downloadDir)) {
                /** @var PromiseInterface<DownloadResult> */
                return reject(new DownloadException(
                    Lang::t('download.dir_create_failed', ['dir' => $this->downloadDir]),
                    0,
                ));
            }
            if ($created) {
                @chmod($this->downloadDir, self::PRIVATE_DIR_MODE);
            }
        }

        // Extract filename from URL and determine final path. (No temp path is
        // minted here: the only temp file is named after the Content-Type
        // adjusted final path, below — a request that fails before headers
        // never touched disk, so there is nothing to clean up [CON-38].)
        $filename = $this->extractFilename($signedUrl, $mediaId);
        $filepath = $this->downloadDir . '/' . $filename;

        // Cancel custody [console-playback-009]: the Deferred's canceller
        // turns the returned promise into a handle. Once the response handler
        // below has armed the fail-closed funnel ($arm['fail']), a cancel()
        // drives the exact leg every transport failure drives — idle timer
        // off, file handle closed, '.tmp.<hex>' unlinked, caller rejected
        // once, body destroyed. A cancel before the response lands settles
        // the caller here and leaves $arm['settled'] as the marker that
        // blinds the late handler: the response is closed unread and no byte
        // ever touches disk.
        /** @var \ArrayObject<string, mixed> $arm */
        $arm = new \ArrayObject();
        /** @var Deferred<DownloadResult> $deferred */
        $deferred = new Deferred(static function (callable $resolve, callable $reject) use ($arm): void {
            $failFn = $arm['fail'] ?? null;
            if ($failFn instanceof \Closure) {
                $failFn(Lang::t('download.cancelled'));

                return;
            }
            $arm['settled'] = true;
            $reject(new DownloadException(Lang::t('download.cancelled'), 0));
        });

        // Use ReactPHP browser to make the streaming request
        $this->fetch($signedUrl, 0)
            ->then(
                function ($response) use ($filepath, $deferred, $onProgress, $arm): void {
                    if (isset($arm['settled'])) {
                        // Cancelled before this response landed
                        // [console-playback-009]: the caller was already
                        // rejected — destroy the stream, mint no temp file,
                        // write nothing.
                        $response->getBody()->close();

                        return;
                    }

                    // Derived-promise custody [console-playback-010]: the result
                    // of this then() is discarded on purpose — the caller holds
                    // the Deferred's promise — so a synchronous throw anywhere
                    // below used to land in an unobserved rejection: nothing
                    // settled, the caller hung forever, and the '.tmp.<hex>'
                    // this body had already minted was orphaned. The
                    // throw-capable sites are ordinary (getHeaderLine() on a
                    // malformed message, ensureExtension(), random_bytes() if
                    // the CSPRNG fails, Loop::get()/addTimer() if no loop can
                    // be built), so the settle state and the fail-closed funnel
                    // are declared BEFORE the body — a funnel defined mid-body
                    // cannot catch what throws above it — and the body runs
                    // inside a try/catch routing every escape through it, the
                    // TrickplayCache CON-S38 shape: settle rejected, never
                    // strand. Every resource the funnel releases is optional,
                    // because a throw can precede all of them.
                    $settled = false;
                    /** @var resource|false $handle */
                    $handle = false;
                    /** @var StreamInterface|ReadableStreamInterface|null $body */
                    $body = null;
                    /** @var LoopInterface|null $loop */
                    $loop = null;
                    /** @var TimerInterface|null $idleTimer */
                    $idleTimer = null;
                    /** @var string|null $finalTmpFilepath */
                    $finalTmpFilepath = null;

                    // Fail-closed settle [CON-9]: every failure leg — cap
                    // breach, failed or short write, size mismatch, stream
                    // error, dead stream, stall, and since
                    // [console-playback-010] a synchronous throw out of the
                    // body itself — funnels through here, so the download
                    // settles exactly once, the tmp file is always unlinked,
                    // and the body is closed so no further byte is pulled off
                    // the wire.
                    $fail = static function (
                        string $message,
                        ?\Throwable $previous = null,
                    ) use (
                        &$settled,
                        &$handle,
                        &$idleTimer,
                        &$loop,
                        &$body,
                        &$finalTmpFilepath,
                        $deferred,
                    ): void {
                        if ($settled) {
                            return;
                        }
                        $settled = true;
                        if ($idleTimer !== null && $loop !== null) {
                            $loop->cancelTimer($idleTimer);
                            $idleTimer = null;
                        }
                        if (is_resource($handle)) {
                            @fclose($handle);
                        }
                        if ($finalTmpFilepath !== null) {
                            @unlink($finalTmpFilepath);
                        }
                        // Rejected BEFORE the body is touched: even a throwing
                        // close() cannot re-strand the caller.
                        $deferred->reject(new DownloadException($message, 0, $previous));
                        if ($body !== null) {
                            $body->close();
                        }
                    };

                    // Arm the cancel handle [console-playback-009]: from this
                    // moment a cancel() on the caller's promise drives the
                    // funnel above — the same fail-closed leg a stalled or
                    // broken stream takes.
                    $arm['fail'] = $fail;

                    try {
                        // Get content length if available. A declared length is a
                        // promise the body must keep [CON-9]: $declared records
                        // whether one was made at all (0 is a valid declaration).
                        // is_numeric alone is not enough [console-playback-059]:
                        // it admits float spellings like '9.3e30' whose (int) cast
                        // wraps to garbage — a negative declared size then slips
                        // past the `> maxBytes` comparison below and the cap
                        // arithmetic runs inside out. Coerce::nint is the estate
                        // idiom: a numeric outside the int range never reaches the
                        // cast, and a number too large to fit an int is past any
                        // int ceiling by definition, so it is refused as an
                        // oversize declaration rather than trusted as a size.
                        $totalBytes = 0;
                        $declared = false;
                        $contentLength = $response->getHeaderLine('Content-Length');
                        if (is_numeric($contentLength)) {
                            $coercedLength = Coerce::nint($contentLength);
                            if ($coercedLength === null) {
                                // Out of int range: there is no int to format,
                                // so the raw declaration is quoted verbatim.
                                $deferred->reject(new DownloadException(
                                    Lang::t('download.declared_too_large', ['declared' => $contentLength, 'limit' => Bytes::human($this->maxBytes)]),
                                    0,
                                ));
                                // Stop the refused body streaming in behind the reject.
                                $response->getBody()->close();
                                return;
                            }
                            $totalBytes = $coercedLength;
                            $declared = true;
                        }

                        // Declared-size guard [review console__secaudit m5, M-CONSOLE-54]:
                        // a server that announces more than the ceiling is refused
                        // before it opens a single file — no head start on the disk.
                        // Sizes reach the user formatted, not as raw ints
                        // [console-playback-023].
                        if ($totalBytes > $this->maxBytes) {
                            $deferred->reject(new DownloadException(
                                Lang::t('download.declared_too_large', ['declared' => Bytes::human($totalBytes), 'limit' => Bytes::human($this->maxBytes)]),
                                0,
                            ));
                            // Stop the refused body streaming in behind the reject.
                            $response->getBody()->close();
                            return;
                        }

                        // Adjust filepath for content type if needed
                        $contentType = $response->getHeaderLine('Content-Type');
                        $finalFilepath = $this->ensureExtension($filepath, $contentType);
                        $finalTmpFilepath = $finalFilepath . '.tmp.' . bin2hex(random_bytes(8));

                        // The body from requestStreaming is a ReadableStreamInterface
                        $body = $response->getBody();

                        if (!method_exists($body, 'on')) {
                            // Not a React stream: refused before a file is opened.
                            $deferred->reject(new DownloadException(
                                Lang::t('download.not_streamable'),
                                0,
                            ));
                            // Stop the refused body behind the reject like every
                            // other early-exit arm [phlix-console-playback-052]:
                            // a PSR-7 body is a StreamInterface, and close() is
                            // part of that contract even when it is not React.
                            $body->close();
                            return;
                        }

                        // Past that gate the body IS a React readable stream —
                        // the duck-type check keeps working on doubles, this
                        // alias only gives the static analyser the interface
                        // the listener registrations below need.
                        /** @var ReadableStreamInterface $stream */
                        $stream = $body;

                        $handle = @fopen($finalTmpFilepath, 'wb');

                        if ($handle === false) {
                            $deferred->reject(new DownloadException(
                                Lang::t('download.tmp_open_failed', ['file' => $finalTmpFilepath]),
                                0,
                            ));
                            // Nowhere to write: stop pulling the body too.
                            $body->close();
                            return;
                        }

                        // Downloads are written private regardless of the process
                        // umask — 0600 (advisory on NTFS; see the PRIVATE modes
                        // note [phlix-console-playback-074]). (chmod-by-path, not
                        // fchmod: this estate's PHP build has no fchmod — measured
                        // function_exists false.)
                        @chmod($finalTmpFilepath, self::PRIVATE_FILE_MODE);

                        $maxBytes = $this->maxBytes;
                        $idleTimeout = $this->idleTimeout;
                        $loop = $this->loop ?? Loop::get();
                        $nowFn = $this->now;
                        $receivedBytes = 0;
                        $deadline = $nowFn() + $idleTimeout;

                        // Streaming (idle) timeout [CON-9, phlix-console-playback-066]:
                        // the Browser's own timeout stops at the response headers, so
                        // a server that goes silent mid-body would otherwise hold the
                        // Deferred open forever. One one-shot deadline tick is armed
                        // and simply rescheduled from its own callback; every chunk
                        // only refreshes $deadline — no per-chunk cancel+add churn.
                        $idleTick = static function () use (
                            &$idleTick,
                            &$idleTimer,
                            &$settled,
                            &$deadline,
                            $loop,
                            $idleTimeout,
                            $nowFn,
                            $fail,
                        ): void {
                            if ($settled) {
                                $idleTimer = null;
                                return;
                            }
                            // The deadline is the last moment new bytes may land;
                            // an early fire (activity refreshed it since arming)
                            // simply re-arms the remaining budget.
                            $remaining = $deadline - $nowFn();
                            if ($remaining <= 0.0) {
                                $idleTimer = null;
                                // {seconds} is countable: the row inflects via
                                // the house _one/_many scheme [S-playback-017,
                                // finding console-playback-057].
                                $fail(Lang::t(
                                    $idleTimeout === 1.0 ? 'download.stalled_one' : 'download.stalled_many',
                                    ['seconds' => $idleTimeout],
                                ));
                                return;
                            }
                            $idleTimer = $loop->addTimer($remaining, $idleTick);
                        };

                        $stream->on('data', static function ($chunk) use (
                            &$handle,
                            &$receivedBytes,
                            &$settled,
                            &$deadline,
                            $maxBytes,
                            $fail,
                            $nowFn,
                            $idleTimeout,
                            $onProgress,
                            $totalBytes,
                            $declared,
                        ): void {
                            if ($settled) {
                                return; // Already settled: discard.
                            }
                            $chunk = (string) $chunk;
                            $length = strlen($chunk);
                            // Streamed-size guard: checked BEFORE the write,
                            // so an absent or lying Content-Length cannot smuggle
                            // an unbounded body and the disk never holds a byte
                            // past the ceiling.
                            if ($receivedBytes + $length > $maxBytes) {
                                $fail(Lang::t('download.past_limit', ['limit' => Bytes::human($maxBytes)]));
                                return;
                            }
                            // Write guard [CON-9]: a failed (false) or short write —
                            // disk full, quota, I/O error — is a failed download,
                            // never a silently truncated file that later resolves.
                            $written = @fwrite($handle, $chunk);
                            if ($written === false || $written !== $length) {
                                $fail(Lang::t('download.write_failed'));
                                return;
                            }
                            $receivedBytes += $written;
                            // One deadline refresh, not a timer operation: the
                            // armed tick reads this on its next fire.
                            $deadline = $nowFn() + $idleTimeout;
                            // Live observation [step S-console-once-16]: report the
                            // newest count after a successful write. A broken
                            // observer must never abort a healthy transfer — the
                            // outcome of the download is the writer's business,
                            // not the UI callback's, so anything it throws dies
                            // right here.
                            if ($onProgress !== null) {
                                try {
                                    $onProgress($receivedBytes, $declared ? $totalBytes : null);
                                } catch (\Throwable) {
                                    // Deliberately swallowed: see above.
                                }
                            }
                        });

                        // The tmp path exists by now — fopen() above proved it —
                        // and the publish leg wants the plain string, not the
                        // nullable state the funnel shares.
                        $tmpPath = $finalTmpFilepath;
                        $stream->on('end', static function () use (
                            &$handle,
                            &$receivedBytes,
                            &$settled,
                            &$idleTimer,
                            $loop,
                            $fail,
                            $tmpPath,
                            $finalFilepath,
                            $deferred,
                            $totalBytes,
                            $declared,
                        ): void {
                            if ($settled) {
                                return;
                            }
                            // Size law [CON-9]: a body that ends short of (or past)
                            // its declared Content-Length is truncated or corrupt.
                            if ($declared && $receivedBytes !== $totalBytes) {
                                $fail(Lang::t('download.incomplete', ['received' => Bytes::human($receivedBytes), 'total' => Bytes::human($totalBytes)]));
                                return;
                            }
                            // Reserve the publish destination BEFORE moving: it must
                            // be vacant. A rename onto an existing path silently
                            // clobbers the prior download on POSIX and dies EEXIST
                            // on Windows [phlix-console-playback-024]. While the
                            // handle is still open, a refusal routes through $fail,
                            // which closes the handle and unlinks our tmp.
                            $publishedFilepath = self::reservePublishPath($finalFilepath);
                            if ($publishedFilepath === null) {
                                $fail(Lang::t('download.name_taken', ['file' => $finalFilepath]));
                                return;
                            }
                            if (!@fclose($handle)) {
                                $fail(Lang::t('download.write_failed'));
                                return;
                            }
                            if (!@rename($tmpPath, $publishedFilepath)) {
                                // The reserved path was vacant at check time; a
                                // failure here means another process claimed the
                                // name in the race window or an I/O fault. Either
                                // way only OUR tmp is unlinked by $fail — nothing
                                // that already exists on disk is disturbed.
                                $fail(Lang::t('download.move_failed', ['file' => $publishedFilepath]));
                                return;
                            }
                            $settled = true;
                            if ($idleTimer !== null) {
                                $loop->cancelTimer($idleTimer);
                                $idleTimer = null;
                            }
                            // The result reports the name ACTUALLY published — the
                            // file the user finds may be a version of the one they
                            // asked for, and a lie about the path is worse than a
                            // rename they can see.
                            $deferred->resolve(new DownloadResult(
                                path: $publishedFilepath,
                                filename: basename($publishedFilepath),
                                size: $receivedBytes,
                                totalBytes: $totalBytes,
                            ));
                        });

                        $stream->on('error', static function (\Throwable $error) use ($fail): void {
                            // Raw transport prose never reaches the row
                            // [console-playback-024]: ExceptionSentences routes
                            // it to the log and shows at most sanitized wire
                            // prose beside the localized context.
                            $fail(ExceptionSentences::composed(Lang::t('download.stream_error'), $error, 'download-stream'), $error);
                        });

                        // Dead-stream settle [CON-9]: a stream that closes without
                        // 'end' (connection dropped, upstream cancelled) must still
                        // settle the Deferred — never leave the caller hanging. A
                        // close after end/error/failure is a no-op.
                        $stream->on('close', static function () use ($fail): void {
                            $fail(Lang::t('download.interrupted'));
                        });

                        $idleTimer = $loop->addTimer($idleTimeout, $idleTick);
                    } catch (\Throwable $error) {
                        // Nothing escapes to the discarded derived promise any
                        // more: the caller's Deferred settles rejected through
                        // the same funnel, and whatever the body managed to
                        // mint — handle, '.tmp.<hex>' — is released with it.
                        $fail(
                            Lang::t('download.aborted', ['message' => $error->getMessage()]),
                            $error,
                        );
                    }
                },
                function (\Throwable $error) use ($deferred): void {
                    if ($error instanceof DownloadException) {
                        // A refusal this service minted upstream (the per-hop
                        // redirect law) already carries curated localized
                        // prose: it stands alone. Wrapping it in the
                        // request-failed context would nest two sentence
                        // prefixes — what the ExceptionSentences doctrine
                        // forbids — and the composed() fallback would bury
                        // the specific refusal under a generic line.
                        $deferred->reject($error);

                        return;
                    }
                    // Same doctrine as the stream-error leg
                    // [console-playback-024]: the transport Throwable rides
                    // through ExceptionSentences::composed(), not its raw
                    // getMessage().
                    $deferred->reject(new DownloadException(
                        ExceptionSentences::composed(Lang::t('download.request_failed'), $error, 'download-request'),
                        0,
                        $error,
                    ));
                },
            );

        // In-flight custody for the exit path [console-playback-009]: the
        // finally observer is both the handle handed to the caller (react
        // propagates a cancel() on it up to the canceller above) and the
        // forget-rule — the registry never grows past the downloads actually
        // in flight, so a settled one, published file and all, is already out
        // of the exit sweep's reach.
        $source = $deferred->promise();
        $handle = $source->finally(static function () use ($source): void {
            unset(self::$inFlight[spl_object_id($source)]);
        });
        self::$inFlight[spl_object_id($source)] = $handle;

        return $handle;
    }

    /**
     * Cancel every download still in flight [console-playback-009].
     *
     * The App's exit path calls this before any teardown: a quit mid-transfer
     * must not strand a live response stream and an open '.tmp.<hex>' on the
     * way out. Each registered handle's cancel() reaches the Deferred's
     * canceller — mid-stream that is the full fail-closed funnel (timer off,
     * file closed, tmp unlinked, caller rejected once, body destroyed);
     * before the response lands it settles the caller and blinds the late
     * handler. Settled downloads are no longer registered, so completed
     * files are never disturbed here.
     */
    public static function cancelInFlightDownloads(): void
    {
        $handles = self::$inFlight;
        self::$inFlight = [];
        foreach ($handles as $handle) {
            $handle->cancel();
        }
    }

    /**
     * First free publish path for {@see $finalFilepath} [phlix-console-playback-024].
     *
     * The final path itself when nothing occupies it, else the first free
     * 'stem (N).ext' version. Returns null only when every version is taken —
     * the caller must then refuse rather than clobber or die on a rename
     * Windows would block with EEXIST.
     */
    private static function reservePublishPath(string $finalFilepath): ?string
    {
        if (!file_exists($finalFilepath)) {
            return $finalFilepath;
        }

        $extension = pathinfo($finalFilepath, PATHINFO_EXTENSION);
        $stem = $extension === ''
            ? $finalFilepath
            : substr($finalFilepath, 0, -strlen($extension) - 1);

        for ($version = 1; $version <= self::MAX_NAME_VERSIONS; $version++) {
            $candidate = $stem . ' (' . $version . ')' . ($extension === '' ? '' : '.' . $extension);
            if (!file_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Reclaim crash fragments left in the download directory [phlix-console-playback-025].
     *
     * A process that dies between the tmp fopen and the publish rename leaves a
     * 0600 '&lt;name&gt;.tmp.&lt;16 hex&gt;' file nothing else ever claims. Called
     * from App::boot() — before this process has any download in flight — and
     * still custody-tight for siblings: only the exact mint shape older than
     * {@see STALE_TMP_MAX_AGE_SECONDS} is removed; finals, young fragments,
     * unknown-mtime files, and look-alikes outside the shape are left alone.
     *
     * @return int number of fragments removed (0 when the directory is absent)
     */
    public static function sweepInterruptedTemporaries(
        ?string $downloadDir = null,
        int $maxAgeSeconds = self::STALE_TMP_MAX_AGE_SECONDS,
    ): int {
        $dir = $downloadDir ?? self::resolveDownloadDir();
        if (!is_dir($dir)) {
            return 0;
        }
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return 0;
        }

        $deadline = time() - max(0, $maxAgeSeconds);
        $removed = 0;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (preg_match(self::TMP_FRAGMENT_PATTERN, $entry) !== 1 || !is_file($path)) {
                continue;
            }
            $mtime = @filemtime($path);
            if (!is_int($mtime) || $mtime > $deadline) {
                continue; // Young or undatable: not ours to remove.
            }
            if (@unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * The home directory this client roots '~' and its default download
     * directory in: HOME on POSIX, USERPROFILE on Windows
     * [phlix-console-playback-073]. One helper so both sites agree on where
     * '~' lives — the tilde expansion used to be HOME-only, so a '~/…'
     * configured on a Windows box (no HOME) passed through raw as a literal
     * relative path even though the default-directory code resolved
     * USERPROFILE beside it.
     */
    private static function homeDir(): string
    {
        return getenv('HOME') ?: (getenv('USERPROFILE') ?: '');
    }

    /**
     * Resolve the download directory from environment or default.
     */
    private static function resolveDownloadDir(): string
    {
        // getenv() over the superglobals: one true process-environment read
        // (putenv lands here; $_ENV only when variables_order says so).
        $dir = getenv(self::ENV_DOWNLOAD_DIR);

        if (is_string($dir) && $dir !== '') {
            return self::expandPath($dir);
        }

        // Default to ~/Downloads
        /** @var string $home */
        $home = self::homeDir();
        if ($home === '') {
            /** @var string $home */
            $home = sys_get_temp_dir();
        }

        $defaultDir = rtrim($home, '/') . '/' . self::DEFAULT_DOWNLOAD_DIR;

        return $defaultDir;
    }

    /**
     * Expand ~ and environment variables in a path.
     */
    private static function expandPath(string $path): string
    {
        if (str_starts_with($path, '~')) {
            /** @var string $home */
            $home = self::homeDir();
            if ($home !== '') {
                $path = $home . substr($path, 1);
            }
        }

        // Expand any ${VAR} or $VAR patterns
        $result = preg_replace_callback(
            '/\$(\w+|\{([^}]+)\})/',
            static function (array $matches): string {
                $name = $matches[2] ?? $matches[1];
                $value = getenv($name);

                return is_string($value) ? $value : $matches[0];
            },
            $path,
        );

        // preg_replace_callback returns string|null; return original path on null
        return is_string($result) ? $result : $path;
    }

    /**
     * Extract a filename from the signed URL's path.
     *
     * The URL path is the only name source: extraction runs before the request
     * is made, so no response header — disposition or otherwise — exists yet,
     * and none is claimed here [phlix-console-playback-054].
     *
     * Trust-boundary note (M-CONSOLE-33 census): $signedUrl has exactly one
     * producer — {@see \Phlix\Console\Api\ApiClient::downloadMedia()} parses
     * the wire `url` through {@see \Phlix\Console\Api\Dto\Coerce::str()}, i.e.
     * Sanitize::untrustedForDisplay at the DTO boundary. parse_url/basename of
     * sanitized text cannot reconstitute an ESC sequence, so the filename that
     * reaches the DetailScreen toast and the on-disk path is terminal-inert by
     * construction; $mediaId is likewise Coerce-sanitized. (No OSC-8 `file://`
     * hyperlink producer exists in this repo — grep ']8;' is empty.)
     */
    private function extractFilename(string $signedUrl, string $mediaId): string
    {
        // Try to extract from URL path
        $parsed = parse_url($signedUrl);
        if (is_array($parsed) && isset($parsed['path'])) {
            /** @var mixed $pathPart */
            $pathPart = $parsed['path'];
            if (is_string($pathPart) && $pathPart !== '') {
                $basename = basename($pathPart);
                // The name must survive the shape law [review console__secaudit
                // m5, M-CONSOLE-54]: a leading dot hides the download from the
                // user's own file picker, and any character outside the
                // conservative printable class (path separators, traversal
                // fragments, control bytes, absurd length) forfeits the
                // server-supplied name. An extension is still required, as
                // before, and the stem must not be a Windows reserved device
                // name [phlix-console-playback-072].
                if (
                    $basename !== ''
                    && !str_starts_with($basename, '.')
                    && str_contains($basename, '.')
                    && preg_match(self::FILENAME_PATTERN, $basename) === 1
                    && !self::isReservedDeviceName($basename)
                ) {
                    return $basename;
                }
            }
        }

        // Default filename based on media ID — the ID embeds into the name, so
        // it is trusted only to the same extent: anything outside the ID shape
        // falls back to a constant rather than through the name.
        if (preg_match(self::MEDIA_ID_PATTERN, $mediaId) === 1) {
            return "phlix_{$mediaId}.mp4";
        }

        return 'phlix-download.mp4';
    }

    /**
     * Whether {@see $basename}'s stem collides with a Windows reserved
     * device name [phlix-console-playback-072]. The device namespace is
     * matched on the part before the first dot — 'CON.mkv', 'aux.log.txt'
     * — case-insensitively; the extension is irrelevant to the collision.
     */
    private static function isReservedDeviceName(string $basename): bool
    {
        $stem = substr($basename, 0, strcspn($basename, '.'));

        return preg_match(self::RESERVED_DEVICE_NAME_PATTERN, $stem) === 1;
    }

    /**
     * Ensure the file has a proper extension based on content type.
     */
    private function ensureExtension(string $filepath, string $contentType): string
    {
        $extension = match (true) {
            str_contains($contentType, 'video/mp4') => '.mp4',
            str_contains($contentType, 'video/webm') => '.webm',
            str_contains($contentType, 'video/ogg') => '.ogv',
            str_contains($contentType, 'video/x-matroska') => '.mkv',
            str_contains($contentType, 'audio/mpeg') => '.mp3',
            str_contains($contentType, 'audio/ogg') => '.ogg',
            str_contains($contentType, 'audio/flac') => '.flac',
            str_contains($contentType, 'audio/wav') => '.wav',
            str_contains($contentType, 'application/pdf') => '.pdf',
            str_contains($contentType, 'application/epub') => '.epub',
            str_contains($contentType, 'application/mobi') => '.mobi',
            default => '',
        };

        if ($extension === '') {
            return $filepath;
        }

        // If filepath already has an extension, don't change it
        if (pathinfo($filepath, PATHINFO_EXTENSION) !== '') {
            return $filepath;
        }

        return $filepath . $extension;
    }
}
