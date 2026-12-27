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
use Phlix\Console\Msg\DetailLoadedMsg;
use Phlix\Console\Msg\FavoriteToggleDoneMsg;
use Phlix\Console\Msg\LikeToggleDoneMsg;
use Phlix\Console\Msg\WatchedToggleDoneMsg;
use Phlix\Console\Screen\DetailScreen;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\DisplayCells;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Core\Util\Width;
use SugarCraft\Image\Mosaic;

/**
 * [review console-screens-068 / S-screens-065] Meta-line glyph widths.
 *
 * The finding assumed the fleet billed the meta line's emoji-class glyphs
 * one cell each, overrunning the column. That premise is false on disk: the
 * vendored scorer — the ONLY width authority (src/Ui/DisplayCells.php) —
 * already charges 👍/👎 (U+1F44D/U+1F44E, Emoji_Presentation=Yes) TWO cells,
 * while ♥ (U+2665) and ✓ (U+2713) are text-default and score the 1 cell they
 * render in. metaLine() cuts to columnWidth() with that scorer and the line
 * is panel-interior (Chrome::frame keeps the content border, and the panel
 * clips with the same vendor scorer), so it cannot overrun its column.
 * The policy is stated once in the width owner's docblock; these goldens
 * pin it at narrow widths.
 */
final class MetaLineGlyphWidthTest extends TestCase
{
    /**
     * A loaded detail screen with all three markers confirmed: a favorite,
     * watched and liked item renders ♥, ✓ and 👍 on one meta line.
     */
    private function screenWithGlyphs(int $cols, ?int $year): DetailScreen
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $item = MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'year' => $year,
        ]);

        [$screen] = (new DetailScreen(
            'm1',
            'The Matrix',
            new MediaStore($api),
            new FavoritesStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            $api->baseUrl(),
            cols: $cols,
            rows: 24,
        ))->update(new DetailLoadedMsg($item));

        [$screen] = $screen->update(new FavoriteToggleDoneMsg('m1', true));
        [$screen] = $screen->update(new WatchedToggleDoneMsg('m1', true));
        [$screen] = $screen->update(new LikeToggleDoneMsg('m1', 2));

        return $screen;
    }

    private function metaLine(DetailScreen $screen): string
    {
        $item = $screen->item();
        self::assertNotNull($item, 'the screen is loaded');

        // [step S-screens-022] metaLine moved to the DetailMetadata seam;
        // the column width and theme it read from the frame ride in as
        // parameters now.
        return $screen->metadata()->metaLine($item, $this->columnWidth($screen), $this->themeOf($screen));
    }

    private function themeOf(DetailScreen $screen): Theme
    {
        return (new ReflectionMethod($screen, 'theme'))->invoke($screen);
    }

    private function columnWidth(DetailScreen $screen): int
    {
        return (int) (new ReflectionMethod($screen, 'columnWidth'))->invoke($screen);
    }

    public function testAllThreeMarkerGlyphsFitANarrowColumn(): void
    {
        $screen = $this->screenWithGlyphs(40, 1999);
        self::assertSame(36, $this->columnWidth($screen), 'narrow columnWidth is cols-4');

        $meta = $this->metaLine($screen);

        // The whole line — ♥, ✓ and 👍 all present — is 33 vendor cells and
        // fits the 36-cell column with the emoji pair already billed at two.
        self::assertSame('Movie  ·  1999  ·  ♥  ·  ✓  ·  👍', $meta);
        self::assertSame(33, Width::string($meta));
        self::assertLessThanOrEqual(
            36,
            DisplayCells::string($meta),
            'with emoji glyphs present the meta row still fits columnWidth() under the conservative scorer',
        );
    }

    public function testThumbsUpIsBilledTwoCellsAtTheCutBoundary(): void
    {
        $screen = $this->screenWithGlyphs(27, null);
        self::assertSame(23, $this->columnWidth($screen));

        // The full line is 24 vendor cells because 👍 costs 2: the glyph does
        // not fit the 23-cell budget and is cut. Had the finding's premise
        // held — the pair billed as 1 cell — the line would have scored 23
        // and the glyph would have survived the cut.
        $meta = $this->metaLine($screen);

        self::assertSame('Movie  ·  ♥  ·  ✓  ·  ', $meta);
        self::assertStringNotContainsString(
            '👍',
            $meta,
            'the vendor 2-cell charge on 👍 is the meta row\'s law; a 1-cell charge would have kept it',
        );
        self::assertLessThanOrEqual(23, DisplayCells::string($meta));
    }

    public function testTheTruncatedRowStillFitsUnderTheConservativeScorer(): void
    {
        $screen = $this->screenWithGlyphs(30, 1999);
        self::assertSame(26, $this->columnWidth($screen));

        // 33 cells into a 26-cell column: the vendor cut drops the trailing
        // '  ·  👍' run whole — no half-cluster, no overrun.
        $meta = $this->metaLine($screen);

        self::assertSame(
            'Movie  ·  1999  ·  ♥  ·  ✓',
            $meta,
            'the kept bytes are exactly what the vendor scorer cuts at this budget',
        );
        self::assertStringNotContainsString('👍', $meta);
        self::assertLessThanOrEqual(
            26,
            DisplayCells::string($meta),
            'the truncated row fits its column under the conservative emoji-aware measure too',
        );
    }
}
