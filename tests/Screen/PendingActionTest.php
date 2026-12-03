<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Screen\CollectionPendingAction;
use Phlix\Console\Screen\DuplicatePendingAction;
use Phlix\Console\Screen\LibraryPendingAction;
use Phlix\Console\Screen\PendingAction;
use Phlix\Console\Screen\PlaylistPendingAction;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class PendingActionTest extends TestCase
{
    private function user(bool $isAdmin = false): AdminUser
    {
        return AdminUser::fromArray(['username' => 'bob', 'is_admin' => $isAdmin]);
    }

    public function testPromptForEachKnownAction(): void
    {
        self::assertSame("Delete user 'bob'? (y/n)", (new PendingAction('delete', $this->user()))->prompt());
        self::assertSame("Reject (delete) pending user 'bob'? (y/n)", (new PendingAction('reject', $this->user()))->prompt());
        self::assertSame("Disable user 'bob'? (y/n)", (new PendingAction('disable', $this->user()))->prompt());
        self::assertSame("Make 'bob' an admin? (y/n)", (new PendingAction('set-admin', $this->user(false)))->prompt());
        self::assertSame("Remove admin from 'bob'? (y/n)", (new PendingAction('set-admin', $this->user(true)))->prompt());
    }

    public function testPromptFallsBackForAnUnknownAction(): void
    {
        $action = new PendingAction('mystery', $this->user());

        self::assertSame("Confirm action on 'bob'? (y/n)", $action->prompt());
        self::assertSame('mystery', $action->action);
    }

    // [review console__screens CONSOLIDATED 067] CollectionPendingAction now
    // carries the family's immutability posture: `final readonly class` with
    // public promoted state and a clone-with withTyped(), like its Playlist
    // and Library siblings (which never mutate after construction).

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
        $pending = (new LibraryPendingAction('delete-all', $library))->withTyped('delete');
        self::assertTrue($pending->isConfirmed(), 'the exact word costs 6 cells and fits');

        $thumb = (new LibraryPendingAction('delete-all', $library))->withTyped('del')->withTyped("\u{1F44D}");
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

    // [phlix-console-admin-004] The duplicate-merge gate no longer derives
    // its word from server data: the cap budget is the FIXED app word
    // 'merge' (5 cells), not the primary name. This pin used to bill the
    // name 'ab' at 2 cells; rewriting it to the word budget keeps the
    // console__screens-055 cell law honest about what it now guards.
    public function testDuplicateTypedConfirmCapIsTheFixedWordCellWidth(): void
    {
        $pending = (new DuplicatePendingAction('m1', 'ab', ['m2']))->withTyped("\u{1F44D}");
        self::assertSame("\u{1F44D}", $pending->typed, 'one thumbs-up costs 2 cells of the 5-cell word budget');

        $overshoot = $pending->withTyped('上海'); // +4 cells: 2 codepoints, 6 total > 5 — refused

        self::assertSame(
            $pending->typed,
            $overshoot->typed,
            'wide paste beyond the word budget is refused (cell law, not codepoint math)'
        );
        self::assertFalse($overshoot->isConfirmed());

        $exact = new DuplicatePendingAction('m1', 'ab', ['m2']);
        foreach (str_split('merge') as $rune) {
            $exact = $exact->withTyped($rune);
        }
        self::assertTrue(
            $exact->isConfirmed(),
            'typing the fixed word confirms — the cap never cuts below the target'
        );
    }

    // [phlix-console-admin-004] The gate word is a fixed app token; the CU-030
    // source scanner only recognises the inline single-quoted literal, so the
    // const (runtime value) and the literal (scanner-visible value) must not
    // drift apart — this pin reddens if either moves alone.
    public function testTheFixedWordConstAndPromptLiteralAgree(): void
    {
        self::assertSame('merge', DuplicatePendingAction::CONFIRM_WORD);
        self::assertStringContainsString(
            "Type 'merge' to confirm",
            (new DuplicatePendingAction('m1', 'Film A', ['m2']))->prompt()
        );
        self::assertMatchesRegularExpression(
            "/Type '[^'\\n]{0,24}' to confirm/u",
            (new DuplicatePendingAction('m1', '', ['m2']))->prompt(),
            'the empty-name prompt still quotes the fixed word'
        );
    }

    // [phlix-console-admin-004, High] The self-confirming bug: the word used
    // to BE the primary name, so an empty name armed a gate whose typed===name
    // held on an untouched buffer. The fixed word makes that shape inert —
    // this pin reddens the moment the gate starts trusting server data again.
    public function testAnEmptyPrimaryNameNeverArmsASelfConfirmingGate(): void
    {
        foreach (['', 'x', 'm', 'e', 'r'] as $char) {
            $pending = (new DuplicatePendingAction('m1', '', ['m2']))->withTyped($char);

            self::assertFalse(
                $pending->isConfirmed(),
                "first keypress '$char' on an empty-named group must not fire the destructive merge"
            );
        }

        $full = (new DuplicatePendingAction('m1', '', ['m2']))
            ->withTyped('m')->withTyped('e')->withTyped('r')->withTyped('g')->withTyped('e');
        self::assertTrue($full->isConfirmed(), 'the full fixed word fires even when the name is empty');
    }

    // [phlix-console-admin-050] Mistype recovery: backspace deletes one
    // pinned-encoding codepoint at a time, is a no-op on an empty buffer,
    // and re-opening the budget lets the corrected word land.
    public function testBackspaceEditsTheDuplicateConfirmBuffer(): void
    {
        $typo = (new DuplicatePendingAction('m1', 'Film', ['m2']))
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
        $full = (new DuplicatePendingAction('m1', 'Film', ['m2']))->withTyped('merge');
        self::assertSame('merge', $full->withTyped('花')->typed, 'wide rune past the 5-cell budget is refused');
        self::assertTrue($full->isConfirmed());

        $wide = (new DuplicatePendingAction('m1', 'Film', ['m2']))->withTyped('mer')->withTyped('花');
        self::assertSame('mer花', $wide->typed, '3 cells + 2 cells = 5 cells — the exact budget fits');
        self::assertFalse($wide->isConfirmed());
        self::assertSame('mer', $wide->withBackspace()->typed, 'one press removes the whole wide rune');
    }
}
