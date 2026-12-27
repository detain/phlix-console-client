<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\I18n;

use Phlix\Console\I18n\Lang;
use Phlix\Console\I18n\Locale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;

/**
 * Parity and sanity gates for the non-English catalogs in resources/lang/.
 *
 * en.php is the single source of truth; every locale file must carry exactly
 * its key set (same order), identical {placeholder} tokens per key, non-empty
 * values, no accidental copy-paste of English outside the documented
 * cognate/untranslatable whitelist, and (for ja) real Japanese text.
 *
 * The same key/placeholder invariants are enforced standalone by
 * scripts/check-i18n-catalogs.php so catalog drift fails CI without the suite.
 */
final class LocaleCatalogsTest extends TestCase
{
    /** @var list<string> the shipped non-English catalogs */
    private const LOCALES = ['es', 'fr', 'de', 'it', 'pt-br', 'ja'];

    /**
     * Keys whose value legitimately equals English:
     * - filter.order_asc / filter.order_desc — 'asc'/'desc' are the standard
     *   width-constrained abbreviations in es/fr/de/it/pt-BR software UIs
     *   (Japanese inflects: 昇順/降順).
     * - detail.cast_label = 'Cast' in Italian — established loanword used
     *   verbatim by Italian film media.
     * - detail.item_one = 'item' in Brazilian Portuguese — a registered loanword
     *   (the plural row inflects to 'itens'; key renamed by S-screens-25).
     * - filter.sort_genre = 'genre' in French — the French word is spelled
     *   identically (Le Trésor du langage français: genre, n.m., invariant
     *   spelling vs. English), not an untranslated value.
     * - library.items_one = '{count} item' in Brazilian Portuguese — the same
     *   registered 'item' loanword as detail.item_one (singular; the plural row
     *   is inflected to 'itens').
     * - palette.collections / palette.photos = 'Collections'/'Photos' in
     *   French — established spelling-identical loanwords used verbatim by
     *   French media software (same class as filter.sort_genre; CU-009).
     *
     * @var array<string, list<string>>
     */
    private const EN_IDENTITY_WHITELIST = [
        // 'player.hint_sleep' is the glyph-only countdown token ('  z ⏰ ') —
        // there is no word to translate, so every locale mirrors en byte-for-
        // byte (review M-CONSOLE-64; same class as the asc/desc order labels).
        // CON-S19 admin-menu section names that are product/protocol terms identical
        // across languages (DLNA, Webhooks, Plugins, Logs, Backup, Dashboard).
        // CON-S17 cognates identical to en by nature: es 'Error', fr 'Public',
        // de/it 'Server: {url}', de 'Name:'.
        'es' => [
            'adminmenu.dlna', 'adminmenu.webhooks', 'filter.order_asc', 'filter.order_desc',
            // 'Plugins' — the es catalog's established term for the concept: the
            // admin.plugins.* rows and the page title already carried the
            // international loanword, and the menu row was the lone
            // 'Complementos' outlier (console-admin-056 drift, unified by
            // S-cadmin-040). Same class as the CON-S19 product terms above.
            'adminmenu.plugins',
            'player.hint_sleep', 'syncplay.modal_error_title',
            // 'auto' — the international ABR term the live-rung chip's Auto
            // label rides as a bare token, mirrored byte-for-byte (same class
            // as player.hint_sleep; S-playback-054 [console-playback-072]).
            // '  {rung}' is the pure placeholder token — the rung id interpolates
            // through it, so every catalog mirrors en (syncplay.modal_title law).
            // ja carries '自動' for chip_auto.
            'player.chip_auto', 'player.chip_rung_brief',
            // 'No' — Spanish negation is spelled identically to English
            // (S-screens-23 active-toggle option; same class as es 'Error').
            'parental.no', 'admin.chrome.no',
            // 'Series'/'Total' — the Spanish nouns are spelled identically
            // (la serie(s), el total; same class as es 'Error'); the padded
            // storage labels mirror en byte-for-byte (S-admin-31d 2026-12).
            'admin.dashboard.storage_series', 'admin.dashboard.storage_total',
            // 'EXIF' — international protocol acronym (Exchangeable Image File
            // Format), used verbatim by Spanish media software (S-screens-23b;
            // same class as the CON-S19 product/protocol terms).
            'photo_viewer.exif_header',
            // 'hub' — international federation term, spelled identically in
            // Spanish UI (misma clase que adminmenu.dlna; S-screens-23d 2026-12).
            'servers.badge_hub',
            // '←→ ±10s' hint — key glyphs, arrows, and numbers carry no prose;
            // mirrored byte-for-byte (S-playback-41 2026-12).
            'cast.hint_seek',
            // '{brand}' pass-through — the product brand rides in as a
            // parameter, never baked prose (S-shell-20 · shell-052).
            'syncplay.modal_title',
            // 'Error: {error}' — the Spanish noun is spelled identically to
            // English (el error; same class as es 'Error'); the libraries row-
            // error label rides with its {error} parameter (S-admin-31c 2026-12).
            'admin.libraries.row_error',
            // [S-admin-31cb] admin-fleet wave identities (measured): international tooling words
            // (Plugin/Plugins/Webhooks/Log(s)), spelling-identical Romance/Germanic
            // cognates (Type/Version/Name/Media/Status/Panel/item), the FFmpeg brand
            // prefix and the wire event-token placeholder, mirrored byte-for-byte.
            'admin.plugin_detail.crumb', 'admin.plugin_detail.title', 'admin.plugins.count_many', 'admin.plugins.count_one', 'admin.plugins.title', 'admin.transcoding.col_panel', 'admin.transcoding.label_ffmpeg', 'admin.webhooks.placeholder_events', 'admin.webhooks.title',
            // [S-screens-048] confirm.word.delete / confirm.word.clear — the fixed
            // app confirm tokens a user TYPES are Latin key text on any locale;
            // every catalog mirrors en byte-for-byte (confirm.yn_suffix law).
            'confirm.word.delete', 'confirm.word.clear',
            // [S-screens-036] confirm.word.revoke / confirm.word.remove — the
            // revoke/remove gate tokens, same law: Latin key text typed on
            // any locale, mirrored byte-for-byte.
            'confirm.word.revoke', 'confirm.word.remove',
        ],
        'fr' => [
            'adminmenu.dlna', 'adminmenu.webhooks',
            'filter.order_asc', 'filter.order_desc', 'filter.sort_genre',
            'palette.collections', 'palette.photos', 'player.hint_sleep', 'syncplay.modal_public',
            // 'auto' + the pure '{rung}' token — mirrored (see es; S-playback-054).
            'player.chip_auto', 'player.chip_rung_brief',
            // 'Navigation' — spelling-identical loanword in French software UI
            // (same class as palette.collections; S-shell-18 key reference).
            'keys.section.navigation',
            // '{count} photos · ...' — the French noun is spelled identically
            // to English (les photos, n.f.p.), so both count-line rows mirror
            // en byte-for-byte (S-screens-23b rows, split into _one/_many by
            // S-screens-25; same class as palette.photos).
            'photo_album.count_line_one', 'photo_album.count_line_many',
            // 'EXIF' — international protocol acronym used verbatim by French
            // media software (S-screens-23b; same class as adminmenu.dlna).
            'photo_viewer.exif_header',
            // 'Album' — spelling-identical loanword in French UI (l'album, n.m.);
            // the column header mirrors en byte-for-byte (S-screens-23c).
            'music.col_album',
            // 'Type' — the French noun is spelled identically (le type, n.m.;
            // same class as filter.sort_genre; S-screens-23d 2026-12).
            'cast.col_type',
            // 'Tuner'/'Guide' — established French loanwords for the LiveTV
            // rail (le tuner, le guide; S-screens-23d 2026-12).
            'livetv.section_tuners', 'livetv.section_guide',
            // 'Albums' — French plural keeps the English spelling (les albums;
            // same class as music.col_album; S-screens-23d 2026-12).
            'music_artists.col_albums',
            // 'hub' — international federation term, spelled identically in
            // French UI (S-screens-23d 2026-12).
            'servers.badge_hub',
            // '←→ ±10s' hint — key glyphs, arrows, and numbers carry no prose;
            // mirrored byte-for-byte (S-playback-41 2026-12).
            'cast.hint_seek',
            // 'Section' — the French UI word is spelled identically (la section);
            // S-admin-31 2026-12.
            'admin.menu.section_header',
            // 'Photos'/'Total' — the French UI words are spelled identically
            // (les photos, le total; same class as palette.photos); the padded
            // storage labels mirror en byte-for-byte (S-admin-31d 2026-12).
            'admin.dashboard.storage_photos', 'admin.dashboard.storage_total',
            // 'Type'/'Active' — the French column words are spelled identically
            // (le type, la rule est active; same class as cast.col_type); the
            // series-rule table headers mirror en byte-for-byte (S-admin-31bb
            // 2026-12).
            'admin.livetv.col_active', 'admin.livetv.col_type',
            // '{brand}' pass-through — the product brand rides in as a
            // parameter, never baked prose (S-shell-20 · shell-052).
            'syncplay.modal_title',
            // 'Port'/'Type' — established French technical loanwords (le port,
            // le type; same class as cast.col_type); the padded remote-access
            // port labels and the table headers mirror en byte-for-byte
            // (S-admin-31c 2026-12).
            'admin.remote_access.label_port',
            'admin.remote_access.col_port', 'admin.libraries.col_type',
            // [S-admin-31cb] admin-fleet wave identities (measured): international tooling words
            // (Plugin/Plugins/Webhooks/Log(s)), spelling-identical Romance/Germanic
            // cognates (Type/Version/Name/Media/Status/Panel/item), the FFmpeg brand
            // prefix and the wire event-token placeholder, mirrored byte-for-byte.
            'admin.duplicates.col_type', 'admin.plugin_catalog.col_type', 'admin.plugin_detail.col_type', 'admin.plugin_detail.crumb', 'admin.plugin_detail.title', 'admin.plugins.col_type', 'admin.plugins.col_version', 'admin.plugins.count_many', 'admin.plugins.count_one', 'admin.plugins.title', 'admin.settings.col_type', 'admin.webhooks.placeholder_events', 'admin.webhooks.title',
            // [S-screens-048] the typed confirm tokens mirror en (see es).
            'confirm.word.delete', 'confirm.word.clear',
            // [S-screens-036] confirm.word.revoke / confirm.word.remove — the
            // revoke/remove gate tokens, same law: Latin key text typed on
            // any locale, mirrored byte-for-byte.
            'confirm.word.revoke', 'confirm.word.remove',
            // [S-shell-014] 'minutes' — the French noun is spelled identically
            // to English (les minutes, n.f.p.; same class as
            // photo_album.count_line_one), so the sleep-preset row — a bare
            // {minutes} placeholder plus the noun — mirrors en byte-for-byte.
            'sleep_timer.preset_minutes',
        ],
        'de' => [
            'adminmenu.dashboard', 'adminmenu.plugins', 'adminmenu.dlna', 'adminmenu.webhooks',
            'filter.order_asc', 'filter.order_desc', 'player.hint_sleep',
            // 'auto' + the pure '{rung}' token — mirrored (see es; S-playback-054).
            'player.chip_auto', 'player.chip_rung_brief',
            'settings.server_line', 'syncplay.modal_name_label',
            // 'Navigation' — established German loanword, spelled identically
            // (Duden: die Navigation); S-shell-18 key reference.
            'keys.section.navigation',
            // 'EXIF' — international protocol acronym used verbatim by German
            // media software (S-screens-23b; same class as adminmenu.dlna).
            'photo_viewer.exif_header',
            // 'Album' — spelling-identical loanword in German (das Album); the
            // column header mirrors en byte-for-byte (S-screens-23c).
            'music.col_album',
            // 'Server' — the German plural is spelled identically (die Server;
            // same class as settings.server_line; S-screens-23d 2026-12).
            'servers.row_title',
            // 'Cache' — established German technical loanword (der Cache;
            // S-screens-23d 2026-12).
            'stats.cache_label',
            // '←→ ±10s' hint — key glyphs, arrows, and numbers carry no prose;
            // mirrored byte-for-byte (S-playback-41 2026-12).
            'cast.hint_seek',
            // 'Status'/'Live' — established German UI loanwords (der Status,
            // live), mirrored byte-for-byte (S-admin-31 2026-12).
            'admin.menu.status_header', 'admin.auth_providers.col_live',
            // 'Port' — established German technical loanword (der Port, same
            // class as stats.cache_label); the padded status label mirrors en
            // byte-for-byte (S-admin-31d 2026-12).
            'admin.dlna.label_port',
            // 'Start'/'Status'/'Name' — established German nouns spelled
            // identically (der Start, der Status, der Name); the Live-TV table
            // headers and the rename-field label mirror en byte-for-byte
            // (S-admin-31bb 2026-12).
            'admin.livetv.col_start', 'admin.livetv.col_status', 'admin.livetv.label_name',
            // 'Status'/'Filter'/'Administrator' — the same German spelling-
            // identical nouns in the users table; the padded filter line rides
            // as a scaffold with its {filter}/{count} parameters
            // (S-admin-31bb 2026-12).
            'admin.users.col_status', 'admin.users.filter_line',
            'admin.users.label_administrator',
            // '{brand}' pass-through — the product brand rides in as a
            // parameter, never baked prose (S-shell-20 · shell-052).
            'syncplay.modal_title',
            // 'Subdomain'/'Hostname'/'Name'/'Status'/'Port' — established German
            // technical loanwords (das Subdomain, der Hostname, der Name, der
            // Status, der Port; same classes as admin.dlna.label_port and the
            // livetv/users headers); the padded remote-access labels mirror en
            // byte-for-byte (S-admin-31c 2026-12).
            'admin.remote_access.panel_subdomain', 'admin.remote_access.label_subdomain',
            'admin.remote_access.label_port', 'admin.remote_access.label_hostname',
            'admin.remote_access.col_hostname', 'admin.remote_access.col_port',
            'admin.libraries.col_name', 'admin.libraries.col_status',
            'admin.user_profiles.field_name',
            // [S-admin-31cb] admin-fleet wave identities (measured): international tooling words
            // (Plugin/Plugins/Webhooks/Log(s)), spelling-identical Romance/Germanic
            // cognates (Type/Version/Name/Media/Status/Panel/item), the FFmpeg brand
            // prefix and the wire event-token placeholder, mirrored byte-for-byte.
            'admin.plugin_detail.crumb', 'admin.plugin_detail.title', 'admin.plugins.col_name', 'admin.plugins.col_version', 'admin.plugins.title', 'admin.transcoding.col_panel', 'admin.transcoding.label_ffmpeg', 'admin.watch_history.col_status', 'admin.webhooks.placeholder_events', 'admin.webhooks.title',
            // [S-screens-048] the typed confirm tokens mirror en (see es).
            'confirm.word.delete', 'confirm.word.clear',
            // [S-screens-036] confirm.word.revoke / confirm.word.remove — the
            // revoke/remove gate tokens, same law: Latin key text typed on
            // any locale, mirrored byte-for-byte.
            'confirm.word.revoke', 'confirm.word.remove',
            // [S-shell-014] 'Server' — the German noun is a spelling-identical
            // loanword (der Server, m.), used verbatim by German software UIs
            // (same class as the CON-S19 product terms); the Config display
            // fallback mirrors en byte-for-byte.
            'server.default_label',
        ],
        'it' => [
            'adminmenu.dashboard', 'adminmenu.backup', 'adminmenu.dlna',
            'detail.cast_label', 'filter.order_asc', 'filter.order_desc', 'player.hint_sleep',
            // 'auto' + the pure '{rung}' token — mirrored (see es; S-playback-054).
            'player.chip_auto', 'player.chip_rung_brief',
            'settings.server_line',
            // 'No' — Italian negation is spelled identically to English
            // (S-screens-23 active-toggle option; same class as es 'Error').
            'parental.no', 'admin.chrome.no',
            // 'Provider' — the English loanword is the established Italian UI
            // term (il provider; S-admin-31 2026-12).
            'admin.auth_providers.col_provider',
            // 'EXIF' — international protocol acronym (dati EXIF), used verbatim
            // by Italian media software (S-screens-23b; adminmenu.dlna class).
            'photo_viewer.exif_header',
            // 'Album' — spelling-identical loanword in Italian (l'album); the
            // column header mirrors en byte-for-byte (S-screens-23c).
            'music.col_album',
            // '{count} album · ...' — the same invariable loanword in the
            // singular photo-album count row (S-screens-25; the plural row
            // diverges from en's 'albums', so only _one is whitelisted).
            'photos.album_count_line_one',
            // 'Password'/'Playlist'/'Server'/'Cache'/'hub' — the Italian UI
            // words are spelled identically (la password, la playlist, i
            // server, la cache, l'hub; S-screens-23d 2026-12).
            'auth.field_password', 'playlist_detail.title', 'servers.row_title',
            'stats.cache_label', 'servers.badge_hub',
            // 'Password' — the same invariable loanword in the create-user
            // form label (la password; S-admin-31bb 2026-12).
            'admin.users.label_password',
            // '←→ ±10s' hint — key glyphs, arrows, and numbers carry no prose;
            // mirrored byte-for-byte (S-playback-41 2026-12).
            'cast.hint_seek',
            // '{brand}' pass-through — the product brand rides in as a
            // parameter, never baked prose (S-shell-20 · shell-052).
            'syncplay.modal_title',
            // 'Hostname'/'Backup' — established invariable Italian loanwords (il
            // hostname, il backup; same class as adminmenu.backup); the padded
            // label and the frame title mirror en byte-for-byte (S-admin-31c
            // 2026-12).
            'admin.remote_access.label_hostname',
            'admin.remote_access.col_hostname', 'admin.backup.title',
            // [S-admin-31cb] admin-fleet wave identities (measured): international tooling words
            // (Plugin/Plugins/Webhooks/Log(s)), spelling-identical Romance/Germanic
            // cognates (Type/Version/Name/Media/Status/Panel/item), the FFmpeg brand
            // prefix and the wire event-token placeholder, mirrored byte-for-byte.
            'admin.plugin_detail.crumb', 'admin.plugin_detail.title', 'admin.plugins.count_one', 'admin.transcoding.label_ffmpeg', 'admin.watch_history.col_media', 'admin.webhooks.placeholder_events',
            // [S-screens-048] the typed confirm tokens mirror en (see es).
            'confirm.word.delete', 'confirm.word.clear',
            // [S-screens-036] confirm.word.revoke / confirm.word.remove — the
            // revoke/remove gate tokens, same law: Latin key text typed on
            // any locale, mirrored byte-for-byte.
            'confirm.word.revoke', 'confirm.word.remove',
            // [S-shell-014] 'Server' — established invariable Italian
            // loanword (il server, m.; same class as adminmenu.webhooks);
            // the Config display fallback mirrors en byte-for-byte.
            'server.default_label',
        ],
        'pt-br' => [
            'adminmenu.plugins', 'adminmenu.logs', 'adminmenu.backup', 'adminmenu.dlna', 'adminmenu.webhooks',
            'detail.item_one', 'filter.order_asc', 'filter.order_desc', 'library.items_one', 'player.hint_sleep',
            // 'auto' + the pure '{rung}' token — mirrored (see es; S-playback-054).
            'player.chip_auto', 'player.chip_rung_brief',
            // 'Status' — established Portuguese UI loanword (S-admin-31 2026-12).
            'admin.menu.status_header',
            // 'Status' — the same loanword in the live-tv and users recording/
            // user table headers (o status; S-admin-31bb 2026-12).
            'admin.livetv.col_status', 'admin.users.col_status',
            // 'Total' — the Portuguese noun is spelled identically (o total;
            // same class as detail.item_one); the padded storage label mirrors
            // en byte-for-byte (S-admin-31d 2026-12).
            'admin.dashboard.storage_total',
            // 'EXIF' — international protocol acronym used verbatim in Brazilian
            // Portuguese software (S-screens-23b; same class as adminmenu.dlna).
            'photo_viewer.exif_header',
            // 'item'/'Playlist'/'hub'/'Cache' — registered loanwords keeping the
            // English spelling (o item, a playlist, o hub, o cache; the count
            // row mirrors detail.item_one's class; S-screens-23d 2026-12).
            'pending.item_one', 'playlist_detail.title', 'servers.badge_hub',
            'stats.cache_label',
            // '←→ ±10s' hint — key glyphs, arrows, and numbers carry no prose;
            // mirrored byte-for-byte (S-playback-41 2026-12).
            'cast.hint_seek',
            // '{brand}' pass-through — the product brand rides in as a
            // parameter, never baked prose (S-shell-20 · shell-052).
            'syncplay.modal_title',
            // 'Status' — the same Portuguese loanword (o status) in the libraries
            // scan-status table header; mirrors en byte-for-byte (S-admin-31c
            // 2026-12).
            'admin.libraries.col_status',
            // [S-admin-31cb] admin-fleet wave identities (measured): international tooling words
            // (Plugin/Plugins/Webhooks/Log(s)), spelling-identical Romance/Germanic
            // cognates (Type/Version/Name/Media/Status/Panel/item), the FFmpeg brand
            // prefix and the wire event-token placeholder, mirrored byte-for-byte.
            'admin.duplicates.items_one', 'admin.logs.title', 'admin.plugin_detail.crumb', 'admin.plugin_detail.title', 'admin.plugins.count_many', 'admin.plugins.count_one', 'admin.plugins.title', 'admin.transcoding.label_ffmpeg', 'admin.watch_history.col_status', 'admin.webhooks.placeholder_events', 'admin.webhooks.title',
            // [S-screens-048] the typed confirm tokens mirror en (see es).
            'confirm.word.delete', 'confirm.word.clear',
            // [S-screens-036] confirm.word.revoke / confirm.word.remove — the
            // revoke/remove gate tokens, same law: Latin key text typed on
            // any locale, mirrored byte-for-byte.
            'confirm.word.revoke', 'confirm.word.remove',
            // 'login' — the established Brazilian Portuguese software loanword
            // (o login), spelled identically to English; the auth flow label
            // mirrors en byte-for-byte (same class as 'adminmenu.logs' and
            // 'servers.badge_hub'; S-api-005 2026-12).
            'api.operation_login',
        ],
        'ja' => ['photo_viewer.exif_header', 'player.hint_sleep',
            // '←→ ±10s' hint — key glyphs, arrows, and numbers carry no prose;
            // mirrored byte-for-byte (S-playback-41 2026-12).
            'cast.hint_seek',
            // '{brand}' pass-through — the product brand rides in as a
            // parameter, never baked prose (S-shell-20 · shell-052).
            'syncplay.modal_title',
            // '  {rung}' — the pure placeholder token the live-rung chip's
            // brief form rides; the rung id interpolates through it, so ja
            // mirrors en byte-for-byte (same class as syncplay.modal_title;
            // S-playback-054 [console-playback-072]).
            'player.chip_rung_brief',
            // [S-admin-31cb] admin-fleet wave identities (measured): international tooling words
            // (Plugin/Plugins/Webhooks/Log(s)), spelling-identical Romance/Germanic
            // cognates (Type/Version/Name/Media/Status/Panel/item), the FFmpeg brand
            // prefix and the wire event-token placeholder, mirrored byte-for-byte.
            'admin.transcoding.label_ffmpeg', 'admin.webhooks.placeholder_events',
            // ' (y/n)' — the Latin y/n key affordance: Japanese software
            // convention mirrors the letter pair byte-for-byte; the gate's
            // prose around it is kana (S-cadmin-047).
            'confirm.yn_suffix',
            // [S-screens-048] the typed confirm tokens ride the same law as
            // ' (y/n)': the word is Latin key text the user types, mirrored
            // byte-for-byte into ja.
            'confirm.word.delete', 'confirm.word.clear',
            // [S-screens-036] confirm.word.revoke / confirm.word.remove — the
            // revoke/remove gate tokens, same law: Latin key text typed on
            // any locale, mirrored byte-for-byte.
            'confirm.word.revoke', 'confirm.word.remove',
        ],
    ];

