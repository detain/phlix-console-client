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
 * tests/Ui/KeyReferenceTest cross-checks it against the shipped
 * docs/clients/console.md Keybindings tables IN BOTH DIRECTIONS [finding 003]:
 * every chord here appears in the manual, and every chord the manual's tables
 * name appears here — so the two cannot drift.
 *
 * Scope: the whole Keybindings chapter except the Administration keys
 * subsection. Admin screens advertise their own keys in their hint lines and
 * the manual's Administration keys table is their reference; folding ~150
 * per-screen compound rows into a 80-column overlay would bury the browse/play
 * surface the overlay exists for. The test window ends at that subsection, so
 * the exemption is enforced, not assumed [finding 003].
 *
 * Only chords the handlers really bind appear (the App-level modifier choke
 * [CON-3] drops ctrl/alt chords other than Ctrl-C / Ctrl-K / Ctrl-Z).
 *
 * Section titles and action labels ride the catalog [S-shell-18, finding 006]
 * (keys.section.* / keys.row.* — en.php mirrors the original literals
 * byte-for-byte, so the default render is unchanged); column 0 stays literal
 * because chords are key names, not prose. Section order and row order mirror
 * the manual, so reading either top-to-bottom walks the client the same way
 * [finding 003]. Siblings add rows mechanically: a new binding lands in the
 * matching section here and in its manual table, and the bidirectional test
 * keeps both honest (S-console-once-21 rides this).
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
                // [review console-once-047] the list-screen j/k alias, spelled
                // out in the manual's Navigation table; the poster grids that
                // take the letters for the A–Z rail / query typing are named
                // in the manual row's prose, not here (the overlay carries
                // chords, not conditionals).
                ['j / k', Lang::t('keys.row.select_row')],
                ['PgUp / PgDn', Lang::t('keys.row.page_grid')],
                ['Home / End', Lang::t('keys.row.first_last_grid')],
                ['Enter', Lang::t('keys.row.open_selected')],
                ['Esc', Lang::t('keys.row.back_dismiss')],
                ['Tab', Lang::t('keys.row.switch_focus')],
                ['Ctrl-C', Lang::t('keys.row.quit')],
                ['A–Z', Lang::t('keys.row.letter_rail')],
                ['R', Lang::t('keys.row.refresh_rails')],
                ['s', Lang::t('keys.row.shuffle_play')],
                ['c', Lang::t('keys.row.clear_filter')],
                ['u / n', Lang::t('keys.row.up_next_rail')],
                ['[ / ]', Lang::t('keys.row.page_rails')],
                ['q', Lang::t('keys.row.quit_home')],
                ['H / P', Lang::t('keys.row.history_playlists')],
                ['Ctrl-Z', Lang::t('keys.row.suspend')],
            ]],
            ['title' => Lang::t('keys.section.search_commands'), 'rows' => [
                ['/', Lang::t('keys.row.global_search')],
                ['Ctrl-K or :', Lang::t('keys.row.command_palette')],
                ['?', Lang::t('keys.row.key_reference')],
                ['Tab / ←→ / c / Esc', Lang::t('keys.row.filter_bar_keys')],
            ]],
            ['title' => Lang::t('keys.section.player'), 'rows' => [
                ['p', Lang::t('keys.row.play_item')],
                ['Space', Lang::t('keys.row.play_pause')],
                ['← / →', Lang::t('keys.row.seek_10s')],
                ['0–9', Lang::t('keys.row.seek_percent')],
                ['[ / ]', Lang::t('keys.row.playback_speed')],
                ['m', Lang::t('keys.row.render_mode')],
                ['s', Lang::t('keys.row.skip_intro')],
                ['o', Lang::t('keys.row.start_over')],
                ['c', Lang::t('keys.row.toggle_captions')],
                ['a / S / C', Lang::t('keys.row.track_pickers')],
                ['v', Lang::t('keys.row.quality_selector')],
                ['n / p', Lang::t('keys.row.next_prev_episode')],
                ['w', Lang::t('keys.row.for_you')],
                ['y', Lang::t('keys.row.syncplay_modal')],
                ['l', Lang::t('keys.row.leave_group')],
                ['z', Lang::t('keys.row.sleep_timer')],
                ['f', Lang::t('keys.row.toggle_chrome')],
                ['r', Lang::t('keys.row.retry_prepare')],
                ['q or Esc', Lang::t('keys.row.close_player')],
            ]],
            ['title' => Lang::t('keys.section.media_detail'), 'rows' => [
                ['p', Lang::t('keys.row.play_title')],
                ['C', Lang::t('keys.row.detail_cast')],
                ['r', Lang::t('keys.row.rate_stars')],
                ['u', Lang::t('keys.row.external_subtitles')],
                ['s', Lang::t('keys.row.shuffle_from_title')],
                ['d', Lang::t('keys.row.download_title')],
                ['a', Lang::t('keys.row.add_to_playlist')],
            ]],
            ['title' => Lang::t('keys.section.watching_ratings'), 'rows' => [
                ['r', Lang::t('keys.row.rate_stars')],
                ['F', Lang::t('keys.row.toggle_favorite')],
                ['w', Lang::t('keys.row.mark_watched')],
                ['l', Lang::t('keys.row.thumbs_up')],
                ['j', Lang::t('keys.row.thumbs_down')],
                ['a', Lang::t('keys.row.watch_filter_cycle')],
                ['H / P', Lang::t('keys.row.history_playlists')],
            ]],
            ['title' => Lang::t('keys.section.lists_playlists'), 'rows' => [
                ['n', Lang::t('keys.row.create_playlist')],
                ['d', Lang::t('keys.row.delete_list')],
                ['a', Lang::t('keys.row.add_to_playlist')],
                ['r', Lang::t('keys.row.remove_from_playlist')],
            ]],
            ['title' => Lang::t('keys.section.photos'), 'rows' => [
                ['← / →', Lang::t('keys.row.photo_prev_next')],
                ['i', Lang::t('keys.row.exif_panel')],
                ['s', Lang::t('keys.row.slideshow')],
                ['Esc', Lang::t('keys.row.back_dismiss')],
            ]],
            ['title' => Lang::t('keys.section.cast'), 'rows' => [
                ['↑ / ↓', Lang::t('keys.row.select_row')],
                ['Enter', Lang::t('keys.row.cast_start')],
                ['r', Lang::t('keys.row.rescan_refresh')],
                ['q or Esc', Lang::t('keys.row.leave_cast')],
                ['Space', Lang::t('keys.row.play_pause')],
                ['x', Lang::t('keys.row.stop_session')],
                ['← / →', Lang::t('keys.row.seek_cast')],
                ['Shift', Lang::t('keys.row.seek_cast_fast')],
            ]],
            ['title' => Lang::t('keys.section.music_audio'), 'rows' => [
                ['↑ / ↓', Lang::t('keys.row.select_row')],
                ['Enter', Lang::t('keys.row.open_selected')],
                ['Space', Lang::t('keys.row.play_pause')],
                ['n / p', Lang::t('keys.row.next_prev_track')],
                ['r', Lang::t('keys.row.resume_saved')],
            ]],
            ['title' => Lang::t('keys.section.servers'), 'rows' => [
                ['↑ / ↓', Lang::t('keys.row.select_row')],
                ['Enter', Lang::t('keys.row.switch_server')],
                ['a', Lang::t('keys.row.add_server')],
                ['h', Lang::t('keys.row.reload_servers')],
                ['r', Lang::t('keys.row.remove_server')],
            ]],
            ['title' => Lang::t('keys.section.settings_screen'), 'rows' => [
                ['s', Lang::t('keys.row.settings_servers')],
                ['d', Lang::t('keys.row.settings_devices')],
                ['l', Lang::t('keys.row.sign_out')],
            ]],
            ['title' => Lang::t('keys.section.recommendations'), 'rows' => [
                ['↑ / ↓', Lang::t('keys.row.select_row')],
                ['j / k', Lang::t('keys.row.select_row')],
                ['Enter', Lang::t('keys.row.open_selected')],
                ['x / X', Lang::t('keys.row.rec_dismiss')],
                ['q / Q / Esc', Lang::t('keys.row.rec_back')],
            ]],
            // [S-console-once-21] the list-side write keys ride the same table
            // the ?-overlay renders and the docs drift guard checks.
            ['title' => Lang::t('keys.section.favorites'), 'rows' => [
                ['↑ / ↓', Lang::t('keys.row.select_row')],
                ['j / k', Lang::t('keys.row.select_row')],
                ['Enter', Lang::t('keys.row.open_selected')],
                ['f', Lang::t('keys.row.favorites_unfavorite')],
                ['q / Q / Esc', Lang::t('keys.row.back_dismiss')],
            ]],
            ['title' => Lang::t('keys.section.watch_history'), 'rows' => [
                ['↑ / ↓', Lang::t('keys.row.select_row')],
                ['j / k', Lang::t('keys.row.select_row')],
                ['Enter', Lang::t('keys.row.open_selected')],
                ['d', Lang::t('keys.row.history_remove')],
                ['D', Lang::t('keys.row.history_clear')],
                ['q / Q / Esc', Lang::t('keys.row.back_dismiss')],
            ]],
            // [S-console-once-18] device session revocation rides the same
            // typed-confirm gate the invite/federation screens use.
            ['title' => Lang::t('keys.section.device_sessions'), 'rows' => [
                ['↑ / ↓', Lang::t('keys.row.select_row')],
                ['j / k', Lang::t('keys.row.select_row')],
                ['r', Lang::t('keys.row.devices_revoke')],
                ['q / Q / Esc', Lang::t('keys.row.back_dismiss')],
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
