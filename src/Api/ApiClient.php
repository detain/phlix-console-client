<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api;

use Phlix\Console\Api\Dto\AlbumPage;
use Phlix\Console\Api\Dto\Audiobook;
use Phlix\Console\Api\Dto\AudiobookChapter;
use Phlix\Console\Api\Dto\AudiobookPage;
use Phlix\Console\Api\Dto\AudiobookProgress;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Api\Dto\Book;
use Phlix\Console\Api\Dto\BookPage;
use Phlix\Console\Api\Dto\Chapter;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\Api\Dto\ContinueWatchingItem;
use Phlix\Console\Api\Dto\RecentlyWatchedItem;
use Phlix\Console\Api\Dto\LetterIndex;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Api\Dto\MediaRatings;
use Phlix\Console\Api\Dto\MusicArtist;
use Phlix\Console\Api\Dto\MusicArtistPage;
use Phlix\Console\Api\Dto\Photo;
use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\Api\Dto\PhotoAlbumPage;
use Phlix\Console\Api\Dto\PlaybackInfo;
use Phlix\Console\Api\Dto\PlaybackMarkers;
use Phlix\Console\Api\Dto\Rating;
use Phlix\Console\Api\Dto\ShuffleResult;
use Phlix\Console\Api\Dto\SubtitleSearchCandidate;
use Phlix\Console\Api\Dto\SubtitleTrack;
use Phlix\Console\Api\Dto\SyncPlayGroup;
use Phlix\Console\Api\Dto\SyncPlaySession;
use Phlix\Console\Api\Dto\TranscodeJob;
use Phlix\Console\Api\Dto\Trickplay;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Shared\Http\Envelope;
use Psr\Http\Message\ResponseInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Promise\Timer\TimeoutException;
use SugarCraft\Async\AsyncCache;
use SugarCraft\Async\TimeoutException as AsyncTimeoutException;
use SugarCraft\Core\Util\Sanitize;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Async, typed client for the Phlix server REST API.
 *
 * Every method returns a promise of a DTO; the App wraps these in a sugar-core
 * Cmd. The client carries the current {@see TokenBundle}, attaches the Bearer
 * header to authed calls, and transparently refreshes-and-retries once on a
 * 401 (a single shared refresh is reused across concurrent calls). Token
 * changes (login + refresh) fire the {@see ApiClient::onTokenChanged()} hook so
 * the caller can persist them.
 *
 * A bearer whose OWN recorded expiry has arrived is refreshed before the dial
 * rather than after its 401 [finding console-api-029]; the 401 ladder stays the
 * recovery path for every rejection this up-front check cannot predict (an
 * unknown expiry, a server-side revocation, a clock the client disagrees with).
 *
 * Response bodies reach this class already bounded [finding console-api-001]:
 * {@see BrowserTransport} refuses anything over
 * {@see BrowserTransport::MAX_RESPONSE_BYTES} (10 MiB, the JSON-rail ceiling)
 * and fails the promise with a typed {@see NetworkError}, so every
 * `(string) $response->getBody()` cast below — `decode()` and the `text/vtt`
 * rail — casts a body proven to fit, and a hostile or misbehaving trusted-tier
 * server can no longer OOM the TUI inside a string cast with no error path to
 * catch. The subtitle rail enforces the smaller ceiling its payloads justify
 * ({@see self::MAX_VTT_BYTES}) on top of the transport's, before the bytes
 * reach the caption renderer. Binary media never rides this seam: downloads
 * stream to disk through {@see \Phlix\Console\Download\DownloadService}.
 *
 * Scope note: the server's quick-connect pairing family (`/auth/quick-connect*`
 * and `GET /auth/identities`) is deliberately not called here — keyboardless
 * sign-in is a web/TV-surface affordance, and the terminal's join path today is
 * the typed login/register flow. The gap is tracked in the Backlog section of
 * docs/dev/client-console.md.
 */
final class ApiClient
{
    /**
     * HTTP 429 (rate limited) — the status whose Retry-After hint decode()
     * surfaces as backoff pressure on the typed error [finding
     * console-api-008].
     */
    private const RATE_LIMITED = 429;

    /**
     * Hard cap on one WebVTT subtitle body, in bytes [finding console-api-001]:
     * 2 MiB, the smaller ceiling the finding names for the `text/vtt` rail on
     * top of {@see BrowserTransport::MAX_RESPONSE_BYTES} (10 MiB) that already
     * bounds everything the transport hands out. A real cue sheet is tens of
     * kilobytes; the headroom exists for a two-hour film with per-word cues,
     * and past it a caption body is as unusable as an oversized JSON envelope —
     * {@see self::vttExchange()} fails closed with a typed {@see NetworkError}
     * rather than feeding megabytes of junk to the caption renderer. Public
     * because the tests and the docs quote the number instead of restating it.
     */
    public const MAX_VTT_BYTES = 2 * 1024 * 1024;

    /**
     * The string-valued keys of the per-user settings map — phlix-server's
     * `updateSettings` allowedFields minus the two numerics (`max_streams`,
     * `max_bitrate`). These are the keys the ingest pass in
     * {@see self::foldUserSettingStrings()} folds to null when the server's
     * text is absent or neutralises to nothing; the numerics must keep their
     * type through the same pass [finding console-api-009].
     */
    private const USER_SETTINGS_STRING_KEYS = [
        'theme',
        'subtitle_mode',
        'preferred_audio_language',
        'preferred_subtitle_language',
        'default_content_rating',
    ];

    private readonly Transport $transport;
    private ?TokenBundle $token = null;
    private ?\Closure $onTokenChanged = null;

    /**
     * Refresh coalescing ledger (sugar-async AsyncCache, finding 020): concurrent
     * refresh() callers share the single in-flight promise. The ledger never
     * STORES a value — every settle preempts adoption (fresh generations via
     * invalidate(), stale ones via the identity check in its release gate) — so
     * its TTL machinery stays inert and the ledger acts as a pure join-or-load
     * slot with a clear() that setBaseUrl() uses to drop doomed flights.
     */
    private readonly AsyncCache $refreshes;

    /**
     * Connection generation: bumped on every setBaseUrl() so a refresh that was
     * started against the previous server can be recognised as stale when it
     * settles, and its bundle never applied/persisted under the new server's
     * identity [CON-7 / CU-004]. The guard sits on the release arms of the
     * refresh ledger: a stale settle must not clear the slot a fresh generation
     * just re-occupied [S-api-17].
     */
    private int $generation = 0;

    /**
     * Runtime knowledge of what this base URL serves: true = hub, false =
     * plain server, null = not yet known. Fed by the caller's explicit
     * {@see setHubConnection()} declaration and by self-learning — a 404 on a
     * hub-marker list route proves the connection is NOT a hub, because a hub
     * answers those routes 200 (empty sets included) [phlix-console-once-058].
     * The capability shape behind the declaration seam: hub GET /health
     * answers carry `service: "phlix-hub"` (phlix-hub src/Health/
     * HealthController.php) while the phlix-server /health answer never does.
     * Reset on every setBaseUrl() — a new connection is a new unknown.
     */
    private ?bool $hubConnection = null;

    /**
     * Per-request deadline default in seconds, or null for none: the whole
     * ladder of one {@see send()} — first leg, 401 refresh and the retried
     * leg — must settle inside this budget, or the promise rejects with a
     * typed {@see NetworkError} [finding console-admin-042]. A stalled admin
     * request used to have no client-side bound at all: only the loop-level
     * watchdog ended a stalled spinner. Set at construction or through
     * {@see setDeadline()}; {@see AdminClientFactory} carries the default
     * every admin (and hub) client is built with.
     */
    private ?float $deadlineSeconds;

    public function __construct(
        private string $baseUrl,
        ?Transport $transport = null,
        ?float $deadlineSeconds = null,
    ) {
        $this->transport = $transport ?? new BrowserTransport();
        $this->refreshes = AsyncCache::new(1.0, false);
        $this->deadlineSeconds = $deadlineSeconds !== null && $deadlineSeconds > 0.0
            ? $deadlineSeconds
            : null;
    }

    /** Point the client at a (different) server — set once the URL is known. */
    public function setBaseUrl(string $baseUrl): void
    {
        $this->baseUrl = $baseUrl;
        // A new connection: invalidate any refresh still in flight against the
        // old server and stop new callers sharing it (clearing the ledger
        // forgets the open slot; the identity gate in refresh() keeps the
        // doomed settle from touching anything afterwards) [S-api-17].
        $this->generation++;
        $this->refreshes->clear();
        // Hub-ness belongs to the connection, not the client: a fresh base URL
        // is a fresh unknown [phlix-console-once-058].
        $this->hubConnection = null;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * The configured per-request deadline default in seconds; null when the
     * client places no client-side bound on its requests.
     */
    public function deadline(): ?float
    {
        return $this->deadlineSeconds;
    }

    /**
     * Set the per-request deadline default — the configurability seam
     * [finding console-admin-042]. The deadline is a property of the client,
     * not of each call site, so the admin surfaces inherit it from the one
     * factory ({@see \Phlix\Console\Api\Admin\AdminClientFactory}) and a
     * caller that needs a different budget (or none: pass null) re-configures
     * the client instead of threading a timeout through every rail.
     *
     * This mutates the one live client rather than returning a copy on
     * purpose: a second ApiClient instance would carry its own token slot,
     * and a 401 refresh landing on one copy would leave the other dialling
     * with a stale (possibly already-rotated) bearer — the estate's refresh
     * coalescing ([S-api-17] ledger, generation guards) is built around the
     * single shared instance the App holds.
     */
    public function setDeadline(?float $seconds): void
    {
        $this->deadlineSeconds = $seconds !== null && $seconds > 0.0 ? $seconds : null;
    }

    public function setToken(?TokenBundle $token): void
    {
        $this->token = $token;
    }

    public function token(): ?TokenBundle
    {
        return $this->token;
    }

    public function clearToken(): void
    {
        $this->token = null;
    }

    /** Register a callback invoked whenever the token changes (login/refresh). */
    public function onTokenChanged(callable $callback): void
    {
        $this->onTokenChanged = $callback(...);
    }

    // ---- auth ----------------------------------------------------------

    /**
     * Log in with a username (or email) and password.
     *
     * @return PromiseInterface<AuthResult>
     */
    public function login(string $usernameOrEmail, string $password): PromiseInterface
    {
        $body = ['username' => $usernameOrEmail, 'password' => $password];
        if (str_contains($usernameOrEmail, '@')) {
            $body['email'] = $usernameOrEmail;
        }

        // Generation captured before the request, same shape as refresh()
        // [review console-api-003]: an in-flight login that settles after App
        // switched servers must never apply/persist the OLD server's bundle
        // under the NEW server's identity.
        $generation = $this->generation;

        return $this->exchange('POST', '/api/v1/auth/login', [], $body, auth: false)
            ->then(function (array $data) use ($generation): AuthResult {
                $bundle = $this->parseAuthBundle($data, $generation, Lang::t('api.operation_login'));
                $this->applyToken($bundle);

                return new AuthResult(AuthUser::fromArray(Coerce::map($data['user'] ?? null)), $bundle);
            });
    }

    /**
     * Register a new user account.
     *
     * @return PromiseInterface<AuthResult>
     */
    public function register(string $username, string $email, string $password): PromiseInterface
    {
        // Generation captured before the request [review console-api-003]:
        // see login() for the stale-settling rationale.
        $generation = $this->generation;

        return $this->exchange('POST', '/api/v1/auth/register', [], [
            'username' => $username,
            'email' => $email,
            'password' => $password,
        ], auth: false)->then(function (array $data) use ($generation): AuthResult {
            // 202 Accepted: the account was created but requires admin approval.
            // No tokens are issued, so surface this as an ApiError so the caller
            // can display the appropriate pending-approval message.
            if (($data['status'] ?? null) === 'pending') {
                throw new ApiError(
                    is_string($data['message'] ?? null)
                        ? Sanitize::untrustedForDisplay($data['message'])
                        // Same catalog sentence the App's 403-approval arm
                        // renders [review console__copywriter #5 / CU-012]:
                        // the client-side default was the family's one producer
                        // still bypassing the catalog.
                        : Lang::t('auth.register_pending'),
                    202,
                    $data,
                );
            }

            $bundle = $this->parseAuthBundle($data, $generation, Lang::t('api.operation_registration'));
            $this->applyToken($bundle);

            return new AuthResult(AuthUser::fromArray(Coerce::map($data['user'] ?? null)), $bundle);
        });
    }

    /**
     * Fetch the authenticated user (used to validate a restored token on boot).
     *
     * @return PromiseInterface<AuthUser>
     */
    public function me(): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/auth/me')
            ->then(static fn (array $data): AuthUser => AuthUser::fromArray(Coerce::map($data['user'] ?? null)));
    }