    /**
     * The established host-role term per catalog as a case-insensitive
     * pattern (Italian software convention keeps the English loanword
     * 'host', as ja keeps ホスト and de the compound Gruppenhost — one
     * uniform term across each catalog).
     *
     * @var array<string, string>
     */
    private const HOST_ROLE_TERMS = [
        'es' => '/anfitri[oó]n/iu',
        'fr' => '/h[oô]te/iu',
        'de' => '/host/iu',
        'it' => '/\bhost\b/iu',
        'pt-br' => '/anfitri[ãa]o/iu',
        'ja' => '/ホスト/u',
    ];

    /**
     * Each catalog's stem for GUEST (morphological net: it ospite/ospiti).
     * None of these may match a value whose English counterpart does not
     * say "guest" (review console__copywriter M-CONSOLE-08 found it.php
     * inverting exactly this).
     *
     * @var array<string, string>
     */
    private const GUEST_ROLE_TERMS = [
        'es' => '/hu[eé]spd/iu',
        'fr' => '/invit/iu',
        'de' => '/gast/iu',
        'it' => '/ospit/iu',
        'pt-br' => '/h[oó]sped/iu',
        'ja' => '/ゲスト/u',
    ];

    /**
     * The established "missing" term per catalog (morphological nets: de
     * fehlt/fehlen/Fehlende, es que falta/que faltan/faltante ...). Every
     * value whose English says "missing" must carry it — review
     * console__copywriter M-CONSOLE-09 found es.php inverting the term.
     *
     * @var array<string, string>
     */
    private const MISSING_TERMS = [
        'es' => '/que falt|faltante/iu',
        'fr' => '/manquant/iu',
        'de' => '/fehl/iu',
        'it' => '/mancant/iu',
        'pt-br' => '/faltant/iu',
        'ja' => '/欠落/u',
    ];

