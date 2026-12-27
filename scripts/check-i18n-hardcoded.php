<?php

declare(strict_types=1);

/**
 * Hardcoded-string guard for the converted i18n surface [S-screens-27].
 *
 * Scope: the WHOLE src/Screen group plus src/Ui/FilterBar.php and
 * src/Ui/KeyReference.php. Non-admin screens live in $files; [S-admin-31]
 * added $adminFiles, the admin group pulled into scope screen by screen as
 * its conversion chain lands (a migrated screen never leaves prose behind).
 * [S-shell-19] added $coreFiles (converted non-screen core files);
 * [S-playback-43] added $playbackFiles, the playback fleet behind the
 * converted screens (SyncPlay/Cast/Audio/Transport service classes, the
 * SyncPlay wire-error mapper, and the playback src/Ui widgets).
 * [S-api-005] added $apiCoreFiles, the converted core API clients.
 * [S-cadmin-030] — the conversion capstone — added $adminApiFiles, the admin
 * API fleet behind the migrated admin screens (every src/Api/Admin/*.php:
 * the client classes, the shared AdminRailHelpers belt trait and the client
 * factory), pinned derived-census-exact like the playback group so a new
 * admin client file is born inside the net.
 * [S-api-005] added $apiCoreFiles, the two converted core API clients
 * (src/Api/ApiClient.php and src/Api/Hub/HubClient.php) whose error-path
 * prose now rides the catalog; hand-pinned like $coreFiles — their siblings
 * in src/Api stay with their own waves. [S-playback-042] added
 * $asyncBridgeFiles, the Workerman→React event bridge hand-pinned by name
 * after its relocation from src/Api/SyncPlay to src/Async (it left the
 * derived playback census with the directory). [S-shell-014] added
 * $shellUiFiles, the converted shell widgets (src/Ui/ConfirmGate, Help,
 * SubtitleTrackList, UserRatingPicker, SleepTimerMenu) and src/Config/Config
 * hand-pinned by name; the other src/Ui widgets stay with their own waves.
 * All lists
 * are pinned against their derived census by
 * tests/Docs/I18nGuardScopeTest.php: a new screen or playback file (or a
 * rename/delete) reddens that test until the lists follow, so the guard can
 * no longer lag the group it protects. The remaining src/Ui widgets stay
 * with their own waves — counted in docs/i18n.md, not scanned here.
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
    'src/Screen/BusyRotationStates.php',
    'src/Screen/CapturesSlash.php',
    'src/Screen/CastScreen.php',
    'src/Screen/CollectionPendingAction.php',
    'src/Screen/CollectionsScreen.php',
    'src/Screen/ComposesHintBars.php',
    'src/Screen/Detail/DetailContainerKeys.php',
    'src/Screen/Detail/DetailItemMessages.php',
    'src/Screen/Detail/DetailLeafKeys.php',
    'src/Screen/Detail/DetailMetadata.php',
    'src/Screen/Detail/DetailPickers.php',
    'src/Screen/Detail/DownloadState.php',
    'src/Screen/DetailScreen.php',
    'src/Screen/DeviceSessionsScreen.php',
    'src/Screen/FavoritesScreen.php',
    'src/Screen/FederationSharesScreen.php',
    'src/Screen/GateBusyStates.php',
    'src/Screen/GridRowActions.php',
    'src/Screen/GridSweep.php',
    'src/Screen/HistoryClearPendingAction.php',
    'src/Screen/HostsConfirmGate.php',
    'src/Screen/HostsTextInput.php',
    'src/Screen/HubListWindow.php',
    'src/Screen/InviteLinksScreen.php',
    'src/Screen/KeyHelpScreen.php',
    'src/Screen/LibraryScreen.php',
    'src/Screen/LineAligned.php',
    'src/Screen/LiveTvEditSession.php',
    'src/Screen/LiveTvPendingCreate.php',
    'src/Screen/LiveTvSection.php',
    'src/Screen/LoadState.php',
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
    'src/Screen/ReleasesGridArt.php',
    'src/Screen/ReleasesSweepArt.php',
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
    'src/Screen/Ticket.php',
    'src/Screen/TracksActionBusy.php',
    'src/Screen/TranslatesAuthErrors.php',
    'src/Screen/WatchHistoryScreen.php',
    'src/Screen/WindowedList.php',
    'src/Ui/FilterBar.php',

];

/**
 * [S-admin-31] admin screens pulled into guard path scope as their conversion
 * lands — the S-admin-31 chain grows this list screen by screen; docs/i18n.md
 * carries the measured pending-admin flag counts for screens still outside.
 */
$adminFiles = [
    'src/Screen/AdminAuthProvidersScreen.php',
    'src/Screen/AdminBackupScreen.php',
    'src/Screen/AdminDashboardScreen.php',
    'src/Screen/AdminDlnaScreen.php',
    'src/Screen/AdminFilesystemScreen.php',
    'src/Screen/AdminLibrariesScreen.php',
    'src/Screen/AdminLiveTvScreen.php',
    'src/Screen/AdminMenuScreen.php',
    'src/Screen/AdminMetricsScreen.php',
    'src/Screen/AdminPluginUpdateScreen.php',
    'src/Screen/AdminRemoteAccessScreen.php',
    'src/Screen/AdminServerRestartScreen.php',
    'src/Screen/AdminUserProfilesScreen.php',
    'src/Screen/AdminUsersScreen.php',
    'src/Screen/AdminDuplicatesScreen.php',
    'src/Screen/AdminLogsScreen.php',
    'src/Screen/AdminPluginCatalogScreen.php',
    'src/Screen/AdminPluginDetailScreen.php',
    'src/Screen/AdminPluginsScreen.php',
    'src/Screen/AdminSettingsScreen.php',
    'src/Screen/AdminTranscodingScreen.php',
    'src/Screen/AdminWatchHistoryScreen.php',
    'src/Screen/AdminWebhooksScreen.php',
];

/**
 * [S-shell-19] converted NON-screen core files enter guard scope as their
 * display prose lands in the catalog: the application shell itself
 * (src/App.php) — boot chrome, roster/settings/revocation toasts, the
 * admin-gate refusal, and the playback failure acks. What the scan still
 * flags there (log-only lines, developer exception prose, debug HUD labels)
 * is disclosed row-by-row in docs/i18n.md ("Guard Keeps").
 *
 * @var list<string>
 */
