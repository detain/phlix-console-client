<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Ui;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * [review phlix-console-admin-054 / S-cadmin-021] — the skeleton body-height
 * budget has ONE home: {@see \Phlix\Console\Ui\Chrome::skeletonHeight()}.
 *
 * Twenty-nine `Skeleton::bars()` call sites across src/Screen each hand-rolled
 * the same arithmetic — `max(1, Chrome::bodyHeight($this->rows) − N)` — with N
 * drifting across the −1..−8 band (−4 nine times, −5 six, −3 four, the rest
 * singles). Drift is the failure class: `AdminUsersScreen` sat on −3 where its
 * admin siblings' preamble measures −4, so its skeleton drew one line the frame
 * would have clipped. The cure moves the arithmetic into Chrome (with the
 * lead tiers named as constants) and leaves every site stating only WHICH
 * preamble it reserves; this pin keeps a re-magicked screen from re-appearing.
 *
 * The law is structural and fail-loud, over the token stream (so a docblock
 * that merely SPEAKS of `Skeleton::bars()` — e.g. ShimmeringScreen's — is not
 * a call site):
 *
 *  1. Every `Skeleton::bars(...)` call in src/Screen must draw its line budget
 *     (the second argument) from `Chrome::skeletonHeight(...)` and never from
 *     `Chrome::bodyHeight(...)` minus a literal.
 *  2. The lead argument may only be one of Chrome's `SKELETON_LEAD_*`
 *     constants or omitted (the standard tier) — a bare integer is the magic
 *     number this lane retired.
 *  3. CENSUS: the per-file tier map below is pinned. A new skeleton site, a
 *     tier change, or a deleted one reddens here and is re-pinned from the
 *     measured state, exactly like the M-CONSOLE-37 duplicate baseline.
 */
final class SkeletonHeightSingleSourceTest extends TestCase
{
    /** Lead tier drawn from the {@see \Phlix\Console\Ui\Chrome} default. */
    private const STANDARD = 'standard';

    /** Lead tier naming `Chrome::SKELETON_LEAD_SPACED`. */
    private const SPACED = 'spaced';

    /** Lead tier naming `Chrome::SKELETON_LEAD_CAPTION`. */
    private const CAPTION = 'caption';

    /** Lead tier naming `Chrome::SKELETON_LEAD_GREETING`. */
    private const GREETING = 'greeting';

    /** Lead tier naming `Chrome::SKELETON_LEAD_TABBED`. */
    private const TABBED = 'tabbed';

    /** Anything else — a hand-rolled reserve, which the law forbids. */
    private const CUSTOM = 'custom';

    /**
     * file basename => lead tier. 20 standard + 2 spaced + 7 caption = the 29
     * sites the finding counted; S-screens-063 added the BrowseScreen greeting
     * and ParentalControlsScreen tabbed sites (31).
     *
     * @var array<string, string>
     */
    private const TIER_BASELINE = [
        'AdminAuthProvidersScreen.php' => self::STANDARD,
        'AdminDuplicatesScreen.php' => self::STANDARD,
        'AdminPluginUpdateScreen.php' => self::STANDARD,
        'AdminSettingsScreen.php' => self::STANDARD,
        'AdminUsersScreen.php' => self::SPACED,
        'AdminWatchHistoryScreen.php' => self::STANDARD,
        'AdminWebhooksScreen.php' => self::STANDARD,
        'ArtistAlbumsScreen.php' => self::CAPTION,
        'AudiobookDetailScreen.php' => self::STANDARD,
        'AudiobooksScreen.php' => self::CAPTION,
        'BookDetailScreen.php' => self::STANDARD,
        'BooksScreen.php' => self::CAPTION,
        'BrowseScreen.php' => self::GREETING,
        'CollectionsScreen.php' => self::STANDARD,
        'DetailScreen.php' => self::STANDARD,
        'DeviceSessionsScreen.php' => self::STANDARD,
        'FavoritesScreen.php' => self::STANDARD,
        'FederationSharesScreen.php' => self::STANDARD,
        'InviteLinksScreen.php' => self::STANDARD,
        'LibraryScreen.php' => self::CAPTION,
        'MusicArtistsScreen.php' => self::CAPTION,
        'MusicScreen.php' => self::SPACED,
        'ParentalControlsScreen.php' => self::TABBED,
        'PhotosScreen.php' => self::CAPTION,
        'PlaylistDetailScreen.php' => self::STANDARD,
        'PlaylistsScreen.php' => self::STANDARD,
        'RecommendationsScreen.php' => self::STANDARD,
        'SearchScreen.php' => self::CAPTION,
        'SharedWithMeScreen.php' => self::STANDARD,
        'StatsScreen.php' => self::STANDARD,
        'WatchHistoryScreen.php' => self::STANDARD,
    ];

    public function testEverySkeletonBarsSiteDrawsItsHeightFromChrome(): void
    {
        $offenders = [];
        foreach (self::barsSites() as $site) {
            if ($site['height'] === '') {
                $offenders[] = $site['file'] . ':' . $site['line'] . ' (no line-count argument)';
            } elseif (!str_contains($site['height'], 'skeletonHeight')) {
                $offenders[] = $site['file'] . ':' . $site['line']
                    . ' (height from `' . $site['height'] . '`, not Chrome::skeletonHeight())';
            } elseif (str_contains($site['height'], 'bodyHeight')) {
                $offenders[] = $site['file'] . ':' . $site['line'] . ' (height subtracts from bodyHeight again)';
            }
        }

        self::assertSame(
            [],
            $offenders,
            'Skeleton::bars() line budgets must come from Chrome::skeletonHeight() '
            . '[review phlix-console-admin-054]: ' . implode('; ', $offenders),
        );
    }

