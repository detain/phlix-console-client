<?php

/**
 * Guard against the M-CONSOLE-22 round-2 class (review console__enduser): the
 * Collections row asserted "items are added/removed from the collection's
 * detail screen" — a flow that exists nowhere in the console. DetailScreen.php
 * carries the add-to-playlist picker (`a` opens it, `Enter` fires the real
 * POST membership call); the `a`/`r` keys on CollectionsScreen/PlaylistsScreen
 * no longer raise notices — `Enter` now opens the membership screen
 * (GET /api/v1/collections/{id}), where `r` removes with the real DELETE and
 * the list re-reads [S-console-once-14]; ApiClient's getPlaylist /
 * addPlaylistItem / removePlaylistItem all have console callers now —
 * createPlaylist ships too: `n` on the list screens arms the library picker
 * + name prompt and POSTs /api/v1/playlists, re-reading the list from the
 * server [S-console-once-14b].
 *
 * The same manual pass swept every Screens-table row's action claims against
 * its handler and corrected two more attribution phantoms: the **Series** row
 * named a screen that does not exist (the drill-down is nested Detail screens
 * in container mode) and the **Stats** row claimed the metrics HUD (Stats
 * screen is a read-only server-statistics view; the HUD is the palette's
 * Show/Hide metrics overlay).
 *
 * Doctrine, per ScreenInventoryDocsTest / DetailScreenClaimsDocsTest: pinned
 * row texts move only with a deliberate rotation, the phantom sentence is
 * banned outright, every promised surface has a producer regex over the real
 * source, the pins stand on the shipped side (the list-screen notices are
 * gone, the membership methods have console callers, DetailScreen carries the
 * picker), and the row-label set is pinned so an orphan row (the Series
 * failure mode) cannot reappear unannounced.
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Docs;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final class CollectionsClaimsDocsTest extends TestCase
{
    /** The manual the rows live in. */
    private const MANUAL = 'docs/clients/console.md';

    /** Section marker of the screens table. */
    private const SCREENS_SECTION = '### Screens';

    /**
     * The four r2-swept row texts (whitespace-normalized). A reword reddens
     * here so the replacement sentence is re-walked against its handler in
     * the same change.
     */
    private const PINNED_ROWS = [
        'Collections' => 'Your collections; `Enter` opens the membership screen — its titles, with'
            . ' add/remove wired to the server — `d` deletes one (typed `delete` confirms), `n` creates a'
            . ' new playlist (pick a library, type a name)',
        'Playlists' => 'Your playlists — the same server-side list as Collections'
            . ' (`GET /api/v1/collections`), with the same keys: `Enter` opens the membership screen,'
            . ' `d` deletes (typed `delete` confirms), `n` creates a new playlist (pick a library, type a name)',
        'Series' => 'Not a screen of its own — `Enter` on a series opens nested **Detail** screens'
            . ' in container mode: a seasons grid, then each season\'s episodes grid,'
            . ' with breadcrumbs tracking the drill-down',
        'Stats' => 'Read-only server statistics screen — admin accounts only: the palette gates it behind'
            . ' the same `is_admin` check as **Admin**, since the data comes from the server\'s admin stats'
            . ' API. Playback totals and storage snapshot sums render in the shared chrome with humanized'
            . ' byte counts; a failed fetch shows its reason in the frame with `r` to retry. The live'
            . ' metrics HUD is separate, toggled by the palette\'s Show/Hide metrics actions',
    ];

    /**
     * Every bolded first-cell label the Screens table may carry. The full
     * census (not just the class-mapped rows — Series is a flow, and the
     * guard's row→manual coverage in ScreenInventoryDocsTest cannot see an
     * orphan) so any added, renamed or dropped row reddens here and forces
     * the sweep to be re-run.
     *
     * @var list<string>
     */
    private const ROW_LABELS = [
        'Home',
        'Library',
        'Detail',
        'Series',
        'Music',
        'Music Artists',
        'Audiobooks',
        'Books',
        'Photos',
        'Player',
        'Cast',
        'Search',
        'Command palette',
        'Admin',
        'Settings',
        'Stats',
        'Server Setup',
        'Login',
        'Register',
        'Collections',
        'Playlists',
        'Favorites',
        'Recently Watched',
        'Recommendations',
        'Servers',
        'Shared With Me',
        'Invite Links',
        'Federation Shares',
        // [S-console-once-18 / 4507ac3] real screen with its own swept table row.
        'Device Sessions',
    ];

    /**
     * Sentences that assert console membership editing — the exact phantom
     * M-CONSOLE-22 r1 proved false. Banned across the whole table.
     *
     * @var list<string>
     */
    private const BANNED_PATTERNS = [
        '/items are added\/removed/i',
    ];

    public function testTheSweptRowTextsArePinnedVerbatim(): void
    {
        foreach (self::PINNED_ROWS as $label => $pinned) {
            self::assertSame(
                $pinned,
                self::extractScreensRow($label),
                'The **' . $label . '** row moved. Re-verify it against its handlers'
                . ' (Collections/Playlists: the a/r arms in their screens; Series: DetailScreen'
                . ' container mode; Stats: StatsScreen + the App metrics-overlay toggle),'
                . ' then rotate the pin in the same change.'
            );
        }
    }

    public function testTheMembershipPhantomSentenceIsBannedFromTheTable(): void
    {
        $table = self::extractScreensTableBody();

        foreach (self::BANNED_PATTERNS as $pattern) {
            self::assertSame(
                0,
                preg_match_all($pattern, $table),
                'The Screens table asserts bare membership editing again — the M-CONSOLE-22'
                . ' phantom shape. The shipped wording names the membership screen and the'
                . ' add-to-playlist picker [S-console-once-14].'
            );
        }
    }

    public function testTheMembershipNoticesAreGoneFromBothListScreens(): void
    {
        foreach (['CollectionsScreen', 'PlaylistsScreen'] as $class) {
            $source = self::readRepoFile('src/Screen/' . $class . '.php');

            self::assertSame(
                0,
                preg_match('/ADD_ITEM_NOT_IMPLEMENTED/', $source),
                $class . ' still carries the ADD_ITEM_NOT_IMPLEMENTED notice — membership'
                . ' add/remove now ships on the membership screen and the detail picker'
                . ' [S-console-once-14]; rotate this pin with the shipped flow, never back.'
            );
        }
    }

    // [review console__writer #2 / console__a11y #3, CU-028] Law: the hint
    // describes what the keys do. Enter now opens the membership screen
    // [S-console-once-14], so the 'a/r  web only' pair is gone — and the list
    // screens must not advertise add/remove keys they do not arm.
    public function testTheListScreenHintsDoNotAdvertiseRefusedCrud(): void
    {
        foreach (['CollectionsScreen', 'PlaylistsScreen'] as $class) {
            $source = self::readRepoFile('src/Screen/' . $class . '.php');

            self::assertSame(
                0,
                preg_match("/private const HINT = '[^']*a\/r  web only[^']*'/", $source),
                $class . "'s HINT advertises 'a/r  web only' again — membership add/remove is"
                . ' a shipped console flow now [S-console-once-14].'
            );

            foreach (['a  add', 'r  remove'] as $claimed) {
                self::assertSame(
                    0,
                    preg_match("/private const HINT = '[^']*" . $claimed . "[^']*'/", $source),
                    $class . ": the HINT advertises '" . $claimed . "' again while the handler only"
                    . ' refuses — fix the hint, never invent the key [CU-028].'
                );
            }

            self::assertSame(
                1,
                preg_match("/private const HINT = '[^']*d  delete[^']*'/", $source),
                $class . "'s HINT dropped 'd  delete' — delete is implemented and stays advertised."
            );

            self::assertSame(
                1,
                preg_match("/private const HINT = '[^']*n  new[^']*'/", $source),
                $class . "'s HINT dropped 'n  new' — playlist creation is implemented and stays"
                . ' advertised [S-console-once-14b].'
            );
        }
    }

    public function testDetailScreenCarriesTheAddToPlaylistSurface(): void
    {
        $source = self::readRepoFile('src/Screen/DetailScreen.php');

        self::assertSame(
            1,
            preg_match('/addPlaylistItem\s*\(/', $source),
            'DetailScreen lost the add-to-playlist membership call — the shipped rows credit it'
            . ' [S-console-once-14].'
        );

        self::assertSame(
            1,
            preg_match('/playlist/i', $source),
            'DetailScreen no longer mentions playlists at all — the add-to-playlist picker'
            . ' shipped with the membership screen [S-console-once-14].'
        );
    }

    public function testTheWiredMembershipMethodsHaveConsoleCallers(): void
    {
        $definer = 'src/Api/ApiClient.php';
        $wired = ['getPlaylist', 'addPlaylistItem', 'removePlaylistItem'];
        $found = array_fill_keys($wired, []);
        $created = [];

        foreach (self::srcPhpFiles() as [ $relative, $source ]) {
            if ($relative === $definer) {
                continue;
            }

            foreach ($wired as $method) {
                if (preg_match('/\b' . $method . '\s*\(/', $source) === 1) {
                    $found[$method][] = $relative;
                }
            }

            if (preg_match('/\bcreatePlaylist\s*\(/', $source) === 1) {
                $created[] = $relative;
            }
        }

        self::assertNotSame([], $found['getPlaylist'], 'getPlaylist has no console caller — the membership screen feeds on it [S-console-once-14].');
        self::assertNotSame([], $found['addPlaylistItem'], 'addPlaylistItem has no console caller — the DetailScreen add-to-playlist picker ships it [S-console-once-14].');
        self::assertNotSame([], $found['removePlaylistItem'], 'removePlaylistItem has no console caller — the membership screen removes with it [S-console-once-14].');

        sort($created);
        self::assertSame(
            ['src/Screen/CollectionsScreen.php', 'src/Screen/PlaylistsScreen.php'],
            $created,
            'createPlaylist callers drifted — the `n` create flow on the two list screens is'
            . ' the only sanctioned caller set [S-console-once-14b].'
        );
    }

    public function testTheSweptHandlersStillProduceWhatTheRowsPromise(): void
    {
        $detail = self::readRepoFile('src/Screen/DetailScreen.php');
        self::assertSame(
            1,
            preg_match('/container mode/i', $detail),
            'The Series row credits DetailScreen container mode for the seasons/episodes'
            . ' drill-down; DetailScreen.php no longer mentions it.'
        );
        self::assertSame(
            1,
            preg_match('/implements Breadcrumbed/', $detail),
            'The Series row promises breadcrumbs; DetailScreen no longer implements Breadcrumbed.'
        );

        $stats = self::readRepoFile('src/Screen/StatsScreen.php');
        self::assertMatchesRegularExpression(
            '/StatsLoadedMsg/',
            $stats,
            'The Stats row describes the fetched server-statistics view; StatsScreen no longer handles StatsLoadedMsg.'
        );

        $app = self::readRepoFile('src/App.php');
        self::assertSame(
            1,
            // S-cadmin-032 (console-admin-042): the Stats rail moved behind
            // AdminClientFactory::metrics() — the one seam that configures the
            // per-request deadline — so the row's admin-API route now reads
            // through the factory mint. The StatsScreen still rides
            // AdminMetricsClient; the guard follows the construction seam.
            preg_match('/new StatsScreen\(AdminClientFactory::metrics/', $app),
            'The Stats row names the admin-API route; App.php no longer builds StatsScreen over AdminClient.'
        );
        self::assertSame(
            1,
            preg_match(
                '/metricsVisible \? Lang::t\(\'palette\.hide_metrics\'\)'
                . ' : Lang::t\(\'palette\.show_metrics\'\)/',
                $app
            ),
            'The Stats row points the HUD at the palette Show/Hide metrics toggle; that action moved.'
        );
        // CU-009 moved the toggle's labels behind catalog keys while the row
        // still promises the Show/Hide English words; pin the en-catalog
        // values the keys resolve to, so a relabel reddens WITH the row text
        // instead of silently stranding it (the raw-label pin did this by
        // construction — the key shape only preserves the wiring).
        $english = require __DIR__ . '/../../resources/lang/en.php';
        self::assertSame(
            'Hide metrics',
            $english['palette.hide_metrics'] ?? null,
            'The Stats row promises the HUD-off arm reads "Hide metrics"; the palette no longer renders it.'
        );
        self::assertSame(
            'Show metrics',
            $english['palette.show_metrics'] ?? null,
            'The Stats row promises the HUD-on arm reads "Show metrics"; the palette no longer renders it.'
        );
    }

    public function testTheScreensTableCarriesExactlyTheSweptLabelSet(): void
    {
        $labels = array_keys(self::extractScreensRows());

        $missing = array_values(array_diff(self::ROW_LABELS, $labels));
        $unknown = array_values(array_diff($labels, self::ROW_LABELS));

        self::assertSame(
            [],
            $missing,
            'Rows vanished from the Screens table: ' . implode(', ', $missing) . '.'
        );
        self::assertSame(
            [],
            $unknown,
            'The Screens table gained row labels with no swept handler behind them: '
            . implode(', ', $unknown) . '. Document the real screen (add it to ScreenInventoryDocsTest'
            . ' census territory) or fold it into the row that owns the flow.'
        );
    }

    /** Row text of a bolded **label** in the docs/clients/console.md "Screens" table. */
    private static function extractScreensRow(string $label): string
    {
        $rows = self::extractScreensRows();
        if (!isset($rows[$label])) {
            throw new RuntimeException(
                'The Screens table has no **' . $label . '** row; did it move out of ' . self::MANUAL . '?'
            );
        }

        return $rows[$label];
    }

    /**
     * The "Screens" table rows: bolded first-cell label mapped to the
     * whitespace-normalized row text (same parsing idiom as the sibling docs
     * suites).
     *
     * @return array<string, string>
     */
    private static function extractScreensRows(): array
    {
        $rows = [];
        foreach (explode("\n", self::extractScreensTableBody()) as $line) {
            if (preg_match('/^\|\s*\*\*(.+?)\*\*\s*\|(.*)$/', trim($line), $match) === 1) {
                $rows[$match[1]] = (string) preg_replace('/\s+/', ' ', trim($match[2], " \t|"));
            }
        }

        if ($rows === []) {
            throw new RuntimeException('The Screens table parsed to zero rows; did its idiom change?');
        }

        return $rows;
    }

    private static function extractScreensTableBody(): string
    {
        $doc = self::readRepoFile(self::MANUAL);
        $start = strpos($doc, self::SCREENS_SECTION);
        if ($start === false) {
            throw new RuntimeException(
                'The "' . self::SCREENS_SECTION . '" section moved out of ' . self::MANUAL . '.'
            );
        }

        $body = substr($doc, (int) $start);
        $end = strpos($body . "\n", "\n## ");

        return $end === false ? $body : substr($body, 0, (int) $end);
    }

    /**
     * Every .php file under src/ as [repo-relative path, contents].
     *
     * @return iterable<string, array{0: string, 1: string}>
     *
     * @throws RuntimeException
     */
    private static function srcPhpFiles(): iterable
    {
        $root = dirname(__DIR__, 2) . '/src';
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

        foreach ($walk as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = (string) substr($file->getPathname(), (int) strlen(dirname(__DIR__, 2)) + 1);
            $contents = file_get_contents($file->getPathname());
            if (!is_string($contents)) {
                throw new RuntimeException('Unable to read ' . $relative . '.');
            }

            yield $relative => [ $relative, $contents ];
        }
    }

    private static function readRepoFile(string $relative): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relative;
        if (!is_file($path)) {
            throw new RuntimeException($relative . ' moved or was deleted; update ' . self::class . '.');
        }

        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read ' . $relative . '.');
        }

        return $contents;
    }
}
