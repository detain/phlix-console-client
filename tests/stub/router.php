<?php

// Stub HTTP server for the CI smoke leg and the admin e2e tests
// [phlix-console-client__admin::S-cadmin-048; findings console-admin-021,
// console-admin-037].
//
// Four surfaces, in dispatch order:
//
//  1. GET /api/v1/libraries — unauthenticated 200 with real rows. The
//     `bin/phlix run --selftest` http-reachable/decode-ok rung dials this
//     exact path with no bearer (see runSelftest() in bin/phlix), and the
//     libraries rail round-trips the rows through the real client stack.
//  2. The ADMIN route table — every [method, pathTemplate] tuple under
//     /api/v1/admin/ that phlix-server registers, read live from the
//     vendored manifest tests/fixtures/server-route-manifest.json (166
//     tuples; the file is never hand-edited, see the
//     server-route-manifest-gate rule). A {param} segment matches any
//     single concrete segment, segment-exactly — never a prefix. The bearer
//     decides the leg: `Bearer admin-token` is served (a shaped payload on
//     the rail-family round-trip routes, a bare {"success":true} on every
//     other admin tuple), `Bearer user-token` gets 403 on EVERY admin tuple
//     — the non-admin fixture leg the e2e sweep pins per route — and any
//     other (or missing) bearer gets 401.
//  3. The /api/v1/profiles/... twins the parental rail dials (user-scoped
//     routes, also read from the manifest): any valid bearer is served, no
//     bearer gets 401.
//  4. Everything else 404s, exactly as the pre-048 stub did.
//
// Dispatch is closure-based on purpose: a router script that both declares
// top-level symbols and executes is the PSR-1 side-effect error this file
// must not carry (it sits under the phpcs tests/ gate).

$uri = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$uri = is_string($uri) && $uri !== '' ? $uri : '/';
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
$token = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : null;

$answer = static function (int $status, array $body): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_THROW_ON_ERROR);
};

/**
 * First template matching the concrete path, or null. Segment-exact: a
 * {param} segment absorbs exactly one non-empty segment, so
 * /users/{id} can never match /users/{id}/profiles.
 *
 * @param list<string> $templates
 */
$match = static function (array $templates, string $path): ?string {
    foreach ($templates as $template) {
        $regex = '#^' . implode('/', array_map(
            static fn (string $segment): string => preg_match('#^\{[^{}]+\}$#', $segment) === 1
                ? '[^/]++'
                : preg_quote($segment, '#'),
            explode('/', $template),
        )) . '$#';
        if (preg_match($regex, $path) === 1) {
            return $template;
        }
    }

    return null;
};

/**
 * Shaped payloads for the rail-family round-trip routes, keyed
 * "METHOD template". Each body is the real controller's answer as pinned
 * by that client's unit tests — envelopes included, because
 * ApiClient::decode() strips {success,data} centrally and the rails read
 * the remainder. Every other admin tuple answers {"success":true}.
 *
 * @return array<string, array<array-key, mixed>>
 */
