<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Api\Dto\Admin\Backup;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Screen\AdminBackupScreen;
use Phlix\Console\Screen\AdminDuplicatesScreen;
use Phlix\Console\Screen\AdminLibrariesScreen;
use Phlix\Console\Screen\AdminUsersScreen;
use Phlix\Console\Screen\CollectionPendingAction;
use Phlix\Console\Screen\HistoryClearPendingAction;
use Phlix\Console\Screen\PlaylistPendingAction;
use Phlix\Console\Ui\ConfirmGate;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SugarCraft\Core\Util\Ansi;

/**
 * The surviving *PendingAction family (Playlist/Collection — routed to their
 * own lanes; Library retired onto Ui/ConfirmGate [S-admin-18c]) plus the law
 * the retired PendingAction + DuplicatePendingAction
 * members used to carry, now pinned where that law actually lives:
 * Ui/ConfirmGate and the screens that arm it [review phlix-console-admin-024].
 */
final class PendingActionTest extends TestCase
{
    /** @param list<string> $duplicateIds */
    private static function mergeGate(string $primaryName, array $duplicateIds): ConfirmGate
    {
        // The gate exactly as AdminDuplicatesScreen arms it: the item label is
        // composed at arm time from the same catalog rows the retired VO used.
        $count = count($duplicateIds);
        $item = $primaryName === '' ? 'this item' : "'{$primaryName}'";
        $label = $count === 1 ? '1 item' : "{$count} items";

        return ConfirmGate::typedAutoFire(
            'merge',
            "Merge {$label} into {$item}? The duplicates will be deleted.",
            ['primary_id' => 'm1', 'duplicate_ids' => $duplicateIds],
            'merge',
            // backspace edits every typed gate under the single policy [S-cadmin-009]
        );
    }

    /** @return array{ConfirmGate, AdminUsersScreen} */
    private function usersArm(string $action, bool $isAdmin = false): array
    {
        $screen = (new ReflectionClass(AdminUsersScreen::class))->newInstanceWithoutConstructor();
        $arm = new ReflectionMethod($screen, 'arm');

        return [$arm->invoke($screen, $action, AdminUser::fromArray(['username' => 'bob', 'is_admin' => $isAdmin]))->pendingAction(), $screen];
    }

    public function testUserActionArmsNameTheirConsequences(): void
    {
        // Each arm names verb + object + consequence [review phlix-console-admin-020];
        // these rows were PendingAction's prompt table before the VO retired.
        // [review phlix-console-admin-036] delete and set-admin climb to the
        // typed tier — their prompts carry the fixed-word instruction instead
        // of the (y/n) suffix (ANSI-stripped per the CU-030 quoting law),
        // while reject/disable/reset-password keep the lighter y/n gate.
        [$gate] = $this->usersArm('delete');
        self::assertSame(
            "Delete user 'bob'? All its data is deleted and every device is signed out. Type 'delete' to confirm: ",
            Ansi::strip($gate?->prompt() ?? '')
        );

        [$gate] = $this->usersArm('reject');
        self::assertSame(
            "Reject (delete) pending user 'bob'? The request is deleted and cannot be restored. (y/n)",
            $gate?->prompt()
        );

        [$gate] = $this->usersArm('disable');
        self::assertSame(
            "Disable user 'bob'? They cannot sign in until an admin re-enables them. (y/n)",
            $gate?->prompt()
        );

        [$gate] = $this->usersArm('reset-password');
        self::assertSame(
            "Reset the password for 'bob'? Their current password stops working and every device is signed out. (y/n)",
            $gate?->prompt()
        );

        [$gate] = $this->usersArm('set-admin');
        self::assertSame(
            "Make 'bob' an admin? They gain full control of every admin screen. Type 'admin' to confirm: ",
            Ansi::strip($gate?->prompt() ?? '')
        );

        [$gate] = $this->usersArm('set-admin', true);
        self::assertSame(
            "Remove admin from 'bob'? They lose access to every admin screen. Type 'admin' to confirm: ",
            Ansi::strip($gate?->prompt() ?? '')
        );
    }