$coreFiles = [
    'src/App.php',
];

/**
 * [S-playback-43] the playback fleet enters guard scope as its display prose
 * lands in the catalog: the SyncPlay/Cast transport-and-service classes, the
 * Audio sessions and the Download fleet behind PlayerScreen/CastScreen (which
 * the census already scans), the SyncPlay wire-error mapper, and the three
 * converted playback src/Ui widgets. The census is the four playback roots
 * plus the named anchors; new files under those roots are born inside the
 * net (tests/Docs/I18nGuardScopeTest.php pins the equality). What the scan
 * still flags here (log-only diagnostics, developer exception prose, wire
 * payload tokens, brand names) is disclosed row-by-row in docs/i18n.md
 * ("Guard Keeps").
 *
 * @var list<string>
 */
$playbackFiles = [
    'src/Api/SyncPlay/Framing.php',
    'src/Api/SyncPlay/HubRelayConsumer.php',
    'src/Api/SyncPlay/PendingPlayMediaCommand.php',
    'src/Api/SyncPlay/SyncPlayControlResult.php',
    'src/Api/SyncPlay/SyncPlayService.php',
    'src/Api/SyncPlay/TimeSync.php',
    'src/Api/SyncPlay/WebSocketDialer.php',
    'src/Api/Cast/CastBackend.php',
    'src/Api/Cast/CastClient.php',
    'src/Audio/AudiobookSession.php',
    'src/Audio/MusicSession.php',
    'src/Audio/NowPlayingSession.php',
    'src/Download/DownloadException.php',
    'src/Download/DownloadProgress.php',
    'src/Download/DownloadResult.php',
    'src/Download/DownloadService.php',
    'src/I18n/SyncPlayErrors.php',
    'src/Ui/SyncPlayModal.php',
    'src/Ui/SyncPlayOverlay.php',
    'src/Ui/AudioTrackList.php',
];

/**
 * [S-cadmin-030] the admin API fleet enters guard scope as the conversion
 * capstone: every src/Api/Admin/*.php — the admin client classes, the shared
 * AdminRailHelpers operator-URL belt and the client factory — behind the
 * already census-pinned Admin* screens. The census is the directory itself
 * (same born-inside-the-net law as the playback roots): new files under
 * src/Api/Admin are caught by tests/Docs/I18nGuardScopeTest.php until this
 * list follows. What the scan still flags here (fan-out fallback exception
 * prose, the brand-default wire payload, the URL-belt single-source
 * sentences) is disclosed row-by-row in docs/i18n.md ("Guard Keeps").
 *
 * @var list<string>
 */
$adminApiFiles = [
    'src/Api/Admin/AdminAuthProvidersClient.php',
    'src/Api/Admin/AdminBackupsClient.php',
    'src/Api/Admin/AdminClient.php',
    'src/Api/Admin/AdminClientFactory.php',
    'src/Api/Admin/AdminDashboardClient.php',
    'src/Api/Admin/AdminDlnaClient.php',
    'src/Api/Admin/AdminHubClient.php',
    'src/Api/Admin/AdminLibrariesClient.php',
    'src/Api/Admin/AdminLiveTvClient.php',
    'src/Api/Admin/AdminMetricsClient.php',
    'src/Api/Admin/AdminParentalClient.php',
    'src/Api/Admin/AdminPluginsClient.php',
    'src/Api/Admin/AdminRailHelpers.php',
    'src/Api/Admin/AdminRemoteAccessClient.php',
    'src/Api/Admin/AdminServerSettingsClient.php',
    'src/Api/Admin/AdminTranscodingClient.php',
    'src/Api/Admin/AdminUserProfilesClient.php',
    'src/Api/Admin/AdminUsersClient.php',
    'src/Api/Admin/AdminWatchHistoryClient.php',
    'src/Api/Admin/AdminWebhooksClient.php',
];

/**
 * [S-api-005] the converted core API clients enter guard scope as their
 * error-path prose lands in the catalog: ApiClient's typed-error raise sites
 * (AuthError/ApiError messages on the refresh, subtitle and auth-bundle
 * paths) and HubClient's server-origin short-circuit refusals. Hand-pinned
 * like $coreFiles — the other src/Api files stay with their own waves. What
 * the scan still flags here (log-only error_log prefixes, developer-facing
 * exception prose on previous-chain diagnostics, wire-payload defaults) is
 * disclosed row-by-row in docs/i18n.md ("Guard Keeps").
 *
 * @var list<string>
 */
$apiCoreFiles = [
    'src/Api/ApiClient.php',
    'src/Api/Hub/HubClient.php',
];

/**
 * [S-playback-042] the Workerman→React event bridge relocated out of
 * src/Api/SyncPlay to src/Async (generic async plumbing — the finding
 * console-playback-088: a non-SyncPlay consumer must be able to import it
 * without the misnamed path). It leaves the derived playback census with
 * the directory and re-enters guard scope hand-pinned by name, the same
 * law as $coreFiles; its disclosed keeps ride the unchanged basename.
 *
 * @var list<string>
 */
$asyncBridgeFiles = [
    'src/Async/WorkermanEventBridge.php',
];

/**
 * [S-shell-014] the converted shell widgets and the server-roster fallback
 * enter guard scope with their catalog routing: the five src/Ui widgets this
 * wave touched (ConfirmGate — already routed by S-cadmin-047 — plus Help,
 * SubtitleTrackList, UserRatingPicker, SleepTimerMenu) and src/Config/Config
 * (the 'Server' display fallback). Hand-pinned like $coreFiles — the other
 * src/Ui widgets stay with their own waves. What the scan still flags here
 * (key-glyph vocabulary, internal invariant messages, config/wire tokens) is
 * disclosed row-by-row in docs/i18n.md ("Guard Keeps").
 *
 * @var list<string>
 */
