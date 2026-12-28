<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api;

use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Psr\Http\Message\ResponseInterface;
use React\EventLoop\LoopInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use React\Socket\Connector;
use SugarCraft\Async\Timeouts;

/**
 * Default {@see Transport} backed by ReactPHP's HTTP Browser.
 *
 * The Browser is configured with `withRejectErrorResponse(false)` so 4xx/5xx
 * responses resolve like any other (the ApiClient maps status → typed error);
 * only genuine transport failures reject.
 *
 * TLS never rides implicit defaults [finding console-api-041]: when this class
 * builds its own Browser it pins an explicit ssl context (verify_peer,
 * verify_peer_name, capture_peer_cert) and honours a CA bundle override —
 * constructor argument or the PHLIX_TLS_CA_BUNDLE environment variable (env
 * beats parameter, house doctrine). An unreadable override fails loudly at
 * construction; a silently ignored CA pin is a security trap. The same
 * context asserts a crypto floor [finding console-api-028]:
 * TLSv1.2|TLSv1.3 — legacy TLS 1.0/1.1 is never negotiated, and 1.3 still
 * wins whenever both ends speak it (a floor, not a cap). The redirect chain
 * obeys the same refusal: a hop that would take an https base down to
 * cleartext http is rejected, never followed [finding console-api-027] — see
 * {@see self::followRedirects()}.
 *
 * Each send() gets TWO timeouts: the per-request header timeout
 * ($timeoutSeconds, react/http `withTimeout` — restarts per hop) and an
 * AGGREGATE deadline ($totalDeadlineSeconds, defaulting to the header
 * timeout) that bounds the WHOLE redirect/retry chain [finding
 * console-api-024]: react/http's timeout covers headers only, so a server
 * that sends headers and stalls the body forever would otherwise hang the
 * client indefinitely. Retry logic is applied for idempotent GET/HEAD
 * requests on connection/timeout errors AND on 429 rate-limit answers
 * [finding console-api-008]: a 429 carries a Retry-After hint (delay-seconds
 * or HTTP-date, RFC 9110 §10.2.3) which the server means literally, and the
 * hint decides the wait (a missing or unparseable header keeps the flat
 * default retry delay). The whole chain — hint included — still lives inside
 * the aggregate deadline [finding console-api-002]: every hint is clamped to
 * {@see MAX_RETRY_AFTER_SECONDS} before it arms a timer, a clamped wait that
 * no longer fits the remaining budget surfaces the 429 immediately as the
 * typed {@see RetryAfterError} (never a generic timeout, never success), and
 * both retry arms re-check settled state before issuing anything — a caller
 * already settled at the deadline (or cancelled mid-chain) never sees a ghost
 * retry fire later.
 *
 * Every response body is bounded [finding console-api-001]: the Browser this
 * class hands out — built here OR injected through the test seam — is
 * configured with `withResponseBuffer(self::MAX_RESPONSE_BYTES)`, so an
 * over-cap declared `Content-Length` is refused AT THE HEADERS, before a single
 * body byte is materialised, and an over-cap streamed body is refused the
 * instant its buffer crosses the line. Both arms reject send()'s promise with a
 * typed {@see NetworkError} carrying the curated network sentence (react/http's
 * raw `\OverflowException` rides the `previous` chain to the log and never
 * reaches a caller), and neither is ever retried — re-dialling would re-fetch
 * the same oversized payload. The cap is a constant, not a knob: an unbounded
 * rail is not a configuration this transport can be talked into. ApiClient
 * documents the smaller bound it enforces on top of this one for the `text/vtt`
 * subtitle rail, and the unbounded media download path deliberately lives
 * outside this class ({@see \Phlix\Console\Download\DownloadService}, which
 * streams to disk instead of buffering).
 *
 * The retry timer AND the aggregate deadline timer are armed on the
 * injected loop (constructor seam, default null → the shared React loop)
 * [finding console-api-019], which lets tests observe the honoured hint
 * and the deadline trip on a fake loop without waiting on the wall clock
 * — and without the deadline silently falling back to a loop the caller
 * does not drive.
 */
