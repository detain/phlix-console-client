<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Msg\FavoritesLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Screen\FavoritesScreen;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * [review console screens-065] Screen-level behavior pins for the movement
 * and open arms of FavoritesScreen::handleKey() (:129-169) — the keys that
 * drive the ▶ cursor and turn a selection into an OpenDetailMsg had no
 * FavoritesScreenTest at all; only generic skeleton/retry/cursor coverage
 * existed elsewhere. The law pinned here: arrows mirror vim keys, the cursor
 * clamps at both ends (never wraps, never moves off-list), Enter carries the
 * CURRENTLY selected row (the SharedWithMe bug class: every Enter answering
 * row 0 no matter where you looked), Enter on an empty list is inert, and
 * back keys route on the message, not a rune accident.
 */
final class FavoritesScreenTest extends TestCase
{
    /** @return list<MediaItem> */
    private function items(): array
    {
        return [
            MediaItem::fromArray(['id' => 'fav-1', 'name' => 'Alien', 'type' => 'movie']),
            MediaItem::fromArray(['id' => 'fav-2', 'name' => 'Blade', 'type' => 'movie']),
            MediaItem::fromArray(['id' => 'fav-3', 'name' => 'Dune', 'type' => 'movie']),
        ];
    }

    private function screen(): FavoritesScreen
    {
        return new FavoritesScreen(new FavoritesStore(new ApiClient('https://srv', new FakeTransport())), 80, 24);
    }

    /** A loaded screen: the payload msg lands on a fresh model like App does. */
    private function loaded(): FavoritesScreen
    {
        [$screen] = $this->screen()->update(new FavoritesLoadedMsg($this->items()));
        self::assertInstanceOf(FavoritesScreen::class, $screen);
        self::assertFalse($screen->isLoading());

        return $screen;
    }

    public function testDownAndUpMoveTheCursorWithoutWrapping(): void
    {
        $screen = $this->loaded();
        self::assertSame(0, $screen->selectedIndex());

        [$down] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertInstanceOf(FavoritesScreen::class, $down);
        self::assertSame(1, $down->selectedIndex(), 'Down moves the cursor');

        [$down2] = $down->update(new KeyMsg(KeyType::Down));
        self::assertSame(2, $down2->selectedIndex());

        [$up] = $down2->update(new KeyMsg(KeyType::Up));
        self::assertSame(1, $up->selectedIndex(), 'Up moves it back');

        [$bottom] = $down2->update(new KeyMsg(KeyType::Down));
        self::assertSame($down2, $bottom, 'the last row is the bottom: Down clamps, never wraps');
        self::assertNull($down2->update(new KeyMsg(KeyType::Down))[1]);

        [$top] = $screen->update(new KeyMsg(KeyType::Up));
        self::assertSame($screen, $top, 'row 0 is the top: Up clamps');
    }

    public function testVimKeysMirrorTheArrows(): void
    {
        $screen = $this->loaded();

        [$viaJ] = $screen->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame(1, $viaJ->selectedIndex(), 'j mirrors Down');

        [$viaK] = $viaJ->update(new KeyMsg(KeyType::Char, 'k'));
        self::assertSame(0, $viaK->selectedIndex(), 'k mirrors Up');

        [$bottom] = $screen->withSelectedIndex(2)->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame(2, $bottom->selectedIndex(), 'j clamps at the last row too');
    }

    public function testEnterOpensTheCurrentlySelectedRow(): void
    {
        $screen = $this->loaded();

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($cmd);
        $msg = $cmd();
        self::assertInstanceOf(OpenDetailMsg::class, $msg);
        self::assertSame('fav-1', $msg->mediaId, 'Enter on row 0 opens row 0');
        self::assertSame('Alien', $msg->name, 'the name rides along so the detail header reads during load');

        [$down] = $screen->update(new KeyMsg(KeyType::Down));
        [, $cmd2] = $down->update(new KeyMsg(KeyType::Enter));
        $msg2 = $cmd2();
        self::assertInstanceOf(OpenDetailMsg::class, $msg2);
        self::assertSame('fav-2', $msg2->mediaId, 'Enter carries the CURRENT cursor, not row 0');
        self::assertSame('Blade', $msg2->name);

        [, $cmd3] = $screen->withSelectedIndex(2)->update(new KeyMsg(KeyType::Enter));
        $msg3 = $cmd3();
        self::assertInstanceOf(OpenDetailMsg::class, $msg3);
        self::assertSame('fav-3', $msg3->mediaId, 'the last row opens the last item');
        self::assertSame('Dune', $msg3->name);
    }

    public function testEnterOnAnEmptyListIsInert(): void
    {
        [$empty] = $this->screen()->update(new FavoritesLoadedMsg([]));
        self::assertInstanceOf(FavoritesScreen::class, $empty);

        [$next, $cmd] = $empty->update(new KeyMsg(KeyType::Enter));
        self::assertSame($empty, $next, 'no items, no navigation intent');
        self::assertNull($cmd, 'Enter on the empty state never fabricates an OpenDetailMsg');
    }

    public function testBackKeysNavigateBackOnTypeNotRuneAccident(): void
    {
        $screen = $this->loaded();

        [, $esc] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertNotNull($esc);
        self::assertInstanceOf(NavigateBackMsg::class, $esc());

        [, $q] = $screen->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertInstanceOf(NavigateBackMsg::class, $q());

        [, $shiftQ] = $screen->update(new KeyMsg(KeyType::Char, 'Q'));
        self::assertInstanceOf(NavigateBackMsg::class, $shiftQ());
    }

    public function testCursorLineFollowsTheSelectionInView(): void
    {
        $screen = $this->loaded();
        self::assertStringContainsString('▶ Alien', $screen->view(), 'the cursor renders on row 0');

        [$down] = $screen->update(new KeyMsg(KeyType::Down));
        $view = $down->view();
        self::assertStringContainsString('▶ Blade', $view, 'the ▶ marks the selected row after moving');
        self::assertStringNotContainsString('▶ Alien', $view, 'and only that row');
    }
}