    /**
     * Each catalog's stems for UNWATCHED ("left to watch") — the inversion
     * M-CONSOLE-09 cured. None may appear in a value whose English
     * counterpart does not say "unwatched"; en.php currently never does, so
     * these are absolute tripwires. The loose pt-br '[aà] assistir' form is
     * deliberately absent: it collides with the benign 'comece a assistir'
     * copy in recommendations.empty (probed at 0ea9bdf), so pt-br pins its
     * explicit não-assistido/por-assistir phrasings only.
     *
     * @var array<string, string>
     */
    private const UNWATCHED_TERMS = [
        'es' => '/sin\s+ver|no\s+visto/iu',
        'fr' => '/non\s+vu|[àa]\s+voir/iu',
        'de' => '/ungesehen|nicht\s+gesehen/iu',
        'it' => '/non\s+visto|da\s+vedere/iu',
        'pt-br' => '/n[ãa]o\s+assistido|por\s+assistir/iu',
        'ja' => '/未視聴/u',
    ];

    /**
     * The established "group" family term per catalog, taken from the
     * majority sibling usage across each syncplay.* key cluster
     * (review console__copywriter M-CONSOLE-10: group_limit_reached
     * invented a sixth synonym for the group in EVERY non-en catalog —
     * de 'Watch-Parties' vs 'synchronisierte Gruppe', es 'salas de
     * visionado' vs 'grupo de visionado', fr 'soirées synchronisées' vs
     * 'groupe synchronisé', it 'sale di visione' vs 'gruppo di visione',
     * ja 'ウォッチパーティ' vs 'ウォッチグループ', pt-br 'sessões
     * sincronizadas' vs 'grupo de exibição').
     *
     * @var array<string, string>
     */
    private const GROUP_FAMILY_TERMS = [
        'es' => '/\bgrupos?\s+de\s+visionado/iu',
        'fr' => '/\bgroupes?\s+synchronis[ée]/iu',
        'de' => '/\bsynchronisierte[nr]?\s+Gruppen?/iu',
        'it' => '/\bgrupp[oi]\s+di\s+visione/iu',
        'pt-br' => '/\bgrupos?\s+de\s+exibi[cç][aã]o/iu',
        'ja' => '/ウォッチグループ/u',
    ];

