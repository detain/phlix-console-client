<?php

declare(strict_types=1);

/**
 * Hardcoded-string guard for the converted i18n surface [S-screens-27].
 *
 * Scope: the WHOLE non-admin src/Screen group plus src/Ui/FilterBar.php and
 * src/Ui/KeyReference.php (70 files). The file list below is pinned to the
 * directory census by tests/Docs/I18nGuardScopeTest.php: a new non-admin
 * screen (or a rename/delete) reddens that test until the list follows, so
 * the guard can no longer lag the group it protects. Admin screens stay with
 * the admin waves and the remaining src/Ui widgets with their own waves —
 * both populations are counted in docs/i18n.md, not scanned here.
 *
 * Surface: both quote forms. Complete literals (T_CONSTANT_ENCAPSED_STRING,
 * single- and double-quoted) are scanned, and since [S-screens-27] so are the
 * text fragments of INTERPOLATED double-quoted strings
 * (T_ENCAPSED_AND_WHITESPACE): prose hidden around {$variables} is exactly
 * the shape that slipped the single-quote-only era. Detection is structural —
 * a literal is flagged only when it reads like display prose AND is not an
 * argument of a Lang:: call (translation keys stay keys).
 *
 * Ratchet: $ratchetKeeps is the disclosed baseline — every remaining flagged
 * literal as an exact (file, value) pair with its row-level keep reason,
 * mirrored in the docs "Guard Keeps" ledger. A flag is skipped only when its
 * pair is in the ratchet, so a NEW display literal fails the guard until it is
 * either localized or explicitly disclosed here. Stale keeps (entries that
 * match nothing anymore) also fail the guard: the ratchet only shrinks on
 * purpose, never by rot.
 *
 * Exit 0 = clean scope; exit 1 = new flags and/or stale keeps.
 */

$repoRoot = dirname(__DIR__);

$files = [
    'src/Screen/AlbumScreen.php',
    'src/Screen/ArtistAlbumsScreen.php',
    'src/Screen/AudiobookDetailScreen.php',
    'src/Screen/AudiobooksScreen.php',
    'src/Ui/KeyReference.php',
    'src/Screen/BookDetailScreen.php',
    'src/Screen/BooksScreen.php',
    'src/Screen/Breadcrumbed.php',
    'src/Screen/BrowseScreen.php',
    'src/Screen/CapturesSlash.php',
    'src/Screen/CastScreen.php',
    'src/Screen/CollectionPendingAction.php',
    'src/Screen/CollectionsScreen.php',
    'src/Screen/ComposesHintBars.php',
    'src/Screen/DetailScreen.php',
    'src/Screen/FavoritesScreen.php',
    'src/Screen/FederationSharesScreen.php',
    'src/Screen/GateBusyStates.php',
    'src/Screen/GridSweep.php',
    'src/Screen/HistoryClearPendingAction.php',
    'src/Screen/HostsConfirmGate.php',
    'src/Screen/HostsTextInput.php',
    'src/Screen/HubListWindow.php',
    'src/Screen/InviteLinksScreen.php',
    'src/Screen/KeyHelpScreen.php',
    'src/Screen/LibraryPendingAction.php',
    'src/Screen/LibraryScreen.php',
    'src/Screen/LineAligned.php',
    'src/Screen/LiveTvEditSession.php',
    'src/Screen/LiveTvPendingCreate.php',
    'src/Screen/LiveTvSection.php',
    'src/Screen/Loadable.php',
    'src/Screen/LoginScreen.php',
    'src/Screen/MusicArtistsScreen.php',
    'src/Screen/MusicScreen.php',
    'src/Screen/PairingWizard.php',
    'src/Screen/ParentalControlsScreen.php',
    'src/Screen/PhotoAlbumScreen.php',
    'src/Screen/PhotoViewerScreen.php',
    'src/Screen/PhotosScreen.php',
    'src/Screen/PlayerScreen.php',
    'src/Screen/PlaylistCreateState.php',
    'src/Screen/PlaylistDetailScreen.php',
    'src/Screen/PlaylistPendingAction.php',
    'src/Screen/PlaylistsScreen.php',
    'src/Screen/PosterAccept.php',
    'src/Screen/PosterFetchPolicy.php',
    'src/Screen/RailStack.php',
    'src/Screen/RecommendationsScreen.php',
    'src/Screen/RegisterScreen.php',
    'src/Screen/ResizesTo.php',
    'src/Screen/ResolvesUrls.php',
    'src/Screen/RetriesFailedLoad.php',
    'src/Screen/RowMemoized.php',
    'src/Screen/SearchScreen.php',
    'src/Screen/SelectsNext.php',
    'src/Screen/SelectsPrevious.php',
    'src/Screen/ServerScreen.php',
    'src/Screen/ServersScreen.php',
    'src/Screen/SettingsScreen.php',
    'src/Screen/SharedWithMeScreen.php',
    'src/Screen/Shimmering.php',
    'src/Screen/ShimmeringScreen.php',
    'src/Screen/StatsScreen.php',
    'src/Screen/TakesModifierChords.php',
    'src/Screen/Teardownable.php',
    'src/Screen/Themed.php',
    'src/Screen/ThemedScreen.php',
    'src/Screen/TranslatesAuthErrors.php',
    'src/Screen/WatchHistoryScreen.php',
    'src/Screen/WindowedList.php',
    'src/Ui/FilterBar.php',

];

