<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use Phlix\Console\I18n\Lang;

/**
 * The single in-app key reference [review console CON-17]: the data behind the
 * `?` overlay ({@see \Phlix\Console\Screen\KeyHelpScreen}) and the palette's
 * "Keyboard shortcuts" action. One table, no hand-copy per surface — the
 * overlay renders straight from {@see sections()}, and
 * tests/Ui/KeyReferenceTest cross-checks every chord here against the shipped
 * docs/clients/console.md Keybindings tables so the two cannot drift.
 *
 * Only chords the handlers really bind appear (the App-level modifier choke
 * [CON-3] drops ctrl/alt chords other than Ctrl-C / Ctrl-K / Ctrl-Z).
 *
 * Section titles and action labels ride the catalog [S-shell-18, finding 006]
 * (keys.section.* / keys.row.* — en.php mirrors the original literals
 * byte-for-byte, so the default render is unchanged); column 0 stays literal
 * because chords are key names, not prose.
 */
final class KeyReference
{
    /**
     * @return list<array{title: string, rows: list<array{0: string, 1: string}>}>
     */
    public static function sections(): array
    {
        return [
            ['title' => Lang::t('keys.section.navigation'), 'rows' => [
                ['↑↓←→', Lang::t('keys.row.move_focus')],
                ['PgUp / PgDn', Lang::t('keys.row.page_grid')],
                ['Home / End', Lang::t('keys.row.first_last_grid')],
                ['Enter', Lang::t('keys.row.open_selected')],
                ['Esc', Lang::t('keys.row.back_dismiss')],
                ['Tab', Lang::t('keys.row.switch_focus')],
                ['R', Lang::t('keys.row.refresh_rails')],
                ['s', Lang::t('keys.row.shuffle_play')],
                ['H / P', Lang::t('keys.row.history_playlists')],
                ['q', Lang::t('keys.row.quit_home')],
                ['Ctrl-C', Lang::t('keys.row.quit')],
                ['Ctrl-Z', Lang::t('keys.row.suspend')],
            ]],
            ['title' => Lang::t('keys.section.search_commands'), 'rows' => [
                ['/', Lang::t('keys.row.global_search')],
                ['Ctrl-K or :', Lang::t('keys.row.command_palette')],
                ['?', Lang::t('keys.row.key_reference')],
            ]],
            ['title' => Lang::t('keys.section.player'), 'rows' => [
                ['Space', Lang::t('keys.row.play_pause')],
                ['← / →', Lang::t('keys.row.seek_10s')],
                ['0–9', Lang::t('keys.row.seek_percent')],
                ['[ / ]', Lang::t('keys.row.playback_speed')],
                ['m', Lang::t('keys.row.render_mode')],
                ['c', Lang::t('keys.row.toggle_captions')],
                ['a / S / C', Lang::t('keys.row.track_pickers')],
                ['n / p', Lang::t('keys.row.next_prev_episode')],
                ['f', Lang::t('keys.row.toggle_chrome')],
                ['q or Esc', Lang::t('keys.row.close_player')],
            ]],
            ['title' => Lang::t('keys.section.lists_playlists'), 'rows' => [
                ['n', Lang::t('keys.row.create_playlist')],
                ['d', Lang::t('keys.row.delete_list')],
                ['a', Lang::t('keys.row.add_to_playlist')],
                ['r', Lang::t('keys.row.remove_from_playlist')],
            ]],
        ];
    }

    /**
     * The flat render lines (section titles,
     * then `key  action` rows, a blank line between sections).
     *
     * @return list<string>
     */
    public static function lines(): array
    {
        $keyW = 0;
        foreach (self::sections() as $section) {
            foreach ($section['rows'] as $row) {
                $keyW = max($keyW, mb_strlen($row[0]));
            }
        }

        $out = [];
        foreach (self::sections() as $i => $section) {
            if ($i > 0) {
                $out[] = '';
            }
            $out[] = '  ' . $section['title'];
            foreach ($section['rows'] as [$key, $action]) {
                $line = '    ' . $key . str_repeat(' ', $keyW - mb_strlen($key)) . '  ' . $action;
                $out[] = $line;
            }
        }

        return $out;
    }
}
