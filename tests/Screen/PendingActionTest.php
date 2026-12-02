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
use Phlix\Console\Screen\PluginUpdatePendingAction;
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

    public function testPluginUpdateTypedConfirmBudgetIsDisplayCellsNotCodepoints(): void
    {
        $pending = (new PluginUpdatePendingAction(2))->withTyped('updat');
        $thumb = $pending->withTyped('e');
        self::assertSame('update', $thumb->typed);
        self::assertTrue($thumb->isConfirmed());

        $overshoot = (new PluginUpdatePendingAction(2))->withTyped('updat')->withTyped("\u{1F44D}");

        self::assertSame(
            'updat',
            $overshoot->typed,
            "'updat'+thumbs-up: 6 codepoints (old cap passed) but 7 cells — refused"
        );
    }

    public function testDuplicateTypedConfirmCapIsThePrimaryNameCellWidth(): void
    {
        $library = Library::fromArray(['id' => 'l1', 'name' => 'Films']);
        $pending = (new DuplicatePendingAction($library, 'm1', 'ab', ['m2']))->withTyped("\u{1F44D}");
        self::assertSame("\u{1F44D}", $pending->typed, 'one thumbs-up costs exactly the name budget (2 cells)');

        $overshoot = $pending->withTyped("\u{1F44D}");

        self::assertSame(
            $pending->typed,
            $overshoot->typed,
            'second thumbs-up: 2 codepoints (old cap passed) but 4 cells > 2 — refused'
        );
        self::assertFalse($overshoot->isConfirmed());

        $exact = (new DuplicatePendingAction($library, 'm1', 'ab', ['m2']))->withTyped('a')->withTyped('b');
        self::assertTrue(
            $exact->isConfirmed(),
            'typing the honest name still confirms — the cap never cuts below the target'
        );
    }
}