/**
 * Technical strings that are not user-facing prose (array keys, sort
 * directions, single-key chords, HTTP verbs, encoding names, ...). Key
 * glyphs in src/Ui/KeyReference.php column 0 land here deliberately.
 *
 * @var list<string>
 */
$knownTechnical = [
    'name', 'year', 'rating', 'date_added', 'runtime',
    'asc', 'desc',
    'p', 'P', 's', 'S', 'C', 'r', 'R', 'f', 'F',
    'w', 'W', 'd', 'D', 'q', 'Q', 'k', 'j',
    'en', 'utf', 'UTF', 'json',
    'true', 'false', 'null',
    'view', 'init', 'update', 'boot', 'render', 'create',
    'GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD',
    'limit', 'offset', 'order', 'sort', 'type', 'mode',
    'recommendations', 'shuffled_ids', 'season', 'series', 'movie',
    'episode', 'item', 'user', 'admin', 'genre', 'artist',
    'tmdb', 'imdb', 'phlix', 'markdown', 'utf-8', 'ascii',
    'PgUp / PgDn', 'Home / End', 'Enter', 'Esc', 'Tab', 'Space',
    'Ctrl-C', 'Ctrl-Z', 'Ctrl-K or :', 'q or Esc',
    'Shift', 'q / Q / Esc', 'Tab / ←→ / c / Esc',
];

/**
 * Disclosed ratchet baseline [S-screens-27]: file basename => flagged literal
 * (after quote-stripping/escape-processing) => keep reason. Measured on the
 * 70-file scope with the detectors above: 127 flagged instances, 119 unique
 * pairs, every row classified in docs/i18n.md ("Guard Keeps").
 *
 * @var array<string, array<string, string>>
 */