$shaped = static function (): array {
    return [
        'GET /api/v1/admin/users' => [
            'users' => [
                ['id' => 'u-1', 'username' => 'bob', 'email' => 'bob@x', 'is_admin' => 1, 'status' => 'active', 'last_login' => '2026-06-26'],
                ['id' => 'u-2', 'username' => 'amy', 'email' => 'amy@x', 'is_admin' => 0, 'status' => 'pending'],
            ],
        ],
        'GET /api/v1/admin/users/{userId}/profiles' => [
            'profiles' => [
                ['id' => 'p-1', 'name' => 'Owner', 'content_rating' => 'R', 'is_active' => 1, 'pin_required_for_admin' => 1],
                ['id' => 'p-2', 'name' => 'Kids', 'content_rating' => 'PG', 'is_active' => 1, 'pin_required_for_admin' => 0],
            ],
        ],
        'GET /api/v1/admin/backup/list' => [
            'success' => true,
            'data' => [
                ['id' => 'b-1', 'label' => 'nightly', 'size_bytes' => 2048, 'is_s3' => 0, 'created_at' => '2026-06-26 12:00:00'],
            ],
            'count' => 1,
        ],
        'GET /api/v1/admin/auth-providers' => [
            'providers' => [
                ['name' => 'github', 'enabled' => true, 'supports_authentication' => true, 'live' => true],
                ['name' => 'ldap', 'enabled' => false, 'supports_authentication' => false],
            ],
        ],
        'GET /api/v1/admin/fs/browse' => [
            'success' => true,
            'data' => [
                'path' => '/srv/media',
                'parent' => '/srv',
                'entries' => [
                    ['name' => 'movies', 'path' => '/srv/media/movies'],
                    ['name' => 'movie.mkv', 'path' => '/srv/media/movie.mkv', 'type' => 'file', 'size' => 1234567, 'modified' => '2026-12-01T00:00:00Z'],
                ],
            ],
        ],
        'POST /api/v1/admin/remote/hub/pair' => [
            'success' => true, 'claimCode' => '492-117', 'claimId' => 'cl-1', 'expiresIn' => 300,
        ],
        'GET /api/v1/admin/dashboard/now-playing' => [
            'success' => true,
            'data' => [['stream_id' => 'st-1', 'username' => 'joe', 'media_title' => 'Heat', 'progress_percent' => 42.0]],
            'count' => 1,
        ],
        'GET /api/v1/admin/dashboard/top-users' => [
            'success' => true,
            'data' => [['user_id' => 'u-1', 'username' => 'joe', 'play_count' => 12]],
            'count' => 1,
        ],
        'GET /api/v1/admin/dashboard/top-media' => [
            'success' => true,
            'data' => [['media_item_id' => 'm-1', 'title' => 'Heat', 'play_count' => 7]],
            'count' => 1,
        ],
        'GET /api/v1/admin/dashboard/storage' => [
            'success' => true,
            'data' => [
                'movie_bytes' => 1000, 'series_bytes' => 2000, 'music_bytes' => 300,
                'photo_bytes' => 40, 'transcode_cache_bytes' => 5,
            ],
        ],
        'GET /api/v1/admin/dashboard/activity' => [
            'success' => true,
            'data' => [['id' => 'a-1', 'event_type' => 'login', 'username' => 'joe', 'occurred_at' => '2026-06-26 12:00:00']],
            'count' => 1,
        ],
        'GET /api/v1/admin/dlna/status' => [
            'enabled' => true, 'running' => true, 'serverId' => 'srv-1',
            'friendlyName' => 'Phlix', 'port' => 1900, 'baseUrl' => 'http://10.0.0.5:1900/',
        ],
        'GET /api/v1/admin/livetv/tuners' => [
            'success' => true,
            'tuners' => [
                ['id' => 't-1', 'tuner_id' => 'hdhr-1', 'type' => 'hdhomerun', 'name' => 'Living Room', 'enabled' => 1, 'status' => 'online'],
                ['id' => 't-2', 'tuner_id' => 'iptv-1', 'type' => 'iptv', 'name' => 'IPTV', 'enabled' => 0, 'status' => 'offline'],
            ],
        ],
        'GET /api/v1/admin/metrics/snapshot' => [
            'success' => true,
            'data' => [
                'bytes_in_per_sec' => 12.5, 'bytes_out_per_sec' => 34.5, 'active_connections' => 7,
                'requests_per_sec' => 1.25, 'error_rate' => 0.0, 'p50_ms' => 10.0, 'p95_ms' => 40.0, 'p99_ms' => 80.0,
            ],
        ],
        'GET /api/v1/profiles/{profileId}/schedules' => [
            'schedules' => [
                ['id' => 1, 'profile_id' => 'p-1', 'name' => 'Weekday Evenings', 'start_time' => '18:00:00', 'end_time' => '22:00:00', 'days_of_week' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'is_active' => true],
            ],
        ],
        'GET /api/v1/admin/plugins' => [
            'plugins' => [
                ['name' => 'trakt', 'version' => '1.0', 'type' => 'scrobbler', 'enabled' => true, 'installed_at' => '2026-06-26T12:00:00-04:00', 'signed' => true],
                ['name' => 'lastfm', 'version' => '2.0', 'type' => 'scrobbler', 'enabled' => false, 'signed' => false],
            ],
        ],
        'GET /api/v1/admin/remote/hub/status' => [
            'paired' => true, 'serverId' => 'srv-1', 'hubUrl' => 'https://hub.example',
            'enrolledAt' => '2026-06-01 08:00:00', 'lastHeartbeat' => '2026-06-26 12:00:00',
        ],
        'GET /api/v1/admin/remote/subdomain/status' => [
            'claimed' => true, 'subdomain' => 'joeserver', 'fqdn' => 'joeserver.phlix.app',
        ],
        'GET /api/v1/admin/remote/relay/status' => [
            'connected' => true, 'active' => true, 'endpoint' => 'wss://relay.example',
        ],
        'GET /api/v1/admin/remote/portforward/status' => [
            'enabled' => true, 'method' => 'upnp', 'externalIp' => '203.0.113.7',
            'externalPort' => 18096, 'hostname' => 'router.lan',
        ],
        'GET /api/v1/admin/settings' => [
            'success' => true,
            'data' => [
                'settings' => ['theme' => 'dark', 'port' => 8096, 'debug' => true],
                'types' => ['theme' => 'string', 'port' => 'int', 'debug' => 'bool'],
                'overridden' => ['port'],
            ],
        ],
        'GET /api/v1/admin/transcoding/accelerators' => [
            'accelerators' => [
                ['name' => 'vaapi', 'encoders' => ['h264_vaapi', 'hevc_vaapi'], 'isHardware' => true],
                ['name' => 'libx264', 'encoders' => ['libx264'], 'isHardware' => false],
            ],
            'ffmpeg_version' => '8.0.1',
            'preferred_accelerator' => 'vaapi',
        ],
        'GET /api/v1/admin/watch-history' => [
            'success' => true,
            'data' => [
                ['id' => 'wh-1', 'media_item_id' => 'm-1', 'media_name' => 'Heat', 'media_type' => 'movie', 'user_id' => 'u-1', 'username' => 'joe', 'last_watched_at' => '2026-12-01 09:00:00', 'playback_status' => 'completed'],
            ],
            'count' => 1,
        ],
        'GET /api/v1/admin/webhooks/subscriptions' => [
            'success' => true,
            'data' => [
                'subscriptions' => [
                    ['id' => 'w-1', 'url' => 'https://hook.example/ep', 'events' => ['item.added'], 'secret' => 'plain-secret', 'is_active' => true],
                ],
                'total' => 1,
            ],
        ],
    ];
};