    /**
     * The invented outlier synonyms from the same census — each family is
     * bound to group_limit_reached alone and has zero legitimate use
     * anywhere in its catalog (pt-br's net is deliberately the compound
     * 'sessões sincronizadas': the bare 'sessão' stem is the legitimate
     * 'session' term in auth.session_expired and 'sincronização' the
     * 'sync error' term in syncplay.unknown_error, both probed at the
     * parent catalogs; it's bare 'sala' likewise appears nowhere else).
     *
     * @var array<string, string>
     */
    private const GROUP_OUTLIER_TERMS = [
        'es' => '/\bsalas?\s+de\s+visionado/iu',
        'fr' => '/\bsoir[ée]e/iu',
        'de' => '/watch[\s-]*parti/iu',
        'it' => '/\bsale?\s+di\s+visione/iu',
        'pt-br' => '/sess[õo]es?\s+sincronizad/iu',
        'ja' => '/ウォッチパーティ/u',
    ];

    /** @var array<string, array<string, string>> locale => catalog, lazily loaded */
    private array $catalogs = [];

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

    /**
     * @return array<string, array{0: string}>
     */
    public static function localeRows(): array
    {
        $rows = [];
        foreach (self::LOCALES as $locale) {
            $rows[$locale] = [$locale];
        }

        return $rows;
    }