$ratchetKeeps = [
    'AlbumScreen.php' => [
        "\n\n  No tracks on this album." => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
    ],
    'ArtistAlbumsScreen.php' => [
        "\n  Loading albums…" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
        "\n  No albums by " => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
    ],
    'BookDetailScreen.php' => [
        "\n  Loading…" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
    ],
    'BooksScreen.php' => [
        'Could not load more books.' => 'load-more failure toast — screen-local by design [S-screens-24 era]',
    ],
    'BrowseScreen.php' => [
        '↑↓  library      ⏎  open      H  history      P  playlists      Tab  rails      q  quit' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        '↑↓  library' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        '⏎  open' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        'H  history' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        'P  playlists' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        'Tab  rails' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        'q  quit' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        '↑↓  rails' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        '←→  items' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        'Tab  menu' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        'a  filter(' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        'R  refresh' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        's  shuffle' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        'u  up-next' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        '[ ]  page' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        '↑↓  rails      ←→  items      ⏎  open      Tab  menu      a  filter(' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        ')      R  refresh      s  shuffle      u  up-next      [ ]  page      q  quit' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
    ],
    'CastScreen.php' => [
        'Press r to rescan.' => 'single-source law: CastScreen::RESCAN_PROMPT pinned against Lang keys by TranslatorTest',
    ],
    'CollectionPendingAction.php' => [
        'DELETE collection \'' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        '\'? This action cannot be undone. Type \'delete\' to confirm: ' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        'Confirm action on collection \'' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
    ],
    'CollectionsScreen.php' => [
        'q/Esc  back      ↑↓  navigate      ⏎  open      d  delete      n  new' => 'reflection-pinned HINT/ERROR_HINT constants',
        'r  retry      q/Esc  back' => 'reflection-pinned HINT/ERROR_HINT constants',
        "\n\n  Loading collections…\n\n" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
        "\n\n  No collections yet." => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
    ],
    'ComposesHintBars.php' => [
        '↑↓  navigate' => 'trait hint segment (ComposesHintBars) — reflection-bound composed hint bars',
        '⏎  open' => 'trait hint segment (ComposesHintBars) — reflection-bound composed hint bars',
        'd  delete' => 'trait hint segment (ComposesHintBars) — reflection-bound composed hint bars',
        'n  new' => 'trait hint segment (ComposesHintBars) — reflection-bound composed hint bars',
    ],
    'DetailScreen.php' => [
        'Shuffled ' => 'composed half of interpolated display sentence (download/subtitle/shuffle notifications, built around variables)',
        ' tracks' => 'composed half of interpolated display sentence (download/subtitle/shuffle notifications, built around variables)',
        'Download complete: ' => 'composed half of interpolated display sentence (download/subtitle/shuffle notifications, built around variables)',
        ') saved to ' => 'composed half of interpolated display sentence (download/subtitle/shuffle notifications, built around variables)',
        'Download failed: ' => 'composed half of interpolated display sentence (download/subtitle/shuffle notifications, built around variables)',
        'Found ' => 'composed half of interpolated display sentence (download/subtitle/shuffle notifications, built around variables)',
        ' subtitle candidate(s)' => 'composed half of interpolated display sentence (download/subtitle/shuffle notifications, built around variables)',
        'Subtitle search failed: ' => 'composed half of interpolated display sentence (download/subtitle/shuffle notifications, built around variables)',
        ' as ' => 'composed half of interpolated display sentence (download/subtitle/shuffle notifications, built around variables)',
    ],
    'FavoritesScreen.php' => [
        "\n\n  Loading favorites…\n\n" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
        "\n\n  No favorites yet.\n  Open an item and press F to add it here!" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
    ],
    'FederationSharesScreen.php' => [
        '↑↓  navigate' => 'reflection-pinned navigate hint segment',
        "\n\n  Loading outgoing shares…\n\n" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
        "\n\n  You have not shared any library with another hub.\n" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
        "\n\n  ⚠ REVOKE outgoing share '" => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        "  This action cannot be undone.\n" => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        '  Type \'revoke\' to confirm: ' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        'to ' => 'composed half of the share-target attribution line',
    ],
    'InviteLinksScreen.php' => [
        '↑↓  navigate' => 'help/error constants composed into the header bar by design',
        'c  create' => 'help/error constants composed into the header bar by design',
        'r  retry      q/Esc  back' => 'help/error constants composed into the header bar by design',
        "\n\n  Loading invite links…\n\n" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
        "\n\n  No invite links yet.\n" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
        "\n\n  ⚠ REVOKE invite link '" => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        "  This action cannot be undone.\n" => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        '  Type \'revoke\' to confirm: ' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        ' used' => 'composed half of the usage-count line',
    ],
    'LibraryPendingAction.php' => [
        'Delete library \'' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        '\'? This removes the library and ALL its items.' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        'Prune library \'' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        '\'? This removes items whose files are gone.' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        'Clear metadata for library \'' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        '\'? Metadata will be re-fetched on next scan.' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        'Clear artwork cache for library \'' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        '\'? Artwork will be re-downloaded on next match.' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        'DELETE ALL ITEMS in library \'' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        '\'? Every item is deleted. Type ' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        ' to confirm: ' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        'LibraryPendingAction: no prompt for action \'' => 'exception developer prose — never rendered as UI copy',
    ],
    'LibraryScreen.php' => [
        'Could not load more items.' => 'load-more failure toast — screen-local by design [S-screens-24 era]',
        '↑↓←→  move      A–Z  jump      /  filter      c  clear      s  shuffle      R  refresh      Esc  back' => 'docs-parsing law: HINT constant parsed from source by GridKeysDocsTest',
        'Shuffled ' => 'composed half of the interpolated shuffle-count toast',
        ' items' => 'composed half of the interpolated shuffle-count toast',
    ],
    'MusicArtistsScreen.php' => [
        'Could not load more artists.' => 'load-more failure toast — screen-local by design [S-screens-24 era]',
        "\n  Loading artists…" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
        "\n  No artists in this library." => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
    ],
    'ParentalControlsScreen.php' => [
        'Unknown section: ' => 'exception developer prose — never rendered as UI copy',
        'parental controls load' => 'error_log context noun (log-only surface)',
        'parental controls action' => 'error_log context noun (log-only surface)',
        'ParentalControlsScreen: a y/n gate never types' => 'exception developer prose — never rendered as UI copy',
        'ParentalControlsScreen: a delete gate must carry an int id payload.' => 'exception developer prose — never rendered as UI copy',
        'ParentalControlsScreen: no gate for action \'' => 'exception developer prose — never rendered as UI copy',
        'parental schedule delete-after-create failed: ' => 'error_log context noun (log-only surface)',
    ],
    'PlayerScreen.php' => [
        'This title has no playable source.' => 'single-source law: PlayerScreen::NO_PLAYABLE_SOURCE/PREPARE_FAILED pinned against Lang keys by TranslatorTest',
        'Could not prepare this title for playback.' => 'single-source law: PlayerScreen::NO_PLAYABLE_SOURCE/PREPARE_FAILED pinned against Lang keys by TranslatorTest',
        'AccessSchedule' => 'wire-matching tokens compared against server payload field names',
        'StreamLimit' => 'wire-matching tokens compared against server payload field names',
        'phlix-player: could not open a playback session after ' => 'error_log context line (log-only surface)',
        ' attempts: ' => 'error_log context line (log-only surface)',
        'Could not load rooms' => 'ExceptionSentences::composed() tail noun — the localized prefix comes from Lang::t syncplay ctx keys',
        'Could not create room' => 'ExceptionSentences::composed() tail noun — the localized prefix comes from Lang::t syncplay ctx keys',
    ],
    'PlaylistDetailScreen.php' => [
        "\n\n  Loading playlist…\n\n" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
    ],
    'PlaylistPendingAction.php' => [
        'DELETE playlist \'' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        '\'? This action cannot be undone. Type \'delete\' to confirm: ' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        'Confirm action on playlist \'' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
    ],
    'PlaylistsScreen.php' => [
        'q/Esc  back      ↑↓  navigate      ⏎  open      d  delete      n  new' => 'reflection-pinned HINT/ERROR_HINT constants',
        'r  retry      q/Esc  back' => 'reflection-pinned HINT/ERROR_HINT constants',
        "\n\n  Loading playlists…\n\n" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
        "\n\n  No playlists yet." => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
    ],
    'ServerScreen.php' => [
        'Enter a server URL.' => 'single-source law: ServerScreen::EMPTY_URL_ERROR pinned against Lang keys by TranslatorTest',
    ],
    'ServersScreen.php' => [
        'Cannot remove the active server.' => 'single-source law: ServersScreen::CANNOT_REMOVE_ACTIVE pinned against Lang keys by TranslatorTest',
        "\n\n  ⚠ REMOVE server '" => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        "'? This action cannot be undone.\n" => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        '  Type \'remove\' to confirm: ' => 'type-to-confirm prompt scaffold — multi-line confirm frames, catalog conversion is a follow-on wave [screens-032]',
        'a  add' => 'composed list-bar hint segments (ServersScreen, both bars)',
        'h  refresh' => 'composed list-bar hint segments (ServersScreen, both bars)',
        'r  remove' => 'composed list-bar hint segments (ServersScreen, both bars)',
    ],
    'SharedWithMeScreen.php' => [
        "\n\n  Loading shared libraries…\n\n" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
        'from ' => 'composed half of the shared-from attribution line',
    ],
    'StatsScreen.php' => [
        'stats overview' => 'error_log context noun (log-only surface)',
        "\n\n  Loading stats…" => 'state scaffold: loading/empty/retry frame — catalog conversion is a follow-on wave [screens-032]',
        "\n\n  Press r to retry." => 'state scaffold: loading/empty/retry frame — catalog conversion is a follow-on wave [screens-032]',
    ],
    'WatchHistoryScreen.php' => [
        "\n\n  Loading watch history…\n\n" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
        "\n\n  No watch history yet.\n  Start watching to build your history!" => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
        "\n  Esc  cancel" => 'composed overlay prompt line (built around the rendered item list)',
    ],
];

