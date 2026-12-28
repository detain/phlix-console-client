<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api;

use Phlix\Console\Api\Cast\CastBackend;
use PHPUnit\Framework\TestCase;

/**
 * S405 console route gate (S280 closure for phlix-console-client).
 *
 * WHAT IT PINS: every URL the console's request-issuing code can put on the
 * SERVER wire is tuple-exact against the VENDORED phlix-server route manifest
 * (`tests/fixtures/server-route-manifest.json`, a byte-for-byte copy of
 * `@phlix/contracts` `dist/server-route-manifest.json` AS TAGGED in contracts
 * v0.5.10 (tag peel 56d3b7fe) — 436 tuples @ phlix-server 7c78e57a, md5
 * a03f7dfd; vendored by S-cononce-009 on 2026-12-25 from then-untagged
 * contracts master fccfc759, and S-ctr-019 (2026-12-28, run d28ctr03) proves
 * those bytes are now the PUBLISHED tag's — byte-identical, an honest-zero
 * re-vendor: the file did not move, the citation rotated). The expected set
 * comes from the SERVER side
 * only — a manifest derived from the client it checks would self-adjust and
 * pass every defect it exists to catch (S276/S279/S280 shipped because no
 * such gate existed on console).
 *
 * Why VENDORING and not a pinned dependency: phlix-contracts is pin-free (a
 * pure-PHP repo) and the console has no node_modules install path for the JS
 * dist — the sanctioned cross-repo pattern is the byte-for-byte vendored copy
 * (identical to mobile, roku and tizen). The tagged import path the prior note
 * promised ("replaces the copies when the next contracts tag ships") is now
 * MOOT for the data: the next contracts tag (v0.5.10) shipped and these
 * copies ARE its bytes; consuming the artifact by subpath instead of by copy
 * stays a separate estate-wide call, unchanged.
 *
 * MATCHING IS SEGMENT-EXACT, NEVER SUBSTRING: `{param}` segments are compared
 * as whole segments (client dynamic parts canonicalise to `{P}` from
 * token_get_all reconstruction); lengths must agree, so `/media/{id}` can
 * never absorb `/media/{id}/markers`. A client LITERAL that lands on a server
 * PARAM (`GET /media/match` riding `/media/{id}` with id='match' — the S405
 * discovery) is a collision the loose compare would hide, so every such
 * occurrence is pinned explicitly below; a new one fails the pin.
 *
 * COVERAGE IS A PIN, NOT A PROMISE: per-class anchor counts, expansion counts
 * per suffix helper, the cast suffix-literal set, per-command cast counts, the
 * hub negative partition per-PATH (console HubClient rides the shared
 * ApiClient — base flips at runtime — so per-FILE exclusion, which tizen
 * could use, is WRONG here), the WS socket pin and the per-file token-count
 * blindness sweep all RED on scanner blindness, silent shrink/grow, or new
 * request surfaces outside the enumerated shapes.
 *
 * SCAN METHODOLOGY (token_get_all — immune to docblock noise):
 * - anchors: authed/exchange/send/request with a literal verb first arg, and
 *   url(path, …) (GET). `self::CONST` resolved from per-file T_CONST harvest;
 *   rawurlencode/$var/method results → `{P}`; PHP 8 casts arrive as
 *   `(`/T_STRING/`)` (no T_CAST token).
 * - suffix helpers (`send('POST', self::BASE . $suffix)`): expanded from every
 *   same-file `->helper(…)` caller's first-argument literal expression.
 * - cast surface: composed at RUNTIME via the production CastBackend enum
 *   (cases/basePath/devicesPath/devicePath + capability guards), paired with
 *   the pinned CastClient literal-suffix set.
 * - returned serve-URL literals (subtitles/external) are pinned as a partition.
 *
 * KNOWN LIMIT (documented, same as the tizen gate): a URL deliberately SPLIT
 * across separate quoted fragments before the call (`const P = '/api'`;
 * `send('GET', P . '/v1/x')`) evades both scanner and sweep; none exists in
 * this tree, and the per-file token accounting makes any accidental split
 * fail the sweep (two swept fragments, one consumed).
 */
final class ServerRouteManifestGateTest extends TestCase
{
    private const GATE_ID = 's405-console-route-gate-v1';

    private const REPO_ROOT = __DIR__ . '/../../..';