    #[DataProvider('localeRows')]
    public function testKeySetMatchesEnglishExactlyIncludingOrder(string $locale): void
    {
        self::assertSame(
            array_keys($this->catalog('en')),
            array_keys($this->catalog($locale)),
            "$locale: key set/order drifted from en.php"
        );
    }

    #[DataProvider('localeRows')]
    public function testPlaceholderTokensMatchEnglishPerKey(string $locale): void
    {
        foreach ($this->catalog('en') as $key => $enValue) {
            self::assertSame(
                self::placeholders($enValue),
                self::placeholders($this->catalog($locale)[$key]),
                "$locale: $key placeholder tokens differ from en"
            );
        }
    }

    #[DataProvider('localeRows')]
    public function testNoEmptyValues(string $locale): void
    {
        foreach ($this->catalog($locale) as $key => $value) {
            self::assertNotSame('', trim($value), "$locale: $key is empty");
        }
    }

    #[DataProvider('localeRows')]
    public function testEnglishLeftoversEqualWhitelistExactly(string $locale): void
    {
        $identical = [];
        foreach ($this->catalog('en') as $key => $enValue) {
            if ($this->catalog($locale)[$key] === $enValue) {
                $identical[] = $key;
            }
        }

        $expected = self::EN_IDENTITY_WHITELIST[$locale];
        sort($identical);
        sort($expected);
        self::assertSame($expected, $identical, "$locale: untranslated values outside the whitelist");
    }

    #[DataProvider('localeRows')]
    public function testLeadingWhitespaceStructureMatchesEnglish(string $locale): void
    {
        foreach ($this->catalog('en') as $key => $enValue) {
            self::assertSame(
                self::leadingWhitespace($enValue),
                self::leadingWhitespace($this->catalog($locale)[$key]),
                "$locale: $key leading whitespace differs from en (layout-sensitive)"
            );
        }
    }