// Surface 1: the selftest rung — unauthenticated, one real library list.
if ($method === 'GET' && $uri === '/api/v1/libraries') {
    $answer(200, [
        'libraries' => [
            ['id' => 'lib-1', 'name' => 'Movies', 'type' => 'movie', 'item_count' => 42],
            ['id' => 'lib-2', 'name' => 'Shows', 'type' => 'series', 'item_count' => 7],
        ],
    ]);
    return;
}

$decoded = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/server-route-manifest.json'), true);
if (!is_array($decoded) || !isset($decoded['routes']) || !is_array($decoded['routes'])) {
    $answer(500, ['error' => 'stub manifest unreadable']);
    return;
}

$adminRoutes = [];
$twinRoutes = [];
foreach ($decoded['routes'] as $tuple) {
    if (!is_array($tuple) || count($tuple) < 2 || !is_string($tuple[0]) || !is_string($tuple[1])) {
        continue;
    }
    if (str_starts_with($tuple[1], '/api/v1/admin/')) {
        $adminRoutes[$tuple[0]][] = $tuple[1];
    } elseif (str_starts_with($tuple[1], '/api/v1/profiles/')) {
        $twinRoutes[$tuple[0]][] = $tuple[1];
    }
}

// Surface 2: the admin route table — the bearer decides the leg.
if (str_starts_with($uri, '/api/v1/admin/')) {
    $template = $match($adminRoutes[$method] ?? [], $uri);
    if ($template === null) {
        $answer(404, ['error' => 'Not Found']);
        return;
    }
    if ($token === 'admin-token') {
        $answer(200, $shaped()[$method . ' ' . $template] ?? ['success' => true]);
        return;
    }
    if ($token === 'user-token') {
        $answer(403, ['error' => 'Admin access required']);
        return;
    }
    $answer(401, ['error' => 'Authentication required']);
    return;
}

// Surface 3: the parental rail's user-scoped profile twins.
if (str_starts_with($uri, '/api/v1/profiles/')) {
    $template = $match($twinRoutes[$method] ?? [], $uri);
    if ($template !== null) {
        if ($token === 'admin-token' || $token === 'user-token') {
            $answer(200, $shaped()[$method . ' ' . $template] ?? ['success' => true]);
            return;
        }
        $answer(401, ['error' => 'Authentication required']);
        return;
    }
}

// Surface 4: the pre-048 default — plain 404.
http_response_code(404);
echo 'Not Found';