    private const MANIFEST_PATH = __DIR__ . '/../../fixtures/server-route-manifest.json';

    private const EXPECTED_MD5 = 'a03f7dfdf87cfa76df8a147ae8274d07';

    private const EXPECTED_SERVER_SHA = '7c78e57a4ffe3ac459ad3568df9fd718a20b2aab';

    // cs#46 currency re-vendor ritual token (code-resident survival assertion target).
    public const CS46_CURRENCY_TOKEN = 'CS46CURRENCYPINX9X1';

    /**
     * Per-anchor-file reconstruction pins, measured on the tree at gate time.
     * A number moving means the client started/stopped issuing URLs (update
     * WITH the manifest check passing) or the scanner went blind (find out
     * which BEFORE touching a number).
     */
    private const PER_CLASS_ANCHORS = [
        // [S-admin-21] split part 1: 120 → 94 here — the metrics/stats,
        // webhooks, auth providers, watch history and backups rails moved
        // verbatim into the per-domain sub-clients (25 anchor sites, pinned
        // individually below) and the pluginUpdateInfo duplicate left with
        // its one anchor site. Moved sites re-home; no endpoint changed.
        // Measured red, rotated.
        // [S-cadmin-022] 10 → 3 — the seven zero-caller config rails (OIDC/
        // LDAP/GitHub GET+SAVE and the LDAP test) left the estate with the
        // phantom settings-form claim they were stranded behind
        // (console-admin-011). Measured red, rotated.
        'src/Api/Admin/AdminAuthProvidersClient.php' => 3,
        'src/Api/Admin/AdminBackupsClient.php' => 3,
        // S-console-once-51 DEBT-CURE (landed by S-console-once-38): 118 → 120 —
        // the two GET service-status rails added per-class anchor sites; the
        // manifest tuples matched (only this size pin went stale). Measured red
        // at 904823c, green at parent a008d31; rotated with attribution.
        // [S-admin-21] split part 2: 94 → 45 — 44 anchor sites re-home to
        // AdminDashboardClient (8), AdminLiveTvClient (18), AdminPluginsClient
        // (16) and AdminServerSettingsClient (2); 5 unwired rails deleted with
        // the disposition (match/apply, posters GET, poster PUT, the trakt and
        // lastfm disconnects). No endpoint entered or left the estate besides
        // those deletions. Measured red, rotated.
        // [S-admin-21] split part 3: 45 → 23 — 22 anchor sites re-home to
        // AdminUsersClient (4), AdminUserProfilesClient (6),
        // AdminLibrariesClient (10) and AdminDlnaClient (2) with the rails
        // moved byte-identical (the USERS const deliberately appears in BOTH
        // user-facing clients — self:: resolves per-file; PROFILES, LIBRARIES,
        // ADMIN_LIBRARIES and DLNA re-home with their callers). No endpoint
        // entered or left the estate. Measured red, rotated.
        // [S-admin-21] split part 4: 23 → 4 — 19 anchor sites re-home to
        // AdminRemoteAccessClient (6), AdminHubClient (3),
        // AdminTranscodingClient (3) and AdminParentalClient (8) with the
        // rails moved byte-identical (the REMOTE const and its remoteAction
        // glue deliberately appear in BOTH remote/hub clients — part-3 const
        // duplication precedent). The root client keeps the server-control
        // and service-status sections. No endpoint entered or left the
        // estate. Measured red, rotated.
        // [S-cononce-022]: 4 → 2 — the two GET service-status rails (trakt,
        // lastfm) left the estate with the prune of the unwired read surface;
        // the root client keeps only the restart + fs/browse server-control
        // anchors. Measured red, rotated.
        'src/Api/Admin/AdminClient.php' => 2,
        'src/Api/Admin/AdminDashboardClient.php' => 8,
        'src/Api/Admin/AdminDlnaClient.php' => 2,
        'src/Api/Admin/AdminHubClient.php' => 3,
        'src/Api/Admin/AdminLibrariesClient.php' => 10,
        'src/Api/Admin/AdminLiveTvClient.php' => 18,
        // [S-cononce-022]: 8 → 6 — statsTopUsers() and statsTopMedia() left
        // the estate with the unwired stats drill-down prune; both rails hung
        // off the surviving STATS const. Measured red, rotated.
        'src/Api/Admin/AdminMetricsClient.php' => 6,
        'src/Api/Admin/AdminParentalClient.php' => 8,
        'src/Api/Admin/AdminPluginsClient.php' => 16,
        'src/Api/Admin/AdminRemoteAccessClient.php' => 6,
        'src/Api/Admin/AdminServerSettingsClient.php' => 2,
        'src/Api/Admin/AdminTranscodingClient.php' => 3,
        'src/Api/Admin/AdminUserProfilesClient.php' => 6,
        'src/Api/Admin/AdminUsersClient.php' => 4,
        'src/Api/Admin/AdminWatchHistoryClient.php' => 1,
        'src/Api/Admin/AdminWebhooksClient.php' => 3,
        // S-console-once-23: 67 → 65 — the dead singular album/track music rails
        // left the file with two anchor sites. Measured red, rotated.
        // [S-console-once-21]: 65 → 67 — the history remove/clear callers added
        // two anchor sites (DELETE /api/v1/users/me/history[/…]). Measured red,
        // tuple-exact against the manifest, rotated.
        // [S-console-once-19]: 67 → 68 — getThemes() added the GET /api/v1/themes
        // anchor site (the theme catalogue rail). Measured red, rotated.
        // 68 → 69 — 0b18512 (the subtitle-download track-id fix in the
        // S-console-once-15b stream) added the downloadSubtitle anchor site
        // but never rotated this pin: it was stale against the file's own
        // content at HEAD before [S-admin-21] (git diff HEAD proves this lane
        // touched no line of the file). Rotated here because the identity
        // assert cannot pass a stale entry; disclosure-only — no ApiClient
        // behavior change rides in this commit. Measured red, rotated.
        // [S-console-once-18]: 69 → 71 — authSessions() and revokeAuthSession()
        // added the GET /api/v1/auth/sessions and DELETE /api/v1/auth/sessions/{id}
        // anchor sites (the sign-in device rails). Measured red, tuple-exact
        // against the manifest fixture, rotated.
        // [S-screens-014]: 71 → 72 — RecommendationsScreen's raw
        // send('GET', '/api/v1/me/recommendations') re-homed here as the typed
        // ApiClient::recommendations() seam, so the anchor site moved files
        // rather than entering the estate (TOTAL_COMPARED held at 223). The
        // screen-side entry left with it: src/Screen now carries zero route
        // literals, pinned by tests/Unit/Screen/
        // ScreensNeverCarryRouteLiteralsTest.php. Measured red, rotated.
        'src/Api/ApiClient.php' => 72,
        'src/Api/Hub/HubClient.php' => 9,
    ];