    /**
     * ja values that are translation-free glyph/whitespace tokens (the sleep
     * countdown is '  z ⏰ ' + a number in every locale, review M-CONSOLE-64)
     * — exempt from the "contains CJK" law, same family as the EN-identity
     * whitelist above. 'photo_viewer.exif_header' joins it as the international
     * protocol acronym EXIF, rendered as Latin initials by Japanese media
     * software (S-screens-23b; the sentence around it still carries CJK).
     *
     * @var list<string>
     */
    private const JA_GLYPH_ONLY_KEYS = ['photo_viewer.exif_header', 'player.hint_sleep',
        // '←→ ±10s' hint — pure arrows/digits carry no prose to translate
        // (S-playback-41 2026-12).
        'cast.hint_seek',
        // '  {rung}' — the live-rung chip's brief form is the pure placeholder
        // token; the rung id interpolates through it, so it carries no kana of
        // its own (same class as syncplay.modal_title; S-playback-054).
        'player.chip_rung_brief',
        // '{brand}' — the product brand parameter passes through with no
        // kana of its own (S-shell-20 · shell-052; same class as
        // player.hint_sleep).
        'syncplay.modal_title',
        // 'FFmpeg: ' — the international tool brand prefix mirrored byte-for-byte
        // into ja (same class as player.hint_sleep); 'media.added,
        // media.updated' — the wire event-token placeholder, protocol strings
        // that are never prose in any locale ([S-admin-31cb] 2026-12).
        'admin.transcoding.label_ffmpeg', 'admin.webhooks.placeholder_events',
        // ' (y/n)' — the Latin y/n key affordance mirrored into ja (Japanese
        // software convention keeps the letter pair); the gate's kana prose
        // rides its sibling keys (S-cadmin-047).
        'confirm.yn_suffix',
        // [S-screens-048] the typed confirm tokens ('delete' / 'clear') are
        // Latin key text typed on any locale — same class as confirm.yn_suffix.
        'confirm.word.delete', 'confirm.word.clear',
        // [S-screens-036] the revoke/remove gate tokens — Latin key text
        // typed on any locale, mirrored byte-for-byte (same law).
        'confirm.word.revoke', 'confirm.word.remove',
    ];

    public function testJapaneseCatalogContainsJapanese(): void
    {
        foreach ($this->catalog('ja') as $key => $value) {
            if (in_array($key, self::JA_GLYPH_ONLY_KEYS, true)) {
                continue;
            }

            self::assertSame(
                1,
                preg_match('/[\x{3040}-\x{30FF}\x{4E00}-\x{9FFF}]/u', $value),
                "ja: $key has no CJK characters"
            );
        }
    }

    public function testLatinCatalogsContainNoAccidentalJapanese(): void
    {
        foreach (['es', 'fr', 'de', 'it', 'pt-br'] as $locale) {
            foreach ($this->catalog($locale) as $key => $value) {
                self::assertSame(
                    0,
                    preg_match('/[\x{3040}-\x{30FF}]/u', $value),
                    "$locale: $key unexpectedly contains kana"
                );
            }
        }
    }

    #[DataProvider('localeRows')]
    public function testCatalogHasNoDuplicateKeyLiterals(string $locale): void
    {
        $source = (string) file_get_contents(__DIR__ . "/../../resources/lang/$locale.php");
        // [S-shell-18] 3-segment keys (keys.section.* / keys.row.*) shipped
        // with the KeyReference catalog; the old 2-segment pattern silently
        // skipped them, so the parsed count no longer matched the array count.
        preg_match_all("/^    '([a-z0-9_]+(?:\.[a-z0-9_]+)+)'/m", $source, $matches);

        self::assertSame(
            count($matches[1]),
            count(array_unique($matches[1])),
            "$locale: duplicate key literal in file"
        );
        self::assertCount(count($this->catalog($locale)), $matches[1], "$locale: parsed key count != array count");
    }

    /**
     * Both-directions host/guest semantic guard derived from en.php:
     * (1) every value whose English says "host" must carry that locale's
     * host term; (2) a locale's guest term may only appear where the
     * English value itself says "guest" — or where the English says
     * "invite": French and kin render 'invite' with the same invit- stem
     * as 'invité' (guest), so an English 'Invite' makes the locale stem
     * legitimate (the net targets role mistranslations, not the
     * invite-links feature; CU-009 palette.invite_links exposure).
     */
    #[DataProvider('localeRows')]
    public function testHostRoleStringsSayHostAndNeverTheGuestTerm(string $locale): void
    {
        foreach ($this->catalog('en') as $key => $enValue) {
            $value = $this->catalog($locale)[$key];

            if (preg_match('/\bhost\b/i', $enValue) === 1) {
                self::assertMatchesRegularExpression(
                    self::HOST_ROLE_TERMS[$locale],
                    $value,
                    "$locale: $key inverts the host role (expected host term)"
                );
            }

            if (
                preg_match('/\bguest\b/i', $enValue) !== 1
                && preg_match('/\binvit/i', $enValue) !== 1
            ) {
                self::assertDoesNotMatchRegularExpression(
                    self::GUEST_ROLE_TERMS[$locale],
                    $value,
                    "$locale: $key uses a guest term where English says no guest"
                );
            }
        }
    }

    /**
     * Both-directions missing/unwatched semantic guard derived from en.php
     * (review console__copywriter M-CONSOLE-09):
     * (1) every value whose English says "missing" must carry that locale's
     * established missing term — es had rendered the missing-episodes
     * warning as 'episodio sin ver' ('episode left to watch'), contradicting
     * its own correct 'los episodios que faltan' one section above;
     * (2) a locale's unwatched term may only appear where the English value
     * itself says "unwatched".
     */
    #[DataProvider('localeRows')]
    public function testMissingEpisodeStringsSayMissingAndNeverUnwatched(string $locale): void
    {
        foreach ($this->catalog('en') as $key => $enValue) {
            $value = $this->catalog($locale)[$key];

            if (preg_match('/\bmissing\b/i', $enValue) === 1) {
                self::assertMatchesRegularExpression(
                    self::MISSING_TERMS[$locale],
                    $value,
                    "$locale: $key says 'missing' in English but not in $locale"
                );
            }

            if (preg_match('/\bunwatched\b/i', $enValue) !== 1) {
                self::assertDoesNotMatchRegularExpression(
                    self::UNWATCHED_TERMS[$locale],
                    $value,
                    "$locale: $key uses an unwatched term where English says nothing unwatched"
                );
            }
        }
    }

    /**
     * Group-family guard for the M-CONSOLE-10 outlier key:
     * syncplay.group_limit_reached must carry the catalog's own
     * established group term, and the invented synonym family must
     * appear nowhere in that catalog at all. The present-side is pinned
     * to this one key rather than derived en-wide because several
     * sibling keys use legitimate anaphoric shortening (fr not_host
     * 'du groupe', de same_host 'Gruppenhost') — the en-wide present-side
     * lives in testSyncplayWatchGroupLinesCarryTheCatalogsGroupTerm below, scoped
     * to the keys whose English itself says "watch group".
     */
    #[DataProvider('localeRows')]
    public function testGroupLimitReachedUsesTheCatalogsOwnGroupTerm(string $locale): void
    {
        $value = $this->catalog($locale)['syncplay.group_limit_reached'];

        self::assertMatchesRegularExpression(
            self::GROUP_FAMILY_TERMS[$locale],
            $value,
            "$locale: syncplay.group_limit_reached does not carry the catalog's established group term"
        );
    }

