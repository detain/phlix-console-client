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
 * [review console-screens-060 / S-screens-058] mixed-unit guard for the
 * label-budget family.
 *
 * The finding: one rule — "does this label fit?" — was measured in three
 * different units across sibling screens. `CollectionPendingAction` billed
 * UTF-8 codepoints (`mb_strlen`), `PlaylistPendingAction` billed display cells
 * (`DisplayCells`), and `ParentalControlsScreen` billed BYTES on its tag gate
 * (`strlen`) while two methods below it billed CODEPOINTS on the schedule-name
 * gate (`mb_strlen`). A wide-char label therefore passed some gates and was cut
 * or wrapped by others (the -027 initials symptom). The fix standardises the
 * whole family on {@see \Phlix\Console\Ui\DisplayCells}, the conservative
 * cell model the renderer actually spends.
 *
 * This guard is the census half of that acceptance ("zero strlen/mb_strlen
 * label-fit checks in src/Screen"). The scan is scoped to the seven files the
 * finding names as the one label-budget family — the three it cites plus the
 * four windowing call sites it points at — because the OTHER `strlen`/
 * `mb_strlen` sites under src/Screen are different concerns, not label fit:
 * the typed-confirm word budgets in the revoke screens (ServersScreen,
 * InviteLinksScreen, DeviceSessionsScreen, FederationSharesScreen — seat
 * S-cadmin-021), a password minimum length (AdminUsersScreen), a profile-name
 * length (AdminUserProfilesScreen), a numeric digit compare (AdminBackupScreen)
 * and a locale-code prefix compare (PlayerScreen). Those carry their own seats;
 * folding them into this census would convict code the step was never scoped to
 * touch. The guard therefore pins the family, and the family is exactly the set
 * of files this step's lock covers.
 */
final class LabelBudgetUnitGuardTest extends TestCase
{
    /**
     * The label-budget family: the three files the finding cites for the
     * three-unit split, plus the four windowing call sites it names.
     *
     * @var list<string>
     */
    private const FAMILY = [
        'CollectionPendingAction.php',
        'PlaylistPendingAction.php',
        'ParentalControlsScreen.php',
        'FavoritesScreen.php',
        'CollectionsScreen.php',
        'PlaylistsScreen.php',
        'WatchHistoryScreen.php',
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

    public function testTheLabelBudgetFamilyCarriesNoStrlenCall(): void
    {
        $dir = dirname(__DIR__, 3) . '/src/Screen/';
        $offenders = [];
        foreach (self::FAMILY as $name) {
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
            'a label-budget file still measures fit in bytes or codepoints — bill it in '
            . 'DisplayCells so a wide label passes exactly when it will fit: '
            . implode(', ', $offenders),
        );
    }

    public function testTheFamilyMeasuresInDisplayCells(): void
    {
        // Non-vacuity for the census above: a file cannot satisfy "no strlen" by
        // dropping the measurement entirely, so every family member must carry
        // the lawful unit.
        $dir = dirname(__DIR__, 3) . '/src/Screen/';
        foreach (self::FAMILY as $name) {
            $body = (string) file_get_contents($dir . $name);
            self::assertStringContainsString(
                'DisplayCells::',
                $body,
                "{$name} standardised on DisplayCells — the census must not be satisfiable by removing the fit check",
            );
        }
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