    /**
     * Exchange the refresh token for a fresh access token. Concurrent callers
     * share a single in-flight refresh.
     *
     * @return PromiseInterface<TokenBundle>
     */
    public function refresh(): PromiseInterface
    {
        return $this->refreshes->fetch('refresh', function (): PromiseInterface {
            // Explicit null branch [review console-api-022]: with no token the
            // guard below still rejects, but the bare property read emitted a PHP
            // warning that poisons the TUI's stream output. (A ?-> combined with ??
            // trips phpstan's nullsafe.neverNull, so the check stays spelled out.)
            $refreshToken = $this->token === null ? '' : $this->token->refreshToken;

            /** @var Deferred<TokenBundle> $gate */
            $gate = new Deferred();
            if ($refreshToken === '') {
                $gate->reject(new AuthError(Lang::t('api.no_refresh_token'), 401));

                return $gate->promise();
            }

            $generation = $this->generation;

            $this->exchange('POST', '/api/v1/auth/refresh', [], ['refresh_token' => $refreshToken], auth: false)
                ->then(
                    function (array $data) use ($gate, $generation): void {
                        if ($generation === $this->generation) {
                            // Release the coalescing slot while it is still
                            // ours; the ledger never adopts this value (end()
                            // finds no flight after the forget) [S-api-17].
                            $this->refreshes->invalidate('refresh');
                        }
                        try {
                            $bundle = $this->parseAuthBundle($data, $generation, Lang::t('api.operation_token_refresh'));
                        } catch (AuthError $error) {
                            $gate->reject($error);

                            return;
                        }
                        // The gate settles BEFORE the token is applied: the
                        // persistence hook runs inside applyToken, and a throwing
                        // hook (read-only fs, disk full) must never leave this
                        // coalescing promise unsettled — every later refresh()
                        // would join the wedge and auth dies until restart
                        // [review console-api-014]. applyToken() carries its own
                        // belt; this ordering is the second one.
                        $gate->resolve($bundle);
                        $this->applyToken($bundle);
                    },
                    function (\Throwable $error) use ($gate, $generation): void {
                        if ($generation === $this->generation) {
                            $this->refreshes->invalidate('refresh');
                        }
                        $gate->reject($error);
                    },
                );

            return $gate->promise();
        });
    }

    /**
     * Revoke one specific bundle against one specific base URL — the
     * server-side sign-out every logout/server-removal path shares.
     *
     * Estate logout law (re-verified at current tips): phlix-server registers
     * the teardown ROOT-LEVEL ONLY — POST /auth/logout
     * (src/Server/Core/Application.php:462-463; the handler
     * src/Server/Http/Controllers/AuthController::logout ends every session
     * behind the bearer, then answers a 302 redirect to /login). phlix-hub
     * answers the JSON twin POST /api/v1/auth/logout with 204
     * (src/Application.php:484 → AuthController::logoutJson). The ladder
     * tries the server form and falls back to the hub form on a 404.
     * Deliberately NOT routed through authed(): a 401 here means the session
     * is already dead, and refreshing-and-retrying would churn a freshly
     * rotated credential against a host that just rejected the old one.
     * Ack shapes on the server leg: React's Browser DOES follow the 302 to
     * /login, and decode(ackOnly: true) maps that HTML 200 (no JSON error
     * envelope) to a resolved [] — everywhere else an unparseable 2xx fails
     * closed [review CON-6] — following the redirect is harmless because the logout
     * handler has already run. A raw 3xx (no followable Location) is also
     * accepted by revokeOnce for the same reason.
     *
     * @return PromiseInterface<array<array-key,mixed>>
     */
    public function logoutAt(string $baseUrl, TokenBundle $bundle): PromiseInterface
    {
        return $this->revokeOnce("$baseUrl/auth/logout", $bundle)->then(
            null,
            function (\Throwable $error) use ($baseUrl, $bundle): PromiseInterface {
                if ($error instanceof ApiError && $error->statusCode === 404) {
                    return $this->revokeOnce("$baseUrl/api/v1/auth/logout", $bundle);
                }

                throw $error;
            },
        );
    }

    /**
     * One explicit-bearer revoke request: the Authorization header is built
     * from $bundle (never from the client's current token), because the
     * removal path drops local state while the request is in flight.
     *
     * @return PromiseInterface<array<array-key,mixed>>
     */
    private function revokeOnce(string $url, TokenBundle $bundle): PromiseInterface
    {
        return $this->transport->send('POST', $url, [
            'Accept' => 'application/json',
            'Authorization' => $bundle->authorizationHeader(),
        ], '')->then(
            static fn (ResponseInterface $response): array => self::decode($response, ackOnly: true),
            static fn (\Throwable $error): never => throw $error instanceof ApiError
                ? $error
                : new NetworkError(ExceptionSentences::network(), 0, null, $error),
        )->then(
            null,
            static function (\Throwable $error): array {
                if ($error instanceof ApiError && $error->statusCode >= 300 && $error->statusCode < 400) {
                    return [];
                }

                throw $error;
            },
        );
    }

    // ---- servers (hub) -------------------------------------------------

    /**
     * Declare what this base URL serves. The App's connection setup owns this
     * knowledge (a hub import, a hand-picked server, or a /health capability
     * read — see the {@see $hubConnection} note); until someone declares (or
     * the client learns otherwise via {@see noteMissingHubRoute()}), hub rails
     * dial freely, exactly as they do today [phlix-console-once-058].
     */
    public function setHubConnection(bool $isHub): void
    {
        $this->hubConnection = $isHub;
    }

    /** True when the connection is KNOWN to be a plain server. */
    public function hubRailsBlocked(): bool
    {
        return $this->hubConnection === false;
    }

    /**
     * Pass-through latch for hub-only rejections: a 404 on a hub-marker list
     * route (a hub answers those 200, empty included) teaches the client it
     * sits on a plain server. Every other error — including a legitimate 404
     * on an id-scoped route — is rethrown untouched [phlix-console-once-058].
     */
    public function noteMissingHubRoute(\Throwable $error): never
    {
        if ($error instanceof ApiError && $error->statusCode === 404) {
            $this->hubConnection = false;
        }

        throw $error;
    }

    /** The honest disclosure line for every short-circuited hub rail. */
    public function warnHubOnly(string $rail): void
    {
        error_log('phlix-console: ' . $rail . ' is hub-only and the connection is server-origin — short-circuited [phlix-console-once-058]');
    }

    /**
     * The list of servers the authenticated user has access to on the hub.
     * Rows are the hub's camelCase ServerInfoDto payloads — `serverId`,
     * `serverName`, `status`, `version`, `lastSeenAt`, `hostnameCandidates`,
     * `relayActive`, `libraryCount`, `subdomain` (SSOT: phlix-hub
     * src/Hub/ServerInfoDto::toPayload; older hubs may omit fields — the
     * estate second source phlix-ui src/api/invite-links.ts declares them
     * optional for that reason) [review w01L2console C1: the {hub_id,name,
     * url} row claim here was fabricated, and the endpoint gained its first
     * PRODUCTION caller — {@see \Phlix\Console\Api\Hub\HubClient::servers()}
     * resolves the invite-create target from it].
     *
     * Hub-only rail [phlix-console-once-058]: on a connection KNOWN to be a
     * plain server this short-circuits to an empty list with a one-line warn
     * instead of paying a 404 round-trip; an unproven connection dials, and a
     * 404 teaches the client the connection is not a hub (later rails
     * short-circuit). The guard adds no wire site: the dial below stays the
     * single canonical send site in the GateScanner HUB_TUPLES census.
     *
     * Rows are hub-controlled text (serverName and friends reach the screens
     * through these arrays): every string key and leaf passes
     * {@see \Phlix\Console\Api\Dto\Coerce::sanitizedMap()} HERE, at the wire
     * boundary, in the same call shape HubClient::mapList() pins for hub list
     * rows — consumers treat the rows as trusted display text and never
     * re-sanitize [review console-api-008].
     *
     * @return PromiseInterface<list<array<string, mixed>>>
     */
    public function myServers(): PromiseInterface
    {
        if ($this->hubRailsBlocked()) {
            $this->warnHubOnly('myServers');

            return resolve([]);
        }

        return $this->authed('GET', '/api/v1/me/servers')->then(static function (array $data): array {
            /** @var list<array<string, mixed>> $servers */
            $servers = [];
            foreach (Coerce::map($data['servers'] ?? null) as $row) {
                $servers[] = Coerce::sanitizedMap(Coerce::map($row));
            }

            return $servers;
        })->otherwise(fn (\Throwable $error): never => $this->noteMissingHubRoute($error));
    }

    // ---- media ---------------------------------------------------------

    /** @return PromiseInterface<list<Library>> */
    public function libraries(): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/libraries')->then(static function (array $data): array {
            $libraries = [];
            foreach (Coerce::map($data['libraries'] ?? null) as $row) {
                if (is_array($row)) {
                    $libraries[] = Library::fromArray($row);
                }
            }