    public function testUserActionPromptFailsLoudForAnUnknownAction(): void
    {
        // The old catch-all "Confirm action on ..." asked permission for an
        // unnamed action; an unknown verb is a programming error now — and it
        // fails at arm time, before any gate can exist.
        self::expectException(\LogicException::class);
        self::expectExceptionMessage("AdminUsersScreen: no prompt for action 'mystery'");

        $this->usersArm('mystery');
    }

    // [review console__screens CONSOLIDATED 067] CollectionPendingAction now
    // carries the family's immutability posture: `final readonly class` with
    // public promoted state and a clone-with withTyped(), like its Playlist
    // sibling (the Library member retired onto Ui/ConfirmGate [S-admin-18c]).

    public function testCollectionPendingActionIsAFinalReadonlyClassLikeItsSiblings(): void
    {
        $reflection = new ReflectionClass(CollectionPendingAction::class);

        self::assertTrue($reflection->isFinal());
        self::assertTrue($reflection->isReadOnly());
        self::assertTrue($reflection->getProperty('typed')->isReadOnly());
    }

    public function testCollectionPendingActionWithTypedClonesInsteadOfMutating(): void
    {
        $collection = MediaItem::fromArray(['id' => 'c1', 'name' => 'Road Trip', 'type' => 'collection']);
        $pending = new CollectionPendingAction('delete', $collection);

        $next = $pending->withTyped('del');

        self::assertNotSame($pending, $next);
        self::assertSame('', $pending->typed, 'the frozen original keeps its own typed prefix');
        self::assertSame('del', $next->typed);
        self::assertSame('delete', $next->action);
        self::assertSame($collection, $next->getCollection());
        self::assertFalse($pending->isConfirmed());
    }

    public function testCollectionPendingActionTypedAccumulationIsCappedLikeTheDonorIdiom(): void
    {
        $collection = MediaItem::fromArray(['id' => 'c1', 'name' => 'Road Trip', 'type' => 'collection']);
        $pending = (new CollectionPendingAction('delete', $collection))->withTyped('delete');

        self::assertTrue($pending->isConfirmed());

        $overshoot = $pending->withTyped('!');

        self::assertSame('delete', $overshoot->typed, 'beyond 6 characters the prefix freezes (Playlist/Library cap)');
        self::assertTrue($overshoot->isConfirmed());
    }

    // ------------------------------------------------------------------
    // [review console__screens-055] the typed-confirm budgets bill DISPLAY
    // CELLS, not codepoints — a codepoint count lets a wide-glyph paste bill
    // far more terminal columns than the confirm line reserves, and the exact
    // word can then scroll out of view mid-confirmation. Each pin below also
    // names the OLD verdict so a regression to mb_strlen() reddenes loudly.
    // ------------------------------------------------------------------

    public function testLibraryTypedConfirmBudgetIsDisplayCellsNotCodepoints(): void
    {
        $library = Library::fromArray(['id' => 'l1', 'name' => 'Films']);
        // [S-admin-18c] the library delete-all arm moved onto the shared gate;
        // the default budget bills the word's display cells (ConfirmGate).
        $gate = ConfirmGate::typedAutoFire('delete-all', "DELETE ALL ITEMS in library 'Films'? Every item is deleted.", $library, 'delete');
        $pending = $gate->withTyped('delete');
        self::assertTrue($pending->isConfirmed(), 'the exact word costs 6 cells and fits');

        $thumb = $gate->withTyped('del')->withTyped("\u{1F44D}");
        self::assertSame(
            "del\u{1F44D}",
            $thumb->typed,
            "'del'+thumbs-up: 4 codepoints, 5 cells — inside budget either way"
        );

        $overshoot = $thumb->withTyped("\u{1F44D}");

        self::assertSame(
            $thumb->typed,
            $overshoot->typed,
            'second thumbs-up: 5 codepoints but 7 CELLS — old codepoint cap took it, cell budget refuses'
        );
        self::assertFalse($overshoot->isConfirmed());
    }

