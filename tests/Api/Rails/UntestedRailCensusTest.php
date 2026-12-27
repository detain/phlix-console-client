<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Rails;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The ledger for [finding console-api-012, step
 * phlix-console-client__api::S-api-012]: thirteen rails reached the wire with
 * zero behavioural coverage — no verb, path, auth or 401-retry law pinned for
 * the whole revoke/write surface.
 *
 * Each rail now owns a file in this directory that observes its request line
 * through the recording fake transport, asserts its typed result shape, and
 * drives one leg through the client's 401 refresh-and-retry ladder. This class
 * is the census the seat's acceptance asks for: per rail it pins that (a) the
 * covering file exists, (b) it calls the rail, (c) it pins the verb + path the
 * rail must put on the wire, and (d) it carries a 401 leg.
 *
 * This is a ledger OVER behaviour files, not a substitute for them — the
 * distinction [finding console-api-015] drew against
 * MediaDownloadRequestLineTest is that a source scan standing IN FOR observed
 * behaviour stays green while the rail rots. Here the behaviour exists in its
 * own right; what this census adds is the ratchet that stops the thirteen
 * files silently draining away again, since a coverage gap is invisible to
 * every other gate in the suite.
 */
final class UntestedRailCensusTest extends TestCase
{
    /**
     * The thirteen rails: method name, the file that covers it, and the
     * verb + path the rail must put on the wire (an id-bearing segment is
     * spelled with the fixture id the covering file dials).
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function railProvider(): array
    {
        return [
            'authSessions' => ['authSessions', 'AuthSessionsRailTest.php', "'GET', '/api/v1/auth/sessions'"],
            'clearHistory' => ['clearHistory', 'ClearHistoryRailTest.php', "'DELETE', '/api/v1/users/me/history'"],
            'deleteMediaRating' => ['deleteMediaRating', 'DeleteMediaRatingRailTest.php', "'DELETE', '/api/v1/media/m-7/rating'"],
            'dismissRecommendation' => ['dismissRecommendation', 'DismissRecommendationRailTest.php', "'DELETE', '/api/v1/me/recommendations/m-7'"],
            'getPlaybackPreferences' => ['getPlaybackPreferences', 'GetPlaybackPreferencesRailTest.php', "'GET', '/api/v1/users/me/settings'"],
            'getThemes' => ['getThemes', 'GetThemesRailTest.php', "'GET', '/api/v1/themes'"],
            'getUserSettings' => ['getUserSettings', 'GetUserSettingsRailTest.php', "'GET', '/api/v1/users/me/settings'"],
            'mediaRatings' => ['mediaRatings', 'MediaRatingsRailTest.php', "'GET', '/api/v1/media/m-7/ratings'"],
            'putUserSettings' => ['putUserSettings', 'PutUserSettingsRailTest.php', "'PUT', '/api/v1/users/me/settings'"],
            'recentlyWatched' => ['recentlyWatched', 'RecentlyWatchedRailTest.php', "'GET', '/api/v1/users/me/recently-watched'"],
            'removeFromHistory' => ['removeFromHistory', 'RemoveFromHistoryRailTest.php', "'DELETE', '/api/v1/users/me/history/m-7'"],
            'revokeAuthSession' => ['revokeAuthSession', 'RevokeAuthSessionRailTest.php', "'DELETE', '/api/v1/auth/sessions/fam-1'"],
            'setMediaRating' => ['setMediaRating', 'SetMediaRatingRailTest.php', "'POST', '/api/v1/media/m-7/ratings'"],
        ];
    }

    /**
     * The census is thirteen, not thirteen-plus-one-drifting: a rail added to
     * the provider without its file (or a file whose rail left the provider)
     * goes red here before the per-rail rows can be read as a complete list.
     */
    public function testTheCensusCarriesEveryNamedRail(): void
    {
        $this->assertCount(13, self::railProvider(), 'console-api-012 names thirteen rails; the census must carry exactly those');
    }

    #[DataProvider('railProvider')]
    public function testEachRailHasBehaviouralCoverage(string $method, string $file, string $requestLine): void
    {
        $text = $this->coveringFile($file);

        $this->assertMatchesRegularExpression(
            '/->' . preg_quote($method, '/') . '\(/',
            $text,
            $file . ' never calls ' . $method . '() — the rail is not under test here',
        );
        $this->assertStringContainsString(
            $requestLine,
            $text,
            $file . ' does not pin the verb + path the ' . $method . ' rail puts on the wire',
        );
        $this->assertStringContainsString(
            'assertRailRequestLine(',
            $text,
            $file . ' does not read the request line off the transport — the bearer law is unpinned',
        );
        $this->assertStringContainsString(
            'fortyOneLadder',
            $text,
            $file . ' has no 401 refresh-and-retry leg — the authed() ladder is unpinned',
        );
        $this->assertGreaterThanOrEqual(
            3,
            (int) preg_match_all('/public function test/', $text),
            $file . ' must cover the request line, the typed result shape and the 401 leg',
        );
    }

    /**
     * Every rail in the finding is an `authed()` dial, so no covering file may
     * pin an unauthenticated leg: the request-line helper it routes through is
     * the one that reads the Authorization header and drives the ladder.
     */
    public function testTheHarnessPinsTheBearerOnEveryObservedLeg(): void
    {
        $text = (string) file_get_contents(__DIR__ . '/RailHarness.php');

        $this->assertStringContainsString("'Authorization'", $text, 'the shared leg stopped reading the bearer header');
        $this->assertStringContainsString(
            '/api/v1/auth/refresh',
            $text,
            'the 401 leg stopped proving the refresh rail healed it',
        );
    }

    private function coveringFile(string $file): string
    {
        $path = __DIR__ . '/' . $file;
        if (!is_file($path)) {
            throw new RuntimeException($file . ' is missing — its rail is untested again [console-api-012].');
        }

        return (string) file_get_contents($path);
    }
}
