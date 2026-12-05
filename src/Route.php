<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console;

/**
 * The top-level screen the {@see App} is showing — this enum names the
 * destination carried by each frame of the App's own screen stack.
 *
 * The stack was hand-rolled when sugar-core's ScreenStack gave no way to
 * write a nested screen's updated model back. That gap is closed in the
 * current vendor contract: Program persists a pushed screen's next model
 * through its persistScreenModel channel (ScreenStack::replaceCurrentModel),
 * so a stateful form hosted on the vendor stack now round-trips. Moving the
 * App's frames onto the vendor stack is therefore feasible but deliberately
 * deferred — these frames also carry teardown and config bookkeeping the
 * vendor stack does not model. Follow-up recorded in docs/dev/upstream-lifts.md.
 */
enum Route
{
    case ServerSetup;
    case Loading;
    case Login;
    case Register;
    case Browse;
    case Library;
    case Detail;
    case Player;
    case Cast;
    case Search;
    case Settings;
    case Stats;
    case Music;
    case MusicArtists;
    case MusicArtistAlbums;
    case Album;
    case Books;
    case BookDetail;
    case Audiobooks;
    case AudiobookDetail;
    case Photos;
    case PhotoAlbum;
    case PhotoViewer;
    case Admin;
    case AdminDashboard;
    case AdminUsers;
    case AdminUserProfiles;
    case AdminPlugins;
    case AdminPluginDetail;
    case AdminPluginCatalog;
    case AdminPluginUpdate;
    case AdminLogs;
    case AdminBackup;
    case AdminSettings;
    case AdminTranscoding;
    case AdminLibraries;
    case AdminDlna;
    case AdminRemote;
    case AdminLiveTv;
    case AdminParentalControls;
    case AdminMetrics;
    case AdminWatchHistory;
    case AdminDuplicates;
    case AdminWebhooks;
    case AdminAuthProviders;
    case AdminServerRestart;
    case AdminFilesystem;
    case Recommendations;
    case WatchHistory;
    case Favorites;
    case Servers;
    case SharedWithMe;
    case InviteLinks;
    case FederationShares;
    case DeviceSessions;
    case Playlists;
    case Collections;
    case PlaylistDetail;
    case KeyHelp;
}