$shellUiFiles = [
    'src/Config/Config.php',
    'src/Ui/ConfirmGate.php',
    'src/Ui/Help.php',
    'src/Ui/SleepTimerMenu.php',
    'src/Ui/SubtitleTrackList.php',
    'src/Ui/UserRatingPicker.php',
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
    // HTTP/wire protocol tokens [S-playback-43]: header names and the TLS
    // fingerprint needles in carriesTlsSignature() are protocol constants,
    // never display prose.
    'Authorization', 'Bearer ', 'Location', 'Content-Length', 'Content-Type',
    // HTTP header name [S-api-005]: the Accept negotiation constant in
    // ApiClient's request builders is a protocol token, never display prose
    // (same class as the entries above).
    'Accept',
    '.tmp.', 'wrong version', 'unknown protocol', 'packet length',
    // IEC binary unit symbols [S-admin-31d]: locale-neutral technical tokens
    // in AdminDashboardScreen::humanBytes() (same class as the protocol
    // constants above), never display prose.
    'KiB', 'MiB', 'GiB', 'TiB', 'PiB',
    // Wire-stat chips [S-admin-31b]: compact fixed-position technical labels
    // in AdminMetricsScreen live panels (requests/errors/connection identity),
    // same class as the protocol constants above, never display prose.
    '  req:', '  err:', '  user:', '  ip:',
    // OS family token [S-shell-014]: PHP_OS_FAMILY comparison constant in
    // Config's permission-probe skip — a protocol fact, never display prose
    // (same class as the wire tokens above).
    'Windows',
];

/**
 * Disclosed ratchet baseline [S-screens-27]: file basename => flagged literal
 * (after quote-stripping/escape-processing) => keep reason. Measured on the
 * 71-file scope with the detectors above: 115 flagged instances, 107 unique
 * pairs, every row classified in docs/i18n.md ("Guard Keeps") — re-measured
 * when the twelve library delete-all rows left the ledger with the retired
 * LibraryPendingAction VO [S-admin-18c].
 *
 * @var array<string, array<string, string>>
 */