    public function testPlaylistTypedConfirmBudgetIsDisplayCellsNotCodepoints(): void
    {
        $playlist = MediaItem::fromArray(['id' => 'p1', 'name' => 'Road Trip', 'type' => 'playlist']);
        $pending = (new PlaylistPendingAction('delete', $playlist))->withTyped('delet');

        $overshoot = $pending->withTyped("\u{82B1}"); // 花 — 1 codepoint, 2 cells

        self::assertSame(
            'delet',
            $overshoot->typed,
            "'delet'+花 is 6 codepoints (old cap passed) but 7 cells — refused"
        );
    }

    public function testMergeGateBudgetIsDisplayCellsNotCodepoints(): void
    {
        // [phlix-console-admin-004] The word is the FIXED app token 'merge'
        // (5 cells); [console__screens-055] the budget bills cells. The gate
        // default (no codepointBudget) is the display-cell law.
        $pending = self::mergeGate('ab', ['m2'])->withTyped("\u{1F44D}");
        self::assertSame("\u{1F44D}", $pending->typed, 'one thumbs-up costs 2 cells of the 5-cell word budget');

        $overshoot = $pending->withTyped('上海'); // +4 cells: 2 codepoints, 6 total > 5 — refused

        self::assertSame(
            $pending->typed,
            $overshoot->typed,
            'wide paste beyond the word budget is refused (cell law, not codepoint math)'
        );
        self::assertFalse($overshoot->isConfirmed());

        $exact = self::mergeGate('ab', ['m2']);
        foreach (str_split('merge') as $rune) {
            $exact = $exact->withTyped($rune);
        }
        self::assertTrue(
            $exact->isConfirmed(),
            'typing the fixed word confirms — the cap never cuts below the target'
        );
    }

    // [phlix-console-admin-004] The gate word is a fixed app token, carried as
    // an inline single-quoted literal inside the bold render [review
    // phlix-console-admin-054]. The CU-030 quoting law is runtime-enforced:
    // strip the ANSI and the `Type 'merge' to confirm` adjacency must hold,
    // and the source literal must equal the word — this pin reddens if any
    // one of the three drifts.
    // [review console-screens-050] One typed-confirm prompt template: every
    // gate's instruction half is minted from the single `confirm.type` key
    // and every gate's byte-exact compare runs against the resolved catalog
    // word — the instruction the user reads and the bytes the gate accepts
    // cannot drift apart. The English rows below pin the collapsed prompts
    // byte-identical to the frames the three divergent phrasings replaced.
    public function testTheTypedGatesShareTheOneConfirmInstructionTemplate(): void
    {
        \SugarCraft\Core\I18n\T::reset();

        $deleteWord = Lang::t('confirm.word.delete');
        $clearWord = Lang::t('confirm.word.clear');
        self::assertSame('delete', $deleteWord, 'the catalog mints the fixed delete word');
        self::assertSame('clear', $clearWord, 'the catalog mints the fixed clear word');

        $playlist = MediaItem::fromArray(['id' => 'p1', 'name' => 'Charlie', 'type' => 'playlist']);
        $collection = MediaItem::fromArray(['id' => 'c1', 'name' => 'Road Trip', 'type' => 'collection']);

        $pl = (new PlaylistPendingAction('delete', $playlist))->withTyped($deleteWord);
        $co = (new CollectionPendingAction('delete', $collection))->withTyped($deleteWord);
        $hist = (new HistoryClearPendingAction())->withTyped($clearWord);

        // gate == Lang::t output, byte-exact, for all three delete/clear gates.
        self::assertTrue($pl->isConfirmed(), 'the playlist gate accepts exactly the resolved catalog word');
        self::assertTrue($co->isConfirmed(), 'the collection gate accepts exactly the resolved catalog word');
        self::assertTrue($hist->isConfirmed(), 'the history gate accepts exactly the resolved catalog word');

        $deleteInstruction = Lang::t('confirm.type', ['word' => "'{$deleteWord}'"]);
        $clearInstruction = Lang::t('confirm.type', ['word' => "'{$clearWord}'"]);
        self::assertSame(
            "DELETE playlist 'Charlie'? This action cannot be undone. {$deleteInstruction}: " . $deleteWord,
            $pl->prompt(),
        );
        self::assertSame(
            "DELETE collection 'Road Trip'? This action cannot be undone. {$deleteInstruction}: " . $deleteWord,
            $co->prompt(),
        );
        self::assertSame(
            "Clear ALL watch history? This cannot be undone. {$clearInstruction}: " . $clearWord,
            $hist->prompt(),
        );

        // The instruction template is one key for the whole family: each
        // prompt carries the byte-exact resolved `confirm.type` output.
        self::assertStringContainsString($deleteInstruction, $pl->prompt());
        self::assertStringContainsString($deleteInstruction, $co->prompt());
        self::assertStringContainsString($clearInstruction, $hist->prompt());

        // A gate never accepts the sibling word: the compare is per-gate
        // against that gate's own resolved token. 'delete' (6 cells) overshoots
        // the clear gate's 5-cell budget and the buffer freezes — the word
        // can never land.
        self::assertFalse((new HistoryClearPendingAction())->withTyped($deleteWord)->isConfirmed(), 'clear gate refuses the delete word');
    }