function tokenIdentity(array|string $token): int|string
{
    return is_array($token) ? $token[0] : $token;
}

function is_array_token(array|string $token): bool
{
    return is_array($token);
}

function isIgnorable(array|string $token): bool
{
    $id = tokenIdentity($token);

    return $id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT;
}

function prevSignificant(array $tokens, int $index): ?int
{
    for ($i = $index - 1; $i >= 0; $i--) {
        if (!isIgnorable($tokens[$i])) {
            return $i;
        }
    }

    return null;
}

function openingParen(array $tokens, int $index): ?int
{
    $depth = 0;
    for ($i = $index - 1; $i >= 0; $i--) {
        $id = tokenIdentity($tokens[$i]);
        if (is_string($id) && ($id === ')' || $id === ']' || $id === '}')) {
            $depth++;
            continue;
        }
        if (is_string($id) && ($id === '(' || $id === '[' || $id === '{')) {
            if ($depth === 0 && $id === '(') {
                return $i;
            }
            $depth--;
            continue;
        }
        if ($depth === 0 && (is_string($id) ? $id === ',' : $id === T_DOUBLE_ARROW)) {
            continue;
        }
        return null;
    }

    return null;
}

function insideLangCall(array $tokens, int $index): bool
{
    $open = prevSignificant($tokens, $index);
    if ($open === null || tokenIdentity($tokens[$open]) !== '(') {
        $open = openingParen($tokens, $index);
        if ($open === null) {
            return false;
        }
    }
    $name = prevSignificant($tokens, $open);
    if ($name === null || tokenIdentity($tokens[$name]) !== T_STRING) {
        return false;
    }
    $scope = prevSignificant($tokens, $name);
    if ($scope === null || tokenIdentity($tokens[$scope]) !== T_DOUBLE_COLON) {
        return false;
    }
    $class = prevSignificant($tokens, $scope);
    if ($class === null || tokenIdentity($tokens[$class]) !== T_STRING) {
        return false;
    }
    $parts = explode('\\', is_array_token($tokens[$class]) ? $tokens[$class][1] : '');

    return end($parts) === 'Lang';
}

