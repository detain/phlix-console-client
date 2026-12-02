<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\FacetsLoadedMsg;
use Phlix\Console\Msg\MediaRangeLoadedMsg;
use Phlix\Console\Screen\LibraryScreen;
use Phlix\Console\Store\FacetsStore;
use Phlix\Console\Store\MediaRange;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\FilterBar;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\Image\Mosaic;

/**
 * [phlix-console-shell-013 r2] FilterBar::render() windows the genre chip
 * strip to the width it is GIVEN — but a window the caller never passes is
 * inert in production: LibraryScreen rendered with no argument, so the strip
 * drew unbounded and Chrome's silent panel clip cut the tail — the cursor
 * chip walked out of sight exactly like the original finding described.
 *
 * The call site now passes cols - 2: the filter line is composed into
 * Chrome::frame's content panel, whose body is cols - 4 wide, and render()
 * keeps its drawn line ≤ given cols - 2 (the [013] margin law) — so passing
 * cols - 2 is the widest argument whose line still lands inside the panel.
 *
 * These pins drive the REAL screen (no direct FilterBar construction): a
 * loaded 80-col library, facets injected, Tab to the GENRE control, Right to
 * the last chip — and demand the cursor chip be VISIBLE. An unbounded strip
 * clipped by the panel cannot satisfy this: only a cursor-following window
 * draws the tail chips inside the body budget.
 */
final class FilterBarWiringTest extends TestCase
{
    /** @return list<string> */
    private static function genres(int $count): array
    {
        return array_map(static fn (int $i): string => "g$i", range(1, $count));
    }

    /** @return array<int, MediaItem> */
    private static function items(int $count): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[$i] = MediaItem::fromArray(['id' => (string) $i, 'name' => 'Item ' . $i, 'type' => 'movie']);
        }

        return $items;
    }

    private static function screen(): LibraryScreen
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $screen = new LibraryScreen(
            'lib-a',
            'Movies',
            new MediaStore($api),
            new FacetsStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            'https://srv',
            cols: 80,
            rows: 24,
        );

        [$loaded] = $screen->update(new MediaRangeLoadedMsg(new MediaRange(self::items(50), 200), 0));

        return $loaded;
    }

    public function testTheChipLineCarriesTheCursorChipAtTheEndOfTheStrip(): void
    {
        [$filtering] = self::screen()->update(new KeyMsg(KeyType::Char, '/'));
        [$filled] = $filtering->update(new FacetsLoadedMsg(['genres' => self::genres(12)], 0));

        // Tab SEARCH -> SORT -> ORDER -> GENRE, then Right x11 to the last chip.
        $state = $filled;
        for ($press = 0; $press < 3; $press++) {
            [$state] = $state->update(new KeyMsg(KeyType::Tab));
        }
        for ($press = 0; $press < 11; $press++) {
            [$state] = $state->update(new KeyMsg(KeyType::Right));
        }

        // Every Right re-issued the query (generation bumped); deliver the
        // final window so the screen is loaded again at generation 11.
        [$shown] = $state->update(new MediaRangeLoadedMsg(new MediaRange(self::items(50), 200), 11));

        self::assertSame(11, $shown->filterBar()->genreCursorIndex());

        $line = self::genresLine($shown->view());

        self::assertStringContainsString(
            '[g12]',
            $line,
            'the cursor chip must never ride into the clipped tail'
        );
        self::assertStringContainsString('[g11]', $line, 'its neighbour stays in the sliding window');
        self::assertStringNotContainsString(
            '[g1]',
            $line,
            'the window slides with the cursor, it does not stay at the head'
        );
        self::assertStringContainsString('Genres:', $line, 'the label line is the chip line');
    }

    /**
     * The margin law the call site trusts: render(C) never draws wider than
     * C - 2, so the screen's argument choice (cols - 2) lands the line inside
     * the Chrome content panel body (cols - 4) untouched by the clip.
     */
    public function testTheMarginLawMakesTheWiredArgumentLandInsideThePanelBody(): void
    {
        $bar = new FilterBar(
            active: 3,
            availableGenres: self::genres(12),
            genreCursor: 11,
        );

        // cols 80 -> the screen passes render(78); the panel body is 76.
        $line = Ansi::strip($bar->render(78));

        self::assertStringContainsString('[g12]', $line);
        self::assertLessThanOrEqual(76, Width::string($line), 'the wired line must fit the content panel body');
    }

    private static function genresLine(string $view): string
    {
        foreach (explode("\n", Ansi::strip($view)) as $line) {
            if (str_contains($line, 'Genres:')) {
                return $line;
            }
        }

        self::fail('the filtering screen rendered no genre chip line at all');
    }
}