    public function testTheFixedWordLiteralIsCarriedByTheArms(): void
    {
        $prompt = self::mergeGate('Film A', ['m2'])->prompt();
        self::assertStringContainsString("\e[1m'merge'\e[0m", $prompt, 'the confirm word renders bold');
        self::assertStringContainsString(
            "Type 'merge' to confirm",
            Ansi::strip($prompt)
        );
        self::assertMatchesRegularExpression(
            "/Type '[^'\\n]{0,24}' to confirm/u",
            Ansi::strip(self::mergeGate('', ['m2'])->prompt()),
            'the empty-name prompt still quotes the fixed word'
        );
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Screen/AdminDuplicatesScreen.php');
        // The bold render moved into ConfirmGate::instruction() with the state
        // machine [review phlix-console-admin-024]; what the screen source must
        // still carry is the arm passing the fixed quoted token as both label
        // and word — the runtime rows above prove they render as one word.
        // Count standalone argument lines only: a prose mention of the word
        // must not inflate the census (the arm passes it twice — label + word).
        self::assertSame(
            2,
            count(array_filter(
                explode("\n", $source),
                static fn (string $line): bool => trim($line) === "'merge',"
            )),
            'the arm carries the fixed word twice: gate label and confirm word'
        );
        $gateSource = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Ui/ConfirmGate.php');
        $boldNeedle = <<<'PHP'
Style::new()->bold()->render("'{$word}'")
PHP;
        self::assertStringContainsString($boldNeedle, $gateSource, 'the gate family renders the quoted word bold');
    }

    // [review phlix-console-admin-020] A gate asked to arm for an action it
    // does not know must fail loud, not invent a generic confirm.
    public function testLibraryPromptFailsLoudForAnUnknownAction(): void
    {
        // [review phlix-console-admin-024] The library gate moved into the screen
        // via Ui/ConfirmGate; the fail-loud moved earlier with it — an unknown
        // verb can never arm a gate at all.
        $screen = (new ReflectionClass(AdminLibrariesScreen::class))->newInstanceWithoutConstructor();

        self::expectException(\LogicException::class);

        (new ReflectionMethod($screen, 'armLibraryAction'))->invoke($screen, 'mystery', Library::fromArray(['id' => 'l1', 'name' => 'Films']));
    }

    public function testBackupPromptFailsLoudForAnUnknownAction(): void
    {
        // [review phlix-console-admin-024] The backup gate moved into the screen
        // via Ui/ConfirmGate; the fail-loud moved earlier with it — an unknown
        // verb can never arm a gate at all.
        $screen = (new ReflectionClass(AdminBackupScreen::class))->newInstanceWithoutConstructor();

        self::expectException(\LogicException::class);

        (new ReflectionMethod($screen, 'arm'))->invoke($screen, 'mystery', new Backup('b-1', 'nightly', '2026-06-26 12:00:00', 1048576, false));
    }

