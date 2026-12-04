<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\CollectionsFailedMsg;
use Phlix\Console\Msg\CollectionsLoadedMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\CollectionPendingAction;
use Phlix\Console\Screen\CollectionsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Util\Ansi;

/**
 * Tests for CollectionsScreen.
 */
final class CollectionsScreenTest extends TestCase
{
    private function createScreenWithItems(array $items): CollectionsScreen
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $screen = new CollectionsScreen($api, 80, 24);

        // Inject loaded items via reflection
        $reflection = new \ReflectionClass($screen);
        $itemsProperty = $reflection->getProperty('items');
        $itemsProperty->setAccessible(true);
        $itemsProperty->setValue($screen, $items);

        $loadingProperty = $reflection->getProperty('loading');
        $loadingProperty->setAccessible(true);
        $loadingProperty->setValue($screen, false);

        return $screen;
    }

    public function testScreenConstructs(): void
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $screen = new CollectionsScreen($api, 80, 24);

        $this->assertInstanceOf(CollectionsScreen::class, $screen);
        $this->assertSame([], $screen->items());
        $this->assertSame(0, $screen->selectedIndex());
        $this->assertTrue($screen->isLoading());
        $this->assertNull($screen->error());
    }

    public function testScreenLoads(): void
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $screen = new CollectionsScreen($api, 80, 24);

        $items = [
            MediaItem::fromArray([
                'id' => 'c1',
                'name' => 'My Collection',
                'type' => 'collection',
            ]),
        ];

        $msg = new CollectionsLoadedMsg($items);
        [$nextScreen, $continuation] = $screen->update($msg);

        $this->assertFalse($nextScreen->isLoading());
        $this->assertNull($nextScreen->error());
        $this->assertCount(1, $nextScreen->items());
        $this->assertSame('My Collection', $nextScreen->items()[0]->name);
    }

    public function testScreenRendersRows(): void
    {
        $items = [
            MediaItem::fromArray([
                'id' => 'c1',
                'name' => 'Collection One',
                'type' => 'collection',
            ]),
            MediaItem::fromArray([
                'id' => 'c2',
                'name' => 'Collection Two',
                'type' => 'collection',
            ]),
        ];

        $screen = $this->createScreenWithItems($items);
        $view = $screen->view();

        $this->assertStringContainsString('Collection One', $view);
        $this->assertStringContainsString('Collection Two', $view);
        $this->assertStringContainsString('▶', $view); // selected row indicator
    }

    public function testScreenHandlesEmptyCollections(): void
    {
        $screen = $this->createScreenWithItems([]);
        $view = $screen->view();

        $this->assertStringContainsString('No collections yet', $view);
    }

    public function testScreenHandlesLoadFailed(): void
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $screen = new CollectionsScreen($api, 80, 24);

        // Force loading to false so we can see the error state
        $reflection = new \ReflectionClass($screen);
        $loadingProperty = $reflection->getProperty('loading');
        $loadingProperty->setAccessible(true);
        $loadingProperty->setValue($screen, false);

        $msg = new CollectionsFailedMsg('Could not load the collections.');
        [$nextScreen] = $screen->update($msg);

        $this->assertFalse($nextScreen->isLoading());
        $this->assertSame('Could not load the collections.', $nextScreen->error());
    }

    public function testScreenNavigation(): void
    {
        $items = [
            MediaItem::fromArray([
                'id' => 'c1',
                'name' => 'Collection One',
                'type' => 'collection',
            ]),
            MediaItem::fromArray([
                'id' => 'c2',
                'name' => 'Collection Two',
                'type' => 'collection',
            ]),
        ];

        $screen = $this->createScreenWithItems($items);

        // Press 'j' (vi-style down) to move selection
        $downKey = new KeyMsg(KeyType::Char, 'j');
        [$nextScreen] = $screen->update($downKey);

        $this->assertSame(1, $nextScreen->selectedIndex());

        // Press 'k' (vi-style up) to move back
        $upKey = new KeyMsg(KeyType::Char, 'k');
        [$nextNextScreen] = $nextScreen->update($upKey);

        $this->assertSame(0, $nextNextScreen->selectedIndex());
    }

    public function testScreenResize(): void
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $screen = new CollectionsScreen($api, 80, 24);

        $msg = new WindowSizeMsg(120, 40);
        // Verify resize message is handled without throwing
        [$nextScreen, $continuation] = $screen->update($msg);

        $this->assertInstanceOf(CollectionsScreen::class, $nextScreen);
        $this->assertNull($continuation);
    }

    public function testBreadcrumbLabel(): void
    {
        $screen = $this->createScreenWithItems([]);
        $this->assertSame('Collections', $screen->crumbLabel());
    }

    // [review console__writer CONSOLIDATED M19] the confirm sentence is
    // authored per action, never suffixed "-ing" onto the action word
    // ("deleteing"), and it echoes the typed prefix like the
    // PlaylistPendingAction sibling — the family's visible contract.

    public function testTheDeletePromptIsPerActionNotGerundSuffixed(): void
    {
        $collection = MediaItem::fromArray(['id' => 'c1', 'name' => 'Road Trip', 'type' => 'collection']);
        $pending = (new CollectionPendingAction('delete', $collection))->withTyped('del');

        $prompt = $pending->prompt();

        $this->assertStringContainsString("DELETE collection 'Road Trip'?", $prompt);
        $this->assertStringNotContainsString('deleteing', $prompt);
        $this->assertStringContainsString("Type 'delete' to confirm: del", $prompt, 'the typed echo is the sibling-honored family contract');
    }

    public function testTheDeletePromptFallsBackToTheIdForAnUnnamedCollection(): void
    {
        $collection = MediaItem::fromArray(['id' => 'c-42', 'name' => '', 'type' => 'collection']);
        $pending = new CollectionPendingAction('delete', $collection);

        $this->assertStringContainsString("DELETE collection 'c-42'?", $pending->prompt());
    }

    public function testLoadingViewBeforeData(): void
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $screen = new CollectionsScreen($api, 80, 24);

        $view = $screen->view();

        $this->assertStringContainsString('Loading', $view);
        $this->assertStringContainsString('Collections', $view);
    }

    // ---- [phlix-console-screens-011] full confirm-flow coverage ----------
    //
    // The pins above assert prompt prose; the pins below DRIVE the flow:
    // arm -> type the confirm word -> execute -> feed the reply back through
    // update(), asserting transport traffic and real model state at each
    // step, not just the sentence the gate renders.

    public function testDeletingACollectionReloadsTheListWithRemainingItems(): void
    {
        // [phlix-console-screens-005] a successful delete used to dispatch an
        // empty Loaded message - the whole list blanked. The delete now
        // re-issues the list command, so the server's remaining items stay on
        // screen (here: Favorites is gone, its neighbours are not).
        $transport = (new FakeTransport())
            ->json(200, ['message' => 'collection deleted'])
            ->json(200, ['collections' => [
                ['id' => 'c1', 'name' => 'Road Trip', 'library_id' => 'l1'],
                ['id' => 'c3', 'name' => 'Archive', 'library_id' => 'l1'],
            ]]);
        $screen = $this->loadedScreen($transport, [
            ['id' => 'c1', 'name' => 'Road Trip'],
            ['id' => 'c2', 'name' => 'Favorites'],
            ['id' => 'c3', 'name' => 'Archive'],
        ])->withSelectedIndex(1);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        $this->assertStringContainsString("DELETE collection 'Favorites'?", Ansi::strip($armed->view()));
        $this->assertSame(0, $transport->requestCount(), 'the arm key only prepares the gate - it touches nothing');

        [$typing] = $armed->update(new KeyMsg(KeyType::Char, 'd'));
        [$typing] = $typing->update(new KeyMsg(KeyType::Char, 'e'));
        [$typing] = $typing->update(new KeyMsg(KeyType::Char, 'l'));
        [$typing] = $typing->update(new KeyMsg(KeyType::Char, 'e'));
        [$typing] = $typing->update(new KeyMsg(KeyType::Char, 't'));
        $this->assertStringContainsString("confirm: delet", Ansi::strip($typing->view()), 'the typed echo rides on the prompt line (tail-anchored: the frame wraps long lines)');
        $this->assertSame(0, $transport->requestCount(), 'an incomplete word never reaches the wire');

        [$inFlight, $cmd] = $typing->update(new KeyMsg(KeyType::Char, 'e'));
        $this->assertTrue($inFlight->isLoading(), 'the screen enters its loading state while the delete runs');
        $this->assertStringNotContainsString('DELETE collection', Ansi::strip($inFlight->view()), 'the gate closes on execute - no second run of the same delete');

        $command = $cmd();
        $this->assertInstanceOf(AsyncCmd::class, $command, 'the delete continuation must be a legal command message (dispatch under strict_types, S-admin-01 class)');
        $msg = $this->await($command->promise);
        $this->assertInstanceOf(CollectionsLoadedMsg::class, $msg, 'a successful delete resolves to the RELOADed list, not an empty one');

        [$final] = $inFlight->update($msg);
        $names = array_map(static fn (MediaItem $item): string => $item->name, $final->items());
        $this->assertSame(['Road Trip', 'Archive'], $names, 'the deleted collection disappears - its neighbours do not');
        $this->assertFalse($final->isLoading());
        $view = Ansi::strip($final->view());
        $this->assertStringContainsString('Road Trip', $view);
        $this->assertStringContainsString('Archive', $view);
        $this->assertStringNotContainsString('No collections yet', $view);

        $this->assertSame(2, $transport->requestCount(), 'exactly DELETE then the follow-up GET');
        $this->assertSame('DELETE', $transport->requestAt(0)['method']);
        $this->assertStringContainsString('/api/v1/collections/c2', $transport->requestAt(0)['url']);
        $this->assertSame('GET', $transport->requestAt(1)['method']);
        $this->assertStringContainsString('/api/v1/collections', $transport->requestAt(1)['url']);
    }

    public function testEscapeCancelsTheArmedDeleteAndAnnouncesItWithoutTouchingTheWire(): void
    {
        $transport = new FakeTransport();
        $screen = $this->loadedScreen($transport, [['id' => 'c1', 'name' => 'Road Trip']]);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        $this->assertStringContainsString('DELETE collection', Ansi::strip($armed->view()));

        [$cancelled, $cmd] = $armed->update(new KeyMsg(KeyType::Escape));
        $this->assertStringNotContainsString('DELETE collection', Ansi::strip($cancelled->view()), 'the gate is disarmed');

        $toast = $cmd();
        $this->assertInstanceOf(ShowToastMsg::class, $toast);
        $this->assertSame('Delete cancelled.', $toast->message);
        $this->assertSame(0, $transport->requestCount(), 'cancel is local - nothing reaches the server');
    }

    public function testAWrongWordKeepsTheGateArmedForeverWithoutTouchingTheWire(): void
    {
        $transport = new FakeTransport();
        $screen = $this->loadedScreen($transport, [['id' => 'c1', 'name' => 'Road Trip']]);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        foreach (['d', 'e', 'l', 'e', 't', 't'] as $rune) {
            [$armed] = $armed->update(new KeyMsg(KeyType::Char, $rune));
        }
        // the seventh rune is refused by the length cap - the frozen prefix stays
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'x'));

        $this->assertStringContainsString("confirm: delett", Ansi::strip($armed->view()), 'frozen six-char prefix echoed (tail-anchored: the frame wraps long lines)');
        $this->assertFalse($armed->isLoading(), 'confirm typing does not put the screen into its loading state');
        $this->assertSame(0, $transport->requestCount(), 'the wrong word must never execute the delete');
    }

    public function testModifierChordsCannotFeedTheConfirmWord(): void
    {
        $transport = new FakeTransport();
        $screen = $this->loadedScreen($transport, [['id' => 'c1', 'name' => 'Road Trip']]);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        foreach (str_split('delete') as $rune) {
            [$armed] = $armed->update(new KeyMsg(KeyType::Char, $rune, ctrl: true));
        }

        $this->assertStringContainsString('DELETE collection', Ansi::strip($armed->view()), 'ctrl-chords carry commands, not text - the gate stays armed');
        $this->assertSame(0, $transport->requestCount(), 'no ctrl-spliced word reaches the wire');
    }

    public function testAServerRejectedDeleteSurfacesTheServerSentenceNotABlankList(): void
    {
        $transport = (new FakeTransport())->fail(new ApiError('Collection not empty', 409));
        $screen = $this->loadedScreen($transport, [
            ['id' => 'c1', 'name' => 'Road Trip'],
            ['id' => 'c2', 'name' => 'Favorites'],
        ])->withSelectedIndex(1);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'd'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'e'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'l'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'e'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 't'));
        [$inFlight, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'e'));

        $command = $cmd();
        $this->assertInstanceOf(AsyncCmd::class, $command);
        $msg = $this->await($command->promise);
        $this->assertInstanceOf(CollectionsFailedMsg::class, $msg);

        [$final] = $inFlight->update($msg);
        $this->assertSame('Could not delete the collection: Collection not empty', $final->error(), 'the server sentence survives composition into the failure line');
        $this->assertFalse($final->isLoading());
        $this->assertSame(1, $transport->requestCount(), 'a failed delete must not chain the reload GET');
    }

    public function testAFailedReloadAfterASuccessfulDeleteIsHonestAboutWhichLegFailed(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['message' => 'collection deleted'])
            ->fail(new ApiError('boom', 500));
        $screen = $this->loadedScreen($transport, [
            ['id' => 'c1', 'name' => 'Road Trip'],
            ['id' => 'c2', 'name' => 'Favorites'],
        ])->withSelectedIndex(1);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'd'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'e'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'l'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'e'));
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 't'));
        [$inFlight, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'e'));

        $command = $cmd();
        $this->assertInstanceOf(AsyncCmd::class, $command);
        $msg = $this->await($command->promise);
        $this->assertInstanceOf(CollectionsFailedMsg::class, $msg);

        [$final] = $inFlight->update($msg);
        $this->assertSame('Could not load the collections.', $final->error(), 'the delete succeeded - the sentence is about the reload leg, never a false "Delete failed"');
        $this->assertSame(2, $transport->requestCount());
    }

    // ---- flow harness ----------------------------------------------------

    /**
     * Seed a loaded screen exactly the way the running program does: dispatch
     * the very message init() resolves to, instead of reflection injection.
     *
     * @param list<array{id:string,name:string}> $rows
     */
    private function loadedScreen(FakeTransport $transport, array $rows): CollectionsScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('t', 'r'));
        $screen = new CollectionsScreen($api, 80, 24);

        $items = array_map(
            static fn (array $row): MediaItem => MediaItem::fromArray([
                'id' => $row['id'],
                'name' => $row['name'],
                'type' => 'collection',
            ]),
            $rows,
        );
        $this->assertNotEmpty($items, 'the harness only ever seeds a non-empty list');

        [$screen] = $screen->update(new CollectionsLoadedMsg($items));

        return $screen;
    }

    private function await(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        $state = ['done' => false, 'value' => null];
        $timer = null;
        $settle = static function () use (&$timer): void {
            if ($timer !== null) {
                Loop::cancelTimer($timer);
                $timer = null;
            }
            Loop::stop();
        };
        $promise->then(
            static function ($v) use (&$state, $settle): void {
                $state['value'] = $v;
                $state['done'] = true;
                $settle();
            },
            static function (\Throwable $e) use (&$state, $settle): void {
                $state['done'] = true;
                $settle();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            if ($timer !== null) {
                Loop::cancelTimer($timer);
            }
        }

        $this->assertTrue($state['done'], 'the promise settled within the timeout');

        return $state['value'];
    }
}