    public function testNoSkeletonLeadArgumentIsAMagicNumber(): void
    {
        $offenders = [];
        foreach (self::barsSites() as $site) {
            if ($site['tier'] === self::CUSTOM) {
                $offenders[] = $site['file'] . ':' . $site['line'] . ' (lead `' . $site['height'] . '`)';
            }
        }

        self::assertSame(
            [],
            $offenders,
            'a skeleton lead must name a Chrome::SKELETON_LEAD_* constant or take the standard default '
            . '— a bare integer is the magic offset this lane retired: ' . implode('; ', $offenders),
        );
    }

    public function testTheLeadTierCensusHolds(): void
    {
        $seen = [];
        foreach (self::barsSites() as $site) {
            $seen[$site['file']] = $site['tier'];
        }
        ksort($seen);

        $expected = self::TIER_BASELINE;
        ksort($expected);

        self::assertSame(
            $expected,
            $seen,
            'the skeleton-site lead-tier census drifted — new screens, deleted skeletons and tier moves '
            . 'are re-pinned from the measured state here, never hand-varied at the call site',
        );
    }

    /**
     * Every `Skeleton::bars(...)` call in src/Screen.
     *
     * @return list<array{file: string, line: int, height: string, tier: string}>
     */
    private static function barsSites(): array
    {
        $dir = dirname(__DIR__, 3) . '/src/Screen';
        if (!is_dir($dir)) {
            throw new RuntimeException('skeleton-height guard expects ' . $dir);
        }

        $files = [];
        $it = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($it) as $f) {
            if ($f->isFile() && $f->getExtension() === 'php') {
                $files[] = $f->getPathname();
            }
        }
        sort($files);
        if ($files === []) {
            throw new RuntimeException('src/Screen discovery broke — the guard would pass vacuously');
        }

        $sites = [];
        foreach ($files as $path) {
            foreach (self::callsIn((string) file_get_contents($path)) as $site) {
                $site['file'] = basename($path);
                $sites[] = $site;
            }
        }

        return $sites;
    }

    /**
     * Token-level scan: `Skeleton::bars(` occurrences outside comments, each
     * followed by its top-level argument list.
     *
     * @return list<array{line: int, height: string, tier: string}>
     */
    private static function callsIn(string $source): array
    {
        $tokens = token_get_all($source);
        $n = count($tokens);
        $sites = [];

        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || $t[0] !== T_STRING || $t[1] !== 'bars') {
                continue;
            }

            // Must be `Skeleton::bars` — walk back over whitespace.
            $owner = null;
            for ($j = $i - 1; $j >= 0; $j--) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                    continue;
                }
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_DOUBLE_COLON) {
                    for ($j--; $j >= 0; $j--) {
                        if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                            continue;
                        }
                        break;
                    }
                    $owner = is_array($tokens[$j] ?? null) ? $tokens[$j][1] : ($tokens[$j] ?? null);
                }
                break;
            }
            if ($owner !== 'Skeleton') {
                continue;
            }

            $open = null;
            for ($j = $i + 1; $j < $n; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                    continue;
                }
                if ($tokens[$j] === '(') {
                    $open = $j;
                }
                break;
            }
            if ($open === null) {
                continue; // a docblock/const reference, not a call
            }

            [$args, $hasNumber] = self::argList($tokens, $open, $n);
            $height = (string) ($args[1] ?? '');
            $tier = self::tierOf($height, (bool) ($hasNumber[1] ?? false));

            $sites[] = ['line' => $tokens[$i][2], 'height' => $height, 'tier' => $tier];
        }

        return $sites;
    }

    /**
     * Split the top-level arguments of the call whose `(` sits at $open.
     *
     * @param array<array{0: mixed}|string> $tokens
     * @return array{0: list<string>, 1: array<int, bool>}
     */
    private static function argList(array $tokens, int $open, int $n): array
    {
        $args = [''];
        $hasNumber = [false];
        $depth = 0;
        for ($j = $open; $j < $n; $j++) {
            $tk = $tokens[$j];
            if ($tk === '(') {
                $depth++;
                if ($depth === 1) {
                    continue;
                }
            } elseif ($tk === ')') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            } elseif ($tk === ',' && $depth === 1) {
                $args[] = '';
                $hasNumber[] = false;
                continue;
            }

            if ($depth >= 1) {
                if (is_array($tk)) {
                    if ($tk[0] === T_LNUMBER) {
                        $hasNumber[count($args) - 1] = true;
                    }
                    if ($tk[0] === T_WHITESPACE || $tk[0] === T_COMMENT || $tk[0] === T_DOC_COMMENT) {
                        continue;
                    }
                    $args[count($args) - 1] .= $tk[1];
                } else {
                    $args[count($args) - 1] .= $tk;
                }
            }
        }

        return [$args, $hasNumber];
    }

    /** Which lead tier the height argument names. */
    private static function tierOf(string $height, bool $hasNumber): string
    {
        if ($hasNumber) {
            return self::CUSTOM; // a bare-integer lead is the retired magic
        }
        if (str_contains($height, 'SKELETON_LEAD_SPACED')) {
            return self::SPACED;
        }
        if (str_contains($height, 'SKELETON_LEAD_CAPTION')) {
            return self::CAPTION;
        }
        if (str_contains($height, 'SKELETON_LEAD_GREETING')) {
            return self::GREETING;
        }
        if (str_contains($height, 'SKELETON_LEAD_TABBED')) {
            return self::TABBED;
        }
        if ($height === '' || $height === 'Chrome::skeletonHeight($this->rows)') {
            return self::STANDARD; // omitted lead: the default tier
        }

        return self::CUSTOM;
    }
}