    /**
     * Glossary law across the whole syncplay.* cluster (CON-19 / CON-28):
     * wherever the English value names the watch group in full, the
     * locale value must carry that catalog's established group term —
     * the error lines and the SyncPlay modal's syncplay.modal_* lines
     * alike. Bare anaphoric "group" in English (the group host, in the
     * group) stays free to shorten (fr 'du groupe', de 'Gruppenhost').
     * Before this law de join_failed/leave_failed said bare 'Gruppe' and
     * ja not_in_group bare 'グループ' where en says "watch group".
     */
    #[DataProvider('localeRows')]
    public function testSyncplayWatchGroupLinesCarryTheCatalogsGroupTerm(string $locale): void
    {
        $checked = 0;
        foreach ($this->catalog('en') as $key => $enValue) {
            if (!str_starts_with($key, 'syncplay.') || preg_match('/\bwatch groups?\b/i', $enValue) !== 1) {
                continue;
            }
            ++$checked;
            self::assertMatchesRegularExpression(
                self::GROUP_FAMILY_TERMS[$locale],
                $this->catalog($locale)[$key],
                "$locale: $key names the watch group without the catalog's established group term"
            );
        }

        self::assertGreaterThanOrEqual(13, $checked, 'the en syncplay.* watch-group census shrank — law went vacuous');
    }

    /**
     * en side of the same law: the current en.php term is "watch group"
     * (owner IA ruling room-vs-watch-group is estate-open; flip both the
     * catalogs and this pin together when it lands) — no syncplay.* line
     * may call it a room.
     */
    public function testEnglishSyncplayCopyNeverCallsTheGroupARoom(): void
    {
        foreach ($this->catalog('en') as $key => $enValue) {
            if (str_starts_with($key, 'syncplay.')) {
                self::assertDoesNotMatchRegularExpression('/\brooms?\b/i', $enValue, "en: $key says room");
            }
        }
    }

    /**
     * Absolute tripwire: no value in any catalog may carry that locale's
     * invented group synonym (the family M-CONSOLE-10 cured; it belongs
     * to no key).
     */
    #[DataProvider('localeRows')]
    public function testInventedGroupSynonymsAppearNowhereInCatalog(string $locale): void
    {
        foreach ($this->catalog($locale) as $key => $value) {
            self::assertDoesNotMatchRegularExpression(
                self::GROUP_OUTLIER_TERMS[$locale],
                $value,
                "$locale: $key uses an invented group synonym for the watch group"
            );
        }
    }

    // ---- loader integration -------------------------------------------

    #[DataProvider('localeRows')]
    public function testTranslateReturnsLocaleValueAfterSetLocale(string $locale): void
    {
        Lang::t('recommendations.title'); // registers the real catalog directory

        T::setLocale($locale);
        self::assertSame($this->catalog($locale)['recommendations.title'], Lang::t('recommendations.title'));
        self::assertSame($this->catalog($locale)['detail.load_failed'], Lang::t('detail.load_failed'));
    }

    public function testInterpolationWorksInEveryLocale(): void
    {
        Lang::t('recommendations.title');

        foreach (self::LOCALES as $locale) {
            T::setLocale($locale);
            $rendered = Lang::t('detail.more_cast', ['count' => 7]);

            self::assertStringNotContainsString('{count}', $rendered, "$locale: {count} not interpolated");
            self::assertStringContainsString('7', $rendered, "$locale: interpolated count missing in '$rendered'");
        }
    }

    public function testBrazilianPortugueseResolvesFromPosixShapeToCatalog(): void
    {
        // The headline pt_BR story, end to end: env shape → code → pt-br.php.
        Lang::t('recommendations.title');
        T::setLocale(Locale::resolve('pt_BR.UTF-8'));

        self::assertSame('Para você', Lang::t('recommendations.title'));
    }

    public function testJapaneseRegionVariantReachesJaCatalog(): void
    {
        Lang::t('recommendations.title');
        T::setLocale(Locale::resolve('JA_JP'));

        self::assertSame('おすすめ', Lang::t('recommendations.title'));
    }

