<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Screen\CollectionPendingAction;
use Phlix\Console\Screen\PendingAction;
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
}
