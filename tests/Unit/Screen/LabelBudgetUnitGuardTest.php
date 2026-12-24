<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Screen\CollectionPendingAction;
use Phlix\Console\Screen\PlaylistPendingAction;
use PHPUnit\Framework\TestCase;

/**
 * [review console-screens-060 / S-screens-058, r1 cure] mixed-unit guard for
 * the label-budget family.
 *
 * The finding: one rule — "does this label fit?" — was measured in three
 * different units across sibling screens: `ParentalControlsScreen` billed
 * BYTES on its tag gate (`strlen`) while two methods below it billed
 * CODEPOINTS on the schedule-name gate (`mb_strlen`), and the list screens cut
 * labels with the vendor `Width`. The r1 review convicted the first cure's
 * over-reach: not every one of these sites is a label-fit budget, and the
 * census now encodes the three LAWFUL units and where each applies:
 *
 *  - {@see \Phlix\Console\Ui\DisplayCells} — lines that ride the FULL terminal
 *    width, plus the two typed-confirm VOs (their word budget is what the
 *    prompt line spends). Its own docblock (src/Ui/DisplayCells.php:43-46)
 *    and the CU-054 register enumerate this disposition.
 *  - vendor `Width` — rows inside a bordered panel: the four `renderItem`
 *    windowing sites and the two create-flow picker lines. The panel's clip
 *    scores them with the SAME vendor scorer (sugar-panels
 *    SugarPanels::strWidth), so a Width-budgeted label cannot overrun it, and
 *    the emoji reservation would only over-trim a cell early.
 *  - `strlen` / `mb_strlen` — ONLY where the gate mirrors a SERVER contract,
 *    not a terminal: the tag gate mirrors `ProfileTagController::
 *    createForProfile`'s byte check (phlix-server src/Server/Http/Controllers/
 *    ProfileTagController.php:151 — a client cell budget there POSTs
 *    server-refused tags into a raw 400), and the schedule-name gate mirrors
 *    `access_schedules.name VARCHAR(100)` under utf8mb4 (100 CHARACTERS;
 *    AccessScheduleController enforces no length at all — a client cell
 *    budget there refuses server-legal CJK names). Both mirrors are pinned
 *    below, so a future "standardisation" must pass through this guard.
 *
 * Scope: the scan is pinned to the seven family files this step's lock
 * covers. The other `strlen`/`mb_strlen` sites under src/Screen are different
 * concerns, not label fit: the typed-confirm word budgets in the revoke
 * screens (ServersScreen, InviteLinksScreen, DeviceSessionsScreen,
 * FederationSharesScreen), a password minimum length (AdminUsersScreen), a
 * profile-name length (AdminUserProfilesScreen), a numeric digit compare
 * (AdminBackupScreen) and a locale-code prefix compare (PlayerScreen).
 * [r1 minor cure] the earlier docblock claimed those excluded sites all
 * "carry their own seats"; that was false for the profile-name length — no
 * finding or seat in reviews/ claims its unit — so they are named here as
 * out-of-scope adjacent concerns, not as seated ones. Folding them into this
 * census would convict code the step was never scoped to touch.
 */
final class LabelBudgetUnitGuardTest extends TestCase
{
    /**
     * Panel-interior rows: the four windowing call sites plus nothing else —
     * they must bill the vendor Width (the unit the panel's own clip scores)
     * and carry no free strlen/mb_strlen call.
     *
     * @var list<string>
     */
    private const PANEL_FAMILY = [
        'FavoritesScreen.php',
        'CollectionsScreen.php',
        'PlaylistsScreen.php',
        'WatchHistoryScreen.php',
    ];

    /**
     * The two typed-confirm VOs: full-line budgets, already on cells via the
     * S-screens-048 landing; no strlen/mb_strlen call may return.
     *
     * @var list<string>
     */
    private const CELL_FAMILY = [
        'CollectionPendingAction.php',
        'PlaylistPendingAction.php',
    ];

    /**
     * A free `strlen`/`mb_strlen` CALL: the name token, not a method or a
     * declaration, and followed by the opening paren of the call.
     *
     * @return list<string> `basename:line` for every call found
     */
    private static function strlenCalls(string $file): array
    {
        $tokens = token_get_all((string) file_get_contents($file));
        $found = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_STRING) {
                continue;
            }
            if (!in_array(strtolower($token[1]), ['strlen', 'mb_strlen'], true)) {
                continue;
            }