    public function testMissingKeysFallBackToEnglishPerKeyWithinLocale(): void
    {
        // Pin the vendor loader's per-key fallback: a locale file that only
        // translates SOME keys must still yield the English value for the
        // rest. This is what lets a locale lag en.php during translation
        // work — and why the key-drift guard fails CI on it instead.
        $dir = (string) realpath(sys_get_temp_dir()) . '/phlix-lang-fixture-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);
        copy(__DIR__ . '/../../resources/lang/en.php', "$dir/en.php");
        file_put_contents("$dir/es.php", "<?php\n\nreturn ['recommendations.title' => 'Título parcial'];\n");

        try {
            T::reset();
            T::register('phlix', $dir);
            T::setLocale('es');

            self::assertSame('Título parcial', T::translate('phlix.recommendations.title'));
            // Key missing from es.php → falls back to the en.php value, not the raw key.
            self::assertSame('Loading…', T::translate('phlix.detail.loading'));
            // Key missing everywhere → the raw namespaced key surfaces visibly.
            self::assertSame('phlix.ghost.key', T::translate('phlix.ghost.key'));
        } finally {
            foreach ((glob("$dir/*.php") ?: []) as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testUnsupportedLocaleFallsBackToEnglishCatalog(): void
    {
        Lang::t('recommendations.title');
        T::setLocale(Locale::resolve('zh_CN.UTF-8'));

        self::assertSame('For You', Lang::t('recommendations.title'));
    }

    // ---- hint format doctrine [CU-013: review console__copywriter #6-#9, console__writer #12] ----

    /**
     * All seven catalogs, English first (en.php is the format SSOT whose
     * doctrine comment reads "spaces separate tokens, the key glyph stays
     * untranslated, only the word moves").
     *
     * @return list<string>
     */
    private function hintLocales(): array
    {
        return ['en', ...self::LOCALES];
    }

    /**
     * recommendations.hint drifted into a per-locale colon form ('Q: Zurück …')
     * while every other hint line kept the house space format, and the glyphs
     * were restated uppercase (Q/X) although the en reference — and the bound
     * lowercase keys — print q/x. Pin the house shape across all seven.
     */
    public function testRecommendationsHintKeepsTheHouseSpaceFormatInEveryLocale(): void
    {
        foreach ($this->hintLocales() as $locale) {
            $value = $this->catalog($locale)['recommendations.hint'];

            $tokens = explode('      ', $value);
            self::assertCount(
                4,
                $tokens,
                $locale . ': recommendations.hint must join exactly four tokens with the house six-space gap'
                    . ' (a colon form or a drifted gap reopens CU-013 — review console__copywriter #6/#8).'
            );

            foreach (['q/Esc', '↑↓', '↵', 'x'] as $index => $glyph) {
                self::assertStringStartsWith(
                    $glyph . '  ',
                    $tokens[$index],
                    $locale . ": recommendations.hint token " . ($index + 1) . " must open with the bound"
                        . " glyph '" . $glyph . "' + two spaces — lowercase, untranslated (review #7)."
                );
            }

            self::assertStringNotContainsString(
                ':',
                $value,
                $locale . ': recommendations.hint carries a colon again — the space format is the house doctrine.'
            );
        }
    }

    /**
     * Back-hint law [S-playback-017, finding console-playback-057]: one
     * affordance, three spellings. PlayerScreen's status rail said '  q back',
     * its plain/preparing/error frames said 'Esc  back', and cast and
     * recommendations said 'q/Esc  back' — while all three screens bind Esc
     * AND q/Q (PlayerScreen.php's back arm, CastScreen.php's,
     * RecommendationsScreen.php's), so every lone-key row advertised less than
     * the screen accepts. One wording per locale from now on: the 'q/Esc'
     * chord plus that locale's own back word, and the word must be the SAME
     * word in every row of the cluster.
     */
    public function testTheBackHintChordIsSpelledOneWayAcrossThePlaybackCluster(): void
    {
        $rows = [
            'player.hint_back',
            'player.esc_back',
            'player.error_hint',
            'player.up_next_banner_one',
            'player.up_next_banner_many',
            'cast.hint_back',
            'cast.picker_hint',
            'recommendations.hint',
            'recommendations.error_hint',
        ];

        foreach ($this->hintLocales() as $locale) {
            $words = [];

            foreach ($rows as $key) {
                $value = $this->catalog($locale)[$key];

                self::assertSame(
                    1,
                    preg_match('/q\/Esc\s+(\S+)/u', $value, $m),
                    "$locale: $key must advertise the shared 'q/Esc  <word>' back chord — the screen"
                        . ' binds both keys, so a lone-key row under-publishes the affordance.',
                );
                $words[$key] = $m[1];
            }

            self::assertCount(
                1,
                array_unique($words),
                "$locale: the back hint drifted into per-row spellings again: "
                    . json_encode($words, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            );
        }
    }

    /**
     * detail.actions_hint joined its two tokens with 2/3/4/8 spaces per locale;
     * every sibling multi-key hint line uses the house 6. Pin it.
     */
    public function testDetailActionsHintCarriesTheHouseSixSpaceGapInEveryLocale(): void
    {
        foreach ($this->hintLocales() as $locale) {
            $value = $this->catalog($locale)['detail.actions_hint'];

            $tokens = explode('      ', $value);
            self::assertCount(
                2,
                $tokens,
                $locale . ': detail.actions_hint must join its two tokens with exactly six spaces'
                    . ' (2/3/4/8-space gaps drifted per locale — review console__copywriter #8).'
            );

            self::assertStringStartsWith(
                '▶  p  ',
                $tokens[0],
                $locale . ': detail.actions_hint opens with the ▶/p glyph pair.'
            );
            self::assertStringStartsWith(
                'Esc  ',
                $tokens[1],
                $locale . ': detail.actions_hint second token opens with the Esc glyph.'
            );
        }
    }

    /**
     * The ja catalog mixed ASCII ': ' fragments with the full-width '：' the
     * '監督：' precedent established (review console__copywriter #9): Japanese
     * labels and punctuated fragments now carry full-width colons. The colon
     * in browse.no_libraries_admin stays ASCII on purpose — there the character
     * IS a key glyph, not punctuation, and its hint-honesty rails pin it.
     */
    public function testJapanesePunctuationUsesFullWidthColons(): void
    {
        $ja = $this->catalog('ja');

        foreach (
            [
                'detail.rating_save_failed',
                'filter.search_label',
                'filter.sort_label',
                'filter.order_label',
                'filter.genre_label',
            ] as $key
        ) {
            self::assertStringEndsWith(
                '：',
                $ja[$key],
                "ja: '{$key}' must end with the full-width colon — the '監督：' precedent (review #9)."
            );
            self::assertStringNotContainsString(
                ': ',
                $ja[$key],
                "ja: '{$key}' mixes an ASCII colon+space fragment into a full-width catalog (review #9)."
            );
        }
    }

    /**
     * CON-20: the empty-library admin hint names the palette entry and the
     * Libraries section by placeholder, so it always matches the on-screen
     * menu wording in every locale.
     */
    public function testNoLibrariesAdminSentenceMatchesOnScreenMenuInEveryLocale(): void
    {
        foreach (['en', 'de', 'es', 'fr', 'it', 'pt-br', 'ja'] as $locale) {
            $cat = $this->catalog($locale);
            self::assertStringContainsString('{admin}', $cat['browse.no_libraries_admin'], $locale);
            self::assertStringContainsString('{libraries}', $cat['browse.no_libraries_admin'], $locale);
            $sentence = strtr($cat['browse.no_libraries_admin'], [
                '{admin}' => $cat['palette.admin'],
                '{libraries}' => $cat['adminmenu.libraries'],
            ]);
            self::assertStringContainsString($cat['palette.admin'] . ' → ' . $cat['adminmenu.libraries'], $sentence, $locale);
            self::assertStringNotContainsString('{', $sentence, $locale);
        }
    }

    // ---- helpers --------------------------------------------------------

    /**
     * @return array<string, string>
     */
    private function catalog(string $locale): array
    {
        if (!isset($this->catalogs[$locale])) {
            /** @var array<string, string> $data */
            $data = require __DIR__ . "/../../resources/lang/$locale.php";
            $this->catalogs[$locale] = $data;
        }

        return $this->catalogs[$locale];
    }

    /**
     * @return list<string>
     */
    private static function placeholders(string $value): array
    {
        preg_match_all('/\{[a-z_]+\}/', $value, $matches);

        return $matches[0];
    }

    private static function leadingWhitespace(string $value): string
    {
        return (string) preg_match('/^\s*/u', $value, $m) ? $m[0] : '';
    }
}
