<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\I18n;

use Phlix\Console\Config\ServerEntry;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Screen\LiveTvSection;
use Phlix\Console\Screen\ServersScreen;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\Util\Ansi;

/**
 * [S-screens-23d, finding screens-003] Locale-render pins for the non-admin
 * screens long tail: the copy these surfaces show must come from the active
 * locale's catalog, not from the source text. Each leg renders a REAL
 * producer (the servers list rows, the LiveTv section enum) inside a locale
 * window and pairs every German assertion with an English notContains
 * counter-leg, so deleting a Lang::t() call site or reverting a catalog value
 * reddens this file (the pattern the 23b/23c parts established).
 */
final class ScreensPart4LocaleRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        T::reset();
    }

    protected function tearDown(): void
    {
        T::reset();
        parent::tearDown();
    }

    public function testTheServersListBadgesResolveThroughTheGermanCatalog(): void
    {
        T::setLocale('de');

        try {
            $raw = ServersScreen::create(
                [
                    new ServerEntry(id: 's1', label: 'Home', url: 'https://home.tld', hubId: 'h1'),
                    new ServerEntry(id: 's2', label: 'Cloud', url: 'https://cloud.tld'),
                ],
                's2',
            )->view();
        } finally {
            T::setLocale('en');
        }

        $text = Ansi::strip($raw);

        self::assertStringContainsString(' [aktiv]', $text, 'the active badge is catalog prose, not a raw literal');
        self::assertStringContainsString(' [Hub]', $text, 'the hub badge renders with the German capitalisation');
        self::assertStringNotContainsString(' [active]', $text);
        self::assertStringNotContainsString(' [hub]', $text);
    }

    public function testTheLiveTvSectionRailLabelsResolveInGerman(): void
    {
        T::setLocale('de');

        try {
            $labels = array_map(
                static fn (LiveTvSection $section): string => $section->label(),
                LiveTvSection::cases(),
            );
        } finally {
            T::setLocale('en');
        }

        self::assertSame(
            ['Tuner', 'Kanäle', 'Programm', 'Aufnahmen', 'Serienregeln'],
            $labels,
            'the section rail comes from the German catalog arms',
        );
        self::assertNotContains('Channels', $labels);
        self::assertNotContains('Series Rules', $labels);
    }

    public function testTheEnglishRenderOfThePart4ProseIsByteIdenticalToTheReplacedLiterals(): void
    {
        // The zero-moved-goldens guarantee [S-screens-23d]: every replaced
        // site renders exactly what the raw literal used to render under the
        // default locale. These are the interpolation shapes and a sample of
        // the bare sentences from the conversion manifest.
        self::assertSame('  Cast "TV" to:', Lang::t('cast.launch_prompt', ['name' => 'TV']));
        self::assertSame('  Casting to Kitchen', Lang::t('cast.casting_to', ['device' => 'Kitchen']));
        // [S-screens-26] re-pinned: the 'mint it' jargon retired, so the
        // byte-golden follows the reworded en value (disclosed golden move).
        self::assertSame(
            'This hub hosts 3 servers — the console creates invites only for a single-server hub.'
                . ' Create one from the web portal instead.',
            Lang::t('invite_links.multi_server_hub', ['count' => 3]),
        );
        // [S-playback-017] re-pinned: the countdown now spells its unit and
        // inflects through the _one/_many scheme, and its back hint carries the
        // q/Esc chord (disclosed golden move).
        self::assertSame(
            '▶ Up next: Episode 4 · starting in 7 seconds…   n play now   q/Esc back',
            Lang::t('player.up_next_banner_many', ['title' => 'Episode 4', 'seconds' => 7]),
        );
        self::assertSame(
            '▶ Up next: Episode 4 · starting in 1 second…   n play now   q/Esc back',
            Lang::t('player.up_next_banner_one', ['title' => 'Episode 4', 'seconds' => 1]),
        );
        self::assertSame('   ↺ Resumed from 1:02:30 · o start over', Lang::t('player.resumed_from', ['position' => '1:02:30']));
        self::assertSame('1 item', Lang::t('pending.item_one'));
        self::assertSame('4 items', Lang::t('library.items_many', ['count' => 4]));
        self::assertSame('this item', Lang::t('pending.this_item'));
        self::assertSame('   (filtered)', Lang::t('library.filtered_suffix'));
        self::assertSame('    Used: ', Lang::t('stats.used_label'));
        self::assertSame('Server Statistics', Lang::t('stats.title'));
        self::assertSame('Enter a server URL.', Lang::t('server.url_prompt'));
    }

    public function testTheCastTableCopyResolvesThroughTheGermanCatalog(): void
    {
        // The converted picker-table copy resolves at call time in the
        // active locale; the German spellings are distinct from every
        // English source word, so an assertSame on the resolved value is
        // itself the counter-leg against the old literal.
        T::setLocale('de');

        try {
            $device = Lang::t('cast.col_device');
            $type = Lang::t('cast.col_type');
            $detail = Lang::t('cast.col_detail');
            $live = Lang::t('cast.badge_live');
            $noVideo = Lang::t('cast.badge_no_video');
        } finally {
            T::setLocale('en');
        }

        self::assertSame('Gerät', $device);
        self::assertSame('Typ', $type);
        self::assertSame('Details', $detail, "German's plural loanword — not the English header's word");
        self::assertSame('  · Live', $live);
        self::assertSame('  · kein Video', $noVideo);
    }
}