final class BrowserTransport implements Transport
{
    /**
     * HTTP methods considered idempotent and safe to retry on transport errors.
     *
     * @var array<string>
     */
    private const RETRYABLE_METHODS = ['GET', 'HEAD'];

    /**
     * Maximum number of retry attempts beyond the initial request.
     *
     * A value of 1 means one initial attempt plus one retry = up to 2 attempts total.
     */
    private const MAX_RETRIES = 1;

    /** Seconds to wait before issuing a retry after a transport failure. */
    private const RETRY_DELAY_SECONDS = 0.25;

    /**
     * HTTP status whose server hint (Retry-After) the retry path honours
     * [finding console-api-008]. Only ever retried for idempotent methods —
     * the GET/HEAD-only retry law of RETRYABLE_METHODS includes 429 retries.
     */
    private const RATE_LIMITED_STATUS = 429;

    /**
     * Hard ceiling on ONE honoured Retry-After wait, in seconds [finding
     * console-api-002]: the parser accepts up to 999999999 s (RFC 9110 §10.2.3
     * delay-seconds is unbounded), and a hint longer than the aggregate
     * deadline would otherwise pin the shared event loop for decades while
     * the caller has already settled. Public because the tests quote the
     * number rather than restate it; it is not a knob any caller may raise.
     */
    public const MAX_RETRY_AFTER_SECONDS = 60.0;

    /** Redirect hops followed before giving up. */
    private const MAX_REDIRECTS = 10;

    /**
     * Operation label the aggregate deadline carries [finding console-api-046]:
     * a TUI catching one TimeoutException among several wrapped calls needs the
     * identity as data ({@see \SugarCraft\Async\TimeoutException::label()}),
     * not archaeology through the stack trace. Public because the tests quote
     * the string rather than restate it; it is not a knob any caller may raise.
     */
    public const DEADLINE_LABEL = 'browser request';

    /**
     * Hard cap on ONE buffered response body, in bytes [finding
     * console-api-001]: 10 MiB, the JSON-rail ceiling named by the finding.
     * Every JSON envelope the client decodes is orders of magnitude smaller —
     * the largest paged window is capped by {@see RangeWindow::MAX_RANGE_PAGES}
     * dials of a bounded page — so the ceiling exists to stop a misbehaving or
     * hostile trusted-tier server (and a captive-portal page) from OOM-killing
     * the TUI inside one `(string) $response->getBody()` cast, with no typed
     * error path to catch. Public because the tests and the docs quote the
     * number rather than restate it; it is not a knob any caller may raise.
     */
    public const MAX_RESPONSE_BYTES = 10 * 1024 * 1024;

    /**
     * Environment variable naming a CA bundle (PEM file) that the TLS pin
     * uses INSTEAD of the system trust store. Read fresh at construction;
     * beats the constructor parameter (house env-doctrine).
     */
    public const ENV_TLS_CA_BUNDLE = 'PHLIX_TLS_CA_BUNDLE';

    /**
     * The HTTP browser seam used to send requests — the vendor ReactPHP
     * {@see Browser} wrapped in {@see ReactHttpBrowser} on the production path,
     * or a scripted double on the test path.
     *
     * Configured with `withRejectErrorResponse(false)` so 4xx/5xx resolve
     * instead of rejecting — only genuine transport failures reject.
     *
     * @var HttpBrowser
     */
    private readonly HttpBrowser $browser;

    /**
     * Aggregate deadline (seconds) bounding one send() across ALL redirect
     * hops, retries and retry delays — headers-only per-hop timeouts cannot.
     */
    private readonly float $deadlineSeconds;

    /**
     * Scheduler seam for retry delays: null keeps the shared React loop
     * (production); tests inject a deterministic fake to observe the
     * honoured Retry-After value without spending wall clock [finding
     * console-api-008].
     */
    private readonly ?LoopInterface $loop;