/**
 * Whether a T_ENCAPSED_AND_WHITESPACE fragment's ENCLOSING interpolated string
 * is an argument of a Lang:: call. Walk back through in-string tokens to the
 * opening double quote, then apply the structural test at that quote.
 */
function enclosingStringInsideLangCall(array $tokens, int $index): bool
{
    for ($i = $index - 1; $i >= 0; $i--) {
        $id = tokenIdentity($tokens[$i]);
        if (is_string($id) && $id === '"') {
            return insideLangCall($tokens, $i);
        }
        $inString = $id === T_ENCAPSED_AND_WHITESPACE || $id === T_VARIABLE
            || $id === T_STRING_VARNAME || $id === T_CURLY_OPEN
            || $id === T_DOLLAR_OPEN_CURLY_BRACES || $id === '{' || $id === '}';
        if (!$inString) {
            return false;
        }
    }

    return false;
}

function isTranslationKey(string $s): bool
{
    return (bool) preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/', $s);
}

/**
 * @param list<string> $knownTechnical
 */
function isTechnical(string $s, array $knownTechnical): bool
{
    if (in_array($s, $knownTechnical, true)) {
        return true;
    }
    if ($s === '') {
        return true;
    }
    // Paths / URLs / regex delimiters / sigils.
    if ($s[0] === '/' || $s[0] === '$') {
        return true;
    }
    // Single lowercase identifier-ish token (array keys, params, types).
    if (preg_match('/^[a-z][a-z0-9._-]*$/', $s)) {
        return true;
    }
    // sprintf-style format strings.
    if (preg_match('/^%[-+ 0#]*[0-9*]*\.?[0-9]*[sdgfeExXbuof]/', $s)) {
        return true;
    }
    // All-caps acronyms / key names / symbol runs.
    if (preg_match('/^[^a-z]+$/', $s)) {
        return true;
    }

    return false;
}

