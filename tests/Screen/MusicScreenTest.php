<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Album;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\MusicFailedMsg;
use Phlix\Console\Msg\MusicRangeLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenAlbumMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\MusicScreen;
use Phlix\Console\Store\MusicRange;
use Phlix\Console\Store\MusicStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;

final class MusicScreenTest extends TestCase
{
    private function screenWith(FakeTransport $transport): MusicScreen
    {
        $api = new ApiClient('https://srv', $transport);

        return new MusicScreen(new MusicStore($api), cols: 120, rows: 40);
    }

    /** The `{ "albums": [ … ] }` envelope with two albums. */
    private function albumsResponse(): array
    {
        return ['albums' => [
            [
                'name' => 'Abbey Road',
                'artist' => 'The Beatles',
                'year' => 1969,
                'track_count' => 17,
                'tracks' => [],
            ],
            [
                'name' => 'Kind of Blue',
                'artist' => null,
                'year' => null,
                'track_count' => 5,
                'tracks' => [],
            ],
        ]];
    }

    /** Load albums into the screen (init → MusicRangeLoadedMsg → update). */
    private function loaded(): MusicScreen
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->albumsResponse()));
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(MusicRangeLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    public function testInitFetchesAlbumsFromTheMusicEndpoint(): void
    {
        $transport = (new FakeTransport())->json(200, $this->albumsResponse());
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(MusicRangeLoadedMsg::class, $msg);
        self::assertCount(2, $msg->range->albums);
        self::assertSame('Abbey Road', $msg->range->albums[0]->name);
        self::assertStringContainsString('/api/v1/music/albums', $transport->requestAt(0)['url']);
    }

    public function testLoadedRendersTheAlbumTable(): void
    {
        $loaded = $this->loaded();

        self::assertTrue($loaded->isLoaded());
        self::assertSame('Abbey Road', $loaded->selectedAlbum()?->name);

        $view = $loaded->view();
        self::assertStringContainsString('Album', $view);
        self::assertStringContainsString('Artist', $view);
        self::assertStringContainsString('Year', $view);
        self::assertStringContainsString('Tracks', $view);
        self::assertStringContainsString('Abbey Road', $view);
        self::assertStringContainsString('The Beatles', $view);
        self::assertStringContainsString('1969', $view, 'the year renders');
        self::assertStringContainsString('17', $view, 'the track count renders');
        self::assertStringContainsString('Kind of Blue', $view);
    }

    public function testNullArtistAndYearRenderAsDashes(): void
    {
        // The second album has a null artist and year → shown as an em dash.
        $view = $this->loaded()->view();

        self::assertStringContainsString('—', $view, 'missing artist/year is shown as a dash');
    }

    public function testTheSelectedAlbumRowRendersReverseVideo(): void
    {
        // Selection is real ANSI reverse-video (sugar-table), not a plain cursor.
        // The first album is selected, so its row — and only its row — is reversed.
        $loaded = $this->loaded();

        self::assertTrue(self::hasReverse($this->lineContaining($loaded->view(), 'Abbey Road')), 'the selected album row is reversed');
        self::assertFalse(self::hasReverse($this->lineContaining($loaded->view(), 'Kind of Blue')), 'the unselected row is not reversed');

        // Move down: the highlight follows the selection to the second album.
        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        self::assertTrue(self::hasReverse($this->lineContaining($down->view(), 'Kind of Blue')));
        self::assertFalse(self::hasReverse($this->lineContaining($down->view(), 'Abbey Road')));
    }

    /** True if a rendered line carries the SGR reverse attribute (7), however encoded. */
    private static function hasReverse(string $line): bool
    {
        return preg_match('/\e\[(?:[0-9;]*;)?7(?:;[0-9;]*)?m/', $line) === 1;
    }

    private function lineContaining(string $view, string $needle): string
    {
        foreach (explode("\n", $view) as $line) {
            if (str_contains($line, $needle)) {
                return $line;
            }
        }
        self::fail("no line contains [{$needle}]");
    }

    public function testLoadingViewBeforeAlbumsArrive(): void
    {
        $screen = $this->screenWith((new FakeTransport())->pending());

        $view = $screen->view();
        self::assertFalse($screen->isLoaded());
        self::assertStringContainsString('Loading music', $view);
        self::assertStringContainsString('Music', $view, 'the title fills the header during load');
    }

    public function testEmptyLibraryShowsTheEmptyState(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, ['albums' => []]));
        $msg = $this->runCmd($screen->init());

        [$loaded] = $screen->update($msg);

        self::assertTrue($loaded->isLoaded());
        self::assertNull($loaded->selectedAlbum());
        self::assertStringContainsString('No albums', $loaded->view());
    }

    public function testFetchFailureShowsAnError(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('boom'));
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(MusicFailedMsg::class, $msg);

        [$failed] = $screen->update($msg);
        self::assertStringContainsString("Could not load more albums.", $failed->view());
        self::assertStringContainsString("Could not load more albums.", (string) $failed->error());
    }

    // ---- load-more failure model [review console__screens-020] ----------

    /**
     * Two albums against a huge total, step the cursor out of the loaded
     * window (arming a page fetch over a pending transport), then fail that
     * page: returns [failed-window, partial-state].
     *
     * @return array{array{0:int,1:int}, MusicScreen}
     */
    private function partialMusicState(): array
    {
        $album = new Album('Abbey Road', 'The Beatles', 1969, 17, []);
        $screen = $this->screenWith((new FakeTransport())->pending());

        [$loaded] = $screen->update(new MusicRangeLoadedMsg(new MusicRange([0 => $album, 1 => $album], 5000), 0));
        [$stepped] = $loaded->update(new KeyMsg(KeyType::Down));
        [$armed, $fetchCmd] = $stepped->update(new KeyMsg(KeyType::Down)); // cursor 2 sits outside [0, 1]
        self::assertNotNull($fetchCmd, 'scrolling past the loaded window arms a page fetch');
        $failedWindow = $armed->requestedRange();

        [$partial] = $armed->update(new MusicFailedMsg('Could not load more albums.'));

        return [$failedWindow, $partial];
    }

    public function testScrollFailureKeepsTheTableAndDisclosesTheHole(): void
    {
        [$failedWindow, $partial] = $this->partialMusicState();

        self::assertNull($partial->error(), 'a load-more failure never becomes the whole-frame error');
        self::assertTrue($partial->isLoaded());

        $view = $partial->view();
        self::assertStringContainsString('Abbey Road', $view, 'the loaded table is kept');
        self::assertStringNotContainsString('r  retry      Esc  back', $view, 'the whole-frame error hint never shows here');
        self::assertStringContainsString('Could not load more albums.', $view);
        self::assertStringContainsString('press r to retry', $view, 'the disclosure rides the hint line');

        self::assertSame('Could not load more albums.', $partial->partialError());
        self::assertSame($failedWindow, $partial->retryWindow(), 'the failed window is queued for r');
        self::assertSame([0, 1], $partial->requestedRange(), 'the dedup window rewinds over the hole');
    }

    public function testBareRRefetchesTheFailedWindowAndClearsTheDisclosure(): void
    {
        [$failedWindow, $partial] = $this->partialMusicState();

        [$retried, $cmd] = $partial->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNotNull($cmd, "'r' re-issues exactly the failed window");
        self::assertNull($retried->partialError(), 'the disclosure clears at dispatch');
        self::assertNull($retried->retryWindow());
        self::assertSame($failedWindow, $retried->requestedRange());
    }

    public function testWholeFrameErrorRetryReissuesFirstWindow(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('boom'));
        [$errored] = $this->screenWith($transport)->update(new MusicFailedMsg('Could not load more albums.'));

        [$retried, $cmd] = $errored->update(new KeyMsg(KeyType::Char, 'R'));

        self::assertNotNull($cmd, 'the whole-frame retry re-runs the first window');
        self::assertNull($retried->error());
        self::assertTrue($retried->isLoading());
    }

    public function testRetryArmsIgnoreModifierChords(): void
    {
        [, $partial] = $this->partialMusicState();
        [$errored] = $this->screenWith(new FakeTransport())->update(new MusicFailedMsg('boom'));

        foreach ([['ctrl', ['ctrl' => true]], ['alt', ['alt' => true]]] as [$name, $flags]) {
            [$kept, $cmd] = $partial->update(new KeyMsg(KeyType::Char, 'r', ...$flags));
            self::assertNull($cmd, "{$name}-r must not fire the hole retry");
            self::assertSame($partial, $kept);

            [$still, $cmd] = $errored->update(new KeyMsg(KeyType::Char, 'r', ...$flags));
            self::assertNull($cmd, "{$name}-r must not fire the whole-frame retry");
            self::assertSame($errored, $still);
        }
    }

    public function testHealthyTableIgnoresBareR(): void
    {
        $album = new Album('Abbey Road', 'The Beatles', 1969, 17, []);
        [$loaded] = $this->screenWith(new FakeTransport())
            ->update(new MusicRangeLoadedMsg(new MusicRange([0 => $album], 1), 0));

        [, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($cmd, "'r' is inert while no failure is on screen");
    }

    public function testAuthErrorBecomesSessionExpired(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'unauthorized']);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    public function testDownAndUpMoveTheSelectionAndClamp(): void
    {
        $loaded = $this->loaded();
        self::assertSame(0, $loaded->selectedIndex());

        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->selectedIndex());
        self::assertSame('Kind of Blue', $down->selectedAlbum()?->name);

        // Down again clamps at the last album (only two).
        [$clamped, $cmd] = $down->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $clamped->selectedIndex());
        self::assertSame($down, $clamped, 'a clamped move is a no-op');
        self::assertNull($cmd);

        // Up at the top clamps at 0.
        [$up] = $down->update(new KeyMsg(KeyType::Up));
        self::assertSame(0, $up->selectedIndex());
        [$topClamped] = $up->update(new KeyMsg(KeyType::Up));
        self::assertSame($up, $topClamped, 'up at the top is a no-op');
    }

    public function testEnterOpensTheSelectedAlbum(): void
    {
        $loaded = $this->loaded();
        [$down] = $loaded->update(new KeyMsg(KeyType::Down));

        [$same, $cmd] = $down->update(new KeyMsg(KeyType::Enter));

        $msg = $cmd?->__invoke();
        self::assertInstanceOf(OpenAlbumMsg::class, $msg);
        self::assertSame('Kind of Blue', $msg->album->name);
        self::assertSame($down, $same, 'opening does not mutate the screen');
    }

    public function testEnterOnAnEmptyLibraryIsANoOp(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, ['albums' => []]));
        [$loaded] = $screen->update($this->runCmd($screen->init()));

        [, $cmd] = $loaded->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd, 'nothing to open');
    }

    public function testArrowsOnAnEmptyLibraryAreNoOps(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, ['albums' => []]));
        [$loaded] = $screen->update($this->runCmd($screen->init()));

        [$down, $downCmd] = $loaded->update(new KeyMsg(KeyType::Down));
        [$up, $upCmd] = $loaded->update(new KeyMsg(KeyType::Up));

        self::assertSame($loaded, $down);
        self::assertSame($loaded, $up);
        self::assertNull($downCmd);
        self::assertNull($upCmd);
    }

    public function testEscapeAndQNavigateBack(): void
    {
        $loaded = $this->loaded();

        [, $escCmd] = $loaded->update(new KeyMsg(KeyType::Escape));
        [, $qCmd] = $loaded->update(new KeyMsg(KeyType::Char, 'q'));

        self::assertInstanceOf(NavigateBackMsg::class, $escCmd?->__invoke());
        self::assertInstanceOf(NavigateBackMsg::class, $qCmd?->__invoke());
    }

    public function testUnhandledKeyAndMessageAreNoOps(): void
    {
        $loaded = $this->loaded();

        [$afterKey, $keyCmd] = $loaded->update(new KeyMsg(KeyType::Char, 'z'));
        self::assertSame($loaded, $afterKey);
        self::assertNull($keyCmd);

        [$afterMsg, $msgCmd] = $loaded->update(new SessionExpiredMsg('ignored here'));
        self::assertSame($loaded, $afterMsg);
        self::assertNull($msgCmd);
    }

    public function testResizeStillRenders(): void
    {
        // A small window must still re-flow and render without error.
        [$small] = $this->loaded()->update(new WindowSizeMsg(60, 20));
        self::assertIsString($small->view());

        // At a comfortable size the album rows are visible after the re-flow.
        [$big] = $this->loaded()->update(new WindowSizeMsg(100, 40));
        self::assertStringContainsString('Abbey Road', $big->view());
    }

    public function testSelectionClampsWhenAReloadReturnsFewerAlbums(): void
    {
        // Select the second album, then a fresh (smaller) result lands.
        $loaded = $this->loaded();
        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->selectedIndex());

        [$reloaded] = $down->update(new MusicRangeLoadedMsg(new MusicRange([0 => $loaded->selectedAlbum()], 1), 0));

        self::assertSame(0, $reloaded->selectedIndex(), 'the cursor is clamped into the smaller list');
    }

    public function testLoadedWindowBoundsUnionAcrossArrivals(): void
    {
        // The per-arrival bounds merge incrementally [screens-061]: a distant
        // window landing later extends the tracked window, it never replaces
        // it. Walking between the two pages stays inside the union, so no
        // refetch is armed. A "last arrival wins" bound would arm one at 0 -> 1.
        $album = new Album('Abbey Road', 'The Beatles', 1969, 17, []);
        $screen = $this->screenWith((new FakeTransport())->pending());

        [$near] = $screen->update(new MusicRangeLoadedMsg(new MusicRange([0 => $album, 1 => $album], 5000), 0));
        [$wide] = $near->update(new MusicRangeLoadedMsg(new MusicRange([100 => $album, 101 => $album], 5000), 0));

        [$step1, $cmd1] = $wide->update(new KeyMsg(KeyType::Down));
        self::assertNull($cmd1, '0 -> 1 stays inside the merged window [0, 101]');

        [$step2, $cmd2] = $step1->update(new KeyMsg(KeyType::Down));
        self::assertNull($cmd2, 'the gap between the windows is covered by the union bounds');
        self::assertSame(2, $step2->selectedIndex());
    }

    public function testFirstArrivalBoundsComeFromThePageNotFromTheSentinel(): void
    {
        // The tracked bounds start as a [0, 0] sentinel and are initialised
        // from the first arrival — a first page that does not include index 0
        // must not leave 0 treated as loaded (a plain min-merge over the
        // sentinel would arm no fetch here; the exact bounds arm one).
        $album = new Album('Kind of Blue', null, null, 5, []);
        $screen = $this->screenWith((new FakeTransport())->pending());

        [$distant] = $screen->update(new MusicRangeLoadedMsg(new MusicRange([100 => $album, 101 => $album], 5000), 0));

        [, $cmd] = $distant->update(new KeyMsg(KeyType::Down));
        self::assertNotNull($cmd, '1 sits below the loaded window [100, 101]: a fetch is armed');
    }

    public function testBreadcrumbLabelAndWithCrumbs(): void
    {
        $loaded = $this->loaded();
        self::assertSame('Music', $loaded->crumbLabel());

        $withCrumbs = $loaded->withCrumbs(['Home', 'Music']);
        self::assertStringContainsString('Home', $withCrumbs->view());
        self::assertStringContainsString('›', $withCrumbs->view());
    }

    public function testAlbumsAccessorReturnsTheLoadedAlbums(): void
    {
        $loaded = $this->loaded();

        $albums = $loaded->albumsByIndex();
        self::assertCount(2, $albums);
        self::assertSame('Abbey Road', $albums[0]->name);
        self::assertSame('Kind of Blue', $albums[1]->name);
    }

    // ---- harness (mirrors DetailScreenTest) ---------------------------

    private function runCmd(?\Closure $cmd): ?Msg
    {
        if ($cmd === null) {
            return null;
        }

        $result = $cmd();
        if ($result instanceof BatchMsg) {
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    return $msg;
                }
            }

            return null;
        }
        if ($result instanceof AsyncCmd) {
            $msg = $this->await($result->promise);

            return $msg instanceof Msg ? $msg : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    private function await(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $timer = null;
        $settle = static function () use (&$timer): void {
            if ($timer !== null) {
                Loop::cancelTimer($timer);
                $timer = null;
            }
            Loop::stop();
        };
        $promise->then(
            function ($v) use (&$state, $settle): void {
                $state['value'] = $v;
                $state['done'] = true;
                $settle();
            },
            function ($e) use (&$state, $settle): void {
                $state['error'] = $e;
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

        if (!$state['done']) {
            throw new \RuntimeException('cmd did not settle in time');
        }
        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }

    /**
     * [S-screens-23c] The display prose resolves through the active locale
     * catalog: title, both hint rails, loading/empty sentences, column
     * headers and the load-more disclosure come from resources/lang, not
     * from raw literals (the notContains pairs give each leg mutation teeth).
     */
    public function testTheMusicProseResolvesThroughTheActiveLocale(): void
    {
        \SugarCraft\Core\I18n\T::setLocale('de');

        $loading = '';
        $failed = '';
        $empty = '';
        $table = '';
        $partial = '';

        try {
            // view() resolves the catalog at call time — render inside the locale window.
            $loading = $this->screenWith(new FakeTransport())->view();

            $failScreen = $this->screenWith((new FakeTransport())->fail(new \RuntimeException('boom')));
            [$failedScreen] = $failScreen->update($this->runCmd($failScreen->init()));
            $failed = $failedScreen->view();

            $emptyScreen = $this->screenWith((new FakeTransport())->json(200, ['albums' => []]));
            [$emptyLoaded] = $emptyScreen->update($this->runCmd($emptyScreen->init()));
            $empty = $emptyLoaded->view();

            $table = $this->loaded()->view();

            $album = new Album('Abbey Road', 'The Beatles', 1969, 17, []);
            $armed = $this->screenWith((new FakeTransport())->pending());
            [$armed] = $armed->update(new MusicRangeLoadedMsg(new MusicRange([0 => $album], 5000), 0));
            [$armed] = $armed->update(new KeyMsg(KeyType::Down)); // cursor 1 sits outside [0, 0]
            [$partialScreen] = $armed->update(new MusicFailedMsg(Lang::t('errors.load_failed_albums')));
            $partial = $partialScreen->view();
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertStringContainsString('Musik wird geladen…', $loading, 'the loading notice is a catalog string');
        self::assertStringNotContainsString('Loading music', $loading);
        self::assertStringContainsString('Musik', $loading, 'the frame title comes from the catalog');

        self::assertStringContainsString('Weitere Alben konnten nicht geladen werden.', $failed, 'the producer resolves the failure reason in the active locale');
        self::assertStringNotContainsString('Could not load more albums.', $failed);
        self::assertStringContainsString('r  erneut      q/Esc  zurück', $failed, 'the failed-state hint rail is a catalog string');
        self::assertStringNotContainsString('r  retry', $failed);

        self::assertStringContainsString('Keine Alben in dieser Bibliothek.', $empty);
        self::assertStringNotContainsString('No albums in this library.', $empty);

        self::assertStringContainsString('↑↓  auswählen      ⏎  öffnen      q/Esc  zurück', $table, 'the hint rail translates select/open/back');
        self::assertStringContainsString('Künstler', $table);
        self::assertStringContainsString('Jahr', $table);
        self::assertStringContainsString('Titel', $table, "the Tracks header is German's spelling-identical catalogue word");
        self::assertStringNotContainsString('Artist', $table);
        self::assertStringNotContainsString('Tracks', $table);

        self::assertStringContainsString(' — drücke r für erneuten Versuch', $partial, 'the retry disclosure rides the translated suffix');
        self::assertStringNotContainsString('press r to retry', $partial);
    }
}