    /**
     * @param ?HttpBrowser    $browser              Injection seam (tests); when null a Browser is
     *                                              built with the pinned TLS context below and
     *                                              wrapped in the seam adapter.
     * @param float           $timeoutSeconds       Per-request header timeout in seconds, defaults
     *                                              to 15.0 (restarts on each redirect hop).
     * @param ?string         $caBundle             PEM CA bundle for the pinned TLS context;
     *                                              PHLIX_TLS_CA_BUNDLE (env) beats this parameter.
     *                                              Null with no env keeps the system trust store
     *                                              (verification stays ON).
     * @param ?float          $totalDeadlineSeconds Aggregate whole-chain deadline in seconds;
     *                                              null/≤0 falls back to $timeoutSeconds.
     * @param ?LoopInterface  $loop                 Scheduler for retry delays; null uses the
     *                                              shared React loop.
     * @throws \RuntimeException When a configured CA bundle is not a readable file.
     */
    public function __construct(
        ?HttpBrowser $browser = null,
        float $timeoutSeconds = 15.0,
        ?string $caBundle = null,
        ?float $totalDeadlineSeconds = null,
        ?LoopInterface $loop = null,
    ) {
        $caFile = self::resolveCaBundle($caBundle);
        $this->browser = ($browser ?? new ReactHttpBrowser(new Browser(new Connector(['tls' => self::tlsContext($caFile)]))))
            ->withRejectErrorResponse(false)
            ->withFollowRedirects(false)
            ->withTimeout($timeoutSeconds)
            // [finding console-api-001] Applied to an INJECTED Browser too: the
            // cap is the transport's law, not a caller's option, so the test
            // seam cannot build an unbounded rail. react/http checks the
            // declared size at the headers and the running buffer per chunk, so
            // this one call bounds both the Content-Length and streamed arms.
            ->withResponseBuffer(self::MAX_RESPONSE_BYTES);
        $this->deadlineSeconds = $totalDeadlineSeconds !== null && $totalDeadlineSeconds > 0.0
            ? $totalDeadlineSeconds
            : $timeoutSeconds;
        $this->loop = $loop;
    }

    /**
     * Env-beats-parameter CA override [finding console-api-041]; a configured
     * bundle that is not readable fails loudly instead of silently riding the
     * system store the operator meant to replace.
     */
    private static function resolveCaBundle(?string $caBundle): ?string
    {
        $env = getenv(self::ENV_TLS_CA_BUNDLE);
        $caFile = $env !== false && $env !== '' ? $env : $caBundle;
        if ($caFile !== null && !is_readable($caFile)) {
            throw new \RuntimeException('TLS CA bundle is not readable: ' . $caFile);
        }

        return $caFile;
    }

    /**
     * The same pinned TLS context this transport builds for itself, for any
     * other React consumer that must not re-decide trust implicitly
     * [finding phlix-console-playback-012, DownloadService parity]: explicit
     * verification flags, the TLS 1.2/1.3 floor, and the PHLIX_TLS_CA_BUNDLE
     * anchor when configured (unreadable bundle fails loud, same law).
     *
     * @return array{verify_peer: bool, verify_peer_name: bool, capture_peer_cert: bool, crypto_method: int, cafile?: string}
     */
    public static function pinnedTlsContext(): array
    {
        return self::tlsContext(self::resolveCaBundle(null));
    }

    /**
     * Explicit client TLS context — verification ON, peer cert captured,
     * a TLSv1.2|TLSv1.3 crypto floor, optional pinned CA.
     *
     * @return array{verify_peer: bool, verify_peer_name: bool, capture_peer_cert: bool, crypto_method: int, cafile?: string}
     */
    private static function tlsContext(?string $caFile): array
    {
        $context = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'capture_peer_cert' => true,
            // [finding console-api-028] Crypto floor: react/socket copies every
            // key of this array onto the live stream as an ssl context option
            // and reads ssl.crypto_method at the handshake, so this mask is the
            // minimum protocol this client will ever agree to — a server
            // insisting on legacy TLS 1.0/1.1 is refused before any application
            // byte moves. TLS 1.3 rides the same mask: a floor, not a cap.
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];
        if ($caFile !== null) {
            $context['cafile'] = $caFile;
        }