    /** url()-anchored sites (GET semantics). */
    private const URL_SITES = [
        ['src/Api/ApiClient.php', 'GET', '/api/v1/media/{P}/subtitles/{P}'],
    ];

    /**
     * Variable-receiver composition sites (cast enum + transport terminal).
     *
     * ApiClient is 2 since [CU-004]: revokeOnce() sends the logout POST
     * through the transport terminal with a variable path (the server/hub
     * URL pair is composed once in logoutAt and arrives as a parameter),
     * beside the pre-existing terminal site.
     */
    private const COMPOSITION_SITES = [
        'src/Api/ApiClient.php' => 2,
        'src/Api/Cast/CastClient.php' => 5,
    ];

    /** Expansion totals per suffix helper (glue sites are replaced by these). */
    private const EXPANSIONS_PER_HELPER = [
        'dlnaAction' => 2,
        'enqueue' => 6,
        'remoteAction' => 8,
    ];

    /** CastClient literal suffixes (new '/…' literal → RED). */
    private const CAST_SUFFIXES = [
        '/cast', '/key/Play', '/pause', '/play', '/resume', '/seek', '/send', '/status', '/stop', '/stream',
    ];

    /** CastClient suffix literal OCCURRENCES (12: /play and /key/Play appear twice). */
    private const CAST_SUFFIX_OCCURRENCES = 12;

    /** Per-command cast enumeration totals produced from the production enum. */
    private const CAST_PER_COMMAND = [
        'castTo' => 4,
        'devices' => 4,
        'pause' => 4,
        'resume' => 3,
        'seek' => 2,
        'status' => 4,
        'stop' => 3,
    ];