/**
 * Whether a literal reads like user-facing prose worth translating.
 */
function looksLikeDisplayProse(string $s): bool
{
    if (!preg_match('/[a-zA-Z]{2}/', $s)) {
        return false;
    }
    if (str_contains($s, ' ')) {
        return true;
    }
    if (str_contains($s, '…') || preg_match('/[.!?]$/', $s)) {
        return true;
    }

    // Capitalised single word (e.g. 'Loading') reads as a label.
    return (bool) preg_match('/^[A-Z][a-z]/', $s);
}

$problems = [];
$keepHits = [];
$disclosed = 0;

foreach ($files as $relative) {
    $file = $repoRoot . '/' . $relative;
    if (!is_file($file)) {
        fwrite(STDERR, "ERROR: guard file-list entry does not exist: $relative\n");
        fwrite(STDERR, "The list is pinned to the src/Screen census (tests/Docs/I18nGuardScopeTest.php) — update it with the rename/delete.\n");
        exit(1);
    }
    $basename = basename($file);
    /** @var list<array{0:int, 1:string, 2:int}|string> $tokens */
    $tokens = token_get_all((string) file_get_contents($file));

    foreach ($tokens as $i => $token) {
        if (!is_array_token($token)) {
            continue;
        }
        $value = null;
        if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $candidate = stripcslashes(substr($token[1], 1, -1));
            if (isTranslationKey($candidate) || isTechnical($candidate, $knownTechnical) || !looksLikeDisplayProse($candidate)) {
                continue;
            }
            if (insideLangCall($tokens, (int) $i)) {
                continue;
            }
            $value = $candidate;
        } elseif ($token[0] === T_ENCAPSED_AND_WHITESPACE) {
            $candidate = stripcslashes($token[1]);
            if (isTechnical($candidate, $knownTechnical) || !looksLikeDisplayProse($candidate)) {
                continue;
            }
            if (enclosingStringInsideLangCall($tokens, (int) $i)) {
                continue;
            }
            $value = $candidate;
        } else {
            continue;
        }

        if (isset($ratchetKeeps[$basename][$value])) {
            $keepHits[$basename][$value] = ($keepHits[$basename][$value] ?? 0) + 1;
            $disclosed++;
            continue;
        }

        $problems[] = [$relative, $token[2], $value];
    }
}

$stale = [];
foreach ($ratchetKeeps as $basename => $values) {
    foreach (array_keys($values) as $value) {
        if (($keepHits[$basename][$value] ?? 0) === 0) {
            $stale[] = [$basename, $value];
        }
    }
}

$failed = false;

if ($problems !== []) {
    $failed = true;
    echo "ERROR: Found potential hardcoded user-facing string(s):\n";
    foreach ($problems as [$file, $line, $value]) {
        $preview = mb_strimwidth(str_replace(["\n", "\t"], ['\n', '\t'], $value), 0, 70, '…');
        echo "  - $file:$line: '$preview'\n";
    }
    echo "\nTo fix: wrap the string in Lang::t() or Lang::_() using a key from resources/lang/en.php\n";
    echo "See docs/i18n.md for conversion guide.\n";
}

if ($stale !== []) {
    $failed = true;
    echo "ERROR: Ratchet keeps that no longer flag anything (the ratchet may only shrink on purpose):\n";
    foreach ($stale as [$file, $value]) {
        $preview = mb_strimwidth(str_replace(["\n", "\t"], ['\n', '\t'], $value), 0, 70, '…');
        echo "  - $file: '$preview'\n";
    }
    echo "Remove each stale entry from \$ratchetKeeps in this script and its row from the docs/i18n.md ledger.\n";
}

if ($failed) {
    exit(1);
}

printf(
    "No hardcoded strings found. Check passed. (%d files, %d disclosed ratchet keeps)\n",
    count($files),
    $disclosed
);