$ratchetKeeps = [
    'AdminAuthProvidersScreen.php' => [
        'e  toggle      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'AdminAuthProvidersScreen: a y/n gate never types' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminAuthProvidersScreen: a disable gate must carry a string name payload.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
    ],
    'AdminBackupScreen.php' => [
        'c  create      x  delete      R  restore      s  upload-S3      e  schedule      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↵  create      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↵  save      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'AdminBackupScreen: a backup gate must carry a Backup payload.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminBackupScreen: no gate for action \'' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
    ],
    'AdminDashboardClient.php' => [
        'dashboard fan-out failed' => 'internal fallback exception prose (RuntimeException throw arm when every panel leg dies) — the screen renders the localized admin.dashboard.load_failed line, this never displays verbatim [S-cadmin-030]',
    ],
    'AdminDashboardScreen.php' => [
        'r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
    ],
    'AdminDlnaScreen.php' => [
        'r  refresh      Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        't  stop' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        's  start' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '      r  refresh      Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
    ],
    'AdminDuplicatesScreen.php' => [
        '↵  view      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'm  arm-merge      Esc  close' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'AdminDuplicatesScreen: a merge gate must carry a merge-target payload.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminDuplicatesScreen: a merge gate must carry a string id and an id list.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminDuplicatesScreen: merge gate duplicate ids must be strings.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
    ],

    'AdminFilesystemScreen.php' => [
        '↑↓  select      ↵  enter dir      ←  parent      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
    ],
    'AdminHubClient.php' => [
        'Phlix Server' => 'product brand proper noun — hubPair() $serverName default, a wire-payload value sent to the hub dashboard, never rendered client-side [S-cadmin-030]',
    ],
    'AdminLibrariesScreen.php' => [
        'c  create      u  update      d  delete      p  prune      M  clear-metadata      A  clear-artwork      D  delete-all      s  scan      R  rescan      m  match      h  history      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↑/↓  scroll      r  refresh      h/Esc  close' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↑↓  type      ↵  next field      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↑↓  type      ↵  update      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '  ↑↓ navigate   Enter next/submit   Esc cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'AdminLibrariesScreen: a confirm gate must carry a Library payload.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminLibrariesScreen: no rail for gate label \'' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminLibrariesScreen: no prompt for action \'' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
    ],
    'AdminLogsScreen.php' => [
        'Tab  focus     ↑↓/PgUp/PgDn  move     ↵  open     r  refresh     f  follow     q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
    ],

    'AdminLiveTvScreen.php' => [
        'Tab/←→  section      ↑↓  select      action keys below      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↵  save      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        's  scan      e  toggle-enabled      E  rename      x  delete' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'e  toggle-enabled      E  rename' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'g  refresh-guide      R  record      S  record-series' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'x  delete      u  upcoming/all' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'E  edit      x  delete' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'AdminLiveTvScreen: a y/n gate never types' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminLiveTvScreen: no fire for gate label \'' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminLiveTvScreen: a delete gate must carry a string id payload.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminLiveTvScreen: a create gate must carry a LiveTvPendingCreate payload.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
    ],
    'AdminMetricsClient.php' => [
        'metrics fan-out failed' => 'internal fallback exception prose (RuntimeException throw arm when the snapshot spine leg dies) — the screen renders the localized admin.metrics.load_failed line, this never displays verbatim [S-cadmin-030]',
    ],
    'AdminMenuScreen.php' => [
        '↑↓  select      ↵  open      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
    ],
    'AdminPluginCatalogScreen.php' => [
        '↑↓  select      ↵/i  install      a  add source      x  remove source      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↵  add      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'AdminPluginCatalogScreen: a y/n gate never types' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminPluginCatalogScreen: no mutation for gate label \'' => 'internal invariant message (LogicException throw arm, interpolated) — developer-facing, carried as its literal head fragment',
        'AdminPluginCatalogScreen: an install gate must carry a CatalogPlugin payload.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminPluginCatalogScreen: a remove-source gate must carry a string payload.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
    ],

    'AdminPluginDetailScreen.php' => [
        '↑↓  select      e/↵  edit      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↵  save      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
    ],

    'AdminPluginUpdateScreen.php' => [
        'a  toggle auto-update   c  set channel   u  apply updates   r  refresh   Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
    ],
    'AdminPluginsScreen.php' => [
        'e  enable/disable      D  detail/settings      C  catalog      x  uninstall      i  install URL      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↵  install      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'AdminPluginsScreen: a y/n gate never types' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminPluginsScreen: an uninstall gate must carry a Plugin payload.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
    ],

    'AdminRailHelpers.php' => [
        'This URL must be an https:// address; refused locally, no request was sent.' => 'single-source law: the belt\'s https-only refusal sentence — one home for the client-side ApiError message; the screen toast renders the byte-identical catalog key admin.plugins.insecure_url [review console-admin-004, enrolled S-cadmin-030]',
        '⚠ This http:// endpoint is delivered unencrypted;' => 'head fragment of the composed PLAINTEXT_URL_WARNING — single-source law: the warn-and-send toast is asserted against this constant by the webhooks/pairing/catalog screen tests [S-cadmin-030]',
        ' prefer an https:// address.' => 'tail fragment of the composed PLAINTEXT_URL_WARNING — same single-source keep as its head [S-cadmin-030]',
        'This URL must be an http:// or https:// address;' => 'head fragment of the composed INVALID_URL_WARNING — single-source law: the transport refusal toast is asserted against this constant by the webhooks/pairing/catalog screen tests [S-cadmin-030]',
        ' refused locally, no request was sent.' => 'tail fragment of the composed INVALID_URL_WARNING — same single-source keep as its head [S-cadmin-030]',
    ],
    'AdminRemoteAccessClient.php' => [
        'remote-status fan-out failed' => 'internal fallback exception prose (RuntimeException throw arm when every sub-area leg dies) — the screen renders the localized admin.remote_access.load_failed line, this never displays verbatim [S-cadmin-030]',
    ],
    'AdminRemoteAccessScreen.php' => [
        '↑/↓  scroll      r  refresh      c/Esc  close' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'r  refresh      Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '      ↑↓  panel      r  refresh      Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'u  unenroll' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'p  pair' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'x  release' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'c  claim' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'e  enable      d  disable      p  ping' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'e  enable      d  disable      c  candidates' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'AdminRemoteAccessScreen: a y/n gate never types' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminRemoteAccessScreen: no mutation for gate label \'' => 'internal invariant message (LogicException throw arm, interpolated) — developer-facing, carried as its literal head fragment',
        'AdminRemoteAccessScreen: no prompt for action \'' => 'internal invariant message (LogicException throw arm, interpolated) — developer-facing, carried as its literal head fragment',
    ],
    'AdminServerRestartScreen.php' => [
        'r  restart server      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
    ],
    'AdminSettingsScreen.php' => [
        '↑↓  select      e/↵  edit      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↵  save      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'phlix-console: admin settings edit opened for secret-named key "%s"; stored value not revealed (blank-to-keep)' => 'log-only notice (error_log sprintf format) — never rendered display prose',
    ],

    'AdminTranscodingScreen.php' => [
        '↑↓  select      e/↵  edit tone-mapping      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↵  save      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
    ],

    'AdminUserProfilesScreen.php' => [
        'c  create      E  edit      x  delete      p  set-PIN      k  clear-PIN      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'Tab/↑↓  field      ↵  save      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↵  save      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'AdminUserProfilesScreen: a y/n gate never types' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminUserProfilesScreen: a confirm gate must carry a Profile payload.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminUserProfilesScreen: no fire for gate label \'' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminUserProfilesScreen: no prompt for action \'' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
    ],
    'AdminUsersScreen.php' => [
        'c  create      E  edit      P  profiles      f  filter      a  approve      d  disable      x  delete      j  reject      m  admin      p  reset-pw      r  refresh      Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'Tab/↑↓  field      ↵  save      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'AdminUsersScreen: a confirm gate must carry an AdminUser payload.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminUsersScreen: no prompt for action \'' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
    ],
    'AdminWatchHistoryScreen.php' => [
        'u  filter-user      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
    ],

    'AdminWebhooksScreen.php' => [
        'n  add      x  delete      r  refresh      q/Esc  back' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        '↵  add      Esc  cancel' => 'glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection law)',
        'AdminWebhooksScreen: a y/n gate never types' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
        'AdminWebhooksScreen: a delete gate must carry a string id payload.' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose',
    ],

    'ApiClient.php' => [
        'phlix-console: ' => 'log-only prefix (error_log in warnHubOnly) — never rendered display prose [S-api-005]',
        ' is hub-only and the connection is server-origin — short-circuited [phlix-console-once-058]' => 'log-only tail of the warnHubOnly error_log line — never rendered display prose [S-api-005]',
        'Phlix Console' => 'wire payload default (createSession $deviceName) — a device-name value sent to the server, never rendered client-side [S-api-005]',
        'WebVTT response body of ' => 'head fragment of the size diagnostic carried as the NetworkError previous chain (log surface only, the toast renders the localized generic line) [S-api-005]',
        ' bytes exceeds maximum of ' => 'middle fragment of the same previous-chain size diagnostic [S-api-005]',
        ' bytes' => 'tail fragment of the same previous-chain size diagnostic [S-api-005]',
        'Like level must be between -2 and 2, got %d.' => 'internal invariant message (InvalidArgumentException rejection arm) — developer-facing, never rendered display prose [S-api-005]',
        'ApiClient: proactive refresh of an expired bearer failed: ' => 'log-only prefix (error_log) — never rendered display prose [S-api-005]',
        'invalid JSON in HTTP ' => 'head fragment of the decode diagnostic carried as the NetworkError previous chain (log surface only) [S-api-005]',
        ' response body: ' => 'middle fragment of the same previous-chain decode diagnostic [S-api-005]',
        'expected a JSON object or array in HTTP ' => 'head fragment of the type diagnostic carried as the NetworkError previous chain (log surface only) [S-api-005]',
        ' response body, got ' => 'tail fragment of the same previous-chain type diagnostic [S-api-005]',
        'ApiClient::onTokenChanged hook failed: ' => 'log-only prefix (error_log) — never rendered display prose [S-api-005]',
    ],

    'AlbumScreen.php' => [
        "\n\n  No tracks on this album." => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
    ],
    'App.php' => [
        'App::copyWith(): unknown override key ' => 'internal invariant message (InvalidArgumentException throw arm) — developer-facing, never rendered display prose [S-shell-19]',
        'a config directory refused by its trust gate' => 'log-only context noun (error_log) — never rendered display prose [S-shell-19]',
        'exit-report drain: ' => 'log-only prefix (error_log) — never rendered display prose [S-shell-19]',
        'phlix-console: exit teardown aborted with ' => 'log-only prefix (error_log) — never rendered display prose [S-shell-19]',
        'Mem' => 'debug HUD metric label — diagnostics overlay, not catalog display prose [S-shell-19]',
        'Term' => 'debug HUD metric label — diagnostics overlay, not catalog display prose [S-shell-19]',
        'Route' => 'debug HUD metric label — diagnostics overlay, not catalog display prose [S-shell-19]',
        'Depth' => 'debug HUD metric label — diagnostics overlay, not catalog display prose [S-shell-19]',
        'Theme' => 'debug HUD metric label — diagnostics overlay, not catalog display prose [S-shell-19]',
        'Audio' => 'debug HUD metric label — diagnostics overlay, not catalog display prose [S-shell-19]',
        ' (paused)' => 'composed HUD fragment on the debug status line — diagnostics overlay keep class [S-shell-19]',
        'save server URL to ' => 'log-context noun slot (ExceptionSentences::contextOnly third argument) — never rendered display prose [S-shell-19]',
        'phlix-console: could not queue revocation retry: ' => 'log-only prefix (error_log) — never rendered display prose [S-shell-19]',
        'phlix-console: could not park the revocation secret: ' => 'log-only prefix (error_log) — the vault-park failure trace demanded by [review console-shell-011]; the row stays queued and the drain discloses a lost secret through the catalog key',
        'phlix-console: could not retire parked revocation secrets: ' => 'log-only prefix (error_log) — the vault-retire failure trace demanded by [review console-shell-011]; never rendered display prose',
        'phlix-console: palette libraries fetch failed: ' => 'log-only prefix (error_log) — the rejection-arm trace demanded by [review console-shell-029]; the user-facing sentence rides the catalog key palette.libraries_failed',
        'phlix-console: palette libraries fetch failed: ' => 'log-only prefix (error_log) — the rejection-arm trace demanded by [review console-shell-029]; the user-facing sentence rides the catalog key palette.libraries_failed',
        'phlix-console: could not settle the revocation queue: ' => 'log-only prefix (error_log) — never rendered display prose [S-shell-19]',
        'phlix-console: could not create the log directory: ' => 'log-only prefix (error_log) — the @-heal failure report demanded by [review console__shell #022]; never rendered display prose',
        'phlix-console: could not tighten the log directory to 0700: ' => 'log-only prefix (error_log) — the @-heal failure report demanded by [review console__shell #022]; never rendered display prose',
        'phlix-console: could not create the error log file: ' => 'log-only prefix (error_log) — the @-heal failure report for the file claim demanded by [review console-shell-021]; never rendered display prose',
        'phlix-console: could not tighten the error log to 0600: ' => 'log-only prefix (error_log) — the @-heal failure report for the file mode demanded by [review console-shell-021]; never rendered display prose',
        'phlix-console: could not rotate the oversized error log: ' => 'log-only prefix (error_log) — the rotation failure report demanded by [review console-shell-021]; never rendered display prose',
        'phlix-console: error log rotated on boot, newest bytes kept (cap ' => 'log-only rotation banner written directly into the error log file, never through the sink and never rendered display prose [review console-shell-021]',
        'No admin screen is wired for section %s.' => 'internal invariant message (RuntimeException throw arm naming an unwired route) — developer-facing [S-shell-19]',
        'save settings to ' => 'log-context noun slot (ExceptionSentences::contextOnly third argument) — never rendered display prose [S-shell-19]',
        'stack replace' => "log-only path label argument to reportTeardownFailures() — never rendered display prose [S-shell-19]",
        '::teardown(): ' => 'log-only class-message joiner (error_log) — never rendered display prose [S-shell-19]',
        'phlix-console: ' => 'log-only prefix (error_log) — never rendered display prose [S-shell-19]',
        ' teardown reported ' => 'log-only joiner (error_log) — never rendered display prose [S-shell-19]',
        ' failure(s): ' => 'log-only joiner (error_log) — never rendered display prose [S-shell-19]',
    ],
    'ArtistAlbumsScreen.php' => [
        "\n  No albums by " => 'state scaffold: loading/empty frame — catalog conversion is a follow-on wave [screens-032]',
    ],
    'BooksScreen.php' => [
        'Could not load more books.' => 'load-more failure toast — screen-local by design [S-screens-24 era]',
    ],
    'BrowseScreen.php' => [
        '↑↓  library      ↵  open      H  history      P  playlists      Tab  rails      q  quit' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        '↑↓  library' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        '↵  open' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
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
        '↑↓  rails      ←→  items      ↵  open      Tab  menu      a  filter(' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
        ')      R  refresh      s  shuffle      u  up-next      [ ]  page      q  quit' => 'docs-parsing law: sidebar/rails hint bars — GridKeysDocsTest and README parse these source literals',
    ],
    'CastBackend.php' => [
        'Chromecast' => 'device brand proper noun in label() — locale-invariant brand name shown in the cast device table [S-playback-43]',
        'Roku' => 'device brand proper noun in label() — locale-invariant brand name shown in the cast device table [S-playback-43]',
        'AirPlay' => 'device brand proper noun in label() — locale-invariant brand name shown in the cast device table [S-playback-43]',
    ],
    'CastClient.php' => [
        'cast discovery failed on every backend' => 'internal exception prose (RuntimeException rejection reason) — ExceptionSentences composes the user-facing line, this never renders verbatim [S-playback-43]',
    ],
    'CastScreen.php' => [
        'Press r to rescan.' => 'single-source law: CastScreen::RESCAN_PROMPT pinned against Lang keys by TranslatorTest',
    ],
    // [S-screens-048] CollectionPendingAction's three prompt scaffolds retired:
    // the VO now composes its prompt from catalog keys (pending.collection_*
    // + the shared confirm.type), so nothing here flags anymore.
    'CollectionsScreen.php' => [
        'q/Esc  back      ↑↓  navigate      ↵  open      d  delete      n  new' => 'reflection-pinned HINT/ERROR_HINT constants',
    ],
    'ComposesHintBars.php' => [
        '↑↓  navigate' => 'trait hint segment (ComposesHintBars) — reflection-bound composed hint bars',
        '↵  open' => 'trait hint segment (ComposesHintBars) — reflection-bound composed hint bars',
        'd  delete' => 'trait hint segment (ComposesHintBars) — reflection-bound composed hint bars',
        'n  new' => 'trait hint segment (ComposesHintBars) — reflection-bound composed hint bars',
    ],
    // [S-screens-036] DetailScreen's seven composed-half keeps retired: the
    // shuffle-count, download complete/failed, subtitle-search-failure and
    // cast-role lines now compose from catalog keys with {param} slots, so
    // nothing here flags anymore.
    'Config.php' => [
        'No config home: none of XDG_CONFIG_HOME, HOME or USERPROFILE resolves, and the console' => 'internal invariant message (RuntimeException throw arm head fragment) — developer-facing, never rendered display prose [S-shell-014]',
        ' refuses to fall back to the shared temp dir — bearer credentials do not belong there' => 'internal invariant message (RuntimeException throw arm tail fragment) — developer-facing, never rendered display prose [S-shell-014]',
        'Credential directory ' => 'internal invariant message (RuntimeException throw arm, interpolated head) — developer-facing, never rendered display prose [S-shell-014]',
        ' is owned by another user — refusing to read or write tokens there' => 'internal invariant message (RuntimeException throw arm, interpolated tail) — developer-facing, never rendered display prose [S-shell-014]',
        'Cannot inspect credential directory: ' => 'internal invariant message (RuntimeException throw arm, interpolated head) — developer-facing, never rendered display prose [S-shell-014]',
        ' is group/world-writable — run \'chmod 700 ' => 'internal invariant message (RuntimeException throw arm, chmod remedy names the literal command) — developer-facing, never rendered display prose [S-shell-014]',
        '\' or point' => 'internal invariant message (RuntimeException throw arm, fragment around the {$dir} slot) — developer-facing, never rendered display prose [S-shell-014]',
        ' XDG_CONFIG_HOME at a private directory' => 'internal invariant message (RuntimeException throw arm, interpolated tail) — developer-facing, never rendered display prose [S-shell-014]',
        'phlix-console: could not create the poster cache directory: ' => 'log-only line (error_log) — never rendered display prose [S-shell-014]',
        'phlix-console: could not tighten the poster cache directory to 0700: ' => 'log-only line (error_log) — never rendered display prose [S-shell-014]',
        'not a JSON object' => 'diagnostic reason token (json_last_error fallback fed to a cataloged {reason} sentence) — the framing is localized, this is a parse fact [S-shell-014]',
        'Config::save() refused: this instance loaded a config document marked schema ' => 'internal invariant message (RuntimeException throw arm, down-migrate guard head) — developer-facing, never rendered display prose [S-shell-014]',
        ' — newer than the schema ' => 'internal invariant message (RuntimeException throw arm, fragment between the version slots) — developer-facing, never rendered display prose [S-shell-014]',
        ' this client understands — saving would silently down-migrate the user\'s settings' => 'internal invariant message (RuntimeException throw arm tail) — developer-facing, never rendered display prose [S-shell-014]',
        'Cannot create config directory: ' => 'internal invariant message (RuntimeException throw arm, interpolated head) — developer-facing, never rendered display prose [S-shell-014]',
        'Config::document() drifted from the pinned SECTIONS key set — refusing a merge that could drop a section' => 'internal invariant message (RuntimeException throw arm) — developer-facing, never rendered display prose [S-shell-014]',
    ],
    'ConfirmGate.php' => [
        'ConfirmGate: unknown mode \'' => 'internal invariant message (LogicException throw arm, interpolated head) — developer-facing, never rendered display prose [S-shell-014]',
        'ConfirmGate: a (y/n) gate carries no typed-word state' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose [S-shell-014]',
        'ConfirmGate: a typed gate needs its fixed app word' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose [S-shell-014]',
        'ConfirmGate: the codepoint budget would make the word untypeable' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose [S-shell-014]',
        'ConfirmGate: only a typed gate has a confirm instruction' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose [S-shell-014]',
        'ConfirmGate: only a typed gate has a mistype sentence' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose [S-shell-014]',
        'ConfirmGate: a (y/n) gate has no typed buffer' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose [S-shell-014]',
        'ConfirmGate: an Enter-submit gate needs a mismatch policy' => 'internal invariant message (LogicException throw arm) — developer-facing, never rendered display prose [S-shell-014]',
    ],
    'DeviceSessionsScreen.php' => [
        '↑↓  navigate' => 'reflection-pinned navigate hint segment (same donor idiom as FederationShares/InviteLinks)',
        // [S-screens-036] the loading/empty frames and the three typed-confirm
        // prompt lines retired — they ride `device_sessions.*`, `pending.*`
        // and the shared `confirm.type` catalog keys now.
    ],
    'DownloadService.php' => [
        'Downloads' => 'default download directory name — filesystem path segment, not display prose [S-playback-43]',
    ],
    'FederationSharesScreen.php' => [
        '↑↓  navigate' => 'reflection-pinned navigate hint segment',
        // [S-screens-036] the loading/empty frames, the three typed-confirm
        // prompt lines and the 'to ' attribution half retired — they ride
        // `federation_shares.*`, `pending.*`, `confirm.type` and
        // `federation_shares.shared_to` now.
    ],
    'Framing.php' => [
        'Message must be a JSON object' => 'internal invariant message (JsonException throw arm) — developer-facing, never rendered display prose [S-playback-43]',
    ],
    'HubRelayConsumer.php' => [
        'Hub relay URL has no host: "%s"' => 'internal invariant message (InvalidArgumentException throw arm) — developer-facing, never rendered display prose [S-playback-43]',
        'Hub relay WS callback error: ' => 'log-only prefix (error_log) — never rendered display prose [S-playback-43]',
        'Hub relay pending-command handler error: ' => 'log-only prefix (error_log) — never rendered display prose [S-playback-43]',
        'Hub relay reconnect error: ' => 'log-only prefix (error_log) — never rendered display prose [S-playback-004]',
        'Hub relay token provider error: ' => 'log-only prefix (error_log) — never rendered display prose [S-playback-043]',
    ],
    'InviteLinksScreen.php' => [
        '↑↓  navigate' => 'help/error constants composed into the header bar by design',
        'c  create' => 'help/error constants composed into the header bar by design',
        // [S-screens-036] the loading/empty frames, the three typed-confirm
        // prompt lines and the ' used' counter half retired — they ride
        // `invite_links.*`, `pending.*`, `confirm.type` and
        // `invite_links.uses_count` now.
    ],
    'LibraryScreen.php' => [
        '↑↓←→  move      A–Z  jump      /  filter      c  clear      p  play      w  watched      s  shuffle      R  refresh      Esc  back' => 'docs-parsing law: HINT constant parsed from source by GridKeysDocsTest',
        // [S-screens-036] the load-more toast raw and both shuffle-count
        // halves retired — they ride `library.load_more_failed` and
        // `library.shuffled` now.
    ],
    'MusicArtistsScreen.php' => [
        'Could not load more artists.' => 'load-more failure toast — screen-local by design [S-screens-24 era]',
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
        'phlix-player: sibling hunt page fetch failed: ' => 'error_log context line (log-only surface) [S-playback-045, finding console-playback-055]',
        'phlix-player: sibling hunt next-page probe failed: ' => 'error_log context line (log-only surface) [S-playback-045, finding console-playback-055]',
        'phlix-player: sibling hunt prev-page probe failed: ' => 'error_log context line (log-only surface) [S-playback-022, finding console-playback-028]',
        'phlix-player: progress report failed: ' => 'error_log context line (log-only surface) [S-playback-045, finding console-playback-081]',
        'phlix-player: session end failed: ' => 'error_log context line (log-only surface) [S-playback-045, finding console-playback-081]',
        'Could not load rooms' => 'ExceptionSentences::composed() tail noun — the localized prefix comes from Lang::t syncplay ctx keys',
        'Could not create room' => 'ExceptionSentences::composed() tail noun — the localized prefix comes from Lang::t syncplay ctx keys',
    ],
    // [S-screens-048] PlaylistPendingAction's three prompt scaffolds retired:
    // the VO now composes its prompt from catalog keys (pending.playlist_*
    // + the shared confirm.type), so nothing here flags anymore.
    'PlaylistsScreen.php' => [
        'q/Esc  back      ↑↓  navigate      ↵  open      d  delete      n  new' => 'reflection-pinned HINT/ERROR_HINT constants',
    ],
    'ServerScreen.php' => [
        'Enter a server URL.' => 'single-source law: ServerScreen::EMPTY_URL_ERROR pinned against Lang keys by TranslatorTest',
    ],
    'ServersScreen.php' => [
        'Cannot remove the active server.' => 'single-source law: ServersScreen::CANNOT_REMOVE_ACTIVE pinned against Lang keys by TranslatorTest',
        // [S-screens-036] the three remove-gate prompt lines retired — they
        // ride `pending.server_remove` and the shared `confirm.type` key now.
        'a  add' => 'composed list-bar hint segments (ServersScreen, both bars)',
        'h  refresh' => 'composed list-bar hint segments (ServersScreen, both bars)',
        'r  remove' => 'composed list-bar hint segments (ServersScreen, both bars)',
    ],
    // [S-screens-036] SharedWithMeScreen's two keeps retired: the loading
    // frame rides `shared_with_me.loading` and the 'from ' attribution half
    // rides `shared_with_me.shared_from`, so nothing here flags anymore.
    'StatsScreen.php' => [
        'stats overview' => 'error_log context noun (log-only surface)',
    ],
    'SyncPlayErrors.php' => [
        'phlix-syncplay: unrecognized error code ' => 'log-only prefix (error_log on unmapped wire codes) — the function returns the localized syncplay.unknown_error line [S-playback-43]',
        ' message: ' => 'log-only joiner (error_log on unmapped wire codes) — never rendered display prose [S-playback-43]',
    ],
    'SyncPlayModal.php' => [
        'SyncPlay' => 'product brand proper noun in BRAND const — the catalog line syncplay.modal_title carries the {brand} placeholder [S-shell-20 law, enrolled S-playback-43]',
    ],
    'SyncPlayService.php' => [
        'wss:// SyncPlay dial failed — the :8097 worker may be plaintext-only. ' => 'log-only TLS escape-hatch hint fragment (TLS_ESCAPE_HATCH_HINT error_log surface) — the localized toast renders the generic line [S-playback-41 docs, enrolled S-playback-43]',
        'Set syncplay_ws_scheme (config.json) or ' => 'log-only TLS escape-hatch hint fragment (TLS_ESCAPE_HATCH_HINT error_log surface) — never rendered display prose [S-playback-43]',
        '=ws to force the scheme.' => 'log-only TLS escape-hatch hint fragment (TLS_ESCAPE_HATCH_HINT error_log surface) — never rendered display prose [S-playback-43]',
        'environment variable ' => 'internal invariant fragment (InvalidArgumentException source label) — developer-facing [S-playback-43]',
        'SyncPlay WebSocket scheme from %s must be "ws" or "wss", got "%s".' => 'internal invariant message (InvalidArgumentException throw arm) — developer-facing, never rendered display prose [S-playback-43]',
        'SyncPlay WS callback error: ' => 'log-only prefix (error_log) — never rendered display prose [S-playback-43]',
        'Anonymous' => 'wire payload default (join-payload member_name) — server payload, not UI prose [S-playback-41 law]',
        'WebSocket connection failed: ' => 'internal exception prose (RuntimeException rejection reason) — the display path renders the localized generic line [S-playback-43]',
        'WebSocket connection closed before the handshake completed' => 'internal exception prose (RuntimeException rejection reason, onClose pre-handshake arm) — the display path renders the localized generic line [S-playback-008]',
        'connect failed' => 'connection diagnostic fragment (describeConnectionError detail, error_log surface) — the toast renders the generic localized line [S-playback-41, enrolled S-playback-43]',
        'send failed' => 'connection diagnostic fragment (describeConnectionError detail, error_log surface) — the toast renders the generic localized line [S-playback-41, enrolled S-playback-43]',
        'error ' => 'connection diagnostic fragment (describeConnectionError detail, error_log surface) — the toast renders the generic localized line [S-playback-41, enrolled S-playback-43]',
        ' detail' => 'connection diagnostic fragment (describeConnectionError detail, error_log surface) — the toast renders the generic localized line [S-playback-41, enrolled S-playback-43]',
        'SyncPlay reconnect stopped after %d failed attempts' => 'reconnect diagnostic detail (onError second arg) — SyncPlayErrors::localize renders the mapped code\'s generic line [S-playback-43]',
        ' — a plaintext-only :8097 worker can cause this; see ' => 'reconnect diagnostic detail (onError second arg) — SyncPlayErrors::localize renders the mapped code\'s generic line [S-playback-43]',
        'SyncPlay server URL has no host: "%s"' => 'internal invariant message (InvalidArgumentException throw arm) — developer-facing, never rendered display prose [S-playback-43]',
        'SyncPlay inbound frame undecodable: ' => 'log-only prefix (error_log) — never rendered display prose [S-playback-43]',
        'SyncPlay inbound frame type has no handler: ' => 'log-only prefix (error_log) — never rendered display prose [S-playback-43]',
        'SyncPlay playback command carries no known action type: ' => 'log-only prefix (error_log) — never rendered display prose [S-playback-43]',
        'SyncPlay group_state refused: names a room other than the current one: ' => 'log-only prefix (error_log) — SPEC §10.1 watermark skip diagnostic [S-cononce-010]',
        'SyncPlay playback frame refused without a current room: ' => 'log-only prefix (error_log) — SPEC §4 LW-044 grouped-delivery refusal diagnostic [S-cononce-011]',
        'SyncPlay inbound frame refused by the envelope gate: ' => 'log-only prefix (error_log) — SPEC §2 envelope refusal diagnostic, never-dark drop demanded by finding phlix-console-once-037 [S-cononce-030]',
        'SyncPlay group_state refused after leave' => 'log-only prefix (error_log) — SPEC §10.1 post-leave intended-membership latch refusal diagnostic [finding phlix-console-once-035, S-cononce-030]',
        'SyncPlay group_state refused as stale: trusted stamp %d is more than %d ms behind adjusted-now %d' => 'log-only sprintf template (error_log) — SPEC §10.1 staleness skip diagnostic [S-cononce-010]',
        'SyncPlay group_state refused as a replay: stamp %d is more than %d ms below the last adopted %d' => 'log-only sprintf template (error_log) — SPEC §10.1 replay skip diagnostic [S-cononce-010]',
        'SyncPlay adjusted-position bounded drop: correction %d ms is within the %d ms floor plus %d ms tolerance — holding the raw position' => 'log-only sprintf template (error_log) — SPEC §5 bounded-correction drop diagnostic [S-cononce-012]',
        'SyncPlay TLS downgrade: the https base %s is dialing plaintext ws:// because the scheme ' => 'log-only sprintf fragment (error_log) — cleartext exposure disclosure demanded by [finding phlix-console-playback-011]; never rendered display prose [S-playback-011]',
        'override (%s / syncplay_ws_scheme) forced it.' => 'log-only sprintf fragment (error_log) — cleartext exposure disclosure demanded by [finding phlix-console-playback-011]; names the two spellings of the deliberate hatch [S-playback-011]',
        'SyncPlay cleartext warning: the bearer token to %s dials unencrypted ws:// — the credential ' => 'log-only sprintf fragment (error_log) — cleartext exposure disclosure demanded by [finding phlix-console-playback-011]; never rendered display prose [S-playback-011]',
        'is readable on the network path. Use an https server base (or a trusted LAN) for this server.' => 'log-only sprintf fragment (error_log) — cleartext exposure disclosure demanded by [finding phlix-console-playback-011]; the remediation sentence of the same line [S-playback-011]',
    ],
    'WatchHistoryScreen.php' => [
        "\n  Esc  cancel" => 'composed overlay prompt line (built around the rendered item list)',
    ],
    'WebSocketDialer.php' => [
        'WebSocketDialer requires a ws(s):// URL with a host, got "%s"' => 'internal invariant message (InvalidArgumentException throw arm) — developer-facing, never rendered display prose [S-playback-43]',
        'WebSocketDialer received a malformed IPv6 literal host, got "%s"' => 'internal invariant message (InvalidArgumentException throw arm) — developer-facing, never rendered display prose [S-playback-43]',
        'TLS CA bundle is not readable: ' => 'internal invariant prefix (RuntimeException throw arm, PHLIX_TLS_CA_BUNDLE parity with BrowserTransport) — developer-facing, never rendered display prose [S-playback-011]',
    ],
    'WorkermanEventBridge.php' => [
        'WorkermanEventBridge watchdog: unhandled error in pump-dispatched callback; draining the bridge. ' => 'log-only prefix (error_log watchdog) — never rendered display prose [S-playback-43]',
        'SyncPlay WS requires the React-loop event bridge; interactive boot installs it — ' => 'internal invariant message (RuntimeException throw arm) — developer-facing, never rendered display prose [S-playback-43]',
        'this call site bypassed App boot (no Workerman event pump is set for this process).' => 'internal invariant message (RuntimeException throw arm) — developer-facing, never rendered display prose [S-playback-43]',
        'WorkermanEventBridge does not own the event loop; the React loop is pumped by the application.' => 'internal invariant message (RuntimeException throw arm) — developer-facing, never rendered display prose [S-playback-43]',
        'WorkermanEventBridge refuses late ' => 'internal invariant fragment (LogicException throw arm) — developer-facing, never rendered display prose [S-playback-43]',
        ' after stop(); the event loop is winding down.' => 'internal invariant fragment (LogicException throw arm) — developer-facing, never rendered display prose [S-playback-43]',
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

foreach ([...$files, ...$adminFiles, ...$coreFiles, ...$playbackFiles, ...$adminApiFiles, ...$apiCoreFiles, ...$asyncBridgeFiles, ...$shellUiFiles] as $relative) {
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
    count($files) + count($adminFiles) + count($coreFiles) + count($playbackFiles) + count($adminApiFiles) + count($apiCoreFiles) + count($asyncBridgeFiles) + count($shellUiFiles),
    $disclosed
);