    /**
     * The ONLY tolerated client-literal-over-server-param collisions: Roku ECP
     * key commands ride `POST /api/v1/roku/devices/{id}/key/{keyName}` with the
     * literal `Play` key (pause toggle + resume). Any new such site (e.g. a
     * GET /media/match riding /media/{id}) fails this pin.
     */
    private const LITERAL_ON_PARAM = [
        'POST /api/v1/roku/devices/{P}/key/Play' => 2,
    ];

    /** Returned stream-serve URL literals (player fetches them outside the client). */
    private const SERVE_URLS = [
        ['src/Api/ApiClient.php', 'GET', '/api/v1/media/{P}/subtitles/external/{P}'],
    ];

    /**
     * Per-file count of `/api/v1`-carrying string tokens measured on the tree.
     * The sweep re-derives the accounted set from the scanner and asserts the
     * two agree 1:1 in BOTH directions (residual = scanner blind; phantom =
     * accounting drift).
     */
    private const SWEEP_TOKEN_COUNTS = [
        // [S-admin-21] split part 1: 30 → 24 — the six moved /api/v1 literals
        // re-home to the five sub-clients (one each; the metrics client
        // carries both the METRICS and the STATS const literals). No new
        // literals entered the estate; none left it. Measured red, rotated.
        'src/Api/Admin/AdminAuthProvidersClient.php' => 1,
        'src/Api/Admin/AdminBackupsClient.php' => 1,
        // [S-admin-21] split part 2: 24 → 18 — five literals re-home to the
        // four new sub-clients (dashboard carries both the DASHBOARD and LOGS
        // consts; live-tv, plugins and settings one each) and the MEDIA const
        // literal left the estate with the deleted match/poster rails.
        // Measured red, rotated.
        // [S-admin-21] split part 3: 18 → 12 — the USERS, PROFILES, LIBRARIES,
        // ADMIN_LIBRARIES and DLNA const literals re-homed with their rails
        // (USERS counts once per file: it appears in both user-facing clients
        // by design), and the inline '/api/v1/admin/media/merge' literal left
        // with the duplicates rails. Measured red, rotated.
        // [S-admin-21] split part 4: 12 → 2 — the ADMIN and SERVICES const
        // literals stay with the root client; the REMOTE literal is now
        // defined in BOTH remote/hub clients (+1: counts once per file under
        // the const-duplication law), TRANSCODING re-homed, and the eight
        // '/api/v1/profiles/…' parental literals re-homed with their rails.
        // Family total 12 → 13 — the one added occurrence is the deliberate
        // REMOTE duplicate, no endpoint entered or left the estate.
        // Measured red, rotated.
        // [S-cononce-022]: 2 → 1 — the SERVICES const literal left the estate
        // with the pruned trakt/lastfm status rails; only ADMIN survives.
        // Measured red, rotated.
        'src/Api/Admin/AdminClient.php' => 1,
        'src/Api/Admin/AdminDashboardClient.php' => 2,
        'src/Api/Admin/AdminDlnaClient.php' => 1,
        'src/Api/Admin/AdminHubClient.php' => 1,
        'src/Api/Admin/AdminLibrariesClient.php' => 3,
        'src/Api/Admin/AdminLiveTvClient.php' => 1,
        'src/Api/Admin/AdminMetricsClient.php' => 2,
        'src/Api/Admin/AdminParentalClient.php' => 8,
        'src/Api/Admin/AdminPluginsClient.php' => 1,
        'src/Api/Admin/AdminRemoteAccessClient.php' => 1,
        'src/Api/Admin/AdminServerSettingsClient.php' => 1,
        'src/Api/Admin/AdminTranscodingClient.php' => 1,
        'src/Api/Admin/AdminUserProfilesClient.php' => 2,
        'src/Api/Admin/AdminUsersClient.php' => 1,
        'src/Api/Admin/AdminWatchHistoryClient.php' => 1,
        'src/Api/Admin/AdminWebhooksClient.php' => 1,
        // S-console-once-23: 68 → 66 — the pruned singular album/track music rails
        // took two /api/v1 literals with them. Measured red, rotated.
        // [S-console-once-21]: 66 → 68 — the two history DELETE literals entered
        // the sweep. Measured red, rotated.
        // [S-console-once-19]: 68 → 69 — getThemes()'s '/api/v1/themes' literal
        // entered the sweep; tuple-exact against the manifest fixture.
        // 69 → 70 — 0b18512's downloadSubtitle literal entered the sweep
        // without rotating this pin (same pre-existing stale entry as the
        // anchor block above; this lane touched no line of the file).
        // Measured red, rotated; disclosure-only.
        // [S-console-once-18]: 70 → 72 — the two device-session rails' path
        // literals (sessions list + the DELETE prefix) entered the sweep.
        // Measured red, rotated.
        // [S-screens-014]: 72 → 73 — the recommendations GET literal re-homed
        // here from RecommendationsScreen (the typed seam); the estate total
        // held, this file gained the one occurrence the screen lost. Measured
        // red, rotated.
        'src/Api/ApiClient.php' => 73,
        'src/Api/Cast/CastBackend.php' => 4,
        // CU-005: 3 → 2 — the fabricated '/api/v1/me/shares' SHARES const left
        // the file with the shared-with-me rail's move to the federation
        // incoming endpoint (one /api/v1 literal fewer). Measured red, rotated.
        'src/Api/Hub/HubClient.php' => 2,
        // S-console-once-38: absent -> 1 — the WS dial literal moved onto the
        // SPEC §8.4 convention path, making it the file's first /api/v1 string
        // literal (accounted by the SyncPlayService.php carve-out in
        // GateScanner::sweep()). Measured red, rotated.
        'src/Api/SyncPlay/SyncPlayService.php' => 1,
    ];

