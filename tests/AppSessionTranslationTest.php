<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\I18n\Lang;
use SugarCraft\Core\Msg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\TranslatesAuthErrors;
use PHPUnit\Framework\TestCase;

/**
 * Wiring guard for the AuthError → SessionExpired translation choke point
 * [phlix-console-screens-040].
 *
 * 110 auth-reject translation arms across 45 screens (plus App.php's track
 * fetch) each asked "is this failure an AuthError" and built a translated
 * SessionExpiredMsg by hand, backed by 44 copies of a private
 * SESSION_EXPIRED_KEY const. A new screen could forget the arm, forget the
 * const, or forget the translation — SessionExpiredCopyTest could only police
 * the copy of arms that existed.
 *
 * The TranslatesAuthErrors trait is now the tree's only spelling of that
 * shape, and these censuses keep it that way: the type test, the message
 * construction, the key const identifier, and the key literal each occur
 * exactly once in src/Screen (in the trait), every caller composes the trait,
 * and the behavior of each helper is pinned through a live probe. A screen
 * that hand-rolls its own AuthError arm from now on trips this file the same
 * commit it would otherwise have shipped forgotten in.
 *
 * {@see \Phlix\Console\Tests\I18n\SessionExpiredCopyTest} polices what the
 * session-expired text says; {@see \Phlix\Console\Tests\Screen\AdminAuthErrorArmTest}
 * drives the real admin screens end-to-end through the choke point.
 */
final class AppSessionTranslationTest extends TestCase
{
    /**
     * The translation choke point must remain the tree's only spelling of the
     * auth-failure question inside the screen layer.
     */
    public function testTheTypeTestIsSingleSourceInScreenLayer(): void
    {
        $sources = self::phpSources(dirname(__DIR__) . '/src/Screen');
        $total = 0;
        $holders = [];
        foreach ($sources as $path => $body) {
            $n = substr_count($body, 'instanceof AuthError');
            if ($n > 0) {
                $total += $n;
                $holders[] = $path;
            }
        }
        self::assertSame(1, $total, 'the AuthError type test must live only in TranslatesAuthErrors');
        self::assertSame(['TranslatesAuthErrors.php'], array_map('basename', $holders));
        self::assertStringContainsString(
            '$e instanceof AuthError',
            $sources[dirname(__DIR__) . '/src/Screen/TranslatesAuthErrors.php'] ?? ''
        );
    }

    /**
     * The session-gone message may only be constructed by the choke point —
     * src/ as a whole, not just the screen layer (src/App.php used to carry a
     * hand-built copy in fetchTrackCmd).
     */
    public function testTheSessionExpiredConstructionIsSingleSourceInSrc(): void
    {
        $sources = self::phpSources(dirname(__DIR__) . '/src');
        $holders = [];
        foreach ($sources as $path => $body) {
            if (str_contains($body, 'new SessionExpiredMsg(')) {
                $holders[] = $path;
            }
        }
        self::assertSame(
            ['TranslatesAuthErrors.php'],
            array_map('basename', $holders),
            'SessionExpiredMsg must be constructed only by the choke point'
        );
    }

    /**
     * [phlix-console-screens-023] The reject arms read `self::expiredOr($e,
     * <fallback>)`, never a hand-written `self::isSessionExpired($e) ? … : …`
     * ternary: the ternary re-exposes the predicate and the escalation the
     * choke point exists to hide, so a screen could drift back to a bespoke
     * arm that forgets one of them. The 15 inline ternaries in Collections,
     * Playlists, PlaylistDetail, Favorites and WatchHistory are folded into
     * expiredOr(); this census keeps the whole of src/ at zero so none can
     * come back. The choke point's own body (TranslatesAuthErrors) is the
     * single place the shape legitimately appears — it IS expiredOr()'s
     * definition — so it is the one excluded holder.
     */
    public function testNoScreenHandRollsTheExpiredTernary(): void
    {
        $shape = 'self::isSessionExpired($e) ?';
        $offenders = [];
        foreach (self::phpSources(dirname(__DIR__) . '/src') as $path => $body) {
            if (basename($path) === 'TranslatesAuthErrors.php') {
                continue;
            }
            $n = substr_count($body, $shape);
            if ($n > 0) {
                $offenders[basename($path)] = $n;
            }
        }
        self::assertSame(
            [],
            $offenders,
            'reject arms must call self::expiredOr(), not hand-write the isSessionExpired ternary'
        );
    }