    // [review phlix-console-admin-020] The previously catch-all backup arms
    // are explicit now: delete/upload-s3 each name their consequence.
    public function testBackupArmsNameTheirConsequences(): void
    {
        // [review phlix-console-admin-024] Pinned through the screen's arm(),
        // where the backup gates are now composed.
        $backup = new Backup('b-1', 'nightly', '2026-06-26 12:00:00', 1048576, false);
        $screen = (new ReflectionClass(AdminBackupScreen::class))->newInstanceWithoutConstructor();
        $arm = new ReflectionMethod($screen, 'arm');

        self::assertStringContainsString(
            "The backup file is deleted for good",
            $arm->invoke($screen, 'delete', $backup)->pendingAction()?->prompt() ?? ''
        );
        self::assertStringContainsString(
            "A copy goes to the configured bucket",
            $arm->invoke($screen, 'upload-s3', $backup)->pendingAction()?->prompt() ?? ''
        );
    }

    // [phlix-console-admin-004, High] The self-confirming bug: the word used
    // to BE the primary name, so an empty name armed a gate whose typed===name
    // held on an untouched buffer. The fixed word makes that shape inert —
    // this pin reddens the moment the gate starts trusting server data again.
    public function testAnEmptyPrimaryNameNeverArmsASelfConfirmingGate(): void
    {
        foreach (['', 'x', 'm', 'e', 'r'] as $char) {
            $pending = self::mergeGate('', ['m2'])->withTyped($char);

            self::assertFalse(
                $pending->isConfirmed(),
                "first keypress '$char' on an empty-named group must not fire the destructive merge"
            );
        }

        $full = self::mergeGate('', ['m2']);
        foreach (str_split('merge') as $rune) {
            $full = $full->withTyped($rune);
        }
        self::assertTrue($full->isConfirmed(), 'the full fixed word fires even when the name is empty');
    }

    // [phlix-console-admin-050] Mistype recovery: backspace deletes one
    // pinned-encoding codepoint at a time, is a no-op on an empty buffer,
    // and re-opening the budget lets the corrected word land.
    public function testBackspaceEditsTheDuplicateConfirmBuffer(): void
    {
        $typo = self::mergeGate('Film', ['m2'])
            ->withTyped('m')->withTyped('x')->withTyped('e');
        self::assertSame('mxe', $typo->typed);
        self::assertFalse($typo->isConfirmed());

        $corrected = $typo->withBackspace()->withBackspace(); // 'mxe' -> 'mx' -> 'm'
        self::assertSame('m', $corrected->typed);

        $word = $corrected;
        foreach (['e', 'r', 'g', 'e'] as $rune) {
            $word = $word->withTyped($rune);
        }
        self::assertTrue($word->isConfirmed(), 'a corrected buffer still confirms');

        self::assertSame('', $corrected->withBackspace()->typed, 'backspace on an empty buffer is a no-op');
    }

    // [phlix-console-admin-050] A backspace on a wide rune removes the whole
    // cluster the operator sees, under the pinned-encoding codepoint law.
    public function testBackspaceOnTheDuplicateBufferCutsByPinnedCodepoint(): void
    {
        // The cap bills cells, so 'merge' (5) fills the budget exactly and any
        // wide tail is refused; 'mer'+花 (3+2) fits and backspace must remove
        // the whole wide rune in one press.
        $full = self::mergeGate('Film', ['m2'])->withTyped('merge');
        self::assertSame('merge', $full->withTyped('花')->typed, 'wide rune past the 5-cell budget is refused');
        self::assertTrue($full->isConfirmed());

        $wide = self::mergeGate('Film', ['m2'])->withTyped('mer')->withTyped('花');
        self::assertSame('mer花', $wide->typed, '3 cells + 2 cells = 5 cells — the exact budget fits');
        self::assertFalse($wide->isConfirmed());
        self::assertSame('mer', $wide->withBackspace()->typed, 'one press removes the whole wide rune');
    }
}