    /** Total server-manifest-compared sites (anchors − glue − hub + expansions + cast + serve-url). */
    // S-console-once-23: 223 → 221 — the two pruned singular music rails left the
    // compared set. Measured red, rotated.
    // S-console-once-51 DEBT-CURE (landed by S-console-once-38): 221 → 223 —
    // the two GET service-status rails re-entered the compared set; each was
    // tuple-exact against the vendored manifest (only this size pin went
    // stale). Measured red at 904823c, green at parent a008d31.
    // [S-console-once-21]: 223 → 225 — the two history DELETE call sites joined
    // the compared set; both are tuple-exact against the vendored manifest.
    // Measured red, rotated.
    // [S-console-once-19]: 225 → 226 — getThemes() joins the compared set with
    // the GET /api/v1/themes anchor (tuple-exact against the fixture).
    // [S-admin-21]: 226 held — the split deletes one compared anchor (the
    // pluginUpdateInfo duplicate), exactly offsetting 0b18512's +1 in
    // ApiClient that never reached this pin (disclosure in the anchor block
    // above); the 25 relocated anchors stay counted under the new files.
    // Measured green at this number in the split tree.
    // [S-admin-21 part 2]: 226 → 221 — the unwired-method disposition deleted
    // five compared rails: media match/apply POST, alternate-posters GET,
    // poster PUT, and the trakt and lastfm disconnect POSTs (the
    // setAlternatePoster alias never sent on its own). Measured red, rotated.
    // [S-console-once-18]: 221 → 223 — the GET /api/v1/auth/sessions and
    // DELETE /api/v1/auth/sessions/{id} rails joined the compared set; both
    // are tuple-exact against the vendored manifest. Measured red, rotated.
    // [S-admin-21 part 4]: 223 held — the remote/hub/transcoding/parental
    // split re-homes compared sites between files, never into or out of the
    // set; the duplicated REMOTE const and its glue add definition sites,
    // not endpoints. Measured green at this number in the split tree.
    // [S-cadmin-022]: 223 → 216 — the seven unwired auth-provider config
    // rails left the compared set (console-admin-011; the settings form the
    // screen docblock claimed was never built, so the rails had zero src
    // callers). Measured red, rotated.
    // [S-cononce-022]: 216 → 212 — four unwired rails left the compared set
    // with the drill-down prune: the two GET service-status rails (trakt,
    // lastfm) and the two stats drill-down rails (top-users, top-media).
    // Measured red, rotated.
    private const TOTAL_COMPARED = 212;

    // ── manifest integrity ─────────────────────────────────────────────

