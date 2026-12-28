<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * M-CONSOLE-37 single-source law for the byte-identical screen helper families.
 *
 * Two guards over a token census of src/Screen/ (visibility + signature + body,
 * whitespace and comments normalized away — the exact identity a "copy the fix
 * across all N sites" patch preserves, and the exact drift this repo keeps
 * re-paying: URL-join edge cases, selection wrap-around, resize bounds):
 *
 *  1. CANONICAL: the four families extracted in the M37 batch (resizedTo x37,
 *     resolveUrl x11, selectPrev x9, selectNext x5) must exist EXACTLY ONCE, in
 *     their trait file. A screen re-adding a local copy — byte-identical or
 *     "just slightly different from" the trait (same normalized tokens) — is a
 *     duplicate definition and goes red here, not in the next audit.
 *  2. RATCHET: the remaining duplicate families are pinned by (name, hash) →
 *     count in DUPLICATE_BASELINE below. Any NEW duplicate family, any count
 *     growth, or any count change (a partial peel without re-pin) is red. The
 *     four withError state-machine shapes (6 sub-families), the onActionDone
 *     message-typed sextet and the rest are known debt with named follow-up
 *     owners — consolidation lanes may only rotate the baseline DOWNWARD, from
 *     a measured red, exactly like the estate census pins.
 *
 * CU-005 hub-screen wave (measured rotation, this lane): the rewritten
 * SharedWithMe/InviteLinks screens PEELLED seven dead two-copy families
 * (the old twin-interface theme(), the lying withCrumbs:2913492d87d3 no-op,
 * the blank view:1a5a675a1be7 pair, back/fetchFailed/manual-subscriptions and
 * the old ctor pair — dropped from the map), JOINED six canonical accessor
 * families by carrying the repo-standard shapes (error/isLoading/items/
 * selectedIndex/withCrumbs/withSelectedIndex, +2 sites each), and added two
 * NEW cohorts the map now pins: the hub-frame __construct (HubClient, cols,
 * rows) pair and the pending() in-flight-clone pair — named here as follow-up
 * debt for the next hub-list screen (FederationSharesScreen, sibling lane) to
 * absorb into a concern.
 *
 * CU-006 hub-screen cure (measured rotation, this lane): FederationSharesScreen
 * was rewritten from the swallow-everything stub onto the canonical hub-list
 * shape, so seven standard cohorts each grew by one member (__construct hub-
 * frame pair -> trio, pending pair -> trio, error/isLoading/items/selectedIndex/
 * withSelectedIndex accessors) and the two init families traded one member (the
 * dead `return null` arm left 165595781cec for the fetchCmd cohort d6e459fc085f).
 * All nine pins above re-measured from the red in this change; the concern
 * extraction this trio now owes (hub-frame ctor + pending) stays named follow-up
 * debt for a consolidation lane — growth here is the consolidation ticket, not
 * a reason to hand-vary the bodies (drift is the failure class 37 stops).
 *
 * CU-007 field-aware printable gate (measured rotation, this lane): the `/`+`:`
 * gate cure added a one-line isEditingText() guard to the ten Input-hosting
 * screens; two pairs came out byte-identical because the guard body is the
 * form property itself (editForm / form read the same way on their pair). The
 * two x2 cohorts above are the measured red re-pinned IN this change — hand-
 * varying the bodies to dodge the ratchet would recreate exactly the drift 37
 * exists to stop. Named follow-up debt: a focused-text-input concern exposing
 * one accessor can peel all ten sites (the six single-member variants would
 * ride along); owned by the next consolidation lane.
 *
 * Hub pairing busy-flag rotation (measured rotation, this lane): the
 * AdminRemoteAccessScreen withError() copy now settles busy through
 * settledBusy() instead of `busy = false`, so it no longer hashes into the
 * withError:5a4c9bf589c3 family. The downward rotation 5 -> 4 is the measured
 * red re-pinned here; the other copies are unchanged.
 *
 * S-admin-12 admin viewport wave (measured rotation, this lane): Duplicates,
 * Watch History and Webhooks switched their Table::render data window from the
 * raw body height to the repo-canonical `- 3` chrome subtraction (blank lead +
 * table header + rule), joining the shape CastScreen already carries. The four
 * definitions are the standard window body, so they hash into one new cohort:
 * viewportRows:28e3db0f1f7e x4, pinned here from the measured red. Hand-varying
 * the three new copies to dodge the ratchet would recreate the drift this guard
 * exists to stop. Named follow-up debt: the four -3 admin/cast copies plus the
 * RemoteAccess candidatesViewportRows sibling want one admin-table viewport
 * concern; owned by the next consolidation lane, not this fix.
 *
 * Red-on-parent law: on the pre-M37 tree, guard 1 fails (37 copies, no trait
 * files) and guard 2 fails (pinned map post-dates the extraction).
 *
 * S-screens-17 GridSweep extraction (measured rotation, this lane): Books,
 * Browse and Detail now drive their grid/window/digest bookkeeping through
 * src/Screen/GridSweep.php. The Books copies of viewportCols/viewportRows/
 * initialWindowEnd vanished (-1 each; initialWindowEnd:5344bef7c76a returns to
 * its pin because the fourth copy was Books'), Books onResize/init left their
 * cohorts, and the planner's own requestedRange()/retryWindow() accessors are
 * byte-identical to the still-pending Library/Photos/Search copies, so they
 * JOIN those cohorts (+1: x4 pinned until parts 17b/17c convert those screens
 * and delete the copies). This rotation also reconciles a PRE-EXISTING stale
 * map: at commit 04f91eb the census (clean git-archive probe, this lane)
 * already showed 15 new families this lane did not author (admin revoke/list-
 * command cohort, the Photos/Search retry-protocol cohort, the PhotoAlbum/
 * Photos onPoster + loadCover pair), 8 vanished pins and 14 drifts. The whole
 * re-pin below is THIS tree's measured red; the retry/onPoster families are
 * named follow-up debt owned by S-screens-17b/17c, the admin cohort by the
 * next admin-screen consolidation lane.
 *
 * S-screens-17b convergence of Library/PhotoAlbum/Photos (measured rotation,
 * this lane): the three screens now drive their grid/window/digest bookkeeping
 * through the same planner, so their private copies left the census: the
 * initialWindowEnd:5344bef7c76a, viewportCols:af50dbe7fc01 and
 * viewportRows:7d2dd319cbef shapes dropped toward the Search remnant, the
 * Photos retryHole/retryWholeFrame pair vanished (that protocol now lives in
 * rewoundAfterFailure()/withRetryDispatched()), and requestedRange/retryWindow/
 * fetchAhead/isRetryKey/init:bb9c6c829ec6 lost their converged copies. The
 * convergence also made the surviving families byte-identical where they
 * previously were not: onPoster/onResize/loadCover/loadVisibleCovers re-hashed
 * into single post-convergence cohorts (x4/x4/x2/x2) and the Library/PhotoAlbum
 * init pair joined init:e23ef3404b86. Pinned again from this tree's measured
 * red, regenerated by the walker, never hand-edited; SearchScreen is the last
 * pending grid carrier (S-screens-17c retires the remnant cohort).
 *
 * S-screens-17c convergence of Search (measured rotation, this lane): the last
 * hand-copied grid carrier now drives its window/generation/rewind/retry/digest
 * bookkeeping through the planner, so its private copies left the census: the
 * requestedRange:8c0d5e47472b and retryWindow:0c7b90132252 shapes fell back to
 * their x2 GridSweep/Music remnant, isRetryKey:013290f709a1 (Music/Search)
 * vanished toward its singleton, and the viewportCols/viewportRows/
 * initialWindowEnd remnants retired with the last non-music carrier. The
 * convergence made Search byte-identical to the already-converged spellings of
 * afterGridChange and the requestedRange/retryWindow/isRetryKey accessors, so
 * those four families joined the Library/Photos twins as new x2 post-
 * convergence cohorts (afterGridChange:21343209dc0a, isRetryKey:b35fb0a5e491,
 * requestedRange:02831091fb7c, retryWindow:4911b3b97fa0). No pending grid
 * carriers remain; the PENDING roster in GridSweepParityTest is empty and the
 * CARD_WIDTH literal lives in exactly one place. Music and the admin grid
 * carriers are separate follow-up consolidation lanes, not part of S-screens-17.
 *
 * S-screens-29 AuthError-translation choke point (measured rotation, this
 * lane): 110 auth-reject arms across src/Screen/ + src/App.php collapsed onto
 * TranslatesAuthErrors (expiredOr/expiredOrNull/expiredSentenceOr), deleting
 * 44 per-screen SESSION_EXPIRED_KEY const copies. The arms themselves live in
 * unnamed closures the walker skips, so only two named-method families changed
 * bytes: PlaylistsScreen/CollectionsScreen armCreate/executeCreate — those two
 * methods already carried identical auth arms at tip (each pair's reject
 * closure is inline code, not a skipped anonymous fn), so the sweep rewrote
 * the bodies in place and rotated both census hashes (armCreate
 * 05376474e53a -> f128d393d79a, executeCreate 21ec42dcc884 -> d7a7572c7106,
 * both still x2 — the pairs' byte-identity itself predates this lane).
 * Re-pinned from this tree's measured red via the regen walker, never
 * hand-edited. Named follow-up debt: the Playlists/Collections create-flow
 * quartet is a genuine byte-identical duplicate family (standing at tip)
 * begging a concern trait — owned by the next consolidation lane, not this
 * fix.
 *
 * S-admin-18b r1 confirm-gate concern extraction (measured rotation, this
 * lane): the pendingAction()/withPending()/cancelPending()/refresh() copies the
 * 18b migration spread across the gate screens are single-sourced in
 * src/Screen/HostsConfirmGate.php, and the Plugins/UserProfiles busy/error
 * rotations in src/Screen/GateBusyStates.php. The trait bodies of
 * cancelPending/idle/working/withError are COMPOSED (through withPending/
 * cancelPending) rather than verbatim, so the pinned Backup/Users pairs of
 * cancelPending:d8b7acf66da9, idle:ad3349890c3a, withError:8d3aaa6a1ae5 and
 * working:0ccdf20fbb06 hold at their pin of 2; the Parental working copy is
 * reordered (observable-identical) instead of left as a third verbatim copy.
 * withTyped:5b9f56916867 dissolves: both members' typed buffers were absorbed
 * into Ui/ConfirmGate::withTyped, outside this src/Screen census, so the entry
 * drops from the map. Re-pinned from this tree's measured red via the regen
 * walker, never hand-edited; the three NEW families that aborted this guard
 * (the gate-copy pendingAction/refresh/withPending cohorts) are gone through
 * extraction, not blessing.
 *
 * S-screens-45 LoadState extraction (measured rotation, part 1 of the
 * S-screens-45 split, this lane): the six public list screens (Collections,
 * Playlists, Favorites, PlaylistDetail, WatchHistory, Recommendations) dropped
 * their byte-identical $error/$loading property pair and the
 * withError/isLoading/error trio onto the new src/Screen/LoadState.php
 * concern — one canonical state machine where a shown error is never also
 * loading. The withError:639c23cc173c x6 family vanished (its sole survivor is
 * the trait definition), error:3beed84b7ad0 rotated 41 -> 36 and
 * isLoading:0b9adf92891c 13 -> 7, all re-pinned from this tree's measured red
 * via the walker, never hand-edited. Named follow-up debt owned by
 * S-screens-45b/45c: the 36 private withError clones (14 content
 * $loaded-polarity hosts plus the 22 admin copies, including the special
 * CastScreen mode-reset and AdminLiveTvScreen 2-arg shapes), the six static-
 * Loading screens' motion-fallback busy pattern, the ERROR_HINT const trio and
 * the baked-newline lang reflow. src/Screen/Concerns/ was already gone at
 * dispatch (the Mutable deletion landed before this lane).
 *
 * [S-screens-45b, this leg]: the 14 content private clones adopted the
 * LoadState concern. The five deec2cb39eeb hosts (Music, ArtistAlbums,
 * MusicArtists, Audiobooks, AudiobookDetail) flipped $loaded-polarity reads
 * onto the canonical flag — their isLoaded bodies became one new family,
 * isLoaded:b96095d5f5b3 x5. The eight 41a7477e3aeb hosts (BookDetail, Books,
 * Browse, Detail, Library, Photos, Player, Search) keep their $loaded render
 * reads for now but take the shared $error property, withError() and
 * error(), syncing $loading wherever $loaded flips; only the lone
 * AdminPluginUpdateScreen copy survives that shape, so
 * withError:41a7477e3aeb leaves the map and the admin sweep (45c) re-pins
 * its families on adoption. CastScreen keeps its mode-reset withError as a
 * class override. [CON-58]: the six static-Loading busy lines (Music,
 * MusicArtists, ArtistAlbums, Audiobooks, AudiobookDetail, BookDetail,
 * Stats) now share the Lang::t + Skeleton::bars motion-fallback pattern
 * (frozen phase under NO_MOTION), and StatsScreen publishes its
 * fetchState gate through Loadable so the App ticker drives it. The six
 * part-1 baked 'Loading X…' literals were reflowed to lang keys. [CON-60]:
 * recommendations.empty lost its baked newline and the Favorites/History
 * baked-newline empty states moved into lang (favorites.empty,
 * history.empty). Measured rotations via the walker: error:3beed84b7ad0
 * 36 -> 23, isLoaded:4f7293604f52 24 -> 19, isLoading:397ff32d7077 5 -> 2,
 * withError:deec2cb39eeb 7 -> 2.
 *
 * [S-screens-45c, this leg]: the admin sweep adopted the same concerns.
 * AdminDuplicatesScreen and AdminWebhooksScreen compose LoadState +
 * RetriesFailedLoad (init()==fetchCmd(), so their r-arms call retryLoad());
 * AdminWatchHistoryScreen and AdminAuthProvidersScreen compose LoadState but
 * keep their local reloading/withError — WatchHistory's arm refetches with
 * currentUserId() where init() passes null, and AuthProviders' copies also
 * clear the toggling and pending states; the trait supplies props, isLoading
 * and error either way. AdminDashboardScreen and AdminMetricsScreen adopted
 * both traits with the $loaded-polarity flip, joining isLoaded:b96095d5f5b3
 * 5 -> 7; their blessed handleKey pair rotated with it (both legs now return
 * retryLoad()) — ebe97b2a3954 out, e784ac115b0d in, same two members. The
 * five gate-less busy screens (Dlna, Filesystem, PluginDetail, Settings,
 * Transcoding) host the new src/Screen/BusyRotationStates.php concern, which
 * takes their verbatim withError/isLoaded/isBusy/error rotation bodies:
 * withError:5a4c9bf589c3 and the two reloading cohorts left the map,
 * error:3beed84b7ad0 23 -> 15, isBusy 12 -> 9, isLoaded:4f7293604f52 19 -> 14
 * (the trait is the one site for each; working/idle/refresh cadences stay
 * host-local at their pins, AdminSettingsScreen keeps its isLoading
 * 397ff32d7077 skeleton predicate). isLoading:0b9adf92891c 7 -> 3: only the
 * FederationShares/InviteLinks/SharedWithMe hub trio keeps the canonical
 * accessor, its LoadState adoption is S-cu-006 territory. The Backup/Users
 * pairs hold at their pin of 2 per the 18b law. The ERROR_HINT trio
 * (Collections, Playlists, InviteLinks) now composes from Help::RETRY +
 * Help::ENTRY_GAP + Help::BACK_DUAL — one literal home, byte-identical bars —
 * and the last two [screens-032] state-scaffold keeps in scope (collections.
 * empty, playlists.empty) moved into the 7-locale catalog. Re-pinned from
 * this tree's measured walker red.
 *
 * S-admin-09 action-busy split (measured rotation, this lane): the ten admin
 * screens now gate mutating input and the 'Working' note on busy || actionBusy,
 * with src/Screen/TracksActionBusy.php carrying the split. The Settings and
 * PluginDetail handleKey bodies converged byte-identically (new
 * handleKey:9693ec7d2de4 x2 — the same hash the corresponding cross-era fix
 * produced for these two screens), and handleKey:4f45b9e8b740 lost its two
 * converted members, leaving the Transcoding remnant a singleton (absent by
 * construction). The same rotation reconciles a PRE-EXISTING stale map: the
 * guard was already red at pristine dced27de (detached-worktree probe, this
 * lane) — the viewportRows:aa8990831669, __construct:0ee650566ed4 and
 * __construct:837a51fc92a4 new families, the vanished coerceError:596e227a29ed
 * and statusLine:deaf070d4e3d pins, and the __construct:b26a51baffce 16 -> 2
 * and viewportRows:28e3db0f1f7e 4 -> 3 count drifts are rails-split/ADMIN-31
 * era movement, adopted per the S-screens-17 stale-map precedent. Re-pinned
 * from this tree's measured walker red, never hand-edited.
 *
 * S-admin-17 EmbeddedForm extraction (measured rotation, this lane): the
 * CU-007 follow-up debt named above is retired — src/Ui/EmbeddedForm.php now
 * carries the one isEditingText() and the quit-intercept/rebuild-on-invalid
 * skeleton (updateEmbeddedForm), adopted by the ten embedded-form admin
 * screens. Both pinned isEditingText cohorts left the src/Screen census (the
 * trait lives in src/Ui, where this walker does not look; the trait-side copy
 * is the single definition, mirroring the S-admin-18b Ui/ConfirmGate placement
 * law); the AdminUsersScreen copy of the cabd08374f49 cohort peeled, leaving
 * its non-admin twin a singleton (absent by construction); and the
 * Users/UserProfiles updateForm pair re-hashed to 11e9af7ad69c at its x2 pin —
 * the wrappers stay byte-identical because the skeleton they call is now
 * single-sourced, which is exactly the drift-stopping shape 37 wants. The new
 * embeddedForms:70bea107ba7f x3 cohort (PluginDetail + Settings + Transcoding
 * — the accessors name the same property, so they hash together) is pinned
 * here as named follow-up debt for the long-term sugar-forms seam (Form::onSubmit /
 * onAbort / embedded() proposed upstream on sugarcraft/sugar-forms; this repo
 * only vendors it — external-target ask, not a blocker), which would retire
 * the accessors and the wrappers alike. Re-pinned from this tree's measured
 * walker red, never hand-edited.
 *
 * CI-sweep-1208 dead-idle removal (measured rotation, this lane): phpstan
 * method.unused convicted six private idle() helpers that no longer have any
 * call site in their own class (AdminBackup/AdminUsers, AdminDlna/
 * AdminPluginDetail/AdminRemoteAccess/AdminSettings — the cadence they served
 * moved to composed paths in earlier consolidation legs). The dead copies
 * deleted; the live idle() users (AdminPluginUpdate, AdminTranscoding) keep
 * their byte-identical pair, so idle:bb3eb9d21a13 rotated 6 -> 2 and the
 * Backup/Users pair idle:ad3349890c3a left the census entirely (a disappearance
 * by deletion, not a partial peel — the 18b law it served is discharged). Re-
 * pinned from this tree's measured walker red, never hand-edited.
 *
 * S-admin-20 PLATE row 11 iecBytes delegation (measured rotation, this lane):
 * the humanBytes:c7e662758ab8 x3 family (AdminDashboard/AdminBackup/
 * AdminLiveTv) folded onto Bytes::human, which now delegates to sugar-core
 * Format::iecBytes; the private copies were deleted outright, so the family
 * left the census entirely (a disappearance by deletion, not a partial peel —
 * the consolidation law it served is discharged, pinned by the extinction arm
 * of tests/Screen/AdminByteFormatterParityTest.php). Re-pinned from this
 * tree's measured walker red, never hand-edited.
 *
 * S-cadmin-023 per-leg backup load fallback (measured rotation, this lane):
 * AdminBackupScreen::withError() now also clears the screen's inline
 * schedule-error state, so the pinned Backup/Users pair
 * withError:8d3aaa6a1ae5 diverged on the Backup side — AdminUsersScreen
 * carries the old body alone and the family drops out of the duplicate
 * census (a disappearance by deliberate divergence, not a partial peel: the
 * second leg's state is exactly what the step adds). Re-pinned from this
 * tree's measured walker red, never hand-edited.
 *
 * S-shell-013 single-owner insecure banner (measured rotation, this lane):
 * the single-owner law dropped the promoted property $insecureServer from
 * LoginScreen::__construct — App::withInsecureBanner() is now the one layer
 * rendering auth.insecure_warning. The pinned Login/Register twin pair
 * __construct:9c6e4b19ba43 diverged on the Login side (RegisterScreen keeps
 * the old shape alone and the family drops out of the duplicate census — a
 * disappearance by deliberate divergence, not a partial peel: the flag's
 * removal is exactly what the step commands). Re-pinned from this tree's
 * measured walker red, never hand-edited.
 *
 * S-screens-023 expiredOr migration of the five list screens (measured
 * rotation, this lane): the 15 hand-written `self::isSessionExpired($e) ? …`
 * reject arms in Collections/Playlists/PlaylistDetail/Favorites/WatchHistory
 * became self::expiredOr() calls, matching the S-screens-29 choke-point
 * shape. The screens' load arms reference per-screen failure classes, so
 * their host methods were never byte-identical twins and rotate silently;
 * the one named-method pair the 29 note pinned is the Playlists/Collections
 * create-flow quartet — both members' inline arms were edited identically,
 * so each pair turned over as one family at its x2 pin: armCreate
 * f128d393d79a -> 5e1e51740b61 and executeCreate d7a7572c7106 ->
 * 92d4b812f77d, same two members each, byte-identity preserved. Re-pinned
 * from this tree's measured walker red, never hand-edited; the named
 * follow-up debt (the quartet begging a concern trait) is untouched and
 * still owned by the next consolidation lane.
 *
 * S-screens-039 auth-wizard resize re-fit (measured rotation, this lane):
 * ServerScreen now threads cols into buildForm and re-aims its input
 * window on WindowSizeMsg (the Login resizedForm idiom, finding
 * console-screens-041). The wizard's new private inputWidth() carries the
 * repo-standard one-line window law (`max(8, $cols - 7)`) byte-identically,
 * so it joins the pinned Login/Register pair: inputWidth:26a080404feb
 * 2 -> 3, re-pinned from this tree's measured walker red, never
 * hand-edited. The wizard's resizedForm copy has no submit-freeze leg
 * (ServerScreen holds no in-flight flag), so it hashes outside the
 * Login/Register resizedForm:7abcfadcefff pair and stays a singleton
 * (absent by construction). Named follow-up debt: the three auth screens'
 * inputWidth copies want one concern trait; owned by the next
 * consolidation lane.
 */
final class ScreenConcernSingleSourceTest extends TestCase
{
    /**
     * The families the M37 batch single-sourced: method => [trait file, census key].
     * The census key is name . ':' . 12-hex md5 over (visibility + signature + body)
     * token text; regenerate with the walker below — do not hand-edit hashes.
     *
     * @var array<string, array{trait: string, key: string}>
     */
    private const CANONICAL = [
        'resizedTo' => ['trait' => 'ResizesTo.php', 'key' => 'resizedTo:a0e140ed4091'],
        'resolveUrl' => ['trait' => 'ResolvesUrls.php', 'key' => 'resolveUrl:628aa06fbe13'],
        'selectPrev' => ['trait' => 'SelectsPrevious.php', 'key' => 'selectPrev:a62b591745b3'],
        'selectNext' => ['trait' => 'SelectsNext.php', 'key' => 'selectNext:ac421f261e67'],
    ];

    /**
     * Duplicate (name, signature, body) families in src/Screen/ NOT yet single-
     * sourced (each key is name . ':' . 12-hex; count is the number of classes
     * carrying the byte-identical definition — the trait files themselves count
     * once and single definitions are absent by construction).
     *
     * @var array<string, int>
     */
    private const DUPLICATE_BASELINE = [
        '__construct:0ee650566ed4' => 2,
        '__construct:6c37938acb1a' => 3,
        // [S-console-once-18]: 4 → 5 — DeviceSessionsScreen's promoted-property
        // constructor joins the common (client, cols=80, rows=24) shape. Measured
        // red, re-pinned (no method body was copied into the file).
        '__construct:7301c5ce50ce' => 5,
        '__construct:837a51fc92a4' => 2,
        // [S-shell-013]: 2 → 1 — the Login/Register twin pair above left the
        // duplicate census when LoginScreen's $insecureServer constructor leg
        // was removed (single-owner banner law); RegisterScreen carries the
        // old shape alone. Measured red, re-pinned.
        '__construct:b26a51baffce' => 2,
        // [phlix-console-client__screens::S-screens-003]: 21343209dc0a →
        // 4d3999630e11, count unchanged at 2. The paged-grid eviction law
        // prepended the same `evictOutsideWindow` pair-call to both members of
        // the Library/Search afterGridChange twin, so the family re-hashed
        // without gaining, losing or moving a member (the census strips
        // comments; the code is identical by design — one law, two grids).
        // Measured walker red, re-pinned; the twin's concern-trait home stays
        // with the S-screens-032 consolidation.
        'afterGridChange:4d3999630e11' => 2,
        'albumsByIndex:4243b72bcb43' => 2,
        // [S-screens-023]: f128d393d79a → 5e1e51740b61 — the expiredOr
        // migration rewrote both members' inline create-arms identically, so
        // the pair rotated as one family at its x2 pin (byte-identity kept;
        // the S-screens-29 note above describes the same rotation one era
        // back). Measured walker red, re-pinned; the quartet's concern-trait
        // debt stays with the next consolidation lane.
        'armCreate:5e1e51740b61' => 2,
        'cancelPending:d8b7acf66da9' => 2,
        'closeEdit:3d3de328ffc8' => 2,
        'closeForm:d34a890eb71f' => 3,
        'coerce:a822c509e3a0' => 2,
        'coerceJson:07adebc467f8' => 2,
        // [phlix-console-client__screens::S-screens-045]: 545f60b6ecd6 → fc6700811a00,
        // count unchanged at 2. The Collections/Playlists createOverlay twins both
        // carried the same hand-rolled `str_replace('{name}', …, Lang::t(…))` line,
        // and the migration rewrote that line identically in both files — so the
        // family re-hashes without gaining, losing or moving a member. Measured
        // walker red, never hand-edited.
        'createOverlay:fc6700811a00' => 2,
        'crumbLabel:a26cf16aa513' => 3,
        'crumbLabel:d5115694604e' => 3,
        'editingKey:c8c0a39d4bcf' => 2,
        // [S-admin-17]: the EmbeddedForm extraction retired both isEditingText
        // cohorts (the concern now lives in src/Ui, outside this census) and
        // re-hashed the Users/UserProfiles updateForm pair; the three
        // [$this->editForm] accessors (PluginDetail, Settings, Transcoding)
        // name the same property, so they hash into this cohort — pinned here
        // as named follow-up debt the long-term sugar-forms Form::embedded()
        // seam retires. Measured walker red, never hand-edited.
        'embeddedForms:70bea107ba7f' => 3,
        'entries:3e32494a5a8d' => 2,
        // [S-console-once-18]: 15 → 16 — DeviceSessionsScreen's error() accessor joins.
        'error:3beed84b7ad0' => 16,
        // [S-screens-023]: d7a7572c7106 → 92d4b812f77d — same rotation as the
        // armCreate pair above, measured walker red, re-pinned.
        // [phlix-console-client__msg::S-msg-005]: 92d4b812f77d →
        // cf9eb97c8127 — the PlaylistCreatedMsg → PlaylistCreateDoneMsg
        // rename edited both members of the Playlists/Collections pair
        // identically (the ctor call lives in executeCreate), so the family
        // turned over as one at its x2 pin, same two members, byte-identity
        // preserved. Measured walker red, re-pinned; the named follow-up debt
        // (the quartet begging a concern trait) is untouched.
        'executeCreate:cf9eb97c8127' => 2,
        'fetchAhead:fee10b3c9dfb' => 4,
        'formError:dec963054647' => 2,
        'grid:fb0b34ba4cae' => 5,
        'handleCreateKey:f7fbd0067500' => 2,
        'handleKey:9693ec7d2de4' => 2,
        'handleKey:e784ac115b0d' => 2,
        'hasHero:1152db42ad5e' => 2,
        // [phlix-console-client__screens::S-screens-063]: family DROPPED (2 → 0).
        // The two byte-identical heroPlaceholder() copies (DetailScreen +
        // BookDetailScreen) folded into the one placeholder idiom: both call
        // sites now draw the image-slot arm through
        // {@see \Phlix\Console\Ui\Skeleton::block()}, so there is no per-screen
        // copy left to pin. Measured walker red, re-pinned by deletion.
        'idle:bb3eb9d21a13' => 2,
        'init:165595781cec' => 5,
        'init:604dc9070fd5' => 2,
        'init:72aaaf30429a' => 2,
        'init:777b09e16101' => 2,
        'init:bb9c6c829ec6' => 4,
        'init:bf44542cbb17' => 3,
        'init:d6e459fc085f' => 21,
        'init:e23ef3404b86' => 2,
        'initialWindowEnd:a846b8a5acdf' => 4,
        // [S-screens-039]: 2 → 3 — ServerScreen's resize re-fit added the
        // standard one-line inputWidth law to the auth wizard. Measured red,
        // re-pinned; hand-varying the body to dodge the ratchet would
        // recreate the drift this guard exists to stop.
        'inputWidth:26a080404feb' => 3,
        'isBusy:6ac4254d769d' => 9,
        // [S-screens-048]: 0 → 2 — the typed-confirm gate law makes the
        // byte-exact compare identical across the delete/clear VOs by design:
        // Collection/HistoryClear isConfirmed() are the one resolved-word
        // compare (`$this->typed !== '' && $this->typed === self::word()`),
        // the Playlist copy keeps its action guard and stays a singleton.
        // Measured red, re-pinned; hand-varying the bodies would recreate the
        // drift this guard exists to stop. Named follow-up debt: the three
        // VOs want one typed-confirm concern; owned by the next consolidation
        // lane.
        'isConfirmed:6354cd64eaa1' => 2,
        'isCreating:b364a5cd3ed2' => 2,
        'isEditing:4b72f14022a8' => 2,
        'isEditing:7de7a84db62b' => 2,
        'isFiltering:3cc4fdab72f6' => 2,
        'isLoaded:4f7293604f52' => 14,
        'isLoaded:b96095d5f5b3' => 7,
        'isLoading:0b9adf92891c' => 4,
        'isLoading:397ff32d7077' => 2,
        'isRetryKey:b35fb0a5e491' => 2,
        'items:149b6d301cf3' => 10,
        'listCommand:9ced0a14f67d' => 2,
        // [S-msg-008]: hash rotated a0841c9944b2 → 1e8df8119a3e at count 2 —
        // Photos/PhotoAlbum loadCover were the pinned pair, and the step's
        // generation tagging edited both members identically. Measured red,
        // re-pinned; the pair itself is unchanged in shape (the named
        // concern-trait debt predates this landing).
        'loadCover:1e8df8119a3e' => 2,
        'loadVisibleCovers:86a58098abd1' => 2,
        'name:35553c293466' => 3,
        'onPoster:5789d1b1b0b6' => 4,
        'onResize:594ad8e7a4d8' => 4,
        'openCreate:bc4e36b2a15d' => 2,
        'openSelected:c734f547b2f3' => 2,
        'partialError:171bfcafb538' => 3,
        'pending:d1ad2ab00e24' => 4,
        'pollEpoch:ee834455d131' => 2,
        'query:ccb55d034c21' => 2,
        'refresh:0e361c8648b5' => 3,
        'requestedRange:02831091fb7c' => 2,
        'requestedRange:8c0d5e47472b' => 2,
        'resizedForm:7abcfadcefff' => 2,
        'retryWindow:0c7b90132252' => 2,
        'retryWindow:4911b3b97fa0' => 2,
        // [S-screens-036]: 0 → 3 — the catalog-resolved revoke confirm-word
        // accessor is the one-line `return Lang::t('confirm.word.revoke');`
        // on DeviceSessions/FederationShares/InviteLinks once their typed
        // prompts moved onto the shared `confirm.type` key (the word the
        // prompt names and the bytes the gate compares cannot drift apart,
        // [review console-screens-050]). Identical by design, same class as
        // the `word:22c80e3c9847` delete-VO pair. Measured red, re-pinned.
        // Named follow-up debt: one typed-confirm concern owning the
        // word/isConfirmed cap across the revoke family.
        'revokeWord:c0b4b01d478c' => 3,
        'selectedAlbum:33302c7a0a82' => 2,
        'selectedIndex:47e270ff73c1' => 18,
        'selectedIndex:fa97ddbb435c' => 14,
        'teardown:145ee1b308bc' => 6,
        'total:86673e3933c3' => 3,
        'update:b40497285a79' => 2,
        'updateForm:11e9af7ad69c' => 2,
        'viewportRows:28e3db0f1f7e' => 3,
        'viewportRows:6c964e2db665' => 3,
        'viewportRows:7619a6bc8349' => 2,
        'viewportRows:9330f2634e3d' => 5,
        'viewportRows:aa8990831669' => 2,
        'viewportRows:ce5064a54ecb' => 6,
        'withCrumbs:1c62c2ce3e24' => 51,
        'withGrid:618a99b61c5d' => 4,
        // [phlix-console-client__msg::S-msg-002]: withHero:ced471cbb73c x2 (the
        // DetailScreen/BookDetailScreen clone-mutate pair) dropped out of the
        // census — DetailScreen's copy grew the inline/overlay embed branch
        // (heroImageId) and is now a singleton, while BookDetailScreen's cover
        // arm already embeds through the load-time marker and keeps the old
        // shape. Measured walker red, re-pinned by deletion; no new cohort
        // formed. Named follow-up debt: if BookDetailScreen ever needs its own
        // embed branch, the two want one hero-accept concern, not a re-inline.
        'withPendingCreate:bf67159b0e16' => 2,
        'withPendingRevoke:6a4d757d484c' => 3,
        'withSelectedIndex:415180d2cb34' => 4,
        'withSelectedIndex:e2cbfac9d35f' => 10,
        'working:0ccdf20fbb06' => 2,
        'working:0d0f93489d35' => 2,
        'working:2574aa17e123' => 6,
        // [S-screens-048]: 0 → 2 — the catalog-resolved confirm-word accessor
        // is the one-line `return Lang::t('confirm.word.delete');` on both
        // delete VOs; identical by design (the seat's own acceptance asks the
        // gates to share one minted token). Measured red, re-pinned. Named
        // follow-up debt: one typed-confirm concern owning word()/isConfirmed()
        // across the PendingAction family; owned by the next consolidation lane.
        'word:22c80e3c9847' => 2,
    ];

    public function testTheExtractedFamiliesAreDefinedExactlyOnceInTheTraits(): void
    {
        $census = self::census();

        foreach (self::CANONICAL as $method => $pin) {
            $sites = $census[$pin['key']] ?? [];
            $files = array_map(static fn(array $s): string => $s[0], $sites);
            self::assertSame(
                [$pin['trait']],
                $files,
                "src/Screen method {$method} must be defined exactly once, in {$pin['trait']} — "
                . 'sites seen: ' . implode(', ', array_map(static fn(array $s): string => $s[0] . ':' . $s[1], $sites))
                . ' (move call sites to `use ' . substr($pin['trait'], 0, -4) . ';` instead of a local copy)',
            );
        }
    }

    public function testEveryCanonicalTraitFileExistsAndTheCensusSeesItsMethod(): void
    {
        foreach (self::CANONICAL as $method => $pin) {
            $path = self::screenDir() . '/' . $pin['trait'];
            self::assertFileExists($path, "the {$method} trait vanished — the screens lost their helper");
            self::assertStringContainsString(
                'function ' . $method . '(',
                (string) file_get_contents($path),
                $pin['trait'] . ' no longer declares ' . $method . '()',
            );
        }
    }

    public function testTheDuplicateFamilyRatchetHolds(): void
    {
        $current = [];
        foreach (self::census() as $key => $sites) {
            if (count($sites) >= 2) {
                $current[$key] = count($sites);
            }
        }

        $new = array_diff_key($current, self::DUPLICATE_BASELINE);
        self::assertSame(
            [],
            $new,
            'new byte-identical copy-paste family/families in src/Screen (extract to a concern trait, '
            . 'or move the call sites to an existing one): '
            . implode(', ', array_map(static fn(string $k): string => $k . ' x' . $current[$k], array_keys($new))),
        );

        $vanished = array_diff_key(self::DUPLICATE_BASELINE, $current);
        self::assertSame(
            [],
            $vanished,
            'pinned duplicate families dropped out of the census without a re-pin of DUPLICATE_BASELINE '
            . '(a consolidation that also rotated the canonical pins needs the baseline regenerated '
            . 'from the measured state): ' . implode(', ', array_keys($vanished)),
        );

        foreach (self::DUPLICATE_BASELINE as $key => $count) {
            self::assertArrayHasKey($key, $current);
            self::assertSame(
                $count,
                $current[$key],
                "family {$key} count drifted (pinned {$count}, seen {$current[$key]}) — growth is the exact "
                . 'failure class M-CONSOLE-37 exists to stop; a downward count means a partial peel: '
                . 'finish the consolidation into the traits or fold the copies back, then re-pin',
            );
        }
    }

    /**
     * Full method census of src/Screen/*.php.
     *
     * @return array<string, list<array{0: string, 1: int}>> key => sites (file, line)
     */
    private static function census(): array
    {
        $fams = [];
        $dir = self::screenDir();
        if (!is_dir($dir)) {
            throw new RuntimeException('single-source guard expects ' . $dir);
        }
        $it = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
        $files = [];
        foreach (new RecursiveIteratorIterator($it) as $f) {
            if ($f->isFile() && $f->getExtension() === 'php') {
                $files[] = $f->getPathname();
            }
        }
        sort($files);
        self::assertNotEmptyForGuard($files);

        foreach ($files as $file) {
            $tokens = token_get_all((string) file_get_contents($file));
            $n = count($tokens);
            for ($i = 0; $i < $n; $i++) {
                $t = $tokens[$i];
                if (!is_array($t) || $t[0] !== T_FUNCTION) {
                    continue;
                }
                $name = null;
                $nameIdx = null;
                for ($j = $i + 1; $j < $n; $j++) {
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                        continue;
                    }
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                        $name = $tokens[$j][1];
                        $nameIdx = $j;
                    }
                    break;
                }
                if ($name === null) {
                    continue;
                }
                $brace = null;
                for ($j = $nameIdx + 1; $j < $n; $j++) {
                    if ($tokens[$j] === '{') {
                        $brace = $j;
                        break;
                    }
                    if ($tokens[$j] === ';') {
                        break;
                    }
                }
                if ($brace === null) {
                    continue;
                }
                $depth = 0;
                $end = null;
                for ($j = $brace; $j < $n; $j++) {
                    $tk = $tokens[$j];
                    if ($tk === '{') {
                        $depth++;
                    } elseif ($tk === '}') {
                        $depth--;
                        if ($depth === 0) {
                            $end = $j;
                            break;
                        }
                    }
                }
                $bodyN = self::normTokens($tokens, $brace + 1, (int) $end);
                $sigN = self::normTokens($tokens, $i, $brace);
                $vis = '';
                for ($j = $i - 1; $j >= 0; $j--) {
                    $tk = $tokens[$j];
                    if (is_array($tk) && $tk[0] === T_WHITESPACE) {
                        continue;
                    }
                    if (is_array($tk) && in_array($tk[0], [T_PRIVATE, T_PUBLIC, T_PROTECTED, T_STATIC, T_FINAL, T_ABSTRACT], true)) {
                        $vis = strtolower($tk[1]) . ' ' . $vis;
                        continue;
                    }
                    break;
                }
                $key = $name . ':' . substr(md5($vis . $sigN . $bodyN), 0, 12);
                $fams[$key][] = [basename($file), $t[2]];
            }
        }

        return $fams;
    }

    /**
     * @param list<array{0: mixed}|string> $tokens
     */
    private static function normTokens(array $tokens, int $from, int $to): string
    {
        $out = '';
        for ($j = $from; $j < $to; $j++) {
            $tk = $tokens[$j];
            if (is_array($tk) && in_array($tk[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($tk) ? $tk[1] : $tk;
        }

        return $out;
    }

    private static function screenDir(): string
    {
        return dirname(__DIR__, 3) . '/src/Screen';
    }


    /**
     * @param list<string> $files
     */
    private static function assertNotEmptyForGuard(array $files): void
    {
        if ($files === []) {
            throw new RuntimeException('src/Screen/ discovery broke — the guard would pass vacuously');
        }
    }
}