            return $libraries;
        });
    }

    /**
     * The available filter facets (genres) for a library, for the faceted search bar.
     *
     * @return PromiseInterface<array<string, list<string>>>
     */
    public function facets(string $libraryId): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/facets', ['libraryId' => $libraryId])
            ->then(static function (array $data): array {
                /** @var list<string> $genreList */
                $genreList = [];
                foreach (Coerce::map($data['genres'] ?? null) as $genre) {
                    if (is_string($genre)) {
                        $genreList[] = $genre;
                    }
                }

                return ['genres' => $genreList];
            });
    }

    /** @return PromiseInterface<MediaPage> */
    public function media(MediaQuery $query): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media', $query->toParams())
            ->then(static fn (array $data): MediaPage => MediaPage::fromArray($data));
    }

    /**
     * Server-side fulltext search across every library: GET /api/v1/media/search.
     * The wire reads only q and limit and answers {items, query, total}; the
     * total is the library-wide match count (ranked by relevance), not the
     * size of the returned page. Facet filtering is not this endpoint's
     * vocabulary — it rides the browse params of {@see media()}.
     *
     * @return PromiseInterface<MediaPage>
     */
    public function mediaSearch(string $q, int $limit = 50): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/search', ['q' => $q, 'limit' => $limit])
            ->then(static fn (array $data): MediaPage => MediaPage::fromArray($data));
    }

    /**
     * The A–Z jump index for the same filters as {@see media()} (paging is
     * ignored server-side). Drives the LetterRail.
     *
     * @return PromiseInterface<LetterIndex>
     */
    public function letterIndex(MediaQuery $query): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/letter-index', $query->toParams())
            ->then(static fn (array $data): LetterIndex => LetterIndex::fromArray($data));
    }

    /** @return PromiseInterface<MediaItem> */
    public function mediaItem(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/' . rawurlencode($id))
            ->then(static function (array $data): MediaItem {
                return MediaItem::fromArray(Coerce::map($data['item'] ?? null));
            });
    }

    /**
     * The chapter list for a media item (movie/episode).
     *
     * @return PromiseInterface<list<Chapter>>
     */
    public function mediaChapters(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/' . rawurlencode($id) . '/chapters')
            ->then(static function (array $data): array {
                $chapters = [];
                foreach (Coerce::map($data['chapters'] ?? null) as $row) {
                    if (is_array($row)) {
                        $chapters[] = Chapter::fromArray($row);
                    }
                }

                return $chapters;
            });
    }

    /**
     * Similar media items to the given item (More Like This).
     *
     * @return PromiseInterface<list<MediaItem>>
     */
    public function similar(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/' . rawurlencode($id) . '/similar')
            ->then(static function (array $data): array {
                $items = [];
                foreach (Coerce::map($data['items'] ?? null) as $row) {
                    if (is_array($row)) {
                        $items[] = MediaItem::fromArray($row);
                    }
                }

                return $items;
            });
    }

    /**
     * Initiate shuffle-play for a media item (album, artist, series, or leaf).
     *
     * The server shuffles the item's children and returns the shuffled IDs
     * plus a mode ('shuffle' for containers, 'single' for leaf items that
     * have no children but are themselves playable). The payload is parsed
     * here, at the API boundary, into a total {@see ShuffleResult}: a
     * degraded response missing either key resolves to an empty list and
     * the 'shuffle' default instead of fataling the screens' success
     * handlers (which construct {@see \Phlix\Console\Msg\ShufflePlayDoneMsg}
     * from the typed object, never from raw wire keys).
     *
     * @return PromiseInterface<ShuffleResult>
     */
    public function shufflePlay(string $mediaId): PromiseInterface
    {
        return $this->authed('POST', '/api/v1/shuffle', [], ['media_id' => $mediaId])
            ->then(static fn (array $data): ShuffleResult => ShuffleResult::fromArray($data));
    }

    /**
     * The missing-episode report for a series media item.
     *
     * The server returns an ENVELOPE (snake_case), NOT a bare array:
     *   `{ total_expected, total_existing, missing_episodes: [{ episode_number }] }`.
     * `total_expected`/`total_existing` are absent on degraded branches (item has
     * no metadata_json or no positive episode_count) which still return
     * `{ missing_episodes: [] }` — hence both totals are optional and the
     * canonical count is always `missing_episodes.length`. Non-2xx throws
     * {@see ApiError}.
     *
     * @return PromiseInterface<array{total_expected?:int,total_existing?:int,missing_episodes:list<array{episode_number:int}>}>
     */
    public function missingEpisodes(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/' . rawurlencode($id) . '/missing-episodes')
            ->then(static function (array $data): array {
                /** @var list<array{episode_number:int}> */
                $missing = [];
                foreach (Coerce::map($data['missing_episodes'] ?? null) as $row) {
                    if (is_array($row)) {
                        $missing[] = [
                            'episode_number' => Coerce::int($row['episode_number'] ?? null),
                        ];
                    }
                }

                $result = ['missing_episodes' => $missing];
                $totalExpected = Coerce::nint($data['total_expected'] ?? null);
                if ($totalExpected !== null) {
                    $result['total_expected'] = $totalExpected;
                }
                $totalExisting = Coerce::nint($data['total_existing'] ?? null);
                if ($totalExisting !== null) {
                    $result['total_existing'] = $totalExisting;
                }

                return $result;
            });
    }

    // ---- music ---------------------------------------------------------

    /**
     * A page of the music library's album list, paged by limit/offset.
     * When `$artist` is given the server filters to that artist's albums only
     * (case-insensitive exact match), so the client does not need to fetch-all.
     *
     * @return PromiseInterface<AlbumPage>
     */
    public function musicAlbums(int $limit = 100, int $offset = 0, ?string $artist = null): PromiseInterface
    {
        $query = ['limit' => (string) $limit, 'offset' => (string) $offset];
        if ($artist !== null) {
            $query['artist'] = $artist;
        }

        return $this->authed('GET', '/api/v1/music/albums', $query)
            ->then(static fn (array $data): AlbumPage => AlbumPage::fromArray($data));
    }

    /**
     * A page of the music library's artist list, paged by limit/offset.
     *
     * @return PromiseInterface<MusicArtistPage>
     */
    public function musicArtists(int $limit = 100, int $offset = 0): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/music/artists', ['limit' => (string) $limit, 'offset' => (string) $offset])
            ->then(static fn (array $data): MusicArtistPage => MusicArtistPage::fromArray($data));
    }

    // ---- books ---------------------------------------------------------

    /**
     * A page of books — scoped to a library when `$libraryId` is given (which
     * paginates that library), otherwise up to 1000 books across all libraries.
     * The server sends no total.
     *
     * @return PromiseInterface<BookPage>
     */
    public function books(?string $libraryId, int $limit = 50, int $offset = 0): PromiseInterface
    {
        $query = array_filter(
            ['library_id' => $libraryId, 'limit' => $limit, 'offset' => $offset],
            static fn (mixed $value): bool => $value !== null,
        );

        return $this->authed('GET', '/api/v1/books', $query)
            ->then(static fn (array $data): BookPage => BookPage::fromArray($data));
    }

    /**
     * A single book's detail, which adds the signed cover/read/download URLs the
     * list shape omits.
     *
     * @return PromiseInterface<Book>
     */
    public function book(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/books/' . rawurlencode($id))
            ->then(static fn (array $data): Book => Book::fromArray(Coerce::map($data['book'] ?? null)));
    }

    // ---- photos --------------------------------------------------------

    /**
     * A page of the photo library's album list, paged by limit/offset.
     * Albums are date-grouped collections of photos, sorted date-descending.
     * Photos are NOT included inline — fetch them separately per album.
     *
     * @return PromiseInterface<PhotoAlbumPage>
     */
    public function photoAlbums(string $libraryId, int $limit = 100, int $offset = 0): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/photo/albums', [
            'library_id' => $libraryId,
            'limit' => (string) $limit,
            'offset' => (string) $offset,
        ])->then(static fn (array $data): PhotoAlbumPage => PhotoAlbumPage::fromArray($data));
    }

    /**
     * A single photo's detail — the shape that adds the full EXIF map alongside
     * the signed thumbnail/full URLs (no `library_id` needed; looked up by id).
     *
     * @return PromiseInterface<Photo>
     */
    public function photo(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/photo/photos/' . rawurlencode($id))
            ->then(static fn (array $data): Photo => Photo::fromArray(Coerce::map($data['photo'] ?? null)));
    }

    // ---- audiobooks ----------------------------------------------------

    /**
     * A page of audiobooks — scoped to a library when `$libraryId` is given,
     * otherwise across all audiobook libraries. The server caps the page at 100
     * and sends no total.
     *
     * @return PromiseInterface<AudiobookPage>
     */
    public function audiobooks(?string $libraryId, int $limit = 50, int $offset = 0): PromiseInterface
    {
        $query = array_filter(
            ['library_id' => $libraryId, 'limit' => $limit, 'offset' => $offset],
            static fn (mixed $value): bool => $value !== null,
        );

        return $this->authed('GET', '/api/v1/audiobooks', $query)
            ->then(static fn (array $data): AudiobookPage => AudiobookPage::fromArray($data));
    }

    /**
     * A single audiobook's detail — the flat shape that adds the signed
     * `stream_url` the list omits.
     *
     * @return PromiseInterface<Audiobook>
     */
    public function audiobook(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/audiobooks/' . rawurlencode($id))
            ->then(static fn (array $data): Audiobook => Audiobook::fromArray(Coerce::map($data['audiobook'] ?? null)));
    }

    /**
     * The formatted chapter list for an audiobook. Each row already carries an
     * `index`; a missing one falls back to its position in the list.
     *
     * @return PromiseInterface<list<AudiobookChapter>>
     */
    public function audiobookChapters(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/audiobooks/' . rawurlencode($id) . '/chapters')
            ->then(static function (array $data): array {
                $chapters = [];
                $ordinal = 0;
                foreach (Coerce::map($data['chapters'] ?? null) as $row) {
                    if (is_array($row)) {
                        $chapters[] = AudiobookChapter::fromArray($row, $ordinal);
                    }
                    $ordinal++;
                }

                return $chapters;
            });
    }

    /**
     * The current listener's progress through an audiobook (position in ms,
     * current/completed chapters, percent complete).
     *
     * @return PromiseInterface<AudiobookProgress>
     */
    public function audiobookProgress(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/audiobooks/' . rawurlencode($id) . '/progress')
            ->then(static fn (array $data): AudiobookProgress => AudiobookProgress::fromArray(Coerce::map($data['progress'] ?? null)));
    }

    /**
     * Persist the listener's progress through an audiobook (position in ms,
     * current chapter, optionally the completed-chapter set and percent), and
     * return the saved progress.
     *
     * @param list<int> $completedChapters
     *
     * @return PromiseInterface<AudiobookProgress>
     */
    public function saveAudiobookProgress(
        string $id,
        int $positionMs,
        int $currentChapterIndex,
        array $completedChapters = [],
        float $percentComplete = 0.0,
    ): PromiseInterface {
        return $this->authed('POST', '/api/v1/audiobooks/' . rawurlencode($id) . '/progress', [], [
            'position_ms' => $positionMs,
            'current_chapter_index' => $currentChapterIndex,
            'completed_chapters' => $completedChapters,
            'percent_complete' => $percentComplete,
        ])->then(static fn (array $data): AudiobookProgress => AudiobookProgress::fromArray(Coerce::map($data['progress'] ?? null)));
    }

    // ---- playback sessions / progress ---------------------------------

    /**
     * Open a playback session (for progress reporting). Returns the session id.
     *
     * @return PromiseInterface<string>
     */
    public function createSession(string $deviceId, string $deviceName = 'Phlix Console', string $deviceType = 'console'): PromiseInterface
    {
        return $this->authed('POST', '/api/v1/sessions', [], [
            'device_id' => $deviceId,
            'device_name' => $deviceName,
            'device_type' => $deviceType,
        ])->then(static fn (array $data): string => Coerce::str($data['session_id'] ?? ''));
    }

    /**
     * Report playback position for a session. `position_ticks`/`duration_ticks`
     * are Jellyfin-style 100ns ticks (1s = 10,000,000), posted verbatim; the
     * server stores them as ticks — callers convert seconds at the seam
     * (see PlayerScreen::reportProgressCmd).
     *
     * @return PromiseInterface<bool>
     */
    public function reportProgress(string $sessionId, string $mediaItemId, int $positionTicks, int $durationTicks, bool $isPaused): PromiseInterface
    {
        return $this->authed('POST', '/api/v1/sessions/' . rawurlencode($sessionId) . '/progress', [], [
            'media_item_id' => $mediaItemId,
            'position_ticks' => $positionTicks,
            'duration_ticks' => $durationTicks,
            'is_paused' => $isPaused,
        ])->then(static fn (array $data): bool => true);
    }

    /**
     * Mark a playback session as complete (removes the item from Continue Watching).
     *
     * @return PromiseInterface<bool>
     */
    public function completeSession(string $sessionId): PromiseInterface
    {
        return $this->authed('POST', '/api/v1/sessions/' . rawurlencode($sessionId) . '/complete')
            ->then(static fn (array $data): bool => true);
    }

    /**
     * End a playback session.
     *
     * @return PromiseInterface<bool>
     */
    public function endSession(string $sessionId): PromiseInterface
    {
        return $this->authed('DELETE', '/api/v1/sessions/' . rawurlencode($sessionId))
            ->then(static fn (array $data): bool => true);
    }

    // ---- transcode fallback --------------------------------------------

    /**
     * Start (or reuse) a server HLS transcode for an item that can't be
     * direct-played, returning the job (incl. the signed master playlist URL and
     * the ABR ladder's `variants`).
     *
     * `$profile` selects the server-side encode profile / target quality; it
     * defaults to `web` (the master multi-variant ladder — server-driven ABR).
     * A caller that has let the viewer pin a rung passes that rendition id
     * instead (the server clamps unknown/too-high rungs to what it can produce).
     *
     * @return PromiseInterface<TranscodeJob>
     */
    public function startTranscode(string $id, string $profile = 'web'): PromiseInterface
    {
        return $this->authed('POST', '/api/v1/media/' . rawurlencode($id) . '/transcode', ['profile' => $profile])
            ->then(static fn (array $data): TranscodeJob => TranscodeJob::fromArray($data));
    }

    /**
     * Poll a transcode job's readiness (status + playlist_ready + progress).
     *
     * @return PromiseInterface<TranscodeJob>
     */
    public function transcodeStatus(string $jobId): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/transcode/' . rawurlencode($jobId) . '/status')
            ->then(static fn (array $data): TranscodeJob => TranscodeJob::fromArray($data));
    }

    // ---- subtitles -----------------------------------------------------

    /**
     * List an item's text subtitle tracks (for the player's caption toggle).
     *
     * @return PromiseInterface<list<SubtitleTrack>>
     */
    public function subtitleTracks(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/' . rawurlencode($id) . '/subtitles')->then(static function (array $data): array {
            $tracks = [];
            foreach (Coerce::map($data['tracks'] ?? null) as $row) {
                if (is_array($row)) {
                    $tracks[] = SubtitleTrack::fromArray($row);
                }
            }

            return $tracks;
        });
    }

    /**
     * Fetch one subtitle track as raw WebVTT text (a `text/vtt` body, not JSON).
     * Uses the 401 refresh-and-retry path on auth expiry.
     *
     * @return PromiseInterface<string>
     */
    public function subtitleVtt(string $id, int $index): PromiseInterface
    {
        return $this->retryOnAuthError(fn (): PromiseInterface => $this->vttExchange($id, $index));
    }

    /**
     * @return PromiseInterface<string>
     */
    private function vttExchange(string $id, int $index): PromiseInterface
    {
        $headers = ['Accept' => 'text/vtt'];
        if ($this->token !== null) {
            $headers['Authorization'] = $this->token->authorizationHeader();
        }

        return $this->transport->send(
            'GET',
            $this->url('/api/v1/media/' . rawurlencode($id) . '/subtitles/' . $index, []),
            $headers,
            '',
        )->then(
            static function (ResponseInterface $response): string {
                $status = $response->getStatusCode();
                if ($status >= 200 && $status < 300) {
                    $body = (string) $response->getBody();
                    // [finding console-api-001] The subtitle rail's own ceiling,
                    // smaller than the transport's 10 MiB JSON bound that
                    // already held this body in check. Measured on the cast
                    // bytes, not the declared Content-Length, so a lying header
                    // cannot smuggle a bigger file past it. An oversized
                    // caption body is as unusable as an over-cap envelope: it
                    // fails closed with the same typed NetworkError family the
                    // transport's over-cap arm mints — the size diagnostic
                    // rides `previous` to the log, never into the UI.
                    if (strlen($body) > self::MAX_VTT_BYTES) {
                        throw new NetworkError(
                            ExceptionSentences::network(),
                            0,
                            null,
                            new \OverflowException(
                                'WebVTT response body of ' . strlen($body) . ' bytes exceeds maximum of '
                                    . self::MAX_VTT_BYTES . ' bytes',
                            ),
                        );
                    }
                    // [S-api-027 / review console-api-031] Magic sniff: a 2xx
                    // body must actually open with the WebVTT token (an
                    // optional UTF-8 BOM may precede it, per the spec). A
                    // captive-portal or proxy HTML error page arrives with
                    // status 200, and passing it through served it to the
                    // caption renderer as garbled subtitles. Fail closed with
                    // the typed ApiError — the same posture as the JSON
                    // envelope's invalid-data arm.
                    $probe = str_starts_with($body, "\xEF\xBB\xBF") ? substr($body, 3) : $body;
                    if (!str_starts_with($probe, 'WEBVTT')) {
                        throw new ApiError(Lang::t('errors.invalid_response'), $status);
                    }

                    return $body;
                }
                if ($status === 401) {
                    throw new AuthError(Lang::t('api.unauthorized'), 401);
                }
                throw new ApiError(Lang::t('api.subtitle_fetch_failed', ['status' => $status]), $status);
            },
            static fn (\Throwable $error): never => throw $error instanceof ApiError
                ? $error
                : new NetworkError(ExceptionSentences::network(), 0, null, $error),
        );
    }

    // ---- external subtitle search ----------------------------------------

    /**
     * Search for external subtitles for a media item from enabled providers
     * (e.g. OpenSubtitles). Returns candidate tracks that can be downloaded.
     *
     * @param string $mediaId The media item id
     * @param string|null $lang ISO 639-1 language code (e.g. 'en', 'es'); multiple
     *                          languages can be comma-separated (e.g. 'en,es')
     *
     * @return PromiseInterface<list<SubtitleSearchCandidate>>
     */
    public function searchSubtitles(string $mediaId, ?string $lang = null): PromiseInterface
    {
        $query = $lang !== null ? ['lang' => $lang] : [];

        return $this->authed('GET', '/api/v1/media/' . rawurlencode($mediaId) . '/subtitles/search', $query)
            ->then(static function (array $data): array {
                $candidates = [];
                foreach (Coerce::map($data['candidates'] ?? null) as $row) {
                    if (is_array($row)) {
                        $candidates[] = SubtitleSearchCandidate::fromArray($row);
                    }
                }

                return $candidates;
            });
    }

    /**
     * Download and attach an external subtitle for a media item.
     * Returns the internal URL where the downloaded subtitle can be accessed.
     *
     * @param string $mediaId The media item id
     * @param string $provider The subtitle provider name (e.g. 'opensubtitles')
     * @param string $downloadId The provider's download identifier
     * @param string $language ISO 639-1 language code
     * @param string|null $format Optional format hint (e.g. 'srt', 'ass')
     *
     * @return PromiseInterface<string> Path-form serve URL for the attached track;
     *                                  fetch it with the session bearer token (the
     *                                  external route sits under the server's signed-URL
     *                                  gate, which admits an existing session) [S-console-once-15b]
     */
    public function downloadSubtitle(
        string $mediaId,
        string $provider,
        string $downloadId,
        string $language,
        ?string $format = null,
    ): PromiseInterface {
        $body = [
            'provider' => $provider,
            'downloadId' => $downloadId,
            'language' => $language,
        ];
        if ($format !== null) {
            $body['format'] = $format;
        }

        return $this->authed('POST', '/api/v1/media/' . rawurlencode($mediaId) . '/subtitles/download', [], $body)
            ->then(static function (array $data) use ($mediaId): string {
                // Success envelope is {"track": {...}} shaped by StreamTrackShaper
                // (RemoteSubtitleController::mapDownloadResult) — the stream-row id
                // key is `id`; the `stream_id` arms below stay as legacy tolerance.
                // The serve URL follows: /api/v1/media/{id}/subtitles/external/{streamId}
                $trackData = Coerce::map($data['track'] ?? null);
                $streamId = Coerce::str($trackData['id'] ?? ($data['stream_id'] ?? ($trackData['stream_id'] ?? '')));

                return '/api/v1/media/' . rawurlencode($mediaId) . '/subtitles/external/' . rawurlencode($streamId);
            });
    }

    /** @return PromiseInterface<list<ContinueWatchingItem>> */
    public function continueWatching(): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/users/me/continue-watching')->then(static function (array $data): array {
            $items = [];
            foreach (Coerce::map($data['items'] ?? null) as $row) {
                if (is_array($row)) {
                    $items[] = ContinueWatchingItem::fromArray($row);
                }
            }

            return $items;
        });
    }

    /** @return PromiseInterface<list<RecentlyWatchedItem>> */
    public function recentlyWatched(): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/users/me/recently-watched')->then(static function (array $data): array {
            $items = [];
            foreach (Coerce::map($data['items'] ?? null) as $row) {
                if (is_array($row)) {
                    $items[] = RecentlyWatchedItem::fromArray($row);
                }
            }

            return $items;
        });
    }

    /**
     * Removes one row from the active profile's watch history [S-console-once-21].
     *
     * The server scopes this to the SESSION's active profile (S80 law), so the
     * id is always the row's own mediaItemId — never an account-wide guess.
     *
     * @return PromiseInterface<bool>
     */
    public function removeFromHistory(string $mediaItemId): PromiseInterface
    {
        return $this->authed('DELETE', '/api/v1/users/me/history/' . rawurlencode($mediaItemId))
            ->then(static fn (array $data): bool => true);
    }

    /**
     * Clears the active profile's whole watch history [S-console-once-21].
     *
     * @return PromiseInterface<bool>
     */
    public function clearHistory(): PromiseInterface
    {
        return $this->authed('DELETE', '/api/v1/users/me/history')
            ->then(static fn (array $data): bool => true);
    }

    /** @return PromiseInterface<PlaybackInfo> */
    public function playbackInfo(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/' . rawurlencode($id) . '/playback')
            ->then(static fn (array $data): PlaybackInfo => PlaybackInfo::fromArray(Coerce::map($data['playback_info'] ?? null)));
    }

    /**
     * Intro/outro skip markers + chapters for the player's scrubber.
     *
     * A SEPARATE endpoint from {@see playbackInfo()} (which returns media
     * sources): `/playback-info` is a flat `{item_id, intro_marker, outro_marker,
     * chapters, skip_button_spec}` object served by the Application router.
     *
     * @return PromiseInterface<PlaybackMarkers>
     */
    public function playbackMarkers(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/' . rawurlencode($id) . '/playback-info')
            ->then(static fn (array $data): PlaybackMarkers => PlaybackMarkers::fromArray($data));
    }

    /**
     * Trickplay (sprite-preview) URLs for the player's scrubber thumbnail strip.
     *
     * Fetched lazily on first scrub — not on player init — to keep the mount
     * path free of non-critical I/O. Both returned URLs may be null when
     * trickplay has not been generated for the item or the feature is disabled.
     *
     * @return PromiseInterface<Trickplay>
     */
    public function trickplay(string $id): PromiseInterface
    {
        // R-CONSOLE-09: the media-authority clamp needs the configured server
        // host at parse time; captured here so the resolver stays static.
        $base = $this->baseUrl;

        return $this->authed('GET', '/api/v1/media/' . rawurlencode($id) . '/trickplay')
            ->then(static function (array $data) use ($base): Trickplay {
                // The server response is {sprite_url, timeline_url}, each possibly
                // null. ONE parse choke: the DTO boundary sanitizer (Coerce) runs
                // inside fromArray — hostile wire bytes never enter the DTO; the
                // host-trust fold (ServerAuthority) rides the same choke.
                return Trickplay::fromArray($data, $base);
            });
    }

    // ---- download -------------------------------------------------------

    /**
     * Get a signed download URL for a media item.
     *
     * The returned URL is signed and time-limited; open it in a browser or
     * download tool to fetch the file. The server validates the rating cap
     * before minting the URL (over-cap items return 404, not a URL).
     *
     * @return PromiseInterface<string> The signed download URL
     */
    public function downloadMedia(string $mediaId): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/' . rawurlencode($mediaId) . '/download')
            ->then(static function (array $data): string {
                // Mirrors the createPlaylist precedent: a wire shape that
                // cannot carry the promised value is a server contract break,
                // surfaced as the typed ApiError here — never as the empty
                // string Coerce::str() would fold it to, which the download
                // leg would then try to dial as a path.
                $url = Coerce::nstr($data['url'] ?? null);
                if ($url === null) {
                    throw new ApiError(Lang::t('api.download_url_absent'), 500, $data);
                }

                return $url;
            });
    }

    // ---- discovery ----------------------------------------------------

    /**
     * The server-wide "most watched" trending rail — the media items most-watched
     * across the WHOLE server (not per-user), served by `StatsCollector::getTopMedia()`.
     *
     * @return PromiseInterface<list<MediaItem>>
     */
    public function mostWatched(int $limit = 20, int $offset = 0): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/most-watched', [
            'limit' => (string) $limit,
            'offset' => (string) $offset,
        ])->then(static function (array $data): array {
            $items = [];
            foreach (Coerce::map($data['items'] ?? null) as $row) {
                if (is_array($row)) {
                    $items[] = MediaItem::fromArray($row);
                }
            }

            return $items;
        });
    }

    /**
     * The user's personalized "For You" recommendations, as raw server-shaped
     * rows. Row coercion to cards stays screen-side per
     * docs/dev/client-console.md Step 2, so the seam hands back rows, not UI
     * value objects. Rides send() so the client deadline budget applies
     * (finding console-admin-042).
     *
     * @return PromiseInterface<list<array<string, mixed>>>
     */
    public function recommendations(int $limit = 20): PromiseInterface
    {
        return $this->send('GET', '/api/v1/me/recommendations', ['limit' => (string) $limit])
            ->then(static function (array $data): array {
                $rows = [];
                foreach (Coerce::map($data['recommendations'] ?? null) as $row) {
                    if (is_array($row)) {
                        $rows[] = Coerce::map($row);
                    }
                }

                return $rows;
            });
    }

    /**
     * Dismiss a "because you watched" recommendation so it no longer appears.
     *
     * @return PromiseInterface<bool>
     */
    public function dismissRecommendation(string $mediaItemId): PromiseInterface
    {
        return $this->authed('DELETE', '/api/v1/me/recommendations/' . rawurlencode($mediaItemId))
            ->then(static fn (array $data): bool => true);
    }

    /**
     * The user's "next up" list — next unwatched episode for each series they are watching.
     *
     * @return PromiseInterface<list<MediaItem>>
     */
    public function nextUp(): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/users/me/next-up')->then(static function (array $data): array {
            $items = [];
            foreach (Coerce::map($data['items'] ?? null) as $row) {
                if (is_array($row)) {
                    $items[] = MediaItem::fromArray($row);
                }
            }

            return $items;
        });
    }

    // ---- ratings -------------------------------------------------------

    /**
     * All ratings for a media item (TMDB, IMDb, user, aggregated).
     *
     * @return PromiseInterface<MediaRatings>
     */
    public function mediaRatings(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/media/' . rawurlencode($id) . '/ratings')
            ->then(static fn (array $data): MediaRatings => MediaRatings::fromArray($data));
    }

    /**
     * Submit or update the authenticated user's personal rating for a media item.
     * Score is a float from 0.0 to 10.0.
     *
     * @return PromiseInterface<bool>
     */
    public function setMediaRating(string $id, float $score): PromiseInterface
    {
        return $this->authed('POST', '/api/v1/media/' . rawurlencode($id) . '/ratings', [], [
            'score' => $score,
        ])->then(static fn (array $data): bool => true);
    }

    /**
     * Delete the authenticated user's personal rating for a media item (clear).
     *
     * @return PromiseInterface<bool>
     */
    public function deleteMediaRating(string $id): PromiseInterface
    {
        // SINGULAR `/rating` on DELETE — the server registers GET/POST on the
        // plural collection rail and DELETE/PUT on the singular one.
        return $this->authed('DELETE', '/api/v1/media/' . rawurlencode($id) . '/rating')
            ->then(static fn (array $data): bool => true);
    }

    // ---- favorites ----------------------------------------------------

    /**
     * Add a media item to the authenticated user's favorites.
     *
     * @return PromiseInterface<bool>
     */
    public function addFavorite(string $mediaId): PromiseInterface
    {
        return $this->authed('POST', '/api/v1/media/' . rawurlencode($mediaId) . '/favorite')
            ->then(static fn (array $data): bool => true);
    }

    /**
     * Remove a media item from the authenticated user's favorites.
     *
     * @return PromiseInterface<bool>
     */
    public function removeFavorite(string $mediaId): PromiseInterface
    {
        return $this->authed('DELETE', '/api/v1/media/' . rawurlencode($mediaId) . '/favorite')
            ->then(static fn (array $data): bool => true);
    }

    /**
     * The authenticated user's favorited media items, paginated.
     *
     * @return PromiseInterface<MediaPage>
     */
    public function favorites(int $limit = 100, int $offset = 0): PromiseInterface
    {
        $query = ['limit' => $limit, 'offset' => $offset];

        return $this->authed('GET', '/api/v1/users/me/favorites', $query)
            ->then(static fn (array $data): MediaPage => MediaPage::fromArray($data));
    }

    // ---- watched -------------------------------------------------------

    /**
     * Mark a media item as watched.
     *
     * @return PromiseInterface<bool>
     */
    public function markWatched(string $mediaId): PromiseInterface
    {
        return $this->authed('POST', '/api/v1/media/' . rawurlencode($mediaId) . '/watched')
            ->then(static fn (array $data): bool => true);
    }

    /**
     * Mark a media item as unwatched.
     *
     * @return PromiseInterface<bool>
     */
    public function markUnwatched(string $mediaId): PromiseInterface
    {
        return $this->authed('POST', '/api/v1/media/' . rawurlencode($mediaId) . '/unwatched')
            ->then(static fn (array $data): bool => true);
    }

    // ---- likes ---------------------------------------------------------

    /**
     * Set the authenticated user's like level for a media item.
     *
     * The like level is a signed integer on the thumbs axis:
     *   -2 = strongly dislike
     *   -1 = dislike
     *    0 = no opinion / unset
     *    1 = like
     *    2 = love
     *
     * Passing the current value when already at that level toggles back to 0.
     *
     * @param string $mediaId The media item id
     * @param int $value The like level, must be in the range [-2, 2]
     * @return PromiseInterface<bool>
     */
    public function setLike(string $mediaId, int $value): PromiseInterface
    {
        if ($value < -2 || $value > 2) {
            // [review console-api-033] The documented contract is "never
            // throws synchronously" (docs/dev/client-console.md): an
            // out-of-range level rejects with the same
            // InvalidArgumentException instead of throwing at the call site.
            return reject(new \InvalidArgumentException(
                sprintf('Like level must be between -2 and 2, got %d.', $value),
            ));
        }

        return $this->authed('PUT', '/api/v1/media/' . rawurlencode($mediaId) . '/like', [], [
            'level' => $value,
        ])->then(static fn (array $data): bool => true);
    }

    // ---- SyncPlay ------------------------------------------------------

    /**
     * Create a new SyncPlay room.
     *
     * Server vocabulary (SyncPlayController createGroup, re-verified at
     * dispatch): the body is {name, password?, memberName?}. There is NO
     * `is_public` key in the create vocabulary — the pre-cure console POSTed
     * exactly that phantom and zero real access keys, so a group the user
     * believed private was created wide open (finding phlix-console-once-024).
     * Absent-or-null access data is OMITTED, not sent empty: the server type-
     * checks each value and its gate reads a present-but-empty digest as a
     * refusal, while an omitted key takes the honest default (open group,
     * memberName 'Host').
     *
     * @param string|null $password   Plaintext group password (the server's
     *                                admitted legacy shape; it hashes it)
     * @param string|null $memberName Display name for the creating member
     *
     * @return PromiseInterface<SyncPlaySession>
     */
    public function createSyncPlayGroup(string $name, ?string $password = null, ?string $memberName = null): PromiseInterface
    {
        $body = ['name' => $name];
        if ($password !== null && $password !== '') {
            $body['password'] = $password;
        }
        if ($memberName !== null && $memberName !== '') {
            $body['memberName'] = $memberName;
        }

        return $this->authed('POST', '/api/v1/syncplay/groups', [], $body)->then(fn (array $data): SyncPlaySession => SyncPlaySession::fromArray($data, $this->baseUrl()));
    }

    /**
     * List the SyncPlay groups visible to you — the server filters the list
     * to groups whose member you are, plus every group for administrators.
     *
     * @return PromiseInterface<list<SyncPlayGroup>>
     */
    public function listSyncPlayGroups(): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/syncplay/groups')->then(static function (array $data): array {
            /** @var list<SyncPlayGroup> */
            $rooms = [];
            foreach (Coerce::map($data['groups'] ?? null) as $row) {
                if (is_array($row)) {
                    /** @var array<string, mixed> $row */
                    $rooms[] = SyncPlayGroup::fromArray($row);
                }
            }

            return $rooms;
        });
    }

    /**
     * Join an existing SyncPlay room.
     *
     * Server vocabulary (SyncPlayController joinGroup, re-verified at
     * dispatch): the body is {password?, memberName?}. The pre-cure console
     * POSTed this route with NO body at all, so a password-protected group
     * could never be entered over REST (finding phlix-console-once-024).
     * With no access data the request keeps its original byte shape: body
     * null (empty payload, no content-type), which the server reads as the
     * open-group join.
     *
     * @param string|null $password   Plaintext group password (server-admitted
     *                                legacy shape)
     * @param string|null $memberName Display name (server default 'Guest')
     *
     * @return PromiseInterface<SyncPlaySession>
     */
    public function joinSyncPlayGroup(string $roomId, ?string $password = null, ?string $memberName = null): PromiseInterface
    {
        $body = [];
        if ($password !== null && $password !== '') {
            $body['password'] = $password;
        }
        if ($memberName !== null && $memberName !== '') {
            $body['memberName'] = $memberName;
        }

        return $this->authed('POST', '/api/v1/syncplay/groups/' . rawurlencode($roomId) . '/join', [], $body === [] ? null : $body)
            ->then(fn (array $data): SyncPlaySession => SyncPlaySession::fromArray($data, $this->baseUrl()));
    }

    /**
     * Leave the current SyncPlay room.
     *
     * @return PromiseInterface<bool>
     */
    public function leaveSyncPlayGroup(string $roomId): PromiseInterface
    {
        return $this->authed('POST', '/api/v1/syncplay/groups/' . rawurlencode($roomId) . '/leave')
            ->then(static fn (array $data): bool => true);
    }

    // ---- user settings --------------------------------------------------

    /**
     * Fetch the authenticated user's persisted settings from the server.
     *
     * [review console-api-009] This rail used to hand the raw decoded body
     * straight to its caller — the only user-facing read without a Coerce
     * pass — and the boot merge (App::restoreCmd) fed that raw payload into
     * Config::withServerSettings() + save(), so a misbehaving server's
     * control-byte text could reach the persisted config. Every string leaf
     * is now sanitized at the boundary (the json-arm companion to str()) and
     * the known string-valued keys fold through nstr(), so text that
     * neutralises to nothing (or arrives as a non-string) reads as ABSENT
     * downstream instead of as hostile text.
     *
     * @return PromiseInterface<array<array-key, mixed>>
     */
    public function getUserSettings(): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/users/me/settings')->then(static function (array $body): array {
            $clean = self::foldUserSettingStrings(Coerce::sanitizedMap(Coerce::map($body)));
            // The server wraps the map in a `settings` envelope; the bare-body
            // shape stays supported (getPlaybackPreferences' documented
            // degrade), so the fold runs on whichever nesting carries the keys.
            if (isset($clean['settings']) && is_array($clean['settings'])) {
                $clean['settings'] = self::foldUserSettingStrings($clean['settings']);
            }

            return $clean;
        });
    }

    /**
     * Read the playback-relevant subset of the user's persisted settings:
     * `subtitle_mode` (server vocabulary: 'always' / 'only_foreign' / 'none')
     * plus the preferred audio and subtitle language tags. The server answers
     * `GET /api/v1/users/me/settings` with the settings map wrapped in a
     * `settings` envelope; a shape without the envelope degrades to the bare
     * body, and absent keys land as nulls — the caller's nothing-to-honor
     * arm. [phlix-console-once-031, S-console-once-24]
     *
     * @return PromiseInterface<array<string,string|null>>
     */
    public function getPlaybackPreferences(): PromiseInterface
    {
        return $this->getUserSettings()->then(static function (array $body): array {
            $settings = Coerce::map($body['settings'] ?? $body);

            return [
                'subtitle_mode' => Coerce::nstr($settings['subtitle_mode'] ?? null),
                'preferred_audio_language' => Coerce::nstr($settings['preferred_audio_language'] ?? null),
                'preferred_subtitle_language' => Coerce::nstr($settings['preferred_subtitle_language'] ?? null),
            ];
        });
    }

    /**
     * Read the server's ui-theme catalogue: `GET /api/v1/themes` answers with a
     * `themes` envelope of `{id, name, ...}` rows, built-ins first then plugin
     * themes. Only the {id, name} pair rides down — the palette SSOT stays in
     * {@see \Phlix\Console\Ui\Theme}; rows without a usable id are dropped, and
     * a missing envelope shapes the honest empty list. [phlix-console-once-026,
     * S-console-once-19]
     *
     * @return PromiseInterface<list<array{id:string,name:string}>>
     */
    public function getThemes(): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/themes')->then(static function (array $body): array {
            $entries = [];
            foreach (Coerce::map($body['themes'] ?? null) as $row) {
                $rowMap = Coerce::map($row);
                $id = Coerce::nstr($rowMap['id'] ?? null);
                if ($id === null || trim($id) === '') {
                    continue;
                }

                $entries[] = [
                    'id' => trim($id),
                    'name' => Coerce::str($rowMap['name'] ?? null, trim($id)),
                ];
            }

            return $entries;
        });
    }

    /**
     * Persist a full or partial settings map to the server.
     *
     * @param array<string, mixed> $settings
     * @return PromiseInterface<array<array-key, mixed>>
     */
    public function putUserSettings(array $settings): PromiseInterface
    {
        return $this->authed('PUT', '/api/v1/users/me/settings', [], $settings);
    }

    /**
     * Read the caller's live sign-in sessions: `GET /api/v1/auth/sessions`
     * answers with a `sessions` envelope of `{id, current, created_at,
     * last_used_at, device_type, device_name}` rows (the server marks the
     * family the caller authenticated with via `current`; the client never
     * decodes its own token). Rows without a usable id are dropped — a
     * session that cannot be addressed cannot be revoked — and a missing
     * envelope shapes the honest empty list. [phlix-console-once-025,
     * S-console-once-18]
     *
     * @return PromiseInterface<list<array{id:string,current:bool,created_at:?string,last_used_at:?string,device_type:?string,device_name:?string}>>
     */
    public function authSessions(): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/auth/sessions')->then(static function (array $body): array {
            $entries = [];
            foreach (Coerce::map($body['sessions'] ?? null) as $row) {
                $rowMap = Coerce::map($row);
                $id = Coerce::nstr($rowMap['id'] ?? null);
                if ($id === null || trim($id) === '') {
                    continue;
                }

                $entries[] = [
                    'id' => trim($id),
                    'current' => Coerce::bool($rowMap['current'] ?? null),
                    'created_at' => Coerce::nstr($rowMap['created_at'] ?? null),
                    'last_used_at' => Coerce::nstr($rowMap['last_used_at'] ?? null),
                    'device_type' => Coerce::nstr($rowMap['device_type'] ?? null),
                    'device_name' => Coerce::nstr($rowMap['device_name'] ?? null),
                ];
            }

            return $entries;
        });
    }

    /**
     * Revoke one sign-in session by id. The server answers 204 with no body
     * (idempotent: revoking an already-revoked own-family session is also a
     * success); an unknown or foreign-owned id surfaces its 404 error
     * envelope as an ApiError, which the caller renders verbatim.
     * [phlix-console-once-025, S-console-once-18]
     *
     * @return PromiseInterface<bool>
     */
    public function revokeAuthSession(string $id): PromiseInterface
    {
        return $this->authed('DELETE', '/api/v1/auth/sessions/' . rawurlencode($id))
            ->then(static fn (array $data): bool => true);
    }

    // ---- playlists ------------------------------------------------------

    /**
     * The user's playlists (collections).
     *
     * [review console-api-027] Screens dereference $row['id']/['name'] on
     * every row, so the bare Coerce::map pass-through promised a shape it
     * never checked: rows are coerced into the typed triple below and any
     * row without a usable id (non-array junk included) is dropped.
     *
     * @return PromiseInterface<list<array{id:string,name:string,library_id:string}>>
     */
    public function getPlaylists(): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/collections')->then(static function (array $data): array {
            $rows = [];
            foreach (Coerce::map($data['collections'] ?? null) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = Coerce::nstr($row['id'] ?? null);
                if ($id === null) {
                    continue;
                }
                $rows[] = [
                    'id' => $id,
                    'name' => Coerce::str($row['name'] ?? null),
                    'library_id' => Coerce::str($row['library_id'] ?? null),
                ];
            }

            return $rows;
        });
    }

    /**
     * Create a new playlist.
     *
     * @param string $name       Playlist name
     * @param string $libraryId  Library to associate with
     * @return PromiseInterface<string> New playlist ID
     */
    public function createPlaylist(string $name, string $libraryId): PromiseInterface
    {
        return $this->authed('POST', '/api/v1/playlists', [], ['name' => $name, 'library_id' => $libraryId])
            ->then(static function (array $data): string {
                $collection = $data['collection'] ?? null;
                if (!is_array($collection) || !isset($collection['id'])) {
                    throw new ApiError(Lang::t('api.playlist_id_absent'), 500, $data);
                }

                return Coerce::str($collection['id']);
            });
    }

    /**
     * A single playlist with its items.
     *
     * @return PromiseInterface<list<MediaItem>>
     */
    public function getPlaylist(string $id): PromiseInterface
    {
        return $this->authed('GET', '/api/v1/collections/' . rawurlencode($id))
            ->then(static function (array $data): array {
                $items = [];
                foreach (Coerce::map($data['items'] ?? null) as $row) {
                    if (is_array($row)) {
                        $items[] = MediaItem::fromArray($row);
                    }
                }

                return $items;
            });
    }

    /**
     * Add a media item to a playlist.
     *
     * @param string $playlistId  The playlist/collection id
     * @param string $mediaId     The media item id to add
     * @return PromiseInterface<bool>
     */
    public function addPlaylistItem(string $playlistId, string $mediaId): PromiseInterface
    {
        return $this->authed('POST', '/api/v1/collections/' . rawurlencode($playlistId) . '/items/' . rawurlencode($mediaId))
            ->then(static fn (array $data): bool => true);
    }

    /**
     * Remove a media item from a playlist.
     *
     * @param string $playlistId  The playlist/collection id
     * @param string $mediaId     The media item id to remove
     * @return PromiseInterface<bool>
     */
    public function removePlaylistItem(string $playlistId, string $mediaId): PromiseInterface
    {
        return $this->authed('DELETE', '/api/v1/collections/' . rawurlencode($playlistId) . '/items/' . rawurlencode($mediaId))
            ->then(static fn (array $data): bool => true);
    }

    /**
     * Delete a playlist (collection).
     *
     * @param string $playlistId  The playlist/collection id to delete
     * @return PromiseInterface<bool>
     */
    public function deletePlaylist(string $playlistId): PromiseInterface
    {
        return $this->authed('DELETE', '/api/v1/collections/' . rawurlencode($playlistId))
            ->then(static fn (array $data): bool => true);
    }

    // ---- admin seam ----------------------------------------------------

    /**
     * The single public authed-JSON seam admin code uses: an authed request that
     * attaches the Bearer token, refreshes-and-retries once on a 401, and resolves
     * the decoded JSON body. Admin clients ({@see \Phlix\Console\Api\Admin\AdminClient})
     * call this rather than reaching into the private {@see authed()} internal.
     *
     * When the client carries a per-request deadline (constructor argument or
     * {@see setDeadline()} — the admin surfaces get one from
     * {@see \Phlix\Console\Api\Admin\AdminClientFactory}) the WHOLE ladder is
     * bounded by it: first leg, the 401 refresh and the retried leg together
     * must settle inside the budget, or the promise rejects with a typed
     * {@see NetworkError} [finding console-admin-042]. The budget sits on the
     * ladder, not on one leg, because the refresh-and-retry path can double
     * the wall time of a request and the transport's own per-hop header
     * timeout bounds neither the retry nor the refresh round-trip. Expiry
     * cancels the in-flight ladder where the chain supports it, so a stalled
     * socket is torn down rather than left to drain; a leg that settles after
     * the deadline already rejected stays inert — no screen handler runs for
     * it, and no token is applied from it (the generation guards in
     * retryOnAuthError/refresh() still apply).
     *
     * @param array<string,scalar|list<string>> $query
     * @param array<string,mixed>|null          $body
     * @return PromiseInterface<array<array-key,mixed>>
     */
    public function send(string $method, string $path, array $query = [], ?array $body = null): PromiseInterface
    {
        $ladder = $this->authed($method, $path, $query, $body);
        if ($this->deadlineSeconds === null) {
            return $ladder;
        }

        return \React\Promise\Timer\timeout($ladder, $this->deadlineSeconds)
            ->otherwise(static function (\Throwable $error): never {
                // [finding console-api-046] Two timeout classes land here: this
                // wrapper's own (react's) and the transport's sugar-async
                // deadline rejection, which now carries its operation label as
                // data. Both are a time bound, so both take the same typed arm.
                if ($error instanceof TimeoutException || $error instanceof AsyncTimeoutException) {
                    // Typed timeout, not a raw timer error: the screens' error
                    // arms classify through the ApiError family, and the
                    // NetworkError docblock already owns the timeout case —
                    // ExceptionSentences renders the curated network sentence
                    // and logs the timer detail instead of leaking it as an
                    // "unexpected error".
                    throw new NetworkError(ExceptionSentences::network(), 0, null, $error);
                }

                throw $error;
            });
    }

    // ---- internals -----------------------------------------------------

    /**
     * An authed request that refreshes up front when the bearer's known expiry
     * has arrived, and refreshes-and-retries once on a 401.
     *
     * [review console-api-032] Thin adapter over the shared retryOnAuthError
     * kernel — it used to carry its own near-verbatim copy of the ladder.
     *
     * @param array<string,scalar|list<string>> $query
     * @param array<string,mixed>|null          $body
     * @return PromiseInterface<array<array-key,mixed>>
     */
    private function authed(string $method, string $path, array $query = [], ?array $body = null): PromiseInterface
    {
        return $this->retryOnAuthError(
            fn (): PromiseInterface => $this->exchange($method, $path, $query, $body, auth: true),
        );
    }

    /**
     * A failure that settles after setBaseUrl() switched servers belongs to
     * the OLD connection. An AuthError from it must not reach the App as a
     * "session expired" for the NEW server (it would bounce the user to
     * login), so it is re-typed as a non-auth ApiError [CON-S7].
     */
    private static function rejectIfServerChanged(\Throwable $error, int $startedOn, int $now): void
    {
        if ($startedOn !== $now && $error instanceof AuthError) {
            throw new ApiError(Lang::t('api.server_changed'), 0, null, $error);
        }
    }

    /**
     * Refresh a bearer whose own recorded expiry has arrived, then retry a
     * promise once on a 401 by refreshing the token first.
     *
     * [review console-api-032] Shared kernel of authed() and subtitleVtt():
     * the two used to be near-verbatim twins of this ladder (generation
     * capture, [CON-S7] server-switch guards, single refresh-and-retry);
     * one body now carries those semantics for both callers. The up-front
     * expiry gate sits here rather than in either caller for the same reason
     * the ladder does — a bearer is a bearer on both paths, so a near-expiry
     * session must not earn a 401 round-trip on one of them.
     *
     * @template T
     * @param \Closure(): PromiseInterface<T> $produce
     * @return PromiseInterface<T>
     */
    private function retryOnAuthError(\Closure $produce): PromiseInterface
    {
        $generation = $this->generation;

        // [finding console-api-029] Every leg of the ladder sits BEHIND the
        // expiry gate, the retried leg included: after a refresh the new
        // bundle's expiry is in the future, so the gate is inert there unless
        // the server handed back a bearer that is already near its end.
        $dial = fn (): PromiseInterface => $this->refreshKnownExpiry()
            ->then(static fn (): PromiseInterface => $produce());

        return $dial()->then(
            null,
            function (\Throwable $error) use ($dial, $generation): PromiseInterface {
                self::rejectIfServerChanged($error, $generation, $this->generation);

                if ($error instanceof AuthError && ($this->token?->hasRefreshToken() ?? false)) {
                    return $this->refresh()->then(
                        function () use ($dial, $generation): PromiseInterface {
                            // [review console-api-022] The retried leg carries
                            // the same [CON-S7] generation recheck as the first
                            // leg and the refresh-failure arm: a setBaseUrl()
                            // landing between the refresh and this retry (or
                            // while it is in flight) makes its 401 a stale
                            // wrong-server artifact — the dial below goes out
                            // to the NEW base URL with the PREVIOUS server's
                            // rotated bearer — never an expiry of the new
                            // server's session.
                            return $dial()->otherwise(
                                function (\Throwable $retryError) use ($generation): never {
                                    self::rejectIfServerChanged($retryError, $generation, $this->generation);

                                    throw $retryError;
                                },
                            );
                        },
                        function (\Throwable $refreshError) use ($generation): never {
                            // The server switched while the refresh was in
                            // flight: this is the OLD server's failure, not
                            // an expiry of the NEW server's session [CON-S7].
                            self::rejectIfServerChanged($refreshError, $generation, $this->generation);

                            if ($refreshError instanceof ApiError && $refreshError->statusCode === self::RATE_LIMITED) {
                                // [finding console-api-008] A REFRESH that got
                                // 429-ed is backoff pressure, not a dead
                                // session: laundering it into the 401
                                // AuthError family would bounce the user to
                                // the login screen over a rate-limit burst.
                                // Surface the typed 429 (with its hint) and
                                // leave the stored tokens alone.
                                throw $refreshError;
                            }

                            throw new AuthError(Lang::t('auth.session_expired'), 401, null, $refreshError);
                        },
                    );
                }

                throw $error;
            },
        );
    }

    /**
     * [finding console-api-029] Exchange the refresh token for a fresh bearer
     * BEFORE the dial when the bearer the client is about to send has recorded
     * an expiry that has arrived (or is inside {@see TokenBundle::isExpired()}'s
     * skew) — so a session that is known to be over never spends a round-trip
     * learning that from the server.
     *
     * Resolves immediately (and the request goes out untouched) when the gate
     * cannot predict anything: no bundle, a bundle with no recorded expiry
     * (`expires_in` absent on the wire — the field stays advisory for those
     * servers, [CON-41]), a bearer still comfortably fresh, or a bundle with
     * no refresh token to heal it. The 401 ladder in
     * {@see self::retryOnAuthError()} remains the recovery path for every
     * rejection this check cannot see coming: a server-side revocation, a
     * clock the client disagrees with, an unknown expiry.
     *
     * A refresh that FAILS here does not decide the request: the error is
     * logged and swallowed, and the dial goes out with the bearer already in
     * hand so the ladder below runs the recovery it owns — including the
     * [finding console-api-008] rule that a 429-ed refresh is backoff pressure
     * rather than a dead session. Typing that failure a second time up here
     * would put a second copy of the refresh-error taxonomy on the dial path,
     * which is how the twins in console-api-032 started; the price of the
     * single copy is one wasted round-trip in the rare case where the
     * proactive refresh was already doomed.
     *
     * @return PromiseInterface<mixed>
     */
    private function refreshKnownExpiry(): PromiseInterface
    {
        // Spelled-out null comparison, same shape as refresh() [review
        // console-api-022]: a signed-out client reaches this gate on every
        // authed dial, and a ?-> chain combined with || trips phpstan's
        // nullsafe.neverNull.
        $token = $this->token;
        if ($token === null || !$token->hasRefreshToken() || !$token->isExpired()) {
            return resolve(null);
        }

        return $this->refresh()->then(
            static fn (TokenBundle $bundle): null => null,
            static function (\Throwable $error): null {
                error_log('ApiClient: proactive refresh of an expired bearer failed: ' . $error->getMessage(), 0);

                return null;
            },
        );
    }

    /**
     * Perform one request and decode the JSON body, mapping a non-2xx status to
     * a typed error, and a transport failure or an unparseable 2xx body
     * [review CON-6] to a {@see NetworkError}.
     *
     * The write path is symmetric with the read path: a request body that
     * cannot be encoded at all rejects with a typed {@see ApiError} without
     * ever reaching the transport [review console-api-011].
     *
     * @param array<string,scalar|list<string>> $query
     * @param array<string,mixed>|null          $body
     * @return PromiseInterface<array<array-key,mixed>>
     */
    private function exchange(string $method, string $path, array $query, ?array $body, bool $auth): PromiseInterface
    {
        $headers = ['Accept' => 'application/json'];
        $payload = '';
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            try {
                // [review console-api-011] JSON_THROW_ON_ERROR: unguarded, an
                // unencodable body (invalid UTF-8 round-tripped from server
                // text, a non-finite float) made json_encode return false and
                // the (string) cast POST a silently EMPTY body — the mutation
                // was lost and the server 400s opaquely. The encode now
                // rejects with a typed ApiError BEFORE any dial is issued,
                // and the JsonException diagnostic rides the previous chain
                // to the log only (ExceptionSentences doctrine).
                $payload = json_encode($body, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                return reject(new ApiError(Lang::t('api.request_failed'), 0, null, $error));
            }
        }
        if ($auth && $this->token !== null) {
            $headers['Authorization'] = $this->token->authorizationHeader();
        }

        return $this->transport->send($method, $this->url($path, $query), $headers, $payload)->then(
            static fn (ResponseInterface $response): array => self::decode($response),
            static fn (\Throwable $error): never => throw $error instanceof ApiError
                ? $error
                : new NetworkError(ExceptionSentences::network(), 0, null, $error),
        );
    }

    /**
     * Decodes an HTTP response and unwraps the standard API envelope.
     *
     * For 2xx responses: if the body contains {success:false}, throws ApiError with
     * the message from the "message" or "error" key. If {success:true,data:...} is
     * present, returns only the "data" key — whose value must itself be an array,
     * or the call fails closed with a typed ApiError [review console-api-012].
     * Bare objects and arrays pass through
     * unchanged — a top-level JSON LIST therefore keeps its integer keys, which is
     * why the declared shape is array-key, not string (callers reaching for named
     * keys guard with `?? null` and Coerce::map; the annotation states the same
     * contract those guards already honour [review console__srphp #7 / CU-045]).
     *
     * For 4xx/5xx responses: throws ApiError (or AuthError on 401) using the "error"
     * key as message, or a generic fallback.
     *
     * Fail closed on an unparseable 2xx body [review CON-6]: a genuinely empty
     * (or whitespace-only) body is an empty success payload and resolves [],
     * but a non-empty body that is not valid JSON (a captive portal, a proxy
     * error page, a truncated stream) is NOT a success — it rejects with a
     * {@see NetworkError} carrying the curated {@see ExceptionSentences::network()}
     * sentence, and the "invalid JSON" diagnostic rides the previous chain to
     * the log only (the ExceptionSentences doctrine; precedent: the bin/phlix
     * selftest decode-ok check, which FAILs the same body). The same curated
     * family rejects a VALID-JSON scalar body (a bare 42/"hello"/true/null):
     * only ''/whitespace folds to the empty success [review console-api-013].
     * The emptiness trim copy is confined to the json_decode failure path so
     * healthy bodies never pay it [review console-api-017], and the body
     * attached to every thrown error has its string leaves display-sanitized
     * at throw time [review console-api-044]. The single exempt
     * caller is the logout ack ladder ($ackOnly), where an HTML 200 is the
     * followed 302 to /login and is a documented success (see logoutAt()).
     *
     * @param bool $ackOnly the caller only needs the acknowledgement, so an
     *                      unparseable 2xx resolves [] instead of rejecting
     *
     * @return array<array-key,mixed>
     * @throws ApiError
     * @throws AuthError
     * @throws NetworkError on a non-empty 2xx body that is not valid JSON
     */
    private static function decode(ResponseInterface $response, bool $ackOnly = false): array
    {
        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            // [review console-api-017] The full-body trim copy is confined to
            // this failure path: a healthy response never pays it. Empty and
            // whitespace-only bodies both land here (json_decode rejects
            // them) and fold to the empty success payload the docblock
            // sanctions.
            if (trim($raw) !== '' && $status >= 200 && $status < 300 && !$ackOnly) {
                throw new NetworkError(
                    ExceptionSentences::network(),
                    0,
                    null,
                    new \UnexpectedValueException(
                        "invalid JSON in HTTP {$status} response body: {$e->getMessage()}",
                        0,
                        $e,
                    ),
                );
            }
            // Whitespace-only (a sanctioned empty payload), or a non-2xx whose
            // status already fails the call: the generic
            // Lang::t('api.request_failed_status') fallback below names it.
            $decoded = [];
        }

        if (!is_array($decoded)) {
            // [review console-api-013] Valid JSON that is not an object or
            // array (a bare 42, "hello", true or null) is NOT a payload:
            // only ''/whitespace folds to the empty success []. A scalar 2xx
            // is as unusable as a captive-portal page, so it rejects with the
            // same curated NetworkError family the JsonException arm mints;
            // the type diagnostic rides the previous chain to the log only.
            if ($status >= 200 && $status < 300 && !$ackOnly) {
                throw new NetworkError(
                    ExceptionSentences::network(),
                    0,
                    null,
                    new \UnexpectedValueException(
                        'expected a JSON object or array in HTTP ' . $status
                            . ' response body, got ' . get_debug_type($decoded),
                    ),
                );
            }
            $decoded = [];
        }
        $verdict = Envelope::classify($status, $decoded);

        if ($status >= 200 && $status < 300) {
            // [S-api-18] The classification decision itself — which envelope
            // category a decoded body lands in, which server-supplied string
            // it nominates, and what payload to carry forward — is the shared
            // kernel's: {@see \Phlix\Shared\Http\Envelope::classify()}, the
            // parse twin of ErrorEnvelope. Everything below this line is pure
            // CONSUMER policy the kernel deliberately leaves open (its
            // docblock names the boundary): display sanitization, the curated
            // fallback copies, and the typed-error taxonomy.
            switch ($verdict['kind']) {
                case Envelope::KIND_UNWRAP:
                    return $verdict['payload'];

                case Envelope::KIND_INVALID_DATA:
                    // [review console-api-012] The kernel reads
                    // {success:true,data:<non-array>} as a server contract
                    // break, not a payload: it fails closed with the typed
                    // ApiError (like the JsonException arm's posture) instead
                    // of escaping as a raw TypeError through every consumer's
                    // instanceof cascade.
                    throw new ApiError(
                        Lang::t('errors.invalid_response'),
                        $status,
                        self::sanitizeDisplayLeaves($verdict['payload']),
                        errorCode: self::serverErrorCode($decoded),
                    );

                case Envelope::KIND_ERROR:
                    $message = $verdict['message'] !== null
                        ? Sanitize::untrustedForDisplay($verdict['message'])
                        : Lang::t('api.request_failed');
                    throw new ApiError(
                        $message,
                        $status,
                        self::sanitizeDisplayLeaves($verdict['payload']),
                        errorCode: self::serverErrorCode($decoded),
                    );

                default:
                    // Envelope::KIND_BARE: bare objects and arrays pass
                    // through unchanged — a top-level JSON LIST keeps its
                    // integer keys.
                    return $verdict['payload'];
            }
        }

        // Non-2xx is always an ERROR verdict in the kernel's table, with the
        // `error` member as the sole nomination; the status-band fallback
        // copy and the 401/429 specializations below are consumer taxonomy.
        $message = $verdict['message'] !== null
            ? Sanitize::untrustedForDisplay($verdict['message'])
            : Lang::t('api.request_failed_status', ['status' => $status]);

        if ($status === 401) {
            throw new AuthError(
                $message,
                401,
                self::sanitizeDisplayLeaves($decoded),
                errorCode: self::serverErrorCode($decoded),
            );
        }

        $body = self::sanitizeDisplayLeaves($decoded);
        if ($status === self::RATE_LIMITED) {
            // [finding console-api-008] The transport already retried once on
            // the server's Retry-After hint; a 429 that still reaches here is
            // real backoff pressure and the callers (stores, refresh/authed
            // paths) deserve the hint the server sent, not just the status.
            // Surface it on the typed error body under a reserved key.
            // [finding console-api-016] The hint is read off the RESPONSE at
            // its law home, not through the production transport's static: a
            // 429 scripted through FakeTransport (or any other transport)
            // carries its hint to decode exactly as the browser's does, so the
            // client kernel names nothing behind its own seam.
            $hint = RetryAfterHint::secondsFrom($response);
            if ($hint !== null) {
                $body += ['retry_after_seconds' => $hint];
            }
        }

        throw new ApiError($message, $status, $body, errorCode: self::serverErrorCode($decoded));
    }

    /**
     * [console-once-034] The server's stable machine code: the top-level
     * `code` member of the error envelope (AuthController sends it alongside
     * `error`, e.g. `auth.invalid_credentials`). Only a string qualifies —
     * a numeric or nested `code` is not the wire contract — and absence is
     * null, never a fabricated code. This rides the typed error as an
     * additive property; message rendering is untouched.
     *
     * @param array<array-key,mixed> $decoded
     */
    private static function serverErrorCode(array $decoded): ?string
    {
        $code = $decoded['code'] ?? null;

        return is_string($code) ? $code : null;
    }

    /**
     * [review console-api-044] decode() hands the server body to every thrown
     * ApiError/AuthError as its `body:` member; the message gets
     * {@see Sanitize::untrustedForDisplay()} but raw leaves would defer that
     * boundary to every consumer. Sanitize each string leaf recursively at
     * throw time (the error path has no perf pressure) so a screen echoing
     * `$error->body['detail']` cannot bypass the display sanitizer.
     *
     * @param array<array-key,mixed> $body
     * @return array<array-key,mixed>
     */
    private static function sanitizeDisplayLeaves(array $body): array
    {
        array_walk_recursive($body, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = Sanitize::untrustedForDisplay($value);
            }
        });

        return $body;
    }

    /**
     * [review console-api-009] Fold the known string-valued keys of a
     * per-user settings map through {@see Coerce::nstr()} — the same
     * absent-is-null law the sibling reads apply locally. A key carrying a
     * non-string, or text that the display sanitizer neutralises to nothing,
     * becomes an explicit null: absent text, never hostile text. Unknown keys
     * (and the numeric `max_streams` / `max_bitrate` arms) pass through with
     * their sanitized-tree types intact.
     *
     * @param array<array-key, mixed> $settings
     * @return array<array-key, mixed>
     */
    private static function foldUserSettingStrings(array $settings): array
    {
        foreach (self::USER_SETTINGS_STRING_KEYS as $key) {
            if (array_key_exists($key, $settings)) {
                $settings[$key] = Coerce::nstr($settings[$key]);
            }
        }

        return $settings;
    }

    /**
     * @param array<string,scalar|list<string>> $query
     */
    private function url(string $path, array $query): string
    {
        $url = $this->baseUrl . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        return $url;
    }

    /**
     * Parse a login/register/refresh success payload into a trusted
     * {@see TokenBundle}, applying the two guards the auth family shares:
     *
     *  - generation [review console-api-003]: if the connection switched
     *    (setBaseUrl) while the request was in flight, the bundle belongs to
     *    the OLD server and must never be applied or persisted under the NEW
     *    server's identity — the same drop refresh() already honoured;
     *  - well-formedness [review console-api-004]: a 2xx without an access
     *    token (e.g. `{"success":true,"data":{}}`) is not a session — folding
     *    it to an all-empty bundle and storing it would wipe the user's
     *    tokens from a single crafted response. It rejects with a typed
     *    AuthError and the stored token stays untouched.
     *
     * @param array<array-key,mixed> $data      the decoded success payload
     * @param int                    $generation the connection generation the request started on
     * @param string                 $operation  localized human label for the auth flow (error prose) [S-api-005]
     *
     * @throws AuthError when either guard trips — nothing is applied in that case
     */
    private function parseAuthBundle(array $data, int $generation, string $operation): TokenBundle
    {
        if ($generation !== $this->generation) {
            throw new AuthError(Lang::t('api.server_changed_during', ['operation' => $operation]), 401);
        }

        $bundle = TokenBundle::fromAuthResponse($data);
        if (!$bundle->isValid()) {
            throw new AuthError(Lang::t('api.invalid_token_bundle_during', ['operation' => $operation]), 401);
        }

        return $bundle;
    }

    private function applyToken(TokenBundle $bundle): void
    {
        $this->token = $bundle;
        if ($this->onTokenChanged === null) {
            return;
        }

        try {
            ($this->onTokenChanged)($bundle);
        } catch (\Throwable $error) {
            // A throwing persistence hook must not strand the auth promise or
            // undo an otherwise-good session: the in-memory token above is
            // already applied, the failure is logged loudly on stderr
            // [review console-api-014]. (AuthStore's own hook already swallows
            // disk hiccups; this belt covers every registrant alike.)
            error_log('ApiClient::onTokenChanged hook failed: ' . $error->getMessage(), 0);
        }
    }
}