    public function testVendoredManifestIsTheContractsArtifactByteIdentical(): void
    {
        $raw = (string) file_get_contents(self::MANIFEST_PATH);
        self::assertSame(self::EXPECTED_MD5, md5($raw), self::GATE_ID . ': vendored manifest drifted from contracts#v0.5.10 (peel 56d3b7fe)');

        $manifest = self::manifest();
        self::assertSame(self::EXPECTED_SERVER_SHA, $manifest['provenance']['serverSha']);
        self::assertSame(436, $manifest['provenance']['total']);
        self::assertSame(436, count($manifest['routes']));
        self::assertSame('scripts/generate-server-route-manifest.mjs', $manifest['provenance']['generator']);

        $unique = [];
        foreach ($manifest['routes'] as [$m, $p]) {
            $unique["{$m} {$p}"] = true;
        }
        self::assertCount(436, $unique, 'manifest tuples must be unique');
    }

    // ── the gate ───────────────────────────────────────────────────────

    public function testAnchorScanMatchesPerClassPins(): void
    {
        $scan = self::scan();
        $perFile = [];
        foreach ($scan['sites'] as $s) {
            $perFile[$s['file']] = ($perFile[$s['file']] ?? 0) + 1;
        }
        ksort($perFile);
        self::assertSame(self::PER_CLASS_ANCHORS, $perFile, 'per-class anchor site counts moved');

        $urlSites = [];
        foreach ($scan['sites'] as $s) {
            if ($s['kind'] === 'url') {
                $urlSites[] = [$s['file'], $s['verb'], $s['path']];
            }
        }
        self::assertSame(self::URL_SITES, $urlSites, 'url()-anchored sites moved');

        $composition = [];
        foreach ($scan['castCalls'] as $c) {
            $composition[$c['file']] = ($composition[$c['file']] ?? 0) + 1;
        }
        ksort($composition);
        self::assertSame(self::COMPOSITION_SITES, $composition, 'variable-receiver composition sites moved');
    }

    public function testSuffixHelperExpansionsArePinnedAndServed(): void
    {
        $scan = self::scan();
        $perHelper = [];
        foreach ($scan['expansions'] as $e) {
            $perHelper[$e['helper']] = ($perHelper[$e['helper']] ?? 0) + 1;
        }
        ksort($perHelper);
        self::assertSame(self::EXPANSIONS_PER_HELPER, $perHelper, 'suffix-helper expansions moved');

        $glue = [];
        foreach ($scan['sites'] as $s) {
            if ($s['glue']) {
                $glue[] = $s['helper'];
            }
        }
        sort($glue);
        $expectedGlue = array_keys(self::EXPANSIONS_PER_HELPER);
        // [S-admin-21] split part 4: the 'remoteAction' glue (with its REMOTE
        // const) is deliberately defined in BOTH AdminRemoteAccessClient and
        // AdminHubClient — part-3 const-duplication precedent — so the tree
        // carries four glue definition sites for three expansion helpers.
        // One expansion total, two definition sites. Measured red, rotated.
        $expectedGlue[] = 'remoteAction';
        sort($expectedGlue);
        self::assertSame($expectedGlue, $glue, 'glue sites must mirror the expansion helpers');
    }

    public function testCastSuffixLiteralsArePinned(): void
    {
        $scan = self::scan();
        self::assertSame(
            self::CAST_SUFFIX_OCCURRENCES,
            count($scan['castSuffixes']),
            'CastClient suffix-literal occurrences moved'
        );
        $distinct = array_values(array_unique($scan['castSuffixes']));
        self::assertSame(self::CAST_SUFFIXES, $distinct, 'CastClient gained/lost a literal suffix — enumerate it here');
    }

    public function testCastSurfaceEnumeratedFromProductionEnumIsServed(): void
    {
        $scan = self::scan();
        $perCmd = [];
        foreach ($scan['cast'] as $c) {
            $perCmd[$c['cmd']] = ($perCmd[$c['cmd']] ?? 0) + 1;
        }
        ksort($perCmd);
        self::assertSame(self::CAST_PER_COMMAND, $perCmd, 'production enum shape changed — re-check capability guards');
        self::assertSame(24, count($scan['cast']));

        $unserved = self::unservedAmong($scan['cast']);
        self::assertSame([], $unserved, 'cast enumeration produced an unserved tuple');
    }

    public function testEveryServerSiteIsTupleExactAgainstTheManifest(): void
    {
        $scan = self::scan();
        self::assertGreaterThan(0, count($scan['compared']), 'non-vacuity: the scan must see request sites');
        self::assertCount(self::TOTAL_COMPARED, $scan['compared'], 'total compared site count moved');

        $unserved = self::unservedAmong($scan['compared']);
        $lines = [];
        foreach ($unserved as $u) {
            $lines[] = "{$u['file']} {$u['verb']} {$u['path']}";
        }
        self::assertSame([], $lines, self::GATE_ID . ': unserved rails reached the wire');
    }