            // Walk back over whitespace/comments to the previous meaningful
            // token: a `->strlen`, `::strlen` or `function strlen` is not a
            // free call and must not convict.
            $prev = null;
            for ($j = $i - 1; $j >= 0; $j--) {
                if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $prev = $tokens[$j];

                break;
            }
            if (
                is_array($prev)
                && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)
            ) {
                continue;
            }

            // Walk forward over whitespace to the `(` of the call.
            $next = null;
            for ($k = $i + 1; $k < $count; $k++) {
                if (is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE) {
                    continue;
                }
                $next = $tokens[$k];

                break;
            }
            if ($next !== '(') {
                continue;
            }

            $found[] = basename($file) . ':' . $token[2];
        }

        return $found;
    }

    public function testPanelRowsCarryNoStrlenCallAndBillTheVendorWidth(): void
    {
        $dir = dirname(__DIR__, 3) . '/src/Screen/';
        $offenders = [];
        foreach (array_merge(self::PANEL_FAMILY, self::CELL_FAMILY) as $name) {
            self::assertFileExists(
                $dir . $name,
                "the family member {$name} moved or vanished — the census would pass vacuously",
            );
            foreach (self::strlenCalls($dir . $name) as $hit) {
                $offenders[] = $hit;
            }
        }

        self::assertSame(
            [],
            $offenders,
            'a display-budget file measures fit in bytes or codepoints again — bill it in '
            . 'Width (panel rows) or DisplayCells (full-width lines): '
            . implode(', ', $offenders),
        );

        foreach (self::PANEL_FAMILY as $name) {
            $body = (string) file_get_contents($dir . $name);
            self::assertStringContainsString(
                'Width::truncate',
                $body,
                "{$name} is a panel-interior row family — its label budget stays on the vendor scorer "
                . 'the panel clip itself uses (src/Ui/DisplayCells.php:43-46, CU-054 register)',
            );
            self::assertStringNotContainsString(
                'DisplayCells::truncate',
                $body,
                "{$name} re-adopted the emoji reservation inside a bordered panel — the r1 major: "
                . 'the panel clips with the same Width scorer, so this only over-trims a cell early',
            );
        }
    }

    public function testTheTypedConfirmFamilyBillsCells(): void
    {
        // Non-vacuity for the census above: a file cannot satisfy "no strlen" by
        // dropping the measurement entirely, so the cell-billed members must
        // carry the lawful unit.
        $dir = dirname(__DIR__, 3) . '/src/Screen/';
        foreach (self::CELL_FAMILY as $name) {
            $body = (string) file_get_contents($dir . $name);
            self::assertStringContainsString(
                'DisplayCells::',
                $body,
                "{$name} bills its typed-word budget in cells — the census must not be satisfiable by removing the fit check",
            );
        }
    }

    public function testParentalGatesMirrorTheirServerContracts(): void
    {
        // [S-screens-058 r1 cure] the two gates in this file are NOT label-fit
        // budgets: they mirror server storage units, so the strlen/mb_strlen
        // calls below are lawful and pinned exactly here — the r1 majors were
        // both silent unit swaps at these lines (cells on a byte-mirrored tag
        // gate POSTs what the server 400s; cells on the codepoint-mirrored
        // name gate refuses what the server stores). Any future unit change at
        // either gate must pass through this pin.
        $file = dirname(__DIR__, 3) . '/src/Screen/ParentalControlsScreen.php';
        $body = (string) file_get_contents($file);

        self::assertStringContainsString(
            "strlen(\$tag) > 100",
            $body,
            'the tag gate must mirror ProfileTagController::createForProfile (bytes, :151)',
        );
        self::assertStringContainsString(
            "mb_strlen(\$name) > 100",
            $body,
            'the schedule-name gate must mirror access_schedules.name VARCHAR(100) utf8mb4 (codepoints)',
        );
        self::assertStringNotContainsString(
            'DisplayCells::',
            $body,
            'ParentalControlsScreen has no full-width display site — the cell unit must not re-enter its contract mirrors',
        );

        // Exactly the two mirrored gates may call strlen/mb_strlen in this file,
        // and each call line must carry its server's expression (a third
        // strlen — or a silent swap of one of these two to another unit —
        // reddens here without pinning brittle line numbers).
        $lines = explode("\n", $body);
        $calls = self::strlenCalls($file);
        self::assertCount(2, $calls, 'only the two mirrored contract gates may call strlen/mb_strlen in this file');
        $callTexts = [];
        foreach ($calls as $hit) {
            [, $line] = explode(':', $hit);
            $callTexts[] = trim($lines[(int) $line - 1]);
        }
        sort($callTexts);
        self::assertSame(
            ['if ($tag === \'\' || strlen($tag) > 100) {', 'if (mb_strlen($name) > 100) {'],
            $callTexts,
            'the two gate expressions must stay byte-for-byte the server mirrors',
        );
    }

    public function testTheScannerConvictsAPlantedStrlenCall(): void
    {
        // The same token rule run over a snippet mimicking the pre-fix tag gate
        // must find the call, while a comment mention and a method call must not
        // — otherwise a scanner change could silently empty the census above.
        $planted = <<<'PHP'
            <?php
            /* mb_strlen in a block comment is exempt */
            // strlen in a line comment is exempt
            $a = $obj->strlen('x');
            $b = strlen($tag) > 100;
            $c = mb_strlen($name);
            PHP;

        $tmp = tempnam(sys_get_temp_dir(), 'lbguard') . '.php';
        file_put_contents($tmp, $planted);

        try {
            $found = self::strlenCalls($tmp);
        } finally {
            unlink($tmp);
        }

        self::assertSame(
            [basename($tmp) . ':5', basename($tmp) . ':6'],
            $found,
            'the two free calls must convict and the comment mentions and the ->strlen method call must not',
        );
    }

    public function testTypedConfirmBudgetsBillCellsNotCodepoints(): void
    {
        // The VO half of the family: the typed gate's budget is the word's
        // display cells. A wide paste beyond the budget is refused even though
        // its codepoint count would fit — the old mb_strlen math that the
        // finding convicted.
        $playlist = MediaItem::fromArray(['id' => 'p1', 'name' => 'Road Trip', 'type' => 'playlist']);
        $collection = MediaItem::fromArray(['id' => 'c1', 'name' => 'Films', 'type' => 'collection']);

        // 'delete' = 6 cells. 'delet' is 5 cells; +花 (2 cells) = 7 cells > 6,
        // but only 6 CODEPOINTS — the codepoint cap would have taken it.
        $over = (new PlaylistPendingAction('delete', $playlist))->withTyped('delet')->withTyped("\u{82B1}");
        self::assertSame('delet', $over->typed, 'PlaylistPendingAction bills cells, not codepoints');

        $overCol = (new CollectionPendingAction('delete', $collection))->withTyped('delet')->withTyped("\u{82B1}");
        self::assertSame('delet', $overCol->typed, 'CollectionPendingAction bills cells, not codepoints');
    }
}