        return $context;
    }

    /**
     * @param array<string,string> $headers
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    public function send(string $method, string $url, array $headers, string $body): PromiseInterface
    {
        // The aggregate deadline covers hops + retries + delays: react/http's
        // withTimeout is headers-only, so bound the WHOLE chain here instead
        // [finding console-api-024]. On expiry the inner promise is cancelled,
        // tearing the stalled socket down.
        // [finding console-api-002] Settled state rides the chain explicitly:
        // the deadline tripping (or a caller cancelling the returned promise)
        // marks the chain settled HERE, so both retry arms can short-circuit
        // at their top instead of firing a ghost request after the caller has
        // already been answered. The canceller also cancels the inner chain,
        // keeping the socket teardown the deadline law promises. (The marker
        // must be set in the canceller, not in a downstream handler: react's
        // cancellation can dead-end inside the settled-request prefix of the
        // chain, and a marker set only on rejection would never arrive.)
        /** @var \ArrayObject<string, bool> $settled */
        $settled = new \ArrayObject();
        $deadlineAt = microtime(true) + $this->deadlineSeconds;
        /** @var PromiseInterface<\Psr\Http\Message\ResponseInterface> $chain */
        $chain = $this->followRedirects($method, $url, $headers, $body, self::originOf($url), 0, $deadlineAt, $settled);
        $resolver = static function (callable $resolve, callable $reject) use ($chain): void {
            $chain->then(
                static function (ResponseInterface $response) use ($resolve): void {
                    $resolve($response);
                },
                static function (\Throwable $error) use ($reject): void {
                    $reject($error);
                },
            );
        };
        $canceller = static function () use ($chain, $settled): void {
            $settled['done'] = true;
            $chain->cancel();
        };
        $guarded = new \React\Promise\Promise($resolver, $canceller);

        // [finding console-api-019] The deadline arms on the SAME injected
        // scheduler the retry sleeps already use: leaving the loop argument
        // out fell back to React's global loop, so a caller running its own
        // loop (the constructor seam exists for exactly that) never saw the
        // aggregate deadline fire. Null keeps production on the shared loop.
        // [finding console-api-046] sugar-async's deadline combinator replaces
        // the raw React\Promise\Timer\timeout call: withDeadline() is the
        // work-side bound (it cancels the inner chain on expiry, exactly as
        // react's timeout did) AND it carries the operation label as data on
        // the rejection, so a caller holding several wrapped waits can branch
        // on TimeoutException::label() instead of parsing prose or walking a
        // stack trace.
        /** @var PromiseInterface<\Psr\Http\Message\ResponseInterface> $timed */
        $timed = Timeouts::withDeadline(
            $guarded,
            $this->deadlineSeconds,
            $this->loop,
            null,
            self::DEADLINE_LABEL,
        );

        return $timed->otherwise(static function (\Throwable $error): never {
            // [finding console-api-001] react/http rejects an over-cap body
            // with a raw \OverflowException. A body the client refuses to
            // materialise is a transport failure, not an HTTP answer: it is
            // minted here as the curated NetworkError family the screens'
            // error arms already classify (statusCode 0, the size diagnostic
            // riding `previous` to the log), so no caller ever has to know
            // react/http's exception taxonomy. Everything else passes through
            // untouched — the deadline's labelled sugar-async TimeoutException
            // [finding console-api-046] and the socket failures the ApiClient's
            // own mapper wraps stay as they were.
            if ($error instanceof \OverflowException) {
                throw new NetworkError(ExceptionSentences::network(), 0, null, $error);
            }

            throw $error;
        });
    }

    /**
     * Follow 3xx hops by hand so the bearer is judged PER HOP [review CON-4].
     * The vendored Browser strips Authorization only when the HOST changes: a
     * same-host https-to-http downgrade or a port change would still carry the
     * bearer. Here Authorization survives a hop only when scheme, host and port
     * all equal the ORIGINAL request's origin; once dropped it never returns.
     * A scheme DOWNGRADE is refused outright, before the hop is dialled
     * [finding console-api-027]: an https request may never be redirected onto
     * cleartext http (the bearer strip is not downgrade protection — a
     * token-in-query and any body would still ride unencrypted); same-scheme
     * hops and http-to-https upgrades are followed. A 3xx without a Location is
     * handed back raw (logoutAt tolerates it).
     *
     * @param array<string,string> $headers
     * @param float                $deadlineAt Absolute wall-clock (microtime) at which the
     *                                         aggregate deadline of this send() trips.
     * @param \ArrayObject<string,bool> $settled Settled-state marker shared by every arm of
     *                                         this chain: set once the caller has been answered.
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    private function followRedirects(
        string $method,
        string $url,
        array $headers,
        string $body,
        ?string $origin,
        int $hop,
        float $deadlineAt,
        \ArrayObject $settled,
    ): PromiseInterface {
        return $this->dispatch($method, $url, $headers, $body, $deadlineAt, $settled)->then(
            function ($response) use ($method, $url, $headers, $body, $origin, $hop, $deadlineAt, $settled) {
                $status = $response->getStatusCode();
                $location = $response->getHeaderLine('Location');
                if ($status < 300 || $status >= 400 || $location === '') {
                    return $response;
                }
                if ($hop >= self::MAX_REDIRECTS) {
                    throw new \RuntimeException('Maximum number of redirects (' . self::MAX_REDIRECTS . ') exceeded');
                }
                $next = self::resolveLocation($url, $location);
                if ($next === null) {
                    throw new \RuntimeException('Refusing redirect to a non-http(s) location');
                }
                // [finding console-api-027] A scheme downgrade is refused
                // outright, before any hop is dialled: a trusted-tier 302 from
                // an https base to plain http would refetch the resource over
                // cleartext, where a token-in-query and any request body ride
                // unencrypted and observable. The per-hop bearer strip below
                // only protects the Authorization header; it is not downgrade
                // protection. Same-scheme hops and http-to-https upgrades still
                // follow — only the https→http direction is refused.
                if (
                    strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
                    && strtolower((string) parse_url($next, PHP_URL_SCHEME)) === 'http'
                ) {
                    throw new \RuntimeException('Refusing an https-to-http scheme-downgrade redirect');
                }
                if (self::originOf($next) !== $origin) {
                    foreach (array_keys($headers) as $name) {
                        if (strcasecmp((string) $name, 'Authorization') === 0) {
                            unset($headers[$name]);
                        }
                    }
                }
                if ($status !== 307 && $status !== 308) {
                    $method = $method === 'HEAD' ? 'HEAD' : 'GET';
                    $body = '';
                    foreach (array_keys($headers) as $name) {
                        if (in_array(strtolower((string) $name), ['content-type', 'content-length'], true)) {
                            unset($headers[$name]);
                        }
                    }
                }

                return $this->followRedirects($method, $next, $headers, $body, $origin, $hop + 1, $deadlineAt, $settled);
            },
        );
    }

    /** scheme://host:port of an absolute http(s) URL, or null. */
    public static function originOf(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
    }

    /**
     * Resolve a Location against the current URL per RFC 3986 §5.2/§5.3
     * [finding console-api-023]: dot-segments are removed, a query-only
     * reference (`?y`) keeps the current path, a relative reference against
     * an empty base path gains its leading `/`, and a `#fragment` never rides
     * onto the next hop. Path-only $current (no scheme/host) resolves to a
     * path-only result. Null when the target is not http(s)-resolvable.
     */
    public static function resolveLocation(string $current, string $location): ?string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return self::originOf($location) === null ? null : $location;
        }
        $fragment = strpos($location, '#');
        if ($fragment !== false) {
            $location = substr($location, 0, $fragment);
        }
        $ref = parse_url($location);
        $base = parse_url($current);
        if (!is_array($ref) || !is_array($base)) {
            return null;
        }
        $hasAuthority = isset($base['scheme'], $base['host']);
        if (!$hasAuthority && (isset($base['scheme']) || str_starts_with($location, '//'))) {
            // scheme-without-host parse shape, or protocol-relative reference
            // against a base with no authority: refuse rather than invent one.
            return null;
        }
        $prefix = '';
        if ($hasAuthority) {
            $prefix = strtolower($base['scheme']) . '://' . strtolower($base['host']);
            if (isset($base['port'])) {
                $prefix .= ':' . $base['port'];
            }
        }
        $refPath = $ref['path'] ?? '';
        $refQuery = array_key_exists('query', $ref) ? $ref['query'] : null;

        if (str_starts_with($location, '//')) {
            // Authority reference: base scheme wins, reference host/port + path;
            // userinfo is never carried across a redirect.
            $schemePart = isset($base['scheme']) ? strtolower($base['scheme']) : null;
            if ($schemePart === null) {
                return null; // belt for the guard above: a '//' ref needs a base scheme
            }
            $hostPort = strtolower((string) ($ref['host'] ?? ''));
            if (isset($ref['port'])) {
                $hostPort .= ':' . $ref['port'];
            }

            return $schemePart . '://' . $hostPort
                . self::removeDotSegments($refPath)
                . self::renderQuery($refQuery);
        }
        if ($refPath === '') {
            // RFC 3986 §5.3: empty reference path keeps the BASE path verbatim
            // (no dot-segment surgery) and takes the reference query, falling
            // back to the base query.
            $path = $base['path'] ?? '';
            $query = $refQuery ?? (array_key_exists('query', $base) ? $base['query'] : null);

            return $prefix . $path . self::renderQuery($query);
        }
        $path = $refPath[0] === '/'
            ? self::removeDotSegments($refPath)
            : self::removeDotSegments(self::mergePaths($base['path'] ?? '', $refPath, $hasAuthority));

        return $prefix . $path . self::renderQuery($refQuery);
    }

    /** RFC 3986 §5.3 merge_paths, for reference paths not starting with '/'. */
    private static function mergePaths(string $basePath, string $refPath, bool $hasAuthority): string
    {
        if ($hasAuthority && $basePath === '') {
            return '/' . $refPath;
        }
        if ($basePath === '') {
            return $refPath;
        }
        $slash = strrpos($basePath, '/');

        return ($slash === false ? '' : substr($basePath, 0, $slash + 1)) . $refPath;
    }

    /** RFC 3986 §5.2.4 remove_dot_segments. */
    private static function removeDotSegments(string $path): string
    {
        $input = $path;
        $output = '';
        while ($input !== '') {
            if (str_starts_with($input, '../')) {
                $input = substr($input, 3);
            } elseif (str_starts_with($input, './')) {
                $input = substr($input, 2);
            } elseif (str_starts_with($input, '/./')) {
                $input = '/' . substr($input, 3);
            } elseif ($input === '/.') {
                $input = '/';
            } elseif (str_starts_with($input, '/../')) {
                $input = '/' . substr($input, 4);
                $slash = strrpos($output, '/');
                $output = $slash === false ? '' : substr($output, 0, $slash);
            } elseif ($input === '/..') {
                $input = '/';
                $slash = strrpos($output, '/');
                $output = $slash === false ? '' : substr($output, 0, $slash);
            } elseif ($input === '.' || $input === '..') {
                $input = '';
            } else {
                $next = strpos($input, '/', $input[0] === '/' ? 1 : 0);
                if ($next === false) {
                    $output .= $input;
                    $input = '';
                } else {
                    $output .= substr($input, 0, $next);
                    $input = substr($input, $next);
                }
            }
        }

        return $output;
    }

    /** @param string|null $query Query WITHOUT leading '?'; null renders nothing. */
    private static function renderQuery(?string $query): string
    {
        return $query === null ? '' : '?' . $query;
    }

    /**
     * One hop, retrying idempotent methods once on transport failure.
     *
     * @param array<string,string> $headers
     * @param float                $deadlineAt Absolute wall-clock (microtime) at which the
     *                                         aggregate deadline of this send() trips.
     * @param \ArrayObject<string,bool> $settled Settled-state marker: set once the caller has
     *                                         been answered — every arm re-checks it.
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    private function dispatch(
        string $method,
        string $url,
        array $headers,
        string $body,
        float $deadlineAt,
        \ArrayObject $settled,
    ): PromiseInterface {
        if (!in_array($method, self::RETRYABLE_METHODS, true)) {
            return $this->browser->request($method, $url, $headers, $body);
        }

        return $this->retryableRequest($method, $url, $headers, $body, 0, $deadlineAt, $settled);
    }

    /**
     * Issue an HTTP request that retries once on a transport failure OR on a
     * 429 answer [finding console-api-008] — idempotent methods only (this
     * path is only reached via RETRYABLE_METHODS). A 429 honours the server's
     * Retry-After hint, clamped to {@see MAX_RETRY_AFTER_SECONDS} and to the
     * remaining deadline budget [finding console-api-002]: a hint that no
     * longer fits the budget surfaces the 429 immediately as the typed
     * {@see RetryAfterError} rather than being laundered into a generic
     * timeout, and an already-settled caller short-circuits at the top of
     * both arms — no ghost retry ever fires after the deadline answered. An
     * exhausted budget returns the 429 verbatim so the caller's status
     * mapping sees it — a rate limit is never success.
     *
     * @param array<string,string> $headers
     * @param float                $deadlineAt Absolute microtime at which the deadline trips.
     * @param \ArrayObject<string,bool> $settled Settled-state marker shared by this chain.
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    private function retryableRequest(
        string $method,
        string $url,
        array $headers,
        string $body,
        int $attempt,
        float $deadlineAt,
        \ArrayObject $settled
    ): PromiseInterface {
        /** @var PromiseInterface<\Psr\Http\Message\ResponseInterface> $requestPromise */
        $requestPromise = $this->browser->request($method, $url, $headers, $body);

        return $requestPromise->then(
            function (ResponseInterface $response) use ($method, $url, $headers, $body, $attempt, $deadlineAt, $settled) {
                if ($response->getStatusCode() === self::RATE_LIMITED_STATUS && $attempt < self::MAX_RETRIES) {
                    // [finding console-api-002] Settled-state check at the top
                    // of the 429 arm: the deadline tripping or a caller cancel
                    // already answered the request — the hint must not queue a
                    // later attempt onto the loop.
                    $hint = RetryAfterHint::secondsFrom($response);
                    if (isset($settled['done']) || microtime(true) >= $deadlineAt) {
                        return \React\Promise\reject(self::rateLimitedWithinBudget($hint));
                    }
                    // The hint decides the wait, clamped so a hostile
                    // `Retry-After: 999999999` can pin the shared loop for
                    // decades. A clamped wait that no longer fits the
                    // remaining budget could never answer before the
                    // deadline: surface the typed 429 now instead of losing
                    // the signal to the timer race.
                    $delay = min($hint ?? self::RETRY_DELAY_SECONDS, self::MAX_RETRY_AFTER_SECONDS);
                    if ($delay > $deadlineAt - microtime(true)) {
                        return \React\Promise\reject(self::rateLimitedWithinBudget($hint));
                    }

                    return $this->delayAndRetry($method, $url, $headers, $body, $attempt, $delay, $deadlineAt, $settled);
                }

                return $response;
            },
            function (\Throwable $reason) use ($method, $url, $headers, $body, $attempt, $deadlineAt, $settled): PromiseInterface {
                // [finding console-api-001] An over-cap body is a verdict on
                // the payload, not a transient socket failure: a retry would
                // re-download the same oversized answer to hit the same wall,
                // so it short-circuits here and send() types it.
                if ($reason instanceof \OverflowException) {
                    return \React\Promise\reject($reason);
                }
                // [finding console-api-002] Same settled-state law on the
                // transport-failure arm: a caller already answered at the
                // deadline earns no ghost retry.
                if (isset($settled['done']) || $attempt >= self::MAX_RETRIES) {
                    return \React\Promise\reject($reason);
                }
                if ($deadlineAt - microtime(true) <= self::RETRY_DELAY_SECONDS) {
                    // No budget left for even the flat default delay: the
                    // retry could only ever be reaped by the deadline.
                    return \React\Promise\reject($reason);
                }

                return $this->delayAndRetry(
                    $method,
                    $url,
                    $headers,
                    $body,
                    $attempt,
                    self::RETRY_DELAY_SECONDS,
                    $deadlineAt,
                    $settled,
                );
            },
        );
    }

    /**
     * The typed 429 reason the ghost-retry guard answers with [finding
     * console-api-002]: the status and the server hint (clamped to
     * {@see MAX_RETRY_AFTER_SECONDS} — a caller scheduling its own backoff
     * off this number must inherit the same ceiling the transport honours)
     * ride the ApiError family the screens' error arms already classify, so
     * a deadline-bounded rate limit never degrades into a generic timeout.
     */
    private static function rateLimitedWithinBudget(?float $hint): RetryAfterError
    {
        return new RetryAfterError(
            Lang::t('api.request_failed_status', ['status' => self::RATE_LIMITED_STATUS]),
            self::RATE_LIMITED_STATUS,
            $hint === null ? null : ['retry_after_seconds' => min($hint, self::MAX_RETRY_AFTER_SECONDS)],
        );
    }

    /**
     * Wait $delaySeconds on the injected scheduler, then call retryableRequest
     * with attempt+1 — unless the wait outlived the caller [finding
     * console-api-002]: the settled-state check runs when the timer fires, so
     * a deadline that tripped (or a cancel that landed) mid-sleep abandons
     * the retry instead of feeding the request arm as a ghost.
     *
     * @param array<string,string> $headers
     * @param float                $delaySeconds Seconds to wait on the scheduler before the retry.
     * @param float                $deadlineAt Absolute microtime at which the deadline trips.
     * @param \ArrayObject<string,bool> $settled Settled-state marker shared by this chain.
     * @return PromiseInterface<\Psr\Http\Message\ResponseInterface>
     */
    private function delayAndRetry(
        string $method,
        string $url,
        array $headers,
        string $body,
        int $attempt,
        float $delaySeconds,
        float $deadlineAt,
        \ArrayObject $settled
    ): PromiseInterface {
        return \React\Promise\Timer\sleep($delaySeconds, $this->loop)->then(
            function () use ($method, $url, $headers, $body, $attempt, $deadlineAt, $settled): PromiseInterface {
                if (isset($settled['done']) || microtime(true) >= $deadlineAt) {
                    return \React\Promise\reject(
                        new \RuntimeException('retry abandoned: aggregate deadline passed')
                    );
                }

                return $this->retryableRequest($method, $url, $headers, $body, $attempt + 1, $deadlineAt, $settled);
            },
        );
    }

    /**
     * This transport's reading of the server hint [finding console-api-008].
     *
     * The RFC 9110 §10.2.3 parse law itself lives at {@see RetryAfterHint}
     * [finding console-api-016]: the hint is a pure function of the response
     * any transport handed back, so the API kernel must not have to name THIS
     * class to read it. What stays here is the transport's own posture — the
     * raw value, before the clamping to {@see MAX_RETRY_AFTER_SECONDS} that
     * only applies to a wait this class is about to arm a timer with.
     */
    public static function retryAfterSeconds(ResponseInterface $response): ?float
    {
        return RetryAfterHint::secondsFrom($response);
    }
}