    public function testLiteralOnParamCollisionsArePinnedExactly(): void
    {
        $scan = self::scan();
        $seen = [];
        foreach ($scan['compared'] as $s) {
            $matches = self::matchRoutes($s['verb'], $s['path']);
            self::assertNotSame([], $matches, "site {$s['path']} must be served before collision analysis");
            $positions = self::literalOnParamPositions($s['path'], $matches);
            if ($positions !== []) {
                $key = "{$s['verb']} {$s['path']}";
                $seen[$key] = ($seen[$key] ?? 0) + 1;
            }
        }
        ksort($seen);
        self::assertSame(
            self::LITERAL_ON_PARAM,
            $seen,
            'a client literal landed on a server param route outside the pinned Roku ECP keys — '
            . 'this is the /media/match collision class: the server routes it to a param handler that 404s'
        );
    }

    public function testHubNegativePartitionIsPerPathAndAbsentFromServerManifest(): void
    {
        $scan = self::scan();
        $found = [];
        foreach ($scan['hubs'] as $h) {
            $found[] = [$h['file'], $h['verb'], $h['path']];
        }
        self::assertSame(
            GateScanner::HUB_TUPLES,
            $found,
            'the hub-addressed partition moved — it must stay per-PATH (shared transport)'
        );

        foreach (GateScanner::HUB_TUPLES as [, $verb, $path]) {
            $shadow = self::matchRoutes(null, $path);
            self::assertSame([], $shadow, "hub rail {$path} unexpectedly matches a SERVER route under some method");
        }
        self::assertGreaterThanOrEqual(10, count($scan['hubs']));
    }

    public function testSyncplayWebsocketIsPinnedOutOfTheHttpManifest(): void
    {
        $scan = self::scan();
        self::assertCount(1, $scan['ws']);
        $ws = $scan['ws'][0];
        self::assertSame('/api/v1/syncplay/ws', $ws['path'], 'the ws dial must use the SPEC §8.4 estate convention path (phlix-console-once-046: group id rides frames, never the URL)');
        self::assertSame(1, $ws['occurrences'], "the ws dial literal must occur exactly once ({$ws['file']})");
        self::assertSame(7, $ws['frames'], 'ws frame sends (terminal, no HTTP literal) must stay 7 — S-console-once-32 added the playing-only 5s position report');

        $shadow = self::matchRoutes(null, $ws['path']);
        $shadowKeys = array_map(static fn (array $r): string => "{$r[0]} {$r[1]}", $shadow);
        self::assertSame(
            [],
            $shadowKeys,
            'the syncplay convention path must not collide with a server HTTP rail — the :8097 worker registers no HTTP routes'
        );
    }

    public function testServeUrlLiteralsArePinnedAndServed(): void
    {
        $scan = self::scan();
        $seen = [];
        foreach ($scan['serveUrls'] as $u) {
            $seen[] = [$u['file'], $u['verb'], $u['path']];
        }
        self::assertSame(self::SERVE_URLS, $seen, 'returned serve-URL literals moved');
        self::assertSame([], self::unservedAmong($scan['serveUrls']), 'a serve-URL literal is unserved');
    }

    public function testBlindnessSweepIsOneToOnePerFile(): void
    {
        $scan = self::scan();
        $counts = [];
        foreach ($scan['sweep'] as $file => $row) {
            $counts[$file] = $row['tokens'];
            self::assertSame([], $row['residual'], "scanner went blind in {$file}: unaccounted /api/v1 tokens");
            self::assertSame([], $row['phantom'], "accounting drifted in {$file}: consumed tokens that do not exist");
        }
        ksort($counts);
        self::assertSame(self::SWEEP_TOKEN_COUNTS, $counts, 'per-file /api/v1 token inventory moved');
    }