    /**
     * The 44 per-screen private const copies are gone and stay gone: the
     * identifier appears nowhere in src/ anymore (the key now lives only as
     * the return value of TranslatesAuthErrors::expiredKey() — PHP 8.3
     * dropped trait constants, so a function is the single-source seam).
     */
    public function testThePerScreenKeyConstsAreFullyRetired(): void
    {
        $sources = self::phpSources(dirname(__DIR__) . '/src');
        foreach ($sources as $path => $body) {
            self::assertStringNotContainsString(
                'SESSION_EXPIRED_KEY',
                $body,
                basename($path) . ' still references the retired per-screen key const'
            );
        }
    }

    /**
     * The screen layer spells the translation key exactly once. The one other
     * occurrence left in src/ is ApiClient's AuthError raise-site — that is
     * the source side of the failure text, not a translation arm, and is out
     * of this choke point's scope by design.
     */
    public function testTheScreenLayerSpellsTheKeyExactlyOnce(): void
    {
        $screenKeyHits = 0;
        foreach (self::phpSources(dirname(__DIR__) . '/src/Screen') as $body) {
            $screenKeyHits += substr_count($body, "'auth.session_expired'");
        }
        self::assertSame(1, $screenKeyHits, 'only TranslatesAuthErrors::expiredKey() may spell the key');

        $app = (string) file_get_contents(dirname(__DIR__) . '/src/App.php');
        self::assertStringNotContainsString("'auth.session_expired'", $app, 'App.php must use the choke point too');

        $srcKeyHolders = array_values(array_filter(
            self::phpSources(dirname(__DIR__) . '/src'),
            static fn (string $body): bool => str_contains($body, "'auth.session_expired'")
        ));
        self::assertCount(
            2,
            $srcKeyHolders,
            'the choke point plus ApiClient raise-site are the only key spellings in src/'
        );
    }

    /**
     * Every file that calls the choke point must compose the trait — a
     * self::expired* call without `use TranslatesAuthErrors;` is a fatal
     * error at dispatch, but this pins it structurally (and pins the roster:
     * 45 screens plus App.php).
     */
    public function testEveryChokePointCallerComposesTheTrait(): void
    {
        $callShapes = [
            'self::expiredOr(',
            'self::expiredOrNull(',
            'self::expiredSentenceOr(',
            'self::expiredSentence(',
            'self::isSessionExpired(',
            'self::sessionExpired(',
        ];
        $users = 0;
        foreach (self::phpSources(dirname(__DIR__) . '/src/Screen') as $path => $body) {
            if (basename($path) === 'TranslatesAuthErrors.php') {
                continue;
            }
            $uses = 0;
            foreach ($callShapes as $shape) {
                $uses += substr_count($body, $shape);
            }
            if ($uses === 0) {
                continue;
            }
            $users++;
            self::assertStringContainsString(
                "\n    use TranslatesAuthErrors;\n",
                $body,
                basename($path) . ' calls the choke point but does not compose the trait'
            );
        }
        // [S-screens-004]: 45 → 46 — DeviceSessionsScreen's two reject arms
        // joined the choke point; the roster is part of the pin.
        // [review console-once-025]: 46 → 47 — GridRowActions composes the
        // trait itself (a trait-of-trait holder, not a screen), so its
        // expiredSentenceOr reject arms ride the same roster.
        // [S-screens-022 fix r1, owner ruling 74]: 47 → 49 — DetailContainerKeys
        // and DetailLeafKeys are trait-of-trait holders too (the GridRowActions
        // precedent): the expiredOr reject arms the handler move carried out of
        // DetailScreen.php ride the roster from the trait files.
        self::assertSame(49, $users, 'the sweep converted 45 screens, S-screens-004 added the 46th, GridRowActions the 47th and the S-screens-022 dispatch traits the 48th-49th; the roster is part of the pin');

        $app = (string) file_get_contents(dirname(__DIR__) . '/src/App.php');
        foreach ($callShapes as $shape) {
            if (str_contains($app, $shape)) {
                self::assertStringContainsString("\n    use TranslatesAuthErrors;\n", $app);
                self::assertStringContainsString(
                    'use Phlix\Console\Screen\TranslatesAuthErrors;',
                    $app,
                    'App.php needs the import to compose a Screen-namespace trait'
                );
                break;
            }
        }
    }

