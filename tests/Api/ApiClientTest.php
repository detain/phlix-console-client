<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\AuthResult;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\Api\NetworkError;
use Phlix\Console\Api\Dto\Album;
use Phlix\Console\Api\Dto\Audiobook;
use Phlix\Console\Api\Dto\AudiobookChapter;
use Phlix\Console\Api\Dto\AudiobookPage;
use Phlix\Console\Api\Dto\AudiobookProgress;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Api\Dto\Book;
use Phlix\Console\Api\Dto\BookPage;
use Phlix\Console\Api\Dto\ContinueWatchingItem;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Api\Dto\Photo;
use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\Api\Dto\PlaybackInfo;
use Phlix\Console\Api\Dto\PlaybackMarkers;
use Phlix\Console\Api\Dto\ShuffleResult;
use Phlix\Console\Api\Dto\SubtitleSearchCandidate;
use Phlix\Console\Api\Dto\SubtitleTrack;
use Phlix\Console\Api\Dto\TranscodeJob;
use Phlix\Console\Api\Dto\Trickplay;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class ApiClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Login/refresh response fixture. */
    private function authResponse(string $access = 'access-1', string $refresh = 'refresh-1'): array
    {
        return [
            'access_token' => $access,
            'refresh_token' => $refresh,
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'user' => ['id' => 'u1', 'username' => 'joe', 'email' => 'joe@x.tld', 'is_admin' => 0, 'status' => 'active'],
        ];
    }

    // ---- login ---------------------------------------------------------

    public function testLoginSucceedsAndStoresToken(): void
    {
        $t = (new FakeTransport())->json(200, $this->authResponse());
        $client = new ApiClient(self::BASE, $t);

        $result = $this->await($client->login('joe', 'secret'));

        self::assertInstanceOf(AuthResult::class, $result);
        self::assertSame('joe', $result->user->username);
        self::assertSame('access-1', $result->tokens->accessToken);
        self::assertSame('access-1', $client->token()?->accessToken, 'token is stored on the client');

        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertSame(self::BASE . '/api/v1/auth/login', $req['url']);
        self::assertArrayNotHasKey('Authorization', $req['headers'], 'login is unauthenticated');
        self::assertSame(['username' => 'joe', 'password' => 'secret'], json_decode($req['body'], true));
    }

    public function testLoginWithEmailAlsoSendsEmailField(): void
    {
        $t = (new FakeTransport())->json(200, $this->authResponse());
        $client = new ApiClient(self::BASE, $t);

        $this->await($client->login('joe@x.tld', 'pw'));

        $body = json_decode($t->requestAt(0)['body'], true);
        self::assertSame('joe@x.tld', $body['username']);
        self::assertSame('joe@x.tld', $body['email']);
    }

    public function testLoginFiresTokenChangedCallback(): void
    {
        $t = (new FakeTransport())->json(200, $this->authResponse());
        $client = new ApiClient(self::BASE, $t);
        $saved = null;
        $client->onTokenChanged(function (TokenBundle $b) use (&$saved): void {
            $saved = $b;
        });

        $this->await($client->login('joe', 'pw'));

        self::assertSame('access-1', $saved?->accessToken);
    }

    public function testLoginInvalidCredentialsRejectsWithAuthError(): void
    {
        $t = (new FakeTransport())->json(401, ['error' => 'Invalid username or password']);
        $client = new ApiClient(self::BASE, $t);

        $error = $this->awaitError($client->login('joe', 'bad'));

        self::assertInstanceOf(AuthError::class, $error);
        self::assertSame('Invalid username or password', $error->getMessage());
        self::assertSame(401, $error->statusCode);
    }

    public function testLoginPendingAccountRejectsWithPlainApiError(): void
    {
        $t = (new FakeTransport())->json(403, ['error' => 'Account is pending approval', 'code' => 'account_pending']);
        $client = new ApiClient(self::BASE, $t);

        $error = $this->awaitError($client->login('joe', 'pw'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertNotInstanceOf(AuthError::class, $error, '403 must not be treated as a refreshable 401');
        self::assertSame('Account is pending approval', $error->getMessage());
        self::assertSame(403, $error->statusCode);
    }

    // ---- register -------------------------------------------------------

    public function testRegisterSucceedsAndStoresToken(): void
    {
        $t = (new FakeTransport())->json(200, $this->authResponse());
        $client = new ApiClient(self::BASE, $t);

        $result = $this->await($client->register('newuser', 'new@example.com', 'secretpassword'));

        self::assertInstanceOf(AuthResult::class, $result);
        self::assertSame('joe', $result->user->username);
        self::assertSame('access-1', $result->tokens->accessToken);
        self::assertSame('access-1', $client->token()?->accessToken, 'token is stored on the client');

        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertSame(self::BASE . '/api/v1/auth/register', $req['url']);
        self::assertArrayNotHasKey('Authorization', $req['headers'], 'register is unauthenticated');
        $body = json_decode($req['body'], true);
        self::assertSame('newuser', $body['username']);
        self::assertSame('new@example.com', $body['email']);
        self::assertSame('secretpassword', $body['password']);
    }

    public function testRegisterUsernameTakenRejectsWithApiError(): void
    {
        // Server returns 400 Bad Request with a descriptive message for username conflicts.
        $t = (new FakeTransport())->json(400, ['error' => 'Username already taken']);
        $client = new ApiClient(self::BASE, $t);

        $error = $this->awaitError($client->register('existing', 'new@example.com', 'pw'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(400, $error->statusCode);
        self::assertSame('Username already taken', $error->getMessage());
    }

    public function testRegisterEmailAlreadyRegisteredRejectsWithApiError(): void
    {
        // Server returns 400 Bad Request when the email address is already in use.
        $t = (new FakeTransport())->json(400, ['error' => 'Email already registered']);
        $client = new ApiClient(self::BASE, $t);

        $error = $this->awaitError($client->register('newuser', 'existing@example.com', 'pw'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(400, $error->statusCode);
        self::assertSame('Email already registered', $error->getMessage());
    }

    public function testRegisterPasswordTooWeakRejectsWithApiError(): void
    {
        $t = (new FakeTransport())->json(400, ['error' => 'Password is too weak: must be at least 8 characters']);
        $client = new ApiClient(self::BASE, $t);

        $error = $this->awaitError($client->register('newuser', 'new@example.com', 'weak'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(400, $error->statusCode);
        self::assertSame('Password is too weak: must be at least 8 characters', $error->getMessage());
    }

    public function testRegisterDisabledRejectsWithApiError(): void
    {
        // Server returns 403 with the 'auth.signups_disabled' error code when
        // self-service registration is disabled by the admin setting.
        $t = (new FakeTransport())->json(403, ['error' => 'Signups are currently disabled.', 'code' => 'auth.signups_disabled']);
        $client = new ApiClient(self::BASE, $t);

        $error = $this->awaitError($client->register('newuser', 'new@example.com', 'password123'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(403, $error->statusCode);
        self::assertSame('Signups are currently disabled.', $error->getMessage());
        self::assertSame('auth.signups_disabled', $error->body['code']);
    }

    public function testRegisterApprovalRequiredRejectsWithApiError(): void
    {
        // Server returns 202 Accepted with status=pending when approval is required.
        // The client surfaces this as an ApiError (not a success) so the caller can
        // display the appropriate pending-approval message.
        $t = (new FakeTransport())->json(202, ['status' => 'pending', 'message' => 'Your account is pending approval.', 'user' => null]);
        $client = new ApiClient(self::BASE, $t);

        $error = $this->awaitError($client->register('newuser', 'new@example.com', 'password123'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(202, $error->statusCode);
        self::assertSame('Your account is pending approval.', $error->getMessage());
        self::assertSame('pending', $error->body['status']);
    }

    public function testRegisterPasswordNeverAppearsInErrorMessage(): void
    {
        // The password must never be echoed back in any error response.
        // This test proves it by attempting registration with every error type and
        // verifying the password string is absent from all error messages and bodies.
        $secretPassword = 'SuperSecret!@#123';

        $cases = [
            ['Username already taken', 400],
            ['Email already registered', 400],
            ['Password is too weak: must be at least 8 characters', 400],
            ['Registration is disabled', 403],
            ['Your account is pending approval.', 202],
        ];

        foreach ($cases as [$serverMessage, $statusCode]) {
            $body = $statusCode === 202
                ? ['status' => 'pending', 'message' => $serverMessage, 'user' => null]
                : ['error' => $serverMessage];

            $t = (new FakeTransport())->json($statusCode, $body);
            $client = new ApiClient(self::BASE, $t);

            $error = $this->awaitError($client->register('testuser', 'test@example.com', $secretPassword));

            self::assertInstanceOf(ApiError::class, $error);
            self::assertStringNotContainsString($secretPassword, $error->getMessage(), 'Password must not appear in error message');
            self::assertStringNotContainsString($secretPassword, json_encode($error->body), 'Password must not appear in error body');
        }
    }

    // ---- authed reads --------------------------------------------------

    public function testMeSendsBearerAndMapsUser(): void
    {
        $t = (new FakeTransport())->json(200, ['user' => ['id' => 'u1', 'username' => 'joe', 'is_admin' => 1, 'status' => 'active']]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('tok-abc', 'ref', 'Bearer', null));

        $user = $this->await($client->me());

        self::assertInstanceOf(AuthUser::class, $user);
        self::assertTrue($user->isAdmin);
        self::assertSame('Bearer tok-abc', $t->requestAt(0)['headers']['Authorization']);
    }

    public function testMyServersHitsEndpointAndMapsTheList(): void
    {
        // Rows re-vendored to hub truth [review w01L2console C1 family]: the
        // hub returns camelCase ServerInfoDto payloads (src/Hub/ServerInfoDto
        // ::toPayload) — the old {hub_id,name,url} fixture was fabricated and
        // the endpoint gained its first PRODUCTION caller (the invite-create
        // path reads `serverId`), so the suite must feed real bytes.
        $t = (new FakeTransport())->json(200, ['servers' => [
            ['serverId' => 'h1', 'serverName' => 'Main Server', 'status' => 'active', 'libraryCount' => 4],
            ['serverId' => 'h2', 'serverName' => 'Backup', 'status' => 'stale', 'libraryCount' => 1],
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('tok-abc', 'ref', 'Bearer', null));

        $servers = $this->await($client->myServers());

        self::assertCount(2, $servers);
        self::assertSame('h1', $servers[0]['serverId']);
        self::assertSame('Main Server', $servers[0]['serverName']);
        self::assertSame('active', $servers[0]['status']);
        self::assertSame('h2', $servers[1]['serverId']);

        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertSame(self::BASE . '/api/v1/me/servers', $req['url']);
        self::assertSame('Bearer tok-abc', $req['headers']['Authorization']);
    }

    // ---- user settings ingest [review console-api-009] ------------------

    public function testGetUserSettingsSanitisesAndFoldsKnownStringKeys(): void
    {
        // The rail used to hand the raw decoded body to its caller; every
        // string leaf is sanitized at the boundary now, and the known
        // string-valued keys fold through nstr() so a pure-control value reads
        // as ABSENT (null) downstream rather than as hostile text.
        $t = (new FakeTransport())->json(200, ['settings' => [
            'theme' => "\x01junk",
            'subtitle_mode' => "\x1b[31malways\x1b[0m",
            'preferred_audio_language' => "\x1b[31m\x07\x7f",
            'max_streams' => 3,
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('tok-abc', 'ref', 'Bearer', null));

        $body = $this->await($client->getUserSettings());

        self::assertIsArray($body);
        $settings = $body['settings'];
        self::assertSame('junk', $settings['theme'], 'control bytes stripped at the boundary');
        self::assertSame('always', $settings['subtitle_mode']);
        self::assertNull($settings['preferred_audio_language'], 'text that neutralises to nothing is absent text');
        self::assertSame(3, $settings['max_streams'], 'the numeric arm keeps its type');
        self::assertStringNotContainsString("\x01", (string) json_encode($settings));
        self::assertStringNotContainsString("\x1b", (string) json_encode($settings));
    }

    public function testGetUserSettingsFoldsAHostileThemeOnTheBareBodyShape(): void
    {
        // The documented degrade: a response without the `settings` envelope
        // is the bare map. The fold must run on that nesting too, or the boot
        // merge would read the hostile theme off the shape Config consumes.
        $t = (new FakeTransport())->json(200, ['theme' => "\x01junk"]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('tok-abc', 'ref', 'Bearer', null));

        $body = $this->await($client->getUserSettings());

        self::assertSame('junk', $body['theme']);
    }

    public function testGetUserSettingsRefusesAWholeWrongTypeTheme(): void
    {
        // Type-garbage in a known string key is absent text, never a value the
        // merge could persist: nstr() folds the array to null at the boundary.
        $t = (new FakeTransport())->json(200, ['settings' => ['theme' => ['nested']]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('tok-abc', 'ref', 'Bearer', null));

        $body = $this->await($client->getUserSettings());

        self::assertNull($body['settings']['theme']);
    }

    // ---- send (admin seam) --------------------------------------------

    public function testSendAttachesBearerAndReturnsTheDecodedBody(): void
    {
        $t = (new FakeTransport())->json(200, ['success' => true, 'data' => ['x' => 1], 'count' => 1]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('tok-abc', 'ref', 'Bearer', null));

        $body = $this->await($client->send('GET', '/api/v1/admin/dashboard/storage'));

        self::assertSame(['x' => 1], $body);
        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertSame(self::BASE . '/api/v1/admin/dashboard/storage', $req['url']);
        self::assertSame('Bearer tok-abc', $req['headers']['Authorization']);
    }

    public function testSendBuildsTheQueryStringAndPostsTheBody(): void
    {
        $t = (new FakeTransport())->json(200, ['success' => true, 'data' => []]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->await($client->send('POST', '/api/v1/admin/thing', ['limit' => 10], ['name' => 'x']));

        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringContainsString('limit=10', $req['url']);
        self::assertSame(['name' => 'x'], json_decode($req['body'], true));
    }

    public function testSendRefreshesAndRetriesOnce(): void
    {
        // First call → 401; the refresh → new tokens; the retry → 200.
        $t = (new FakeTransport())
            ->json(401, ['error' => 'expired'])
            ->json(200, $this->authResponse('access-2', 'refresh-2'))
            ->json(200, ['success' => true, 'data' => ['ok' => true]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('stale', 'ref', 'Bearer', null));

        $body = $this->await($client->send('GET', '/api/v1/admin/dashboard/now-playing'));

        self::assertSame(['ok' => true], $body);
        self::assertSame(3, $t->requestCount(), '401 → refresh → retry');
        self::assertSame('Bearer access-2', $t->requestAt(2)['headers']['Authorization'], 'the retry uses the refreshed token');
    }

    public function testRefreshSettlingAfterServerSwitchDoesNotApplyOrPersistBundle(): void
    {
        $transport = new class () implements \Phlix\Console\Api\Transport {
            /** @var \React\Promise\Deferred<\Psr\Http\Message\ResponseInterface> */
            public \React\Promise\Deferred $pending;

            public function send(string $method, string $url, array $headers, string $body): PromiseInterface
            {
                $this->pending = new \React\Promise\Deferred();

                return $this->pending->promise();
            }
        };
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('stale', 'ref-A', 'Bearer', null));
        $persisted = [];
        $client->onTokenChanged(function (TokenBundle $b) use (&$persisted): void {
            $persisted[] = $b;
        });

        $outcome = null;
        $client->refresh()->then(
            static function () use (&$outcome): void {
                $outcome = 'resolved';
            },
            static function (\Throwable $e) use (&$outcome): void {
                $outcome = $e;
            },
        );

        // Switch to server B while A's refresh is in flight.
        $client->setBaseUrl('https://other.example');
        $client->setToken(null);

        $transport->pending->resolve(new \React\Http\Message\Response(
            200,
            ['Content-Type' => 'application/json'],
            (string) json_encode($this->authResponse('access-A', 'refresh-A')),
        ));

        self::assertSame([], $persisted, "A's bundle must not be persisted under B's identity");
        self::assertNull($client->token(), "A's bundle must not become B's token");
        self::assertInstanceOf(AuthError::class, $outcome);
    }

    public function testOldServerAuthFailureAfterSwitchIsNotASessionExpiredForTheNewServer(): void
    {
        $transport = new class () implements \Phlix\Console\Api\Transport {
            /** @var \React\Promise\Deferred<\Psr\Http\Message\ResponseInterface> */
            public \React\Promise\Deferred $pending;

            public function send(string $method, string $url, array $headers, string $body): PromiseInterface
            {
                $this->pending = new \React\Promise\Deferred();

                return $this->pending->promise();
            }
        };
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('stale', 'ref-A', 'Bearer', null));

        $outcome = null;
        $client->libraries()->then(
            static function () use (&$outcome): void {
                $outcome = 'resolved';
            },
            static function (\Throwable $e) use (&$outcome): void {
                $outcome = $e;
            },
        );

        // Server A answers 401 -> the client starts a refresh against A.
        $transport->pending->resolve(new \React\Http\Message\Response(401, [], ''));

        // The user switches to server B while A's refresh is in flight.
        $client->setBaseUrl('https://other.example');
        $client->setToken(null);

        $transport->pending->resolve(new \React\Http\Message\Response(
            200,
            ['Content-Type' => 'application/json'],
            (string) json_encode($this->authResponse('access-A', 'refresh-A')),
        ));

        self::assertInstanceOf(\Phlix\Console\Api\ApiError::class, $outcome);
        self::assertNotInstanceOf(
            AuthError::class,
            $outcome,
            "A's stale failure must not surface as a session-expired AuthError (the App would bounce B to login)",
        );
    }

    public function testLibrariesMapsList(): void
    {
        $t = (new FakeTransport())->json(200, ['libraries' => [
            ['id' => 'l1', 'name' => 'Movies', 'type' => 'movie', 'item_count' => 10],
            ['id' => 'l2', 'name' => 'TV', 'type' => 'series', 'item_count' => 5],
            'garbage',
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $libs = $this->await($client->libraries());

        self::assertContainsOnlyInstancesOf(Library::class, $libs);
        self::assertCount(2, $libs);
        self::assertSame('Movies', $libs[0]->name);
    }

    public function testFacetsRequestLine(): void
    {
        $t = (new FakeTransport())->json(200, ['genres' => ['Action', 'Comedy', 'Drama']]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->await($client->facets('lib-movies'));

        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertSame(self::BASE . '/api/v1/media/facets?libraryId=lib-movies', $req['url']);
    }

    public function testFacetsMapsGenresResponse(): void
    {
        $t = (new FakeTransport())->json(200, ['genres' => ['Action', 'Comedy', 'Drama']]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $facets = $this->await($client->facets('lib-movies'));

        self::assertSame(['genres' => ['Action', 'Comedy', 'Drama']], $facets);
    }

    public function testMediaBuildsQueryAndMapsPage(): void
    {
        $t = (new FakeTransport())->json(200, [
            'items' => [['id' => 'a', 'name' => 'A', 'type' => 'movie']],
            'total' => 42,
            'limit' => 18,
            'offset' => 0,
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $page = $this->await($client->media(MediaQuery::forLibrary('lib-7', limit: 18)));

        self::assertInstanceOf(MediaPage::class, $page);
        self::assertSame(42, $page->total);
        $url = $t->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/media?', $url);
        self::assertStringContainsString('libraryId=lib-7', $url);
        self::assertStringContainsString('limit=18', $url);
        self::assertStringContainsString('offset=0', $url);
    }

    public function testShapedMediaPageIsScannedOnceAtParse(): void
    {
        // [phlix-console-api-037 / S-api-033] The three-pass walk is gone:
        // hoistUserData used to sweep the envelope, then every row, before
        // MediaItem's own parse pass touched them. The count pin is two-sided
        // — the pre-passes no longer exist (each shaped row is walked exactly
        // once, at parse) and the wire shape still resolves through the real
        // media() route, so the pin cannot go vacuous.
        self::assertFalse(
            (new \ReflectionClass(ApiClient::class))->hasMethod('hoistUserData'),
            'the envelope pre-walk was deleted; rows are scanned once, at parse',
        );
        self::assertFalse(
            (new \ReflectionClass(ApiClient::class))->hasMethod('hoistRowUserData'),
            'the per-row flattening pre-walk was deleted; MediaItem reads the nested block',
        );

        $t = (new FakeTransport())->json(200, [
            'items' => [[
                'id' => 'a',
                'name' => 'A',
                'type' => 'movie',
                'user_data' => ['watched' => true, 'position_ticks' => 90, 'duration_ticks' => 300, 'progress_percent' => 30],
            ]],
            'total' => 1,
            'limit' => 50,
            'offset' => 0,
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $page = $this->await($client->media(MediaQuery::forLibrary('lib-7')));

        $item = $page->items[0];
        self::assertTrue($item->watched);
        self::assertSame(90, $item->resumePositionTicks, 'nested ticks reach the DTO without a flattening pre-pass');
        self::assertSame(300, $item->resumeDurationTicks);
    }

    public function testLetterIndexHitsEndpointWithFiltersAndMaps(): void
    {
        $t = (new FakeTransport())->json(200, [
            'letters' => [
                ['letter' => '#', 'offset' => 0, 'count' => 2],
                ['letter' => 'A', 'offset' => 2, 'count' => 5],
                ['letter' => 'B', 'offset' => 7, 'count' => 0],
            ],
            'total' => 7,
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $index = $this->await($client->letterIndex(MediaQuery::forLibrary('lib-7')));

        self::assertSame(7, $index->total);
        self::assertSame(2, $index->offsetFor('A'));
        self::assertSame(['#', 'A'], $index->enabledLetters());
        $url = $t->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/media/letter-index?', $url);
        self::assertStringContainsString('libraryId=lib-7', $url);
    }

    public function testMediaItemMapsSingleItem(): void
    {
        $t = (new FakeTransport())->json(200, ['item' => ['id' => 'm1', 'name' => 'Matrix', 'type' => 'movie', 'stream_url' => 'https://s/x?sig=1']]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $item = $this->await($client->mediaItem('m1'));

        self::assertInstanceOf(MediaItem::class, $item);
        self::assertSame('https://s/x?sig=1', $item->streamUrl);
        self::assertStringEndsWith('/api/v1/media/m1', $t->requestAt(0)['url']);
    }

    // ---- music ---------------------------------------------------------

    public function testMusicAlbumsHitsEndpointAndMapsAlbumsWithTracks(): void
    {
        $t = (new FakeTransport())->json(200, ['albums' => [
            [
                'name' => 'Abbey Road',
                'artist' => 'The Beatles',
                'year' => 1969,
                'track_count' => 2,
                'tracks' => [
                    ['id' => 't1', 'name' => 'x', 'metadata' => ['title' => 'Come Together', 'track_number' => 1, 'duration_secs' => 259]],
                    ['id' => 't2', 'name' => 'x', 'metadata' => ['title' => 'Something', 'track_number' => 2, 'duration_secs' => 182]],
                ],
            ],
            [
                'name' => 'Revolver',
                'artist' => 'The Beatles',
                'year' => 1966,
                'track_count' => 1,
                'tracks' => [
                    ['id' => 't3', 'name' => 'x', 'metadata' => ['title' => 'Taxman', 'track_number' => 1]],
                ],
            ],
            'garbage',
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $page = $this->await($client->musicAlbums());

        self::assertContainsOnlyInstancesOf(Album::class, $page->albums);
        self::assertCount(2, $page->albums, 'non-array rows are skipped');
        self::assertSame('Abbey Road', $page->albums[0]->name);
        self::assertCount(2, $page->albums[0]->tracks);
        self::assertSame('Come Together', $page->albums[0]->tracks[0]->title);
        self::assertSame('Revolver', $page->albums[1]->name);
        self::assertSame('Taxman', $page->albums[1]->tracks[0]->title);

        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertStringContainsString('/api/v1/music/albums?', $req['url']);
    }

    // ---- books ---------------------------------------------------------

    public function testBooksHitsEndpointWithLibraryIdAndPagingAndMaps(): void
    {
        $t = (new FakeTransport())->json(200, [
            'books' => [
                ['id' => 'b1', 'name' => 'dune.epub', 'path' => '/x/dune.epub', 'metadata' => ['title' => 'Dune', 'author' => 'Frank Herbert']],
                'garbage',
            ],
            'limit' => 24,
            'offset' => 0,
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $page = $this->await($client->books('lib-1', 24, 0));

        self::assertInstanceOf(BookPage::class, $page);
        self::assertCount(1, $page->books, 'non-array rows are skipped');
        self::assertSame('Dune', $page->books[0]->title);
        self::assertSame('epub', $page->books[0]->format);
        self::assertSame(24, $page->limit);
        self::assertSame(0, $page->offset);

        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertStringContainsString('/api/v1/books?', $req['url']);
        self::assertStringContainsString('library_id=lib-1', $req['url']);
        self::assertStringContainsString('limit=24', $req['url']);
        self::assertStringContainsString('offset=0', $req['url']);
    }

    public function testBooksOmitsLibraryIdWhenNull(): void
    {
        $t = (new FakeTransport())->json(200, ['books' => [], 'limit' => 50, 'offset' => 0]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->await($client->books(null));

        $url = $t->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/books?', $url);
        self::assertStringNotContainsString('library_id', $url, 'a null library_id is omitted');
        self::assertStringContainsString('limit=50', $url);
        self::assertStringContainsString('offset=0', $url);
    }

    public function testBookMapsTheSignedDetail(): void
    {
        $t = (new FakeTransport())->json(200, ['book' => [
            'id' => 'b1',
            'name' => 'dune.epub',
            'type' => 'book',
            'path' => '/x/dune.epub',
            'metadata' => ['title' => 'Dune', 'author' => 'Frank Herbert'],
            'cover_url' => '/api/v1/books/b1/cover?sig=abc',
            'read_url' => '/api/v1/books/b1/read?sig=def',
            'download_url' => '/api/v1/books/b1/download?sig=ghi',
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $book = $this->await($client->book('b1'));

        self::assertInstanceOf(Book::class, $book);
        self::assertSame('Dune', $book->title);
        self::assertSame('Frank Herbert', $book->author);
        self::assertSame('/api/v1/books/b1/cover?sig=abc', $book->coverUrl);
        self::assertSame('/api/v1/books/b1/read?sig=def', $book->readUrl);
        self::assertSame('/api/v1/books/b1/download?sig=ghi', $book->downloadUrl);
        self::assertSame('epub', $book->format);
        self::assertStringEndsWith('/api/v1/books/b1', $t->requestAt(0)['url']);
    }

    // ---- photos --------------------------------------------------------

    public function testPhotoAlbumsHitsEndpointWithLibraryIdAndMaps(): void
    {
        $t = (new FakeTransport())->json(200, [
            'albums' => [
                [
                    'id' => 'a1',
                    'date' => '2023-11-14',
                    'photo_count' => 2,
                    'cover_photo' => [
                        'id' => 'p1',
                        'name' => 'IMG_0001.jpg',
                        'thumbnail_url' => '/api/v1/photo/photos/p1/thumbnail?sig=cover',
                        'full_url' => '/api/v1/photo/photos/p1/full?sig=cover',
                    ],
                    'photos' => [
                        ['id' => 'p1', 'name' => 'IMG_0001.jpg', 'thumbnail_url' => '/t/p1', 'full_url' => '/f/p1'],
                        ['id' => 'p2', 'name' => 'IMG_0002.jpg', 'thumbnail_url' => '/t/p2', 'full_url' => '/f/p2'],
                    ],
                ],
                'garbage',
            ],
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $page = $this->await($client->photoAlbums('lib-1'));

        self::assertContainsOnlyInstancesOf(PhotoAlbum::class, $page->albums);
        self::assertCount(1, $page->albums, 'non-array rows are skipped');
        self::assertSame('a1', $page->albums[0]->id);
        self::assertSame('2023-11-14', $page->albums[0]->date);
        self::assertSame(2, $page->albums[0]->photoCount);
        self::assertInstanceOf(Photo::class, $page->albums[0]->coverPhoto);
        self::assertSame('/api/v1/photo/photos/p1/thumbnail?sig=cover', $page->albums[0]->coverPhoto->thumbnailUrl);
        self::assertCount(2, $page->albums[0]->photos);
        self::assertSame('p2', $page->albums[0]->photos[1]->id);
        self::assertSame('/f/p2', $page->albums[0]->photos[1]->fullUrl);

        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertStringContainsString('/api/v1/photo/albums?', $req['url']);
        self::assertStringContainsString('library_id=lib-1', $req['url']);
    }

    public function testPhotoMapsTheDetailWithExifAndSignedUrls(): void
    {
        $t = (new FakeTransport())->json(200, ['photo' => [
            'id' => 'p1',
            'name' => 'IMG_0001.jpg',
            'path' => '/photos/2023/IMG_0001.jpg',
            'metadata' => ['camera_make' => 'Canon', 'camera_model' => 'EOS R5'],
            'exif' => [
                'camera_make' => 'Canon',
                'camera_model' => 'EOS R5',
                'iso' => 400,
                'aperture' => 'f/2.8',
                'width' => 4000,
                'height' => 3000,
                'gps_lat' => 51.5074,
            ],
            'thumbnail_url' => '/api/v1/photo/photos/p1/thumbnail?sig=abc',
            'full_url' => '/api/v1/photo/photos/p1/full?sig=def',
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $photo = $this->await($client->photo('p1'));

        self::assertInstanceOf(Photo::class, $photo);
        self::assertSame('p1', $photo->id);
        self::assertSame('IMG_0001.jpg', $photo->name);
        self::assertNotNull($photo->exif);
        self::assertSame('Canon', $photo->exif->cameraMake);
        self::assertSame('EOS R5', $photo->exif->cameraModel);
        self::assertSame(400, $photo->exif->iso);
        self::assertSame('f/2.8', $photo->exif->aperture);
        self::assertSame(4000, $photo->exif->width);
        self::assertSame(51.5074, $photo->exif->gpsLat);
        self::assertSame('/api/v1/photo/photos/p1/thumbnail?sig=abc', $photo->thumbnailUrl);
        self::assertSame('/api/v1/photo/photos/p1/full?sig=def', $photo->fullUrl);
        self::assertStringEndsWith('/api/v1/photo/photos/p1', $t->requestAt(0)['url']);
    }

    // ---- audiobooks ----------------------------------------------------

    public function testAudiobooksHitsEndpointWithLibraryIdAndPagingAndMaps(): void
    {
        $t = (new FakeTransport())->json(200, [
            'audiobooks' => [
                ['id' => 'a1', 'name' => 'dune.m4b', 'metadata' => ['author' => 'Frank Herbert', 'duration_ms' => 75600000]],
                'garbage',
            ],
            'limit' => 100,
            'offset' => 0,
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $page = $this->await($client->audiobooks('lib-1', 100, 0));

        self::assertInstanceOf(AudiobookPage::class, $page);
        self::assertCount(1, $page->audiobooks, 'non-array rows are skipped');
        self::assertSame('a1', $page->audiobooks[0]->id);
        self::assertSame('Frank Herbert', $page->audiobooks[0]->author);
        self::assertSame(100, $page->limit);
        self::assertSame(0, $page->offset);

        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertStringContainsString('/api/v1/audiobooks?', $req['url']);
        self::assertStringContainsString('library_id=lib-1', $req['url']);
        self::assertStringContainsString('limit=100', $req['url']);
        self::assertStringContainsString('offset=0', $req['url']);
    }

    public function testAudiobooksOmitsLibraryIdWhenNull(): void
    {
        $t = (new FakeTransport())->json(200, ['audiobooks' => [], 'limit' => 50, 'offset' => 0]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->await($client->audiobooks(null));

        $url = $t->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/audiobooks?', $url);
        self::assertStringNotContainsString('library_id', $url, 'a null library_id is omitted');
        self::assertStringContainsString('limit=50', $url);
        self::assertStringContainsString('offset=0', $url);
    }

    public function testAudiobookMapsTheSignedDetail(): void
    {
        $t = (new FakeTransport())->json(200, ['audiobook' => [
            'id' => 'a1',
            'title' => 'Dune',
            'author' => 'Frank Herbert',
            'narrator' => 'Scott Brick',
            'duration_ms' => 75600000,
            'cover_url' => '/var/data/covers/dune.jpg', // filesystem path — not exposed
            'stream_url' => '/api/v1/audiobooks/a1/stream?sig=abc',
            'read_url' => '/api/v1/audiobooks/a1/read?sig=def',
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $audiobook = $this->await($client->audiobook('a1'));

        self::assertInstanceOf(Audiobook::class, $audiobook);
        self::assertSame('Dune', $audiobook->title);
        self::assertSame('Frank Herbert', $audiobook->author);
        self::assertSame('Scott Brick', $audiobook->narrator);
        self::assertSame(75600000, $audiobook->durationMs);
        self::assertSame('/api/v1/audiobooks/a1/stream?sig=abc', $audiobook->streamUrl);
        self::assertStringEndsWith('/api/v1/audiobooks/a1', $t->requestAt(0)['url']);
    }

    public function testAudiobookChaptersMapsWithOrdinalFallback(): void
    {
        $t = (new FakeTransport())->json(200, ['chapters' => [
            ['index' => 0, 'title' => 'One', 'start_ms' => 0, 'end_ms' => 1000, 'duration_ms' => 1000],
            ['title' => 'Two', 'start_ms' => 1000, 'end_ms' => 3000, 'duration_ms' => 2000], // no index → ordinal 1
            'garbage',
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $chapters = $this->await($client->audiobookChapters('a1'));

        self::assertContainsOnlyInstancesOf(AudiobookChapter::class, $chapters);
        self::assertCount(2, $chapters, 'the non-array row is skipped');
        self::assertSame(0, $chapters[0]->index);
        self::assertSame('One', $chapters[0]->title);
        self::assertSame(1, $chapters[1]->index, 'a missing index falls back to the list ordinal');
        self::assertSame('Two', $chapters[1]->title);
        self::assertSame(2000, $chapters[1]->durationMs);
        self::assertStringEndsWith('/api/v1/audiobooks/a1/chapters', $t->requestAt(0)['url']);
    }

    public function testAudiobookProgressMaps(): void
    {
        $t = (new FakeTransport())->json(200, ['progress' => [
            'audiobook_id' => 'a1',
            'user_id' => 'u1',
            'position_ms' => 5000,
            'current_chapter_index' => 1,
            'completed_chapters' => [0],
            'percent_complete' => 10.0,
            'last_played_at' => 1700000000,
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $progress = $this->await($client->audiobookProgress('a1'));

        self::assertInstanceOf(AudiobookProgress::class, $progress);
        self::assertSame('a1', $progress->audiobookId);
        self::assertSame(5000, $progress->positionMs);
        self::assertSame(1, $progress->currentChapterIndex);
        self::assertSame([0], $progress->completedChapters);
        self::assertSame(10.0, $progress->percentComplete);
        self::assertSame('GET', $t->requestAt(0)['method']);
        self::assertStringEndsWith('/api/v1/audiobooks/a1/progress', $t->requestAt(0)['url']);
    }

    public function testSaveAudiobookProgressPostsTheBodyAndMaps(): void
    {
        $t = (new FakeTransport())->json(200, [
            'message' => 'saved',
            'progress' => [
                'audiobook_id' => 'a1',
                'user_id' => 'u1',
                'position_ms' => 12345,
                'current_chapter_index' => 2,
                'completed_chapters' => [0, 1],
                'percent_complete' => 25.0,
                'last_played_at' => 1700000001,
            ],
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $progress = $this->await($client->saveAudiobookProgress('a1', 12345, 2, [0, 1], 25.0));

        self::assertInstanceOf(AudiobookProgress::class, $progress);
        self::assertSame(12345, $progress->positionMs);
        self::assertSame(2, $progress->currentChapterIndex);
        self::assertSame([0, 1], $progress->completedChapters);
        self::assertSame(25.0, $progress->percentComplete);

        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringEndsWith('/api/v1/audiobooks/a1/progress', $req['url']);
        $body = json_decode($req['body'], true);
        self::assertSame(12345, $body['position_ms']);
        self::assertSame(2, $body['current_chapter_index']);
        self::assertSame([0, 1], $body['completed_chapters']);
        // JSON has no float/int distinction, so 25.0 encodes as `25`; assert the
        // numeric value rather than the round-tripped PHP type.
        self::assertEqualsWithDelta(25.0, $body['percent_complete'], 0.0001);
    }

    public function testContinueWatchingMapsEntries(): void
    {
        $t = (new FakeTransport())->json(200, ['items' => [
            ['media_item_id' => 'm1', 'name' => 'Show', 'type' => 'episode', 'position_ticks' => 30, 'duration_ticks' => 100, 'metadata' => ['poster_url' => 'https://p/1.jpg']],
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $entries = $this->await($client->continueWatching());

        self::assertContainsOnlyInstancesOf(ContinueWatchingItem::class, $entries);
        self::assertSame('m1', $entries[0]->item->id);
        self::assertEqualsWithDelta(0.3, $entries[0]->progress(), 0.0001);
        self::assertStringEndsWith('/api/v1/users/me/continue-watching', $t->requestAt(0)['url']);
    }

    public function testPlaybackInfoMaps(): void
    {
        $t = (new FakeTransport())->json(200, ['playback_info' => ['id' => 'm1', 'name' => 'X', 'type' => 'movie', 'media_sources' => [['id' => 'default']]]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $info = $this->await($client->playbackInfo('m1'));

        self::assertInstanceOf(PlaybackInfo::class, $info);
        self::assertStringEndsWith('/api/v1/media/m1/playback', $t->requestAt(0)['url']);
    }

    public function testPlaybackMarkersMapsTheFlatShape(): void
    {
        $t = (new FakeTransport())->json(200, [
            'item_id' => 'm1',
            'intro_marker' => ['start_seconds' => 5, 'end_seconds' => 30],
            'outro_marker' => null,
            'chapters' => [['start_seconds' => 0, 'end_seconds' => 50, 'title' => 'One']],
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $markers = $this->await($client->playbackMarkers('m1'));

        self::assertInstanceOf(PlaybackMarkers::class, $markers);
        self::assertSame(5.0, $markers->intro?->start);
        self::assertNull($markers->outro);
        self::assertCount(1, $markers->chapters);
        self::assertStringEndsWith('/api/v1/media/m1/playback-info', $t->requestAt(0)['url']);
    }

    public function testTrickplayMapsSpriteAndTimelineUrls(): void
    {
        $t = (new FakeTransport())->json(200, [
            'sprite_url' => '/trickplay/m1/sprite.jpg',
            'timeline_url' => '/trickplay/m1/timeline.json',
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $tp = $this->await($client->trickplay('m1'));

        self::assertInstanceOf(Trickplay::class, $tp);
        self::assertSame('/trickplay/m1/sprite.jpg', $tp->spriteUrl);
        self::assertSame('/trickplay/m1/timeline.json', $tp->timelineUrl);
        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertStringEndsWith('/api/v1/media/m1/trickplay', $req['url']);
    }

    public function testTrickplayHandlesNullUrlsWhenUnavailable(): void
    {
        $t = (new FakeTransport())->json(200, [
            'sprite_url' => null,
            'timeline_url' => null,
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $tp = $this->await($client->trickplay('m1'));

        self::assertInstanceOf(Trickplay::class, $tp);
        self::assertNull($tp->spriteUrl);
        self::assertNull($tp->timelineUrl);
    }

    public function testMostWatchedReturnsItemsAndUsesCorrectPath(): void
    {
        $t = (new FakeTransport())->json(200, ['items' => [
            ['id' => 'm1', 'name' => 'Top Film', 'type' => 'movie', 'poster_url' => 'https://p/m1.jpg'],
            ['id' => 'm2', 'name' => 'Second Film', 'type' => 'movie', 'poster_url' => 'https://p/m2.jpg'],
        ], 'total' => 2, 'limit' => 20, 'offset' => 0]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $items = $this->await($client->mostWatched());

        self::assertCount(2, $items);
        self::assertSame('m1', $items[0]->id);
        self::assertSame('m2', $items[1]->id);
        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertStringContainsString('/api/v1/media/most-watched', $req['url']);
        self::assertStringContainsString('limit=20', $req['url']);
        self::assertStringContainsString('offset=0', $req['url']);
    }

    public function testMostWatchedWithCustomPaging(): void
    {
        $t = (new FakeTransport())->json(200, ['items' => [], 'total' => 0, 'limit' => 10, 'offset' => 5]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->await($client->mostWatched(limit: 10, offset: 5));

        $req = $t->requestAt(0);
        self::assertStringContainsString('limit=10', $req['url']);
        self::assertStringContainsString('offset=5', $req['url']);
    }

    public function testMostWatchedDefaultsToEmptyArrayOnMalformedPayload(): void
    {
        // Defensive: a malformed payload must not throw — must return [].
        $t = (new FakeTransport())->json(200, ['not-items' => 'nonsense']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $items = $this->await($client->mostWatched());

        self::assertSame([], $items);
    }

    public function testNextUpReturnsItemsAndUsesCorrectPath(): void
    {
        $t = (new FakeTransport())->json(200, ['items' => [
            ['id' => 'ep1', 'name' => 'Episode 1', 'type' => 'episode', 'poster_url' => 'https://p/ep1.jpg'],
            ['id' => 'ep2', 'name' => 'Episode 2', 'type' => 'episode', 'poster_url' => 'https://p/ep2.jpg'],
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $items = $this->await($client->nextUp());

        self::assertCount(2, $items);
        self::assertSame('ep1', $items[0]->id);
        self::assertSame('ep2', $items[1]->id);
        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertStringContainsString('/api/v1/users/me/next-up', $req['url']);
    }

    public function testShufflePlayPostsMediaIdAndReturnsShuffledIds(): void
    {
        $t = (new FakeTransport())->json(200, [
            'shuffled_ids' => ['track-1', 'track-3', 'track-2'],
            'mode' => 'shuffle',
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->shufflePlay('album-42'));

        self::assertInstanceOf(ShuffleResult::class, $result);
        self::assertSame(['track-1', 'track-3', 'track-2'], $result->shuffledIds);
        self::assertSame('shuffle', $result->mode);
        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringEndsWith('/api/v1/shuffle', $req['url']);
        self::assertStringContainsString('"media_id":"album-42"', $req['body']);
    }

    public function testShufflePlaySingleItemReturnsSingleMode(): void
    {
        $t = (new FakeTransport())->json(200, [
            'shuffled_ids' => ['movie-99'],
            'mode' => 'single',
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->shufflePlay('movie-99'));

        self::assertInstanceOf(ShuffleResult::class, $result);
        self::assertSame(['movie-99'], $result->shuffledIds);
        self::assertSame('single', $result->mode);
    }

    public function testShufflePlayDegradedPayloadResolvesATotalResultInsteadOfFataling(): void
    {
        // [S-screens-44] The screens used to read $result['shuffled_ids'] /
        // $result['mode'] raw off the wire array inside their success closures
        // (whose typed ShufflePlayDoneMsg constructor is strict); a degraded 200
        // with the keys absent reached them as missing keys. The promise now
        // resolves ShuffleResult::fromArray, which totalises the payload:
        // empty list + the 'shuffle' default. Stripping the DTO's ?? null
        // tolerance reddens this pin with a TypeError at the strict ctor.
        $t = (new FakeTransport())->json(200, []);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->shufflePlay('album-42'));

        self::assertInstanceOf(ShuffleResult::class, $result);
        self::assertSame([], $result->shuffledIds);
        self::assertSame('shuffle', $result->mode);
    }

    public function testShufflePlayHostilePayloadShapesAreDroppedAtTheBoundary(): void
    {
        // A non-array shuffled_ids coerces to the empty list, and non-string
        // entries never reach the list<string> the player queues into; an
        // empty-string mode falls back to the default (Coerce::str ?: 'shuffle').
        $t = (new FakeTransport())->json(200, [
            'shuffled_ids' => 'not-a-list',
            'mode' => '',
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->shufflePlay('album-42'));

        self::assertSame([], $result->shuffledIds);
        self::assertSame('shuffle', $result->mode);

        $t2 = (new FakeTransport())->json(200, [
            'shuffled_ids' => ['ok-1', 7, null, ['nested'], 'ok-2'],
            'mode' => 'single',
        ]);
        $client2 = new ApiClient(self::BASE, $t2);
        $client2->setToken(new TokenBundle('t', 'r'));

        $result2 = $this->await($client2->shufflePlay('album-43'));

        self::assertSame(['ok-1', 'ok-2'], $result2->shuffledIds);
        self::assertSame('single', $result2->mode);
    }

    public function testMissingEpisodesHitsTheCorrectEndpointAndMapsTheReport(): void
    {
        $t = (new FakeTransport())->json(200, [
            'total_expected' => 10,
            'total_existing' => 8,
            'missing_episodes' => [
                ['episode_number' => 3],
                ['episode_number' => 7],
            ],
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $report = $this->await($client->missingEpisodes('series-42'));

        self::assertSame(10, $report['total_expected']);
        self::assertSame(8, $report['total_existing']);
        self::assertCount(2, $report['missing_episodes']);
        self::assertSame(3, $report['missing_episodes'][0]['episode_number']);
        self::assertSame(7, $report['missing_episodes'][1]['episode_number']);
        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertStringEndsWith('/api/v1/media/series-42/missing-episodes', $req['url']);
    }

    public function testMissingEpisodesDegradedResponseWithoutTotals(): void
    {
        // When the server has no episode_count metadata it returns just missing_episodes.
        $t = (new FakeTransport())->json(200, [
            'missing_episodes' => [
                ['episode_number' => 4],
            ],
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $report = $this->await($client->missingEpisodes('series-99'));

        self::assertArrayNotHasKey('total_expected', $report);
        self::assertArrayNotHasKey('total_existing', $report);
        self::assertCount(1, $report['missing_episodes']);
        self::assertSame(4, $report['missing_episodes'][0]['episode_number']);
    }

    /**
     * [S-api-029 / finding console-api-033] '1e400' passes is_numeric yet
     * folds to INF, so the ad-hoc (int) cast published it as 0 — a total the
     * server never sent, and one the screen renders as "0 episodes expected".
     * Coerce::nint refuses it, so the key stays absent exactly as on the
     * degraded branches the callers' `?? null` reads already handle.
     */
    public function testMissingEpisodesRefusesAnOverflowTotalInsteadOfPublishingZero(): void
    {
        $t = (new FakeTransport())->json(200, [
            'total_expected' => '1e400',
            'total_existing' => 8,
            'missing_episodes' => [],
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $report = $this->await($client->missingEpisodes('series-42'));

        self::assertArrayNotHasKey('total_expected', $report, "nint refuses the overflow input; it must not reach the screen as 0");
        self::assertSame(8, $report['total_existing'], 'the in-range sibling total still lands');
    }

    public function testMissingEpisodesEmptyReport(): void
    {
        $t = (new FakeTransport())->json(200, [
            'missing_episodes' => [],
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $report = $this->await($client->missingEpisodes('series-42'));

        self::assertSame([], $report['missing_episodes']);
    }

    public function testCreateSessionPostsTheDeviceAndReturnsTheId(): void
    {
        $t = (new FakeTransport())->json(201, ['session_id' => 'sess-9']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $id = $this->await($client->createSession('dev-1', 'Phlix Console', 'console'));

        self::assertSame('sess-9', $id);
        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringEndsWith('/api/v1/sessions', $req['url']);
        self::assertStringContainsString('"device_id":"dev-1"', $req['body']);
    }

    public function testReportProgressPostsTicks(): void
    {
        $t = (new FakeTransport())->json(200, ['message' => 'Progress updated']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $ok = $this->await($client->reportProgress('sess-9', 'm1', 100000000, 360000000, true));

        self::assertTrue($ok);
        $req = $t->requestAt(0);
        self::assertStringEndsWith('/api/v1/sessions/sess-9/progress', $req['url']);
        self::assertStringContainsString('"position_ticks":100000000', $req['body']);
        self::assertStringContainsString('"is_paused":true', $req['body']);
    }

    public function testEndSessionDeletes(): void
    {
        $t = (new FakeTransport())->json(200, ['message' => 'Session ended']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $ok = $this->await($client->endSession('sess-9'));

        self::assertTrue($ok);
        $req = $t->requestAt(0);
        self::assertSame('DELETE', $req['method']);
        self::assertStringEndsWith('/api/v1/sessions/sess-9', $req['url']);
    }

    public function testCompleteSessionPostsTheCompleteRoute(): void
    {
        $t = (new FakeTransport())->json(200, ['message' => 'Session completed']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $ok = $this->await($client->completeSession('sess-9'));

        self::assertTrue($ok);
        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringEndsWith('/api/v1/sessions/sess-9/complete', $req['url']);
    }

    public function testStartTranscodePostsWithProfile(): void
    {
        $t = (new FakeTransport())->json(200, ['job_id' => 'j1', 'master_url' => '/hls/j1/master.m3u8', 'status' => 'running']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $job = $this->await($client->startTranscode('m1'));

        self::assertInstanceOf(TranscodeJob::class, $job);
        self::assertSame('j1', $job->jobId);
        self::assertSame('/hls/j1/master.m3u8', $job->masterUrl);
        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringContainsString('/api/v1/media/m1/transcode', $req['url']);
        self::assertStringContainsString('profile=web', $req['url']);
    }

    public function testStartTranscodePassesTheChosenProfile(): void
    {
        $t = (new FakeTransport())->json(200, ['job_id' => 'j1', 'master_url' => '/hls/j1/master.m3u8', 'status' => 'running']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->await($client->startTranscode('m1', '720p'));

        self::assertStringContainsString('profile=720p', $t->requestAt(0)['url'], 'the caller-supplied profile is sent, not the hardcoded web');
    }

    public function testStartTranscodeDecodesTheVariantLadder(): void
    {
        $t = (new FakeTransport())->json(200, [
            'job_id' => 'j1',
            'master_url' => '/hls/j1/master.m3u8',
            'status' => 'running',
            'variants' => [
                ['id' => '1080p', 'label' => '1080p', 'url' => '/hls/j1/media_v1080p.m3u8'],
                ['id' => '720p', 'label' => '720p', 'url' => '/hls/j1/media_v720p.m3u8'],
            ],
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $job = $this->await($client->startTranscode('m1'));

        self::assertCount(2, $job->variants);
        self::assertSame('1080p', $job->variants[0]->id);
    }

    public function testTranscodeStatusMaps(): void
    {
        $t = (new FakeTransport())->json(200, [
            'job_id' => 'j1', 'status' => 'running', 'playlist_ready' => true, 'progress' => 42, 'master_url' => '/hls/j1/master.m3u8',
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $job = $this->await($client->transcodeStatus('j1'));

        self::assertTrue($job->playlistReady);
        self::assertSame(42.0, $job->progress);
        self::assertTrue($job->isPlayable());
        self::assertStringEndsWith('/api/v1/transcode/j1/status', $t->requestAt(0)['url']);
    }

    public function testSubtitleTracksMapsRows(): void
    {
        $t = (new FakeTransport())->json(200, ['tracks' => [
            ['index' => 0, 'language' => 'eng', 'label' => 'English', 'default' => true, 'codec' => 'subrip'],
            ['index' => 1, 'language' => 'fra', 'label' => 'French', 'default' => false, 'codec' => 'ass'],
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $tracks = $this->await($client->subtitleTracks('m1'));

        self::assertCount(2, $tracks);
        self::assertInstanceOf(SubtitleTrack::class, $tracks[0]);
        self::assertSame('eng', $tracks[0]->language);
        self::assertTrue($tracks[0]->default);
        self::assertSame(1, $tracks[1]->index);
        self::assertStringEndsWith('/api/v1/media/m1/subtitles', $t->requestAt(0)['url']);
    }

    public function testSubtitleVttReturnsTheRawBody(): void
    {
        $vtt = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHi";
        $t = (new FakeTransport())->raw(200, $vtt);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $body = $this->await($client->subtitleVtt('m1', 2));

        self::assertSame($vtt, $body);
        self::assertStringEndsWith('/api/v1/media/m1/subtitles/2', $t->requestAt(0)['url']);
        // [S-api-027] The rail declares the media type it wants, not opaque bytes.
        self::assertSame('text/vtt', $t->requestAt(0)['headers']['Accept']);
    }

    /**
     * [review console-api-031] A 2xx body that does not open with the WEBVTT
     * token (e.g. a captive-portal/proxy HTML error page served with status
     * 200) is a contract break, not a subtitle: it must reject with the typed
     * ApiError instead of reaching the caption renderer as garbled text.
     */
    public function testSubtitleVttRejectsNonWebvttBodyWithTypedError(): void
    {
        $html = "<!DOCTYPE html>\n<html><head><title>Sign in</title></head><body>Please log in.</body></html>";
        $t = (new FakeTransport())->raw(200, $html);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->subtitleVtt('m1', 0));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertNotInstanceOf(NetworkError::class, $error);
        self::assertSame(200, $error->statusCode);
        self::assertSame(Lang::t('errors.invalid_response'), $error->getMessage());
    }

    /** A UTF-8 BOM before the WEBVTT token is legal per the spec and must pass the sniff. */
    public function testSubtitleVttAcceptsBomPrefixedWebvttBody(): void
    {
        $vtt = "\xEF\xBB\xBFWEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHi";
        $t = (new FakeTransport())->raw(200, $vtt);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $body = $this->await($client->subtitleVtt('m1', 1));

        self::assertSame($vtt, $body, 'the body passes through unchanged, BOM included');
    }

    /**
     * [finding console-api-001] The subtitle rail's documented ceiling: a 2xx
     * body past {@see ApiClient::MAX_VTT_BYTES} is refused BEFORE the caption
     * renderer ever sees it, with the same curated NetworkError family the
     * transport's over-cap arm mints (statusCode 0, the size diagnostic on
     * `previous`). Measured on the body bytes, so a lying Content-Length
     * cannot smuggle a bigger file past it.
     */
    public function testSubtitleVttRefusesOverCapBodyWithTypedNetworkError(): void
    {
        $vtt = "WEBVTT\n" . str_repeat('x', ApiClient::MAX_VTT_BYTES + 1);
        $t = (new FakeTransport())->raw(200, $vtt);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->subtitleVtt('m1', 0));

        self::assertInstanceOf(NetworkError::class, $error);
        self::assertSame(0, $error->statusCode);
        self::assertSame(Lang::t('errors.network'), $error->getMessage());
        self::assertInstanceOf(\OverflowException::class, $error->getPrevious());
        self::assertStringContainsString('exceeds maximum', $error->getPrevious()->getMessage());
    }

    /** The cap is a bound, not a target: a body at exactly MAX_VTT_BYTES passes. */
    public function testSubtitleVttAcceptsBodyAtExactlyTheCap(): void
    {
        $head = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n";
        $vtt = $head . str_repeat('x', ApiClient::MAX_VTT_BYTES - strlen($head));
        self::assertSame(ApiClient::MAX_VTT_BYTES, strlen($vtt), 'fixture sits exactly on the cap');
        $t = (new FakeTransport())->raw(200, $vtt);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $body = $this->await($client->subtitleVtt('m1', 0));

        self::assertSame($vtt, $body);
    }

    public function testSubtitleVttThrowsOnNon2xx(): void
    {
        $t = (new FakeTransport())->raw(404, 'nope');
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->expectException(ApiError::class);
        $this->await($client->subtitleVtt('m1', 0));
    }

    public function testSubtitleVttRefreshesAndRetriesOnceOn401(): void
    {
        $vtt = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHi";
        $t = (new FakeTransport())
            ->json(401, ['error' => 'Unauthorized'])             // 1: subtitleVtt() 401
            ->json(200, $this->authResponse('access-2', 'refresh-2')) // 2: refresh
            ->raw(200, $vtt);                                      // 3: subtitleVtt() retried
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('stale', 'refresh-1', 'Bearer', null));
        $refreshed = null;
        $client->onTokenChanged(function (TokenBundle $b) use (&$refreshed): void {
            $refreshed = $b;
        });

        $body = $this->await($client->subtitleVtt('m1', 2));

        self::assertSame($vtt, $body);
        self::assertSame(3, $t->requestCount(), 'subtitleVtt → refresh → subtitleVtt');
        self::assertSame(self::BASE . '/api/v1/auth/refresh', $t->requestAt(1)['url']);
        self::assertSame(['refresh_token' => 'refresh-1'], json_decode($t->requestAt(1)['body'], true));
        self::assertSame('Bearer access-2', $t->requestAt(2)['headers']['Authorization'], 'retry uses the refreshed token');
        self::assertSame('access-2', $refreshed?->accessToken);
    }

    public function testSearchSubtitlesHitsCorrectEndpoint(): void
    {
        $t = (new FakeTransport())->json(200, ['candidates' => [
            [
                'provider' => 'opensubtitles',
                'download_id' => 'abc123',
                'language' => 'eng',
                'name' => 'OpenSubtitles',
                'format' => 'srt',
                'release_name' => 'Movie.2024.1080p.x264',
                'hearing_impaired' => false,
            ],
            [
                'provider' => 'opensubtitles',
                'download_id' => 'def456',
                'language' => 'eng',
                'name' => 'OpenSubtitles HI',
                'format' => 'srt',
                'release_name' => 'Movie.2024.1080p.x264.HI',
                'hearing_impaired' => true,
            ],
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $candidates = $this->await($client->searchSubtitles('m1', 'en'));

        self::assertCount(2, $candidates);
        self::assertInstanceOf(SubtitleSearchCandidate::class, $candidates[0]);
        self::assertSame('opensubtitles', $candidates[0]->provider);
        self::assertSame('abc123', $candidates[0]->downloadId);
        self::assertSame('eng', $candidates[0]->language);
        self::assertSame('srt', $candidates[0]->format);
        self::assertFalse($candidates[0]->hearingImpaired);
        self::assertTrue($candidates[1]->hearingImpaired);

        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertStringStartsWith(self::BASE . '/api/v1/media/m1/subtitles/search', $req['url']);
        self::assertSame('lang=en', parse_url($req['url'], PHP_URL_QUERY));
    }

    public function testSearchSubtitlesWithoutLangOmitsQueryParam(): void
    {
        $t = (new FakeTransport())->json(200, ['candidates' => []]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->await($client->searchSubtitles('m1'));

        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertSame(self::BASE . '/api/v1/media/m1/subtitles/search', $req['url']);
        self::assertStringNotContainsString('?', $req['url'], 'no query string when lang is null');
    }

    // ---- favorites ----------------------------------------------------

    public function testAddFavoritePostsTheRouteAndReturnsTrue(): void
    {
        $t = (new FakeTransport())->json(200, ['message' => 'added']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->addFavorite('m1'));

        self::assertTrue($result);
        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringEndsWith('/api/v1/media/m1/favorite', $req['url']);
    }

    public function testRemoveFavoriteDeletesTheRouteAndReturnsTrue(): void
    {
        $t = (new FakeTransport())->json(200, ['message' => 'removed']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->removeFavorite('m1'));

        self::assertTrue($result);
        $req = $t->requestAt(0);
        self::assertSame('DELETE', $req['method']);
        self::assertStringEndsWith('/api/v1/media/m1/favorite', $req['url']);
    }

    public function testFavoritesHitsEndpointWithPaginationAndMapsPage(): void
    {
        $t = (new FakeTransport())->json(200, [
            'items' => [['id' => 'm1', 'name' => 'A', 'type' => 'movie']],
            'total' => 42,
            'limit' => 20,
            'offset' => 10,
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $page = $this->await($client->favorites(20, 10));

        self::assertInstanceOf(MediaPage::class, $page);
        self::assertSame(42, $page->total);
        self::assertSame(20, $page->limit);
        self::assertSame(10, $page->offset);
        self::assertCount(1, $page->items);
        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertStringContainsString('/api/v1/users/me/favorites?', $req['url']);
        self::assertStringContainsString('limit=20', $req['url']);
        self::assertStringContainsString('offset=10', $req['url']);
    }

    // ---- playlists -----------------------------------------------------

    public function testGetPlaylistsSendsGetRequest(): void
    {
        $t = (new FakeTransport())->json(200, ['collections' => [
            ['id' => 'c1', 'name' => 'My Playlist', 'library_id' => 'l1'],
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->await($client->getPlaylists());

        $req = $t->requestAt(0);
        self::assertSame('GET', $req['method']);
        self::assertStringContainsString('/api/v1/collections', $req['url']);
    }

    public function testGetPlaylistsCoercesRowsAndDropsUnusableEntries(): void
    {
        $t = (new FakeTransport())->json(200, ['collections' => [
            ['id' => 'c1', 'name' => 'Mix', 'library_id' => 'l1'],
            ['name' => 'No id at all'],
            'not-an-array',
            ['id' => 42, 'name' => null, 'library_id' => null],
        ]]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $rows = $this->await($client->getPlaylists());

        // [review console-api-027] every row is the typed triple screens
        // dereference; junk and id-less rows never reach the list.
        self::assertSame([
            ['id' => 'c1', 'name' => 'Mix', 'library_id' => 'l1'],
            ['id' => '42', 'name' => '', 'library_id' => ''],
        ], $rows);
    }

    public function testCreatePlaylistSendsPostRequestWithNameAndLibraryId(): void
    {
        $t = (new FakeTransport())->json(201, ['collection' => ['id' => 'new-playlist-id']]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $id = $this->await($client->createPlaylist('Test Playlist', 'lib-123'));

        self::assertSame('new-playlist-id', $id);
        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringContainsString('/api/v1/playlists', $req['url']);
        $body = json_decode($req['body'], true);
        self::assertSame('Test Playlist', $body['name']);
        self::assertSame('lib-123', $body['library_id']);
    }

    public function testAddPlaylistItemSendsPostRequest(): void
    {
        $t = (new FakeTransport())->json(200, ['message' => 'item added']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->addPlaylistItem('playlist-42', 'media-99'));

        self::assertTrue($result);
        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringContainsString('/api/v1/collections/playlist-42/items/media-99', $req['url']);
    }

    public function testRemovePlaylistItemSendsDeleteRequest(): void
    {
        $t = (new FakeTransport())->json(200, ['message' => 'item removed']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->removePlaylistItem('playlist-42', 'media-99'));

        self::assertTrue($result);
        $req = $t->requestAt(0);
        self::assertSame('DELETE', $req['method']);
        self::assertStringContainsString('/api/v1/collections/playlist-42/items/media-99', $req['url']);
    }

    public function testDeletePlaylistSendsDeleteRequest(): void
    {
        $t = (new FakeTransport())->json(200, ['message' => 'playlist deleted']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->deletePlaylist('playlist-42'));

        self::assertTrue($result);
        $req = $t->requestAt(0);
        self::assertSame('DELETE', $req['method']);
        self::assertStringContainsString('/api/v1/collections/playlist-42', $req['url']);
    }

    // ---- watched -------------------------------------------------------

    public function testMarkWatchedPostsTheRouteAndReturnsTrue(): void
    {
        $t = (new FakeTransport())->json(200, ['message' => 'watched']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->markWatched('m1'));

        self::assertTrue($result);
        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringEndsWith('/api/v1/media/m1/watched', $req['url']);
    }

    public function testMarkUnwatchedPostsTheRouteAndReturnsTrue(): void
    {
        $t = (new FakeTransport())->json(200, ['message' => 'unwatched']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->markUnwatched('m1'));

        self::assertTrue($result);
        $req = $t->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringEndsWith('/api/v1/media/m1/unwatched', $req['url']);
    }

    // ---- likes ---------------------------------------------------------

    public function testSetLikeSendsPutRequestWithLevel(): void
    {
        $t = (new FakeTransport())->json(200, ['message' => 'liked']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->setLike('m1', 2));

        self::assertTrue($result);
        $req = $t->requestAt(0);
        self::assertSame('PUT', $req['method']);
        self::assertStringEndsWith('/api/v1/media/m1/like', $req['url']);
        $body = json_decode($req['body'], true);
        self::assertSame(2, $body['level']);
    }

    public function testSetLikeAcceptsAllValidValues(): void
    {
        // Five loop iterations fire five PUTs — script all five; the old single
        // response let the remaining four ride the silent-200 default
        // [review console-admin-007].
        $t = (new FakeTransport())
            ->json(200, ['message' => 'ok'])
            ->json(200, ['message' => 'ok'])
            ->json(200, ['message' => 'ok'])
            ->json(200, ['message' => 'ok'])
            ->json(200, ['message' => 'ok']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        foreach ([-2, -1, 0, 1, 2] as $value) {
            $this->await($client->setLike('m1', $value));
            $req = $t->requestAt($t->requestCount() - 1);
            $body = json_decode($req['body'], true);
            self::assertSame($value, $body['level'], "Value {$value} should be accepted");
        }

        self::assertSame(5, $t->requestCount());
    }

    public function testSetLikeRejectsValuesBelowMinusTwo(): void
    {
        $t = new FakeTransport();
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Like level must be between -2 and 2, got -3.');

        $this->await($client->setLike('m1', -3));
    }

    public function testSetLikeRejectsValuesAboveTwo(): void
    {
        $t = new FakeTransport();
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Like level must be between -2 and 2, got 3.');

        $this->await($client->setLike('m1', 3));
    }

    public function testSetLikeRejectsAsynchronouslyWithoutThrowingSynchronously(): void
    {
        $t = new FakeTransport();
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        // [review console-api-033] obtaining the promise must not throw: the
        // invalid-level error arrives as an async rejection.
        $promise = $client->setLike('m1', -3);
        self::assertInstanceOf(PromiseInterface::class, $promise);

        $error = $this->awaitError($promise);
        self::assertInstanceOf(\InvalidArgumentException::class, $error);
        self::assertSame('Like level must be between -2 and 2, got -3.', $error->getMessage());
        self::assertSame(0, $t->requestCount(), 'a rejected like must not touch the network');
    }

    // ---- 401 refresh-and-retry ----------------------------------------

    public function testUnauthorizedTriggersRefreshAndRetry(): void
    {
        $t = (new FakeTransport())
            ->json(401, ['error' => 'Unauthorized'])           // 1: me() rejected
            ->json(200, $this->authResponse('access-2', 'refresh-2')) // 2: refresh
            ->json(200, ['user' => ['id' => 'u1', 'username' => 'joe']]); // 3: me() retried
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('stale', 'refresh-1', 'Bearer', null));
        $refreshed = null;
        $client->onTokenChanged(function (TokenBundle $b) use (&$refreshed): void {
            $refreshed = $b;
        });

        $user = $this->await($client->me());

        self::assertSame('joe', $user->username);
        self::assertSame(3, $t->requestCount(), 'me → refresh → me');
        self::assertSame(self::BASE . '/api/v1/auth/refresh', $t->requestAt(1)['url']);
        self::assertSame(['refresh_token' => 'refresh-1'], json_decode($t->requestAt(1)['body'], true));
        self::assertSame('Bearer access-2', $t->requestAt(2)['headers']['Authorization'], 'retry uses the refreshed token');
        self::assertSame('access-2', $refreshed?->accessToken);
    }

    public function testRefreshFailureRejectsWithAuthError(): void
    {
        $t = (new FakeTransport())
            ->json(401, ['error' => 'Unauthorized'])
            ->json(401, ['error' => 'Invalid refresh token']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('stale', 'refresh-1', 'Bearer', null));

        $error = $this->awaitError($client->me());

        self::assertInstanceOf(AuthError::class, $error);
        self::assertSame('Your session expired. Please sign in again.', $error->getMessage());
        self::assertSame(2, $t->requestCount(), 'no second retry after a failed refresh');
    }

    public function testUnauthorizedWithoutRefreshTokenDoesNotRetry(): void
    {
        $t = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('stale', '', 'Bearer', null)); // no refresh token

        $error = $this->awaitError($client->me());

        self::assertInstanceOf(AuthError::class, $error);
        self::assertSame(1, $t->requestCount(), 'nothing to refresh with → single attempt');
    }

    // ---- proactive expiry gate [finding console-api-029] --------------

    public function testNearExpiryTokenRefreshesBeforeTheDial(): void
    {
        $t = (new FakeTransport())
            ->json(200, $this->authResponse('access-2', 'refresh-2')) // 1: proactive refresh
            ->json(200, ['user' => ['id' => 'u1', 'username' => 'joe']]); // 2: me() on fresh bearer
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('stale', 'refresh-1', 'Bearer', time() + 10)); // inside the 30s skew

        $user = $this->await($client->me());

        self::assertSame('joe', $user->username);
        self::assertSame(2, $t->requestCount(), 'refresh → me: the request never earns a 401 round-trip');
        self::assertSame(self::BASE . '/api/v1/auth/refresh', $t->requestAt(0)['url'], 'the refresh is the FIRST dial');
        self::assertSame(['refresh_token' => 'refresh-1'], json_decode($t->requestAt(0)['body'], true));
        self::assertArrayNotHasKey('Authorization', $t->requestAt(0)['headers'], 'the refresh itself is unauthenticated');
        self::assertSame('Bearer access-2', $t->requestAt(1)['headers']['Authorization'], 'the dial goes out on the refreshed bearer');
    }

    public function testFreshBearerDialsWithoutAPreRefresh(): void
    {
        $t = (new FakeTransport())->json(200, ['user' => ['id' => 'u1', 'username' => 'joe']]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('fresh', 'refresh-1', 'Bearer', time() + 3600));

        $user = $this->await($client->me());

        self::assertSame('joe', $user->username);
        self::assertSame(1, $t->requestCount(), 'a bearer comfortably inside its expiry is not pre-refreshed');
        self::assertSame(self::BASE . '/api/v1/auth/me', $t->requestAt(0)['url']);
    }

    public function testUnknownExpiryStaysReactive(): void
    {
        // expiresAt null (a server that omits expires_in): the gate cannot
        // predict anything, so the dial goes out and the 401 ladder owns it
        // [CON-41].
        $t = (new FakeTransport())
            ->json(401, ['error' => 'Unauthorized'])                  // 1: me() rejected
            ->json(200, $this->authResponse('access-2', 'refresh-2')) // 2: refresh
            ->json(200, ['user' => ['id' => 'u1', 'username' => 'joe']]); // 3: me() retried
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('stale', 'refresh-1', 'Bearer', null));

        $user = $this->await($client->me());

        self::assertSame('joe', $user->username);
        self::assertSame(3, $t->requestCount(), 'no expiry known → the classic 401 ladder, unchanged');
        self::assertSame(self::BASE . '/api/v1/auth/me', $t->requestAt(0)['url'], 'the first dial is the request, not a refresh');
    }

    public function testFailedProactiveRefreshStillDialsAndFallsToTheLadder(): void
    {
        $t = (new FakeTransport())
            ->json(401, ['error' => 'Invalid refresh token'])  // 1: proactive refresh fails (swallowed)
            ->json(401, ['error' => 'Unauthorized'])           // 2: the dial on the bearer in hand
            ->json(401, ['error' => 'Invalid refresh token']); // 3: the ladder's refresh fails too
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('stale', 'refresh-1', 'Bearer', time() - 5)); // already expired

        $error = $this->awaitError($client->me());

        self::assertInstanceOf(AuthError::class, $error);
        self::assertSame('Your session expired. Please sign in again.', $error->getMessage());
        self::assertSame(3, $t->requestCount(), 'a swallowed proactive refresh does not decide the request — the ladder still runs its recovery');
    }

    public function testSubtitleVttRefreshesBeforeTheDialToo(): void
    {
        $vtt = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHi";
        $t = (new FakeTransport())
            ->json(200, $this->authResponse('access-2', 'refresh-2')) // 1: proactive refresh
            ->raw(200, $vtt);                                         // 2: subtitleVtt() on fresh bearer
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('stale', 'refresh-1', 'Bearer', time() + 10));

        $body = $this->await($client->subtitleVtt('m1', 2));

        self::assertSame($vtt, $body);
        self::assertSame(2, $t->requestCount(), 'the gate sits on the shared kernel, not on one caller');
        self::assertSame(self::BASE . '/api/v1/auth/refresh', $t->requestAt(0)['url']);
        self::assertSame('Bearer access-2', $t->requestAt(1)['headers']['Authorization'], 'the dial goes out on the refreshed bearer');
    }

    public function testConcurrentRefreshCallsShareOneInFlightPromise(): void
    {
        // A never-settling transport keeps the refresh in flight so we can
        // observe that a second call returns the same promise.
        $client = new ApiClient(self::BASE, (new FakeTransport())->pending());
        $client->setToken(new TokenBundle('stale', 'refresh-1', 'Bearer', null));

        $first = $client->refresh();
        $second = $client->refresh();

        self::assertSame($first, $second);
    }

    public function testRefreshWithoutTokenRejects(): void
    {
        $client = new ApiClient(self::BASE, new FakeTransport());

        $error = $this->awaitError($client->refresh());

        self::assertInstanceOf(AuthError::class, $error);
    }

    // ---- transport failures -------------------------------------------

    public function testTransportFailureBecomesNetworkError(): void
    {
        $t = (new FakeTransport())->fail(new \RuntimeException('Connection refused'));
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->libraries());

        self::assertInstanceOf(NetworkError::class, $error);
        self::assertStringContainsString('Could not reach the server', $error->getMessage());
        // M11 source fix: the minted message is the curated sentence EXACTLY —
        // raw transport prose rides the previous chain only, never the
        // message every bare catch arm echoes.
        self::assertSame(ExceptionSentences::network(), $error->getMessage());
        self::assertStringNotContainsString('Connection refused', $error->getMessage());
        self::assertInstanceOf(\RuntimeException::class, $error->getPrevious());
        self::assertSame('Connection refused', $error->getPrevious()?->getMessage());
    }

    /**
     * @return array<string,array{string}>
     */
    public static function unparseableSuccessBodies(): array
    {
        return [
            'html captive portal' => ['<!doctype html><title>Sign in to Wi-Fi</title>'],
            'plain garbage' => ['garbage'],
            'truncated object' => ['{"libraries":[{"id":"l1"'],
        ];
    }

    /**
     * CON-6: a 2xx whose non-empty body is not JSON must fail closed — it is
     * NOT an empty success payload. Mutation teeth: reverting decode() to the
     * old `is_array($decoded) ? $decoded : []` coercion resolves [] here and
     * awaitError() fails.
     */
    #[DataProvider('unparseableSuccessBodies')]
    public function testUnparseableSuccessBodyFailsClosedAsNetworkError(string $body): void
    {
        $t = (new FakeTransport())->raw(200, $body);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->send('GET', '/api/v1/libraries'));

        self::assertInstanceOf(NetworkError::class, $error);
        // ExceptionSentences idiom: the minted message is the curated sentence
        // EXACTLY; the diagnostic rides the previous chain to the log only.
        self::assertSame(ExceptionSentences::network(), $error->getMessage());
        self::assertSame(0, $error->statusCode);
        self::assertNull($error->body);
        $previous = $error->getPrevious();
        self::assertInstanceOf(\UnexpectedValueException::class, $previous);
        self::assertStringContainsString('invalid JSON', $previous->getMessage());
        self::assertStringContainsString('HTTP 200', $previous->getMessage());
        self::assertInstanceOf(\JsonException::class, $previous->getPrevious());
        self::assertSame(1, $t->requestCount(), 'a bad 2xx body is not retried');
    }

    public function testUnparseableSuccessBodyFailsClosedThroughATypedEndpoint(): void
    {
        // The typed wrappers must not launder the failure into an empty list.
        $t = (new FakeTransport())->raw(200, '<html>proxy error</html>');
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->libraries());

        self::assertInstanceOf(NetworkError::class, $error);
        self::assertSame(ExceptionSentences::network(), $error->getMessage());
    }

    /**
     * @return array<string,array{int,string}>
     */
    public static function genuinelyEmptySuccessBodies(): array
    {
        return [
            '200 empty' => [200, ''],
            '204 empty' => [204, ''],
            '200 whitespace only' => [200, " \n\t"],
        ];
    }

    #[DataProvider('genuinelyEmptySuccessBodies')]
    public function testGenuinelyEmptySuccessBodyStaysEmptyArray(int $status, string $body): void
    {
        $t = (new FakeTransport())->raw($status, $body);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        self::assertSame([], $this->await($client->send('POST', '/api/v1/noop')));
    }

    public function testUnparseableErrorBodyStaysApiErrorWithItsStatus(): void
    {
        // Non-2xx already fails closed on its status: a garbage 502 body is
        // still the status-bearing ApiError, not a NetworkError.
        $t = (new FakeTransport())->raw(502, '<html>Bad Gateway</html>');
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->send('GET', '/api/v1/libraries'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertNotInstanceOf(NetworkError::class, $error);
        self::assertSame(502, $error->statusCode);
        self::assertSame('Request failed (HTTP 502)', $error->getMessage());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideNonArrayEnvelopeData(): array
    {
        return [
            'string' => ['{"success":true,"data":"x"}'],
            'null' => ['{"success":true,"data":null}'],
            'int' => ['{"success":true,"data":42}'],
        ];
    }

    /**
     * [review console-api-012] Envelope data that is not a JSON object/array is a
     * server contract break: it must fail closed as the typed ApiError with the
     * curated invalid-response sentence — previously it escaped decode()'s
     * ': array' return type as a raw TypeError through every consumer's
     * instanceof cascade.
     */
    #[DataProvider('provideNonArrayEnvelopeData')]
    public function testNonArrayEnvelopeDataThrowsTypedApiErrorNotTypeError(string $body): void
    {
        $t = (new FakeTransport())->raw(200, $body);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->send('GET', '/api/v1/libraries'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertNotInstanceOf(NetworkError::class, $error);
        self::assertSame(200, $error->statusCode);
        self::assertSame(Lang::t('errors.invalid_response'), $error->getMessage());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideScalarJsonBodies(): array
    {
        return [
            'int' => ['42', 'int'],
            'string' => ['"hello"', 'string'],
            'bool' => ['true', 'bool'],
            'null' => ['null', 'null'],
            'float' => ['3.5', 'float'],
        ];
    }

    /**
     * [review console-api-013] Valid JSON that is not an object/array is NOT a
     * payload: only ''/whitespace fold to the empty success []. A scalar 2xx
     * body rejects as the curated NetworkError family (a captive portal can
     * serve anything parseable); the type diagnostic rides the previous chain
     * to the log only, and nothing retries.
     */
    #[DataProvider('provideScalarJsonBodies')]
    public function testScalarValidJsonBodyRejectsAsCuratedNetworkError(string $body, string $typeWord): void
    {
        $t = (new FakeTransport())->raw(200, $body);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->send('GET', '/api/v1/libraries'));

        self::assertInstanceOf(NetworkError::class, $error);
        self::assertSame(ExceptionSentences::network(), $error->getMessage());
        self::assertSame(0, $error->statusCode);
        self::assertNull($error->body);
        $previous = $error->getPrevious();
        self::assertInstanceOf(\UnexpectedValueException::class, $previous);
        self::assertStringContainsString('HTTP 200', $previous->getMessage());
        self::assertStringContainsString('got ' . $typeWord, $previous->getMessage());
        self::assertSame(1, $t->requestCount());
    }

    public function testScalarBodyOnNonSuccessStatusKeepsStatusBearingApiError(): void
    {
        // A scalar on a 5xx stays the generic status-bearing ApiError — the
        // decode shape law only hardens paths that would otherwise "succeed".
        $t = (new FakeTransport())->raw(500, '42');
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->send('GET', '/api/v1/libraries'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertNotInstanceOf(NetworkError::class, $error);
        self::assertSame(500, $error->statusCode);
        self::assertSame('Request failed (HTTP 500)', $error->getMessage());
    }

    public function testErrorEnvelopeMessageAndBodyLeavesAreDisplaySanitized(): void
    {
        // [review console-api-044] The message is display-sanitized at capture
        // and every string leaf of the attached body at throw time, so a screen
        // echoing $error->body[...] cannot bypass the sanitizer.
        $t = (new FakeTransport())->json(200, [
            'success' => false,
            'message' => "failed\x1b[2;3;999H quiet",
            'detail' => ['inner' => "host\x07\x7f\x00 tail"],
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->send('GET', '/api/v1/libraries'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertDisplayInert($error->getMessage(), 'failed');
        $body = $error->body;
        self::assertIsArray($body);
        self::assertIsString($body['detail']['inner']);
        self::assertDisplayInert($body['detail']['inner'], 'tail');
    }

    public function testAuthErrorBodyLeavesAreDisplaySanitized(): void
    {
        $t = (new FakeTransport())->json(401, [
            'error' => "bad token \x1b[31m",
            'detail' => ['hint' => "see \x07 docs"],
        ]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', '', 'Bearer', null)); // no refresh: 401 surfaces directly

        $error = $this->awaitError($client->send('GET', '/api/v1/libraries'));

        self::assertInstanceOf(AuthError::class, $error);
        self::assertDisplayInert($error->getMessage(), 'bad token');
        $body = $error->body;
        self::assertIsArray($body);
        self::assertIsString($body['detail']['hint']);
        self::assertDisplayInert($body['detail']['hint'], 'docs');
    }

    public function testLargeValidEnvelopeDecodesIntact(): void
    {
        // [review console-api-017] The full-body trim copy is reachable only on
        // the json_decode failure path now; a large valid body decodes and
        // resolves untouched (no ~1MB transient per successful request).
        $items = [];
        for ($i = 0; $i < 2000; $i++) {
            $items[] = ['id' => $i, 'name' => str_repeat('phlix-', 100) . $i];
        }
        $body = json_encode(['success' => true, 'data' => ['items' => $items]]);
        self::assertIsString($body);
        self::assertGreaterThan(1_000_000, strlen($body));

        $t = (new FakeTransport())->raw(200, $body);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $result = $this->await($client->send('GET', '/api/v1/libraries'));

        self::assertSame(['items' => $items], $result);
    }

    /**
     * Terminal-control posture (mirrors ServerTextControlInjectionTest): none of
     * the hostile bytes survive, and the visible text does.
     */
    private function assertDisplayInert(string $text, string $mustKeep): void
    {
        foreach (["\x1b", "\x07", "\x7f", "\x00"] as $hostile) {
            self::assertStringNotContainsString($hostile, $text);
        }
        self::assertStringContainsString($mustKeep, $text);
    }

    public function testServerErrorBecomesApiError(): void
    {
        $t = (new FakeTransport())->json(500, ['error' => 'boom']);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->libraries());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(500, $error->statusCode);
        self::assertNotInstanceOf(AuthError::class, $error);
    }

    public function testClearToken(): void
    {
        $client = new ApiClient(self::BASE, new FakeTransport());
        $client->setToken(new TokenBundle('t', 'r'));

        $client->clearToken();

        self::assertNull($client->token());
    }

    // ---- request body encoding [review console-api-011] ----------------

    /**
     * console-api-011: an unencodable body must reject with a typed ApiError
     * BEFORE any dial is issued. Unguarded, json_encode returned false on
     * invalid UTF-8, the (string) cast turned that into '' and the client
     * POSTed a silently EMPTY body — the mutation was lost and the server 400s
     * opaquely. Mutation teeth: drop JSON_THROW_ON_ERROR and the transport
     * records a request whose body is '', failing both assertions below.
     */
    public function testInvalidUtf8RequestBodyRejectsTypedWithoutDialling(): void
    {
        $t = new FakeTransport();
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->send('POST', '/api/v1/media/m1/ratings', [], [
            'score' => 8.5,
            'comment' => "kept \xFF\xFE invalid utf-8",
        ]));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertNotInstanceOf(NetworkError::class, $error, 'a local encode failure is not a transport failure');
        self::assertNotInstanceOf(AuthError::class, $error, 'an unencodable body says nothing about the session');
        self::assertSame('Request failed', $error->getMessage());
        self::assertSame(0, $error->statusCode);
        self::assertNull($error->body);
        // ExceptionSentences doctrine: the JsonException diagnostic rides the
        // previous chain to the log only, never into the message.
        self::assertInstanceOf(\JsonException::class, $error->getPrevious());
        self::assertSame(0, $t->requestCount(), 'the client never dials with an unencodable body');
    }

    /**
     * The same guard on a typed rail: a non-finite float score is as
     * unencodable as invalid UTF-8, and the caller must learn that from the
     * promise rather than from an opaque server 400.
     */
    public function testNonFiniteFloatRequestBodyRejectsTypedWithoutDialling(): void
    {
        $t = new FakeTransport();
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $error = $this->awaitError($client->setMediaRating('m1', NAN));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Request failed', $error->getMessage());
        self::assertInstanceOf(\JsonException::class, $error->getPrevious());
        self::assertSame(0, $t->requestCount());
    }

    /**
     * The guard must not cost the healthy path anything: an ordinary body is
     * still encoded once and sent byte-for-byte.
     */
    public function testEncodableRequestBodyStillSendsItsPayload(): void
    {
        $t = (new FakeTransport())->json(200, []);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('t', 'r'));

        $this->await($client->setMediaRating('m1', 8.5));

        self::assertSame(1, $t->requestCount());
        $req = $t->requestAt(0);
        self::assertSame('application/json', $req['headers']['Content-Type']);
        self::assertSame(['score' => 8.5], json_decode($req['body'], true));
    }

    // ---- auth bundle guards [reviews console-api-003 / 004 / 022] -----

    public function testLoginSettlingAfterServerSwitchDoesNotApplyOrPersistBundle(): void
    {
        $transport = new class () implements \Phlix\Console\Api\Transport {
            /** @var \React\Promise\Deferred<\Psr\Http\Message\ResponseInterface> */
            public \React\Promise\Deferred $pending;

            public function send(string $method, string $url, array $headers, string $body): PromiseInterface
            {
                $this->pending = new \React\Promise\Deferred();

                return $this->pending->promise();
            }
        };
        $client = new ApiClient(self::BASE, $transport);
        $persisted = [];
        $client->onTokenChanged(function (TokenBundle $b) use (&$persisted): void {
            $persisted[] = $b;
        });

        $outcome = null;
        $client->login('joe', 'secret')->then(
            static function () use (&$outcome): void {
                $outcome = 'resolved';
            },
            static function (\Throwable $e) use (&$outcome): void {
                $outcome = $e;
            },
        );

        // Switch to server B while A's login is still in flight.
        $client->setBaseUrl('https://other.example');
        $client->setToken(null);

        $transport->pending->resolve(new \React\Http\Message\Response(
            200,
            ['Content-Type' => 'application/json'],
            (string) json_encode($this->authResponse('access-A', 'refresh-A')),
        ));

        self::assertInstanceOf(AuthError::class, $outcome);
        self::assertStringContainsString(Lang::t('api.server_changed_during', ['operation' => Lang::t('api.operation_login')]), $outcome->getMessage());
        self::assertSame([], $persisted, "A's bundle must not be persisted under B's identity");
        self::assertNull($client->token(), "A's bundle must not become B's token");
    }

    public function testRegisterSettlingAfterServerSwitchDoesNotApplyOrPersistBundle(): void
    {
        $transport = new class () implements \Phlix\Console\Api\Transport {
            /** @var \React\Promise\Deferred<\Psr\Http\Message\ResponseInterface> */
            public \React\Promise\Deferred $pending;

            public function send(string $method, string $url, array $headers, string $body): PromiseInterface
            {
                $this->pending = new \React\Promise\Deferred();

                return $this->pending->promise();
            }
        };
        $client = new ApiClient(self::BASE, $transport);
        $persisted = [];
        $client->onTokenChanged(function (TokenBundle $b) use (&$persisted): void {
            $persisted[] = $b;
        });

        $outcome = null;
        $client->register('joe', 'joe@x.tld', 'secret')->then(
            static function () use (&$outcome): void {
                $outcome = 'resolved';
            },
            static function (\Throwable $e) use (&$outcome): void {
                $outcome = $e;
            },
        );

        // Switch to server B while A's registration is still in flight.
        $client->setBaseUrl('https://other.example');
        $client->setToken(null);

        $transport->pending->resolve(new \React\Http\Message\Response(
            200,
            ['Content-Type' => 'application/json'],
            (string) json_encode($this->authResponse('access-A', 'refresh-A')),
        ));

        self::assertInstanceOf(AuthError::class, $outcome);
        self::assertStringContainsString(Lang::t('api.server_changed_during', ['operation' => Lang::t('api.operation_registration')]), $outcome->getMessage());
        self::assertSame([], $persisted, "A's bundle must not be persisted under B's identity");
        self::assertNull($client->token(), "A's bundle must not become B's token");
    }

    public function testLoginRejectsGarbageBundleAndKeepsStoredSession(): void
    {
        // A success-shaped 2xx carrying no token must not wipe a good session
        // by being folded into an all-empty bundle [review console-api-004].
        $t = (new FakeTransport())->json(200, ['success' => true, 'data' => []]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('keep-me', 'keep-ref'));
        $persisted = [];
        $client->onTokenChanged(function (TokenBundle $b) use (&$persisted): void {
            $persisted[] = $b;
        });

        $error = $this->awaitError($client->login('joe', 'secret'));

        self::assertInstanceOf(AuthError::class, $error);
        self::assertStringContainsString(Lang::t('api.invalid_token_bundle_during', ['operation' => Lang::t('api.operation_login')]), $error->getMessage());
        self::assertSame('keep-me', $client->token()?->accessToken, 'the stored token is not overwritten by garbage');
        self::assertSame([], $persisted, 'nothing is persisted when the bundle fails validation');
    }

    public function testRegisterRejectsGarbageBundleAndKeepsStoredSession(): void
    {
        $t = (new FakeTransport())->json(200, ['success' => true, 'data' => []]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('keep-me', 'keep-ref'));
        $persisted = [];
        $client->onTokenChanged(function (TokenBundle $b) use (&$persisted): void {
            $persisted[] = $b;
        });

        $error = $this->awaitError($client->register('joe', 'joe@x.tld', 'secret'));

        self::assertInstanceOf(AuthError::class, $error);
        self::assertStringContainsString(Lang::t('api.invalid_token_bundle_during', ['operation' => Lang::t('api.operation_registration')]), $error->getMessage());
        self::assertSame('keep-me', $client->token()?->accessToken);
        self::assertSame([], $persisted);
    }

    public function testRefreshRejectsGarbageBundleAndKeepsStoredToken(): void
    {
        $t = (new FakeTransport())->json(200, ['success' => true, 'data' => []]);
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('keep-me', 'keep-ref'));
        $persisted = [];
        $client->onTokenChanged(function (TokenBundle $b) use (&$persisted): void {
            $persisted[] = $b;
        });

        $error = $this->awaitError($client->refresh());

        self::assertInstanceOf(AuthError::class, $error);
        self::assertStringContainsString(Lang::t('api.invalid_token_bundle_during', ['operation' => Lang::t('api.operation_token_refresh')]), $error->getMessage());
        self::assertSame('keep-me', $client->token()?->accessToken);
        self::assertSame([], $persisted);
        self::assertSame(1, $t->requestCount(), 'the rejected bundle is not retried');
    }

    public function testRefreshWithoutTokenEmitsNoPhpWarning(): void
    {
        // The bare property read on a null token warned into the TUI stream
        // before the null-safe fix [review console-api-022].
        $client = new ApiClient(self::BASE, new FakeTransport());

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            if ($level === E_WARNING) {
                $warnings[] = $message;
            }

            return true;
        });

        try {
            $error = $this->awaitError($client->refresh());
        } finally {
            restore_error_handler();
        }

        self::assertInstanceOf(AuthError::class, $error);
        self::assertSame(Lang::t('api.no_refresh_token'), $error->getMessage());
        foreach ($warnings as $warning) {
            self::assertStringNotContainsString('refreshToken', $warning);
        }
    }

    // ---- helpers -------------------------------------------------------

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

        self::fail('Expected the promise to reject, but it resolved.');
    }
}