    public function testExactCompareControlsAndPlantedProbeTripTheGate(): void
    {
        // Non-vacuity control: the membership function itself must be exact.
        self::assertTrue(self::isServed('GET', '/api/v1/media/{P}'), 'sanity: media detail rail is served');
        self::assertFalse(self::isServed('GET', '/api/v1/media/{P}/not-registered'), 'sibling-wildcard absorption must fail');
        self::assertFalse(self::isServed('GET', '/api/v1/s405-planted-probe'), 'planted probe must never read served');
        self::assertFalse(self::isServed('POST', '/api/v1/admin/services'), 'the removed aggregate rail must stay unserved');
        // The /media/match collision class: a loose compare alone WOULD pass it
        // (server GET /media/{id} shadows it with id='match'); the literal-on-
        // param pin test is what turns that into a gate failure. Demonstrate
        // the detection half here: it must flag positions, not pass silently.
        $routes = self::manifest()['routes'];
        $collision = GateScanner::literalOnParam(
            '/api/v1/media/match',
            GateScanner::matchRoutes($routes, 'GET', '/api/v1/media/match')
        );
        self::assertNotSame(
            [],
            $collision,
            'the removed review-list rail must be flagged as a literal-on-param collision'
        );
        self::assertTrue(self::isServed('DELETE', '/api/v1/media/{P}/rating'), 'the S405 repointed singular rail is served');
        self::assertTrue(self::isServed('GET', '/api/v1/users/me/settings'), 'the S405 repointed settings rail is served');
        // cs#43 / S240: the additive music query-param rails must be present in the
        // vendored manifest (the client retired its singular album rail in
        // S-console-once-23; these pins now guard manifest regression only); if the
        // vendored manifest regressed to the pre-S240 402-tuple set these two RED.
        self::assertTrue(self::isServed('GET', '/api/v1/music/album'), 'the S240 album query rail is served');
        self::assertTrue(self::isServed('GET', '/api/v1/music/artist'), 'the S240 artist query rail is served');
        self::assertTrue(
            self::isServed('GET', '/api/v1/admin/libraries/{P}/duplicates'),
            'the S405 admin-prefixed duplicates rail is served'
        );

        // And the full filter pipeline must flag it if a planted site entered the scan.
        $planted = [['file' => 'src/PLANTED.php', 'verb' => 'GET', 'path' => '/api/v1/s405-planted-probe']];
        self::assertSame($planted, self::unservedAmong($planted), 'unserved detection must not silently pass a phantom');
    }

    // ── machinery ──────────────────────────────────────────────────────

    /**
     * @return array{routes: list<array{0:string,1:string}>}
     */
    private static function manifest(): array
    {
        /** @var array{provenance: array<string,mixed>, routes: list<array{0:string,1:string}>} $m */
        $m = json_decode((string) file_get_contents(self::MANIFEST_PATH), true, 512, JSON_THROW_ON_ERROR);
        return $m;
    }

    /**
     * @return array{sites: list<array<string,mixed>>, expansions: list<array<string,mixed>>,
     *   castCalls: list<array<string,mixed>>, hubs: list<array<string,mixed>>,
     *   compared: list<array<string,mixed>>, cast: list<array<string,mixed>>,
     *   serveUrls: list<array<string,mixed>>, ws: list<array<string,mixed>>,
     *   sweep: array<string, array<string,mixed>>, castSuffixes: list<string>}
     */
    private static function scan(): array
    {
        $src = realpath(self::REPO_ROOT . '/src') ?: self::REPO_ROOT . '/src';
        $root = realpath(self::REPO_ROOT) ?: self::REPO_ROOT;
        return GateScanner::scan($src, $root);
    }

    /**
     * @param list<array<string,mixed>> $sites
     * @return list<array<string,mixed>>
     */
    private static function unservedAmong(array $sites): array
    {
        $out = [];
        foreach ($sites as $s) {
            if (self::matchRoutes($s['verb'], $s['path']) === []) {
                $out[] = $s;
            }
        }
        return $out;
    }

    /**
     * @return list<array{0:string,1:string}>
     */
    private static function matchRoutes(?string $verb, string $clientPath): array
    {
        return GateScanner::matchRoutes(self::manifest()['routes'], $verb, $clientPath);
    }

    private static function isServed(string $verb, string $clientPath): bool
    {
        return self::matchRoutes($verb, $clientPath) !== [];
    }

    /**
     * @param list<array{0:string,1:string}> $matches
     * @return list<int>
     */
    private static function literalOnParamPositions(string $clientPath, array $matches): array
    {
        return GateScanner::literalOnParam($clientPath, $matches);
    }
}