    public function testAuthErrorEscalatesThroughExpiredOr(): void
    {
        $fallback = ShowToastMsg::error('browse failed');
        $msg = self::probe()->probeExpiredOr(new AuthError('Invalid credentials', 401), $fallback);
        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(Lang::t('auth.session_expired'), $msg->reason);
        self::assertNotSame('auth.session_expired', $msg->reason, 'the reason must be translated, not the bare key');
        self::assertNotSame('', $msg->reason);
    }

    public function testOtherFailuresKeepTheirOwnMessage(): void
    {
        $fallback = ShowToastMsg::error('forbidden');
        foreach (
            [
            new ApiError('forbidden', 403),
            new ApiError('server exploded', 500),
            new \RuntimeException('transport died'),
            ] as $e
        ) {
            self::assertSame($fallback, self::probe()->probeExpiredOr($e, $fallback), get_class($e) . ' must not escalate');
        }
    }

    public function testNullableArmsMatchThePredicateBothWays(): void
    {
        $probe = self::probe();
        self::assertInstanceOf(
            SessionExpiredMsg::class,
            $probe->probeExpiredOrNull(new AuthError('Invalid credentials', 401), null)
        );
        self::assertNull($probe->probeExpiredOrNull(new ApiError('gone', 404), null));
    }

    public function testSentenceSelectionFollowsTheChokePoint(): void
    {
        $probe = self::probe();
        self::assertSame(
            Lang::t('auth.session_expired'),
            $probe->probeExpiredSentenceOr(new AuthError('Invalid credentials', 401), 'detail.playlist_load_failed')
        );
        self::assertSame(
            Lang::t('detail.playlist_load_failed'),
            $probe->probeExpiredSentenceOr(new ApiError('boom', 500), 'detail.playlist_load_failed')
        );
    }

    public function testPredicateIsolatesAuthError(): void
    {
        $probe = self::probe();
        self::assertTrue($probe->probeIsSessionExpired(new AuthError('Invalid credentials', 401)));
        self::assertFalse($probe->probeIsSessionExpired(new ApiError('forbidden', 401)));
        self::assertFalse($probe->probeIsSessionExpired(new \RuntimeException('plain')));
    }

    /**
     * A live class composing the private trait methods behind public wrappers
     * — exercising the real dispatch path, not a reimplementation of it. The
     * wrappers carry distinct names: a class method shadows the same-named
     * trait method, which would turn a self-call into infinite recursion.
     */
    private static function probe(): object
    {
        return new class {
            use TranslatesAuthErrors;

            public function probeExpiredOr(\Throwable $e, Msg $otherwise): Msg
            {
                return self::expiredOr($e, $otherwise);
            }

            public function probeExpiredOrNull(\Throwable $e, ?Msg $otherwise): ?Msg
            {
                return self::expiredOrNull($e, $otherwise);
            }

            public function probeExpiredSentenceOr(\Throwable $e, string $otherwiseKey): string
            {
                return self::expiredSentenceOr($e, $otherwiseKey);
            }

            public function probeIsSessionExpired(\Throwable $e): bool
            {
                return self::isSessionExpired($e);
            }
        };
    }

    /**
     * @return array<string,string> absolute path => file contents (PHP files, sorted)
     */
    private static function phpSources(string $dir): array
    {
        $sources = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $sources[str_replace('\\', '/', $file->getPathname())] =
                    (string) file_get_contents($file->getPathname());
            }
        }
        ksort($sources);
        return $sources;
    }
}
