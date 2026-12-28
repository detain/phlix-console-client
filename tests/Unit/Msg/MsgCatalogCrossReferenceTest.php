<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Msg;

use Phlix\Console\App;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The CI-visible Msg catalog cross-reference harness [S-msg-18].
 *
 * The whole S-msg wave (13/13b/16 and the delete steps) moved this family by
 * hand: renames, dead-carrier removals, grammar repairs. Every one of those
 * steps left a docblock promise that its exceptions are "allowlisted in the
 * S-msg-18 catalog harness" — this file is that promise kept, the gate that
 * makes the catalog's invariants CI-visible instead of folklore:
 *
 * (a) wiring: every carrier is both EMITTED (some src site constructs it or
 *     calls its factories) and HANDLED (an App::msgHandlers() key or a screen
 *     instanceof arm) — KEEP_UNWIRED below is the escape hatch and it is
 *     EMPTY at landing, exactly because the delete steps swept the dead six,
 *     the download trio, InitMsg and the subtitle pair out of existence; the
 *     pair came back half-way, since SubtitleDownloadedMsg was re-landed with
 *     a producer (src/Screen/DetailScreen.php:1045) while SyncPlayLeftMsg
 *     stayed removed, and a wired carrier needs no entry here;
 * (b) tests: every carrier is TOUCHED BY TEST CODE under tests/ —
 *     dispatched, statically asserted or armed on — except the documented
 *     seed set. [review console-msg-010] tightened the probe from the bare
 *     word to code patterns: an import line or a docblock sentence used to
 *     satisfy this arm, which made it decorative;
 * (c) grammar: fetches pair `<Domain>LoadedMsg` with `<Domain>FailedMsg` and
 *     actions end `<Verb>DoneMsg` — the nine S-msg-13b exceptions are
 *     allowlisted HERE (notably RegisterSucceededMsg, deliberately kept
 *     Succeeded by 13b and retired-pinned by the suffix census below).
 *     The Done law was folklore until [review console-msg-005]: five success
 *     carriers hid under past participles the pairing arm could not see,
 *     pinning their Failed siblings into UNPAIRED_FAILED_STEMS forever; the
 *     five were renamed onto the Done suffix, their stems deleted from the
 *     allowlist, and the Done-concept census arm below makes the law
 *     CI-visible so a participle can never again impersonate a Done carrier;
 * (d) isolation: src/Msg files never import a Screen or Ui class (the
 *     S-msg-07 envelope-purity invariant — a Msg must not know where it is
 *     rendered), with the one measured Bytes-formatting exception named;
 * (e) property words: failure text is `reason` (post S-msg-14 cohort,
 *     shrinking), admin failure text is uniformly `message`, nothing declares
 *     `error`, the poster family speaks `marker`/`imageId`, never `mediaId`
 *     (the two hero carriers are the adjudicated exception — they MUST stamp
 *     `mediaId`, [review console-msg-001], and so MUST the three player
 *     async carriers S-msg-009 stamped: TrickplayLoaded/Failed and
 *     SiblingsLoaded, pinned by testPlayerAsyncCarriersStampMediaId), and no
 *     non-admin carrier speaks
 *     `mediaItemId` (S-msg-004 renamed the three drifting carriers onto
 *     `mediaId`). The supersession stamp — the counter whose whole job is
 *     "apply only if still the latest request" — speaks `generation` and
 *     nothing else: S-msg-006 swept the two non-admin carriers that had
 *     drifted onto `seq`/`epoch` (SearchDebouncedMsg, DownloadTickMsg), and
 *     the self-sustaining tick-chain `epoch` carriers are the adjudicated
 *     distinct concept allowlisted below [review console-msg-006].
 *
 * (f) dispatch coverage [review console-msg-010]: every carrier is either
 *     an App::msgHandlers() dispatch key or has a real dispatch site under
 *     tests/ (the S-msg-16 `new X`/`->update(X` regex from
 *     AppDispatchMapTest) — else it sits in UNTESTED_ALLOWLIST citing a
 *     finding token. The producer-side idiom (run the async command,
 *     assert what landed) means most carriers legitimately never construct
 *     their envelope in a test; the allowlist is the designed set that
 *     admits it, and its rot guard forces an entry out the moment a
 *     carrier is both touched by test code and genuinely dispatched.
 *
 * (g) domain prefixes [review console-msg-019]: the transcode domain rides
 *     two prefixes and the split is adjudicated, not accidental —
 *     `Transcode{Started,Poll,Status}Msg` are the player's (consumed only by
 *     src/Screen/PlayerScreen.php, the S-msg-003 ladder/poll arms) while
 *     `Transcoding{Loaded,Failed,ActionDone,ActionFailed}Msg` are the admin
 *     console's (consumed only by src/Screen/AdminTranscodingScreen.php).
 *     The admin quartet rides non-admin names because renaming it onto
 *     `Admin*` moves the admin-group file boundary itself — the Admin*
 *     prefix is what HeaderGateTest.php:32-35 and the reason/message arms
 *     carve the groups on — so the rename stays a cross-group owner call and
 *     this step lands the document-and-pin arm under owner ruling n22 (go,
 *     build-out preference). Started/Poll/Status answer to no
 *     Loaded/Failed/Done law, which is exactly why the pairing arm can never
 *     see drift here; the census pin below
 *     (testTranscodePrefixesStayOnTheirDocumentedSide) convicts a new
 *     `Transcod*` carrier or an existing one wired into another screen, so
 *     every carrier lands on the documented side.
 *
 * Allowlists are living documents with rot guards: every entry is asserted
 * STILL-true today (a newly paired stem, newly tested class, or newly
 * reason-worded cohort member must be deleted from this file before it can
 * pass), so the lists only ever shrink.
 *
 * Mutation teeth (recorded in the landing commit): planting a fresh
 * src/Msg/ProbeMsg.php that nothing constructs turns arm (a) red; deleting a
 * grammar exception from the allowlist turns arm (c) red; deleting the
 * S-msg-003 transcode tests turns arm (f) red — TranscodeStartedMsg and
 * TranscodePollMsg lose their only dispatch sites; and SessionStartedMsg /
 * SubtitleVttLoadedMsg, whose only occurrences under tests/ were an import
 * and prose, now have to sit in the allowlist because the tightened arm (b)
 * no longer counts text. Planting src/Msg/TranscodeLoadedMsg.php, or wiring
 * TranscodingLoadedMsg into any non-admin screen, turns arm (g) red.
 */
final class MsgCatalogCrossReferenceTest extends TestCase
{
    /**
     * The nine carriers S-msg-13b documented as deliberate grammar
     * exceptions (each names this harness in its own docblock).
     */
    private const GRAMMAR_EXCEPTIONS = [
        'BrowseFavoritesLoadedMsg',
        'CastActionDoneMsg',
        'CastActionFailedMsg',
        'DownloadCompleteMsg',
        'FavoritesLoadedMsg',
        'PlayerPrepareFailedMsg',
        'PlayerReadyMsg',
        'RegisterFailedMsg',
        'RegisterSucceededMsg',
    ];

    /**
     * `<Stem>LoadedMsg` carriers with no same-stem `FailedMsg` sibling.
     * Pure-state fetches whose failure path rides the generic error-toast
     * surface rather than a per-domain FailedMsg; seed from the measured
     * catalog — shrinking only.
     */
    private const UNPAIRED_LOADED_STEMS = [
        'AdminBackups',
        'AdminDlnaStatus',
        'AdminLiveTvChannels',
        'AdminLiveTvGuide',
        'AdminLiveTvRecordings',
        'AdminLiveTvSeriesRules',
        'AdminLiveTvTuners',
        'AdminLogFiles',
        'AdminLogTail',
        'AdminRemoteStatus',
        'AdminScanStatus',
        'AudioTracks',
        'AudiobookChapters',
        'AudiobookProgress',
        'AudiobooksRange',
        'BookDetailPoster',
        'BooksRange',
        'CastStatus',
        'ChildPoster',
        'ContinueWatching',
        'CreateLibraries',
        'DetailPoster',
        'Facets',
        'FederationSharesOutgoing',
        'GridPoster',
        'LetterIndex',
        'LibraryMedia',
        'MediaRange',
        'MusicArtistsRange',
        'MusicRange',
        'PaletteLibraries',
        'ParentalSchedules',
        'ParentalStreamLimits',
        'ParentalTags',
        'PhotoExif',
        'PhotoRange',
        'PlaybackMarkers',
        'PlaybackPrefs',
        'PlaylistAddChoices',
        'PlaylistChoices',
        'Poster',
        'Ratings',
        'Siblings',
        'SubtitleVtt',
        'SyncPlayGroups',
        'ThemeCatalog',
    ];

    /**
     * `<Stem>FailedMsg` carriers with no same-stem Loaded/Done sibling —
     * mutations and admin probes that report failure but never announce a
     * loaded state; seed from the measured catalog — shrinking only.
     */
    private const UNPAIRED_FAILED_STEMS = [
        'AdminBackup',
        'AdminDlna',
        'AdminLiveTv',
        'AdminLog',
        'AdminPluginSetting',
        'AdminRemote',
        'Audiobooks',
        'Books',
        'Cast',
        'Download',
        'FederationShares',
        'Library',
        'MusicArtists',
        'Music',
        'Photos',
        'RatingSet',
        'SyncPlay',
    ];

    /**
     * Carriers with no src site constructing (or factory-calling) them.
     * EMPTY at landing by design: the S-msg delete waves (dead six,
     * download trio, InitMsg, SubtitleDownloaded/SyncPlayLeft) removed every
     * carrier that was not wired, and S-msg-13b retired
     * ShufflePlayMsg behind its enum parse. The subtitle pair came back
     * half-way: SubtitleDownloadedMsg was re-landed with a producer by
     * [S-console-once-15] (src/Screen/DetailScreen.php:1045) while
     * SyncPlayLeftMsg stayed removed, so the wired survivor needs no entry
     * here and the list is still empty. A future genuine keep-unwired
     * decision lands HERE with a finding token, never as a silent red.
     */
    private const KEEP_UNWIRED = [];

    /**
     * Carriers the coverage gate excuses, each citing the finding token
     * that put it here [review console-msg-010]. An entry excuses either
     * arm: (b) no test CODE touches the class at all — imports and docblock
     * prose stopped counting when the probe tightened to code patterns — or
     * (f) no dispatch site under tests/ and no App::msgHandlers() key, the
     * producer-side idiom (run the async command, assert what landed) never
     * constructing the envelope itself. Seed from the measured catalog —
     * shrinking only, rot-guarded: once a carrier is both touched and
     * dispatched the entry excuses nothing and must go, and every entry
     * must keep its finding token.
     *
     * @var array<string, string> carrier short name => finding token
     */
    private const UNTESTED_ALLOWLIST = [
        'AdminAuthProvidersFailedMsg' => '[review console-msg-010]',
        'AdminAuthProvidersToggledMsg' => '[review console-msg-010]',
        'AdminBackupActionDoneMsg' => '[review console-msg-010]',
        'AdminBackupActionFailedMsg' => '[review console-msg-010]',
        'AdminBackupScheduleUpdatedMsg' => '[review console-msg-010]',
        'AdminBackupsPartialMsg' => '[review console-msg-010]',
        'AdminDashboardLoadedMsg' => '[review console-msg-010]',
        'AdminDlnaActionDoneMsg' => '[review console-msg-010]',
        'AdminDlnaActionFailedMsg' => '[review console-msg-010]',
        'AdminDlnaFailedMsg' => '[review console-msg-010]',
        'AdminDuplicatesFailedMsg' => '[review console-msg-010]',
        'AdminFilesystemFailedMsg' => '[review console-msg-010]',
        'AdminLibraryActionFailedMsg' => '[review console-msg-010]',
        'AdminLibraryScanHistoryFailedMsg' => '[review console-msg-010]',
        'AdminLiveTvActionDoneMsg' => '[review console-msg-010]',
        'AdminLiveTvActionFailedMsg' => '[review console-msg-010]',
        'AdminLiveTvChannelsLoadedMsg' => '[review console-msg-010]',
        'AdminLiveTvFailedMsg' => '[review console-msg-010]',
        'AdminLiveTvGuideLoadedMsg' => '[review console-msg-010]',
        'AdminLiveTvRecordingsLoadedMsg' => '[review console-msg-010]',
        'AdminLiveTvSeriesRulesLoadedMsg' => '[review console-msg-010]',
        'AdminLogsFollowRetryMsg' => '[review console-msg-010]',
        'AdminMergeFailedMsg' => '[review console-msg-010]',
        'AdminMetricsFailedMsg' => '[review console-msg-010]',
        'AdminPluginActionDoneMsg' => '[review console-msg-010]',
        'AdminPluginActionFailedMsg' => '[review console-msg-010]',
        'AdminPluginCatalogActionDoneMsg' => '[review console-msg-010]',
        'AdminPluginCatalogActionFailedMsg' => '[review console-msg-010]',
        'AdminPluginCatalogFailedMsg' => '[review console-msg-010]',
        'AdminPluginDetailFailedMsg' => '[review console-msg-010]',
        'AdminPluginSettingFailedMsg' => '[review console-msg-010]',
        'AdminPluginSettingSavedMsg' => '[review console-msg-010]',
        'AdminPluginsLoadedMsg' => '[review console-msg-010]',
        'AdminPortForwardCandidatesFailedMsg' => '[review console-msg-010]',
        'AdminProfileActionDoneMsg' => '[review console-msg-010]',
        'AdminProfileActionFailedMsg' => '[review console-msg-010]',
        'AdminProfilesLoadedMsg' => '[review console-msg-010]',
        'AdminRemoteActionDoneMsg' => '[review console-msg-010]',
        'AdminRemoteActionFailedMsg' => '[review console-msg-010]',
        'AdminRemoteFailedMsg' => '[review console-msg-010]',
        'AdminRemoteStatusLoadedMsg' => '[review console-msg-010]',
        'AdminServerRestartFailedMsg' => '[review console-msg-010]',
        'AdminSettingActionFailedMsg' => '[review console-msg-010]',
        'AdminSettingsFailedMsg' => '[review console-msg-010]',
        'AdminSettingsLoadedMsg' => '[review console-msg-010]',
        'AdminUserActionDoneMsg' => '[review console-msg-010]',
        'AdminUserActionFailedMsg' => '[review console-msg-010]',
        'AdminWebhooksFailedMsg' => '[review console-msg-010]',
        'AudioTracksLoadedMsg' => '[review console-msg-010]',
        'AudiobookFailedMsg' => '[review console-msg-010]',
        'AudiobooksFailedMsg' => '[review console-msg-010]',
        'BookFailedMsg' => '[review console-msg-010]',
        'BookLoadedMsg' => '[review console-msg-010]',
        'BootResolvedMsg' => '[review console-msg-010]',
        'CastDevicesFailedMsg' => '[review console-msg-010]',
        'CastDevicesLoadedMsg' => '[review console-msg-010]',
        'CastStopDoneMsg' => '[review console-msg-010]',
        'CastStopFailedMsg' => '[review console-msg-010]',
        'ChildrenFailedMsg' => '[review console-msg-010]',
        'DetailFailedMsg' => '[review console-msg-010]',
        'FavoriteRemoveDoneMsg' => '[review console-msg-010]',
        'FavoriteRemoveFailedMsg' => '[review console-msg-010]',
        'HistoryClearDoneMsg' => '[review console-msg-010]',
        'HistoryClearFailedMsg' => '[review console-msg-010]',
        'HistoryRemoveDoneMsg' => '[review console-msg-010]',
        'HistoryRemoveFailedMsg' => '[review console-msg-010]',
        'HubPairingDoneMsg' => '[review console-msg-010]',
        'HubPairingPollDoneMsg' => '[review console-msg-010]',
        'LetterIndexLoadedMsg' => '[review console-msg-010]',
        'ParentalSchedulesLoadedMsg' => '[review console-msg-010]',
        'PlaybackPrefsLoadedMsg' => '[review console-msg-010]',
        'PlaylistCreateFailedMsg' => '[review console-msg-010]',
        'PlaylistCreateDoneMsg' => '[review console-msg-010]',
        'PlaylistDetailFailedMsg' => '[review console-msg-010]',
        'PlaylistItemAddedMsg' => '[review console-msg-010]',
        'PlaylistsFailedMsg' => '[review console-msg-010]',
        'RecommendationDismissFailedMsg' => '[review console-msg-010]',
        'SessionStartedMsg' => '[review console-msg-010]',
        'ShufflePlayFailedMsg' => '[review console-msg-010]',
        'SleepTimerTickMsg' => '[review console-msg-010]',
        'StatsFailedMsg' => '[review console-msg-010]',
        'StatsLoadedMsg' => '[review console-msg-010]',
        'SubtitleSearchFailedMsg' => '[review console-msg-010]',
        'SubtitleVttLoadedMsg' => '[review console-msg-010]',
        'SyncPlayGroupStateMsg' => '[review console-msg-010]',
        'SyncPlayHostChangedMsg' => '[review console-msg-010]',
    ];

    /**
     * Non-admin FailedMsg carriers whose error text is still `$message` — or
     * that carry no user-visible error text at all (pure markers / generation
     * carriers: `TrickplayFailedMsg` names only the failed item's `$mediaId`
     * [review console-msg-009], `PhotoImageFailedMsg`
     * holds only the load `$generation`). The S-msg-14 rename wave
     * standardises the visible cohort onto `reason`; these are the measured
     * survivors — shrinking only, rot-guarded.
     */
    private const ERROR_WORD_MESSAGE_COHORT = [
        'PhotoImageFailedMsg',
        'TrickplayFailedMsg',
    ];

    /**
     * src/Msg files permitted to import a Ui class: Bytes is a pure
     * formatting value object (byte-count rendering for the download
     * envelope), not a screen dependency — the S-msg-07 purity invariant is
     * about renderers, not formatters.
     */
    private const UI_IMPORT_EXCEPTIONS = [
        'DownloadCompleteMsg' => ['Phlix\\Console\\Ui\\Bytes'],
    ];

    /**
     * The cell/grid poster-render family: their identity is marker/imageId
     * (Child carries its owning parentId), never mediaId.
     */
    private const POSTER_LOADED_FAMILY = [
        'ChildPosterLoadedMsg',
        'GridPosterLoadedMsg',
        'PhotoImageLoadedMsg',
        'PosterLoadedMsg',
    ];

    /**
     * The hero-poster carriers: the adjudicated mediaId exception
     * [review console-msg-001] — a stacked detail screen drops a late hero
     * by comparing the stamped requested id against its own, so the stamp
     * is mandatory, pinned by testHeroCarriersStampMediaId.
     */
    private const HERO_POSTER_LOADED_FAMILY = [
        'BookDetailPosterLoadedMsg',
        'DetailPosterLoadedMsg',
    ];

    /**
     * The player's async carriers S-msg-009 stamped with the requested
     * `mediaId` [review console-msg-009]: the App routes resolved messages
     * to the TOP screen, so each player arm compares this id against its own
     * item before applying — the stamp is mandatory, pinned by
     * testPlayerAsyncCarriersStampMediaId.
     */
    private const PLAYER_ASYNC_STAMPED = [
        'SiblingsLoadedMsg',
        'TrickplayFailedMsg',
        'TrickplayLoadedMsg',
    ];

    /**
     * The self-sustaining tick-chain carriers whose `$epoch` is a re-arm token
     * for a heartbeat (each tick re-arms the next), not a request supersession
     * stamp — the adjudicated distinct concept [review console-msg-006]: the
     * supersession-stamp word the family speaks is `generation`, and these
     * five are the measured survivors under `epoch`. Admin* carriers keep
     * their own `$seq`/`$epoch` attempt tokens (out of the sweep's scope, same
     * exclusion as the reason/message arms). Seed from the measured catalog —
     * shrinking only, rot-guarded, so a tick carrier standardised onto
     * `generation` must be deleted from this list before the arm can pass.
     */
    private const TICK_CHAIN_EPOCH_ALLOWLIST = [
        'AudiobookTickMsg',
        'CastStatusLoadedMsg',
        'CastStatusTickMsg',
        'NowPlayingTickMsg',
        'PhotoSlideTickMsg',
    ];

    /**
     * The two non-admin carriers S-msg-006 swept onto the supersession-stamp
     * word: `generation` is required on both, so a rename that drops the stamp
     * entirely reddens the arm instead of quietly shrinking the census.
     */
    private const SUPERSESSION_STAMP_SWEPT = [
        'DownloadTickMsg',
        'SearchDebouncedMsg',
    ];

    /**
     * The adjudicated transcode-domain split [review console-msg-019]:
     * carrier short name => the only src screen permitted to consume it.
     * `Transcode*` (Started/Poll/Status) is the player's ladder vocabulary,
     * `Transcoding*` (Loaded/Failed/ActionDone/ActionFailed) is the admin
     * console's; the admin quartet rides non-admin names because the rename
     * onto `Admin*` is itself an admin-group boundary call (see arm (g) in
     * the class header). The census is pinned EXACT, so a new `Transcod*`
     * carrier — or a rename, or a deletion — must update this table in the
     * same commit and can never land on the undocumented side silently.
     *
     * @var array<string, string> carrier short name => consumer file basename
     */
    private const TRANSCODE_DOMAIN_CONSUMERS = [
        'TranscodePollMsg' => 'PlayerScreen.php',
        'TranscodeStartedMsg' => 'PlayerScreen.php',
        'TranscodeStatusMsg' => 'PlayerScreen.php',
        'TranscodingActionDoneMsg' => 'AdminTranscodingScreen.php',
        'TranscodingActionFailedMsg' => 'AdminTranscodingScreen.php',
        'TranscodingFailedMsg' => 'AdminTranscodingScreen.php',
        'TranscodingLoadedMsg' => 'AdminTranscodingScreen.php',
    ];

    /**
     * Memoised catalog; same shape as {@see self::catalog()}.
     *
     * @var array{carriers: list<string>, emitted: array<string,bool>, handled: array<string,bool>,
     *             mentioned: array<string,bool>, dispatched: array<string,bool>, appKeys: list<string>,
     *             imports: array<string,list<string>>, consumers: array<string,list<string>>}|null
     */
    private static ?array $catalog = null;

    /**
     * @return array{carriers: list<string>, emitted: array<string,bool>, handled: array<string,bool>,
     *               mentioned: array<string,bool>, dispatched: array<string,bool>, appKeys: list<string>,
     *               imports: array<string,list<string>>, consumers: array<string,list<string>>}
     */
    private static function catalog(): array
    {
        if (self::$catalog !== null) {
            return self::$catalog;
        }
        $root = dirname(__DIR__, 3);
        $names = MsgScanner::carriers($root . '/src/Msg');
        $srcFiles = MsgScanner::phpFiles($root . '/src');
        $testFiles = MsgScanner::phpFiles($root . '/tests');
        self::$catalog = [
            'carriers' => $names,
            'emitted' => MsgScanner::emittedMap($srcFiles, $root . '/src/Msg', $names),
            'handled' => MsgScanner::handledMap($srcFiles, $root . '/src/Msg', $names),
            'mentioned' => MsgScanner::mentionedMap($testFiles, $names),
            'dispatched' => MsgScanner::dispatchedMap($testFiles, $names),
            'appKeys' => self::appMapKeys(),
            'imports' => MsgScanner::screenUiImports(MsgScanner::phpFiles($root . '/src/Msg')),
            'consumers' => MsgScanner::consumerMap($srcFiles, $root . '/src/Msg', $names),
        ];
        return self::$catalog;
    }

    /**
     * Short class names of the App::msgHandlers() dispatch keys — the
     * wired-by-construction leg of arm (f) [review console-msg-010].
     *
     * @return list<string>
     */
    private static function appMapKeys(): array
    {
        $method = new ReflectionMethod(App::class, 'msgHandlers');
        /** @var array<class-string, \Closure> $handlers */
        $handlers = $method->invoke(null);
        $keys = [];
        foreach (array_keys($handlers) as $class) {
            $keys[] = substr((string) $class, (int) strrpos((string) $class, '\\') + 1);
        }
        sort($keys);
        return $keys;
    }

    public function testTheCatalogIsTheMeasuredSize(): void
    {
        // A drop below 281 means files vanished from src/Msg; the wave steps
        // delete deliberately and each deletion is its own auditable
        // commit, so a silent count change is always news.
        $carriers = self::catalog()['carriers'];
        self::assertGreaterThanOrEqual(281, count($carriers));
        $sorted = $carriers;
        sort($sorted);
        self::assertSame($sorted, $carriers, 'carrier census must be deterministic (sorted)');
    }

    public function testEveryCarrierIsEmittedAndHandledOutsideKeepUnwired(): void
    {
        $catalog = self::catalog();
        $offenders = [];
        foreach ($catalog['carriers'] as $name) {
            if (in_array($name, self::KEEP_UNWIRED, true)) {
                continue;
            }
            if (!$catalog['emitted'][$name] || !$catalog['handled'][$name]) {
                $offenders[] = $name . ' emitted=' . var_export($catalog['emitted'][$name], true)
                    . ' handled=' . var_export($catalog['handled'][$name], true);
            }
        }
        self::assertSame([], $offenders, 'dead Msg wiring: carriers with no emit or no dispatch arm');
    }

    public function testKeepUnwiredEntriesAreGenuinelyDead(): void
    {
        // Rot guard: an allowlist entry that IS wired today must be deleted
        // from the list, so KEEP_UNWIRED can only ever shrink honestly.
        $catalog = self::catalog();
        $stale = [];
        foreach (self::KEEP_UNWIRED as $name) {
            if ($catalog['emitted'][$name] && $catalog['handled'][$name]) {
                $stale[] = $name;
            }
        }
        self::assertSame([], $stale, 'wired carriers still listed in KEEP_UNWIRED');
    }

    public function testEveryCarrierIsMentionedUnderTestsOutsideTheShrinkingAllowlist(): void
    {
        $mentioned = self::catalog()['mentioned'];
        $unmentioned = array_keys(array_filter($mentioned, static fn(bool $v): bool => !$v));
        sort($unmentioned);
        $offenders = array_values(array_diff($unmentioned, array_keys(self::UNTESTED_ALLOWLIST)));
        self::assertSame([], $offenders, 'carriers with zero test-code mention');
    }

    public function testEveryCarrierIsAnAppMapKeyOrHasADispatchSiteUnderTests(): void
    {
        // Arm (f) [review console-msg-010]: the dispatch-site leg reuses
        // the S-msg-16 regex (tests/Unit/AppDispatchMapTest.php:241);
        // `new X` or `->update(X` under tests/, or the App itself keys the
        // carrier in msgHandlers(). A carrier satisfying neither is only
        // excused by an UNTESTED_ALLOWLIST entry citing a finding token —
        // removing the S-msg-003 transcode tests reddens this arm, because
        // TranscodeStartedMsg/TranscodePollMsg lose their only sites.
        $catalog = self::catalog();
        $offenders = [];
        foreach ($catalog['carriers'] as $name) {
            if (in_array($name, $catalog['appKeys'], true) || $catalog['dispatched'][$name]) {
                continue;
            }
            if (array_key_exists($name, self::UNTESTED_ALLOWLIST)) {
                continue;
            }
            $offenders[] = $name;
        }
        self::assertSame([], $offenders, 'carriers with no App dispatch key and no test dispatch site');
    }

    public function testUntestedAllowlistEntriesCarryFindingTokens(): void
    {
        foreach (self::UNTESTED_ALLOWLIST as $name => $token) {
            self::assertSame(
                1,
                preg_match('/^\[review console-msg-[0-9]+\]$/', $token),
                $name . ' sits in UNTESTED_ALLOWLIST without a finding token'
            );
        }
    }

    public function testUntestedAllowlistEntriesStillExcuseAnArm(): void
    {
        // Rot guard [review console-msg-010]: an entry exists to excuse a
        // carrier from arm (b) (no test code touches it) or arm (f) (no
        // dispatch site, no App key). Once a carrier is both touched by
        // test code AND genuinely dispatched, the entry excuses nothing
        // and must be deleted — the list only ever shrinks (delete-step
        // list hygiene, same law).
        $catalog = self::catalog();
        $stale = [];
        foreach (array_keys(self::UNTESTED_ALLOWLIST) as $name) {
            if (
                $catalog['mentioned'][$name]
                && (in_array($name, $catalog['appKeys'], true) || $catalog['dispatched'][$name])
            ) {
                $stale[] = $name;
            }
        }
        self::assertSame([], $stale, 'allowlisted carriers tests now both touch and dispatch');
    }

    public function testLoadedAndFailedCarriersPairUnlessStemAllowlisted(): void
    {
        $carriers = self::catalog()['carriers'];
        $set = array_flip($carriers);
        $offenders = [];
        foreach ($carriers as $name) {
            if (in_array($name, self::GRAMMAR_EXCEPTIONS, true)) {
                continue;
            }
            if (str_ends_with($name, 'LoadedMsg')) {
                $stem = substr($name, 0, -strlen('LoadedMsg'));
                if (!isset($set[$stem . 'FailedMsg']) && !in_array($stem, self::UNPAIRED_LOADED_STEMS, true)) {
                    $offenders[] = $name . ' has no ' . $stem . 'FailedMsg';
                }
            }
            if (str_ends_with($name, 'FailedMsg')) {
                $stem = substr($name, 0, -strlen('FailedMsg'));
                $paired = isset($set[$stem . 'LoadedMsg']) || isset($set[$stem . 'DoneMsg']);
                if (!$paired && !in_array($stem, self::UNPAIRED_FAILED_STEMS, true)) {
                    $offenders[] = $name . ' has no ' . $stem . 'LoadedMsg/DoneMsg';
                }
            }
        }
        self::assertSame([], $offenders, 'Loaded/Failed/Done grammar violations');
    }

    public function testPairingAllowlistEntriesAreGenuinelyUnpaired(): void
    {
        // Rot guard: pairs created later force their stems out of the lists.
        $carriers = self::catalog()['carriers'];
        $set = array_flip($carriers);
        $staleLoaded = [];
        foreach (self::UNPAIRED_LOADED_STEMS as $stem) {
            if (isset($set[$stem . 'FailedMsg'])) {
                $staleLoaded[] = $stem;
            }
        }
        $staleFailed = [];
        foreach (self::UNPAIRED_FAILED_STEMS as $stem) {
            if (isset($set[$stem . 'LoadedMsg']) || isset($set[$stem . 'DoneMsg'])) {
                $staleFailed[] = $stem;
            }
        }
        self::assertSame([], $staleLoaded, 'paired stems still in UNPAIRED_LOADED_STEMS');
        self::assertSame([], $staleFailed, 'paired stems still in UNPAIRED_FAILED_STEMS');
    }

    public function testDoneConceptCarriersNeverLandUnderForeignParticiples(): void
    {
        // Suffix census [review console-msg-005]: the pairing arm sees a
        // Done-concept success carrier only as `<Stem>LoadedMsg` or
        // `<Stem>DoneMsg`, so a same-concept participle sibling
        // (`PlaylistCreatedMsg` next to `PlaylistCreateFailedMsg`) used to
        // hide from it entirely — the five carriers S-msg-005 renamed were
        // permanently pinned in UNPAIRED_FAILED_STEMS exactly that way.
        // This arm convicts the shape: for any non-admin `<Stem>FailedMsg`
        // whose stem ends in a mapped verb, a carrier named
        // `<Stem-minus-verb><Participle>Msg` is a Done-concept success
        // carrier under a foreign suffix and must be named `<Stem>DoneMsg`.
        // Lifecycle announcements (`*StartedMsg`, `SyncPlayJoinedMsg` — no
        // Start/Join Failed sibling) are not action confirmations and stay
        // outside the verb map; a verb whose -ed form is itself (`Set`) is
        // indistinguishable from a bare stem — `RatingSetMsg` speaks no
        // suffix at all, and the census convicts suffixes, so `Set` is out of
        // the map. Admin* carriers mirror hub-side action names and keep the
        // same exclusion as the reason/message arms. Mutation tooth (proved
        // at landing): restoring the pre-rename src/Msg/PlaylistCreatedMsg.php
        // beside PlaylistCreateFailedMsg reddens this arm naming the pair —
        // the pairing arm can be kept silent with an allowlist entry, but a
        // participle impersonating a Done carrier cannot survive here.
        $carriers = array_flip(self::catalog()['carriers']);
        $participles = [
            'Create' => 'Created',
            'Toggle' => 'Toggled',
            'Dismiss' => 'Dismissed',
            'Update' => 'Updated',
            'Save' => 'Saved',
            'Add' => 'Added',
            'Remove' => 'Removed',
            'Delete' => 'Deleted',
            'Clear' => 'Cleared',
            'Join' => 'Joined',
            'Leave' => 'Left',
            'Fire' => 'Fired',
        ];
        $offenders = [];
        foreach (self::catalog()['carriers'] as $name) {
            if (!str_ends_with($name, 'FailedMsg') || str_starts_with($name, 'Admin')) {
                continue;
            }
            $stem = substr($name, 0, -strlen('FailedMsg'));
            foreach ($participles as $verb => $participle) {
                if (!str_ends_with($stem, $verb)) {
                    continue;
                }
                $foreign = substr($stem, 0, -strlen($verb)) . $participle . 'Msg';
                if (isset($carriers[$foreign])) {
                    $offenders[] = $name . ' pairs with ' . $foreign . ' — rename it ' . $stem . 'DoneMsg';
                }
            }
        }
        self::assertSame([], $offenders, 'Done-concept carriers speaking a foreign past participle');
    }

    public function testGrammarExceptionsStillExist(): void
    {
        // The nine docblock promises of S-msg-13b must each still be a live
        // carrier: a rename or deletion must update this list (and the nine
        // docblocks that point at it) in the same commit.
        $carriers = self::catalog()['carriers'];
        $missing = array_values(array_filter(
            self::GRAMMAR_EXCEPTIONS,
            static fn(string $n): bool => !in_array($n, $carriers, true)
        ));
        self::assertSame([], $missing, 'allowlisted exception classes no longer in src/Msg');
    }

    public function testRetiredNameShapesStayRetired(): void
    {
        // Permanence of the S-msg-13/13b retirements: SubtitleSearchResult,
        // TranscodingLoadFailed and the two Succeeded renames must never
        // resurrect, and the Complete/Ready shapes have exactly the two
        // allowlisted members.
        $carriers = self::catalog()['carriers'];
        $resultish = array_values(array_filter($carriers, static fn(string $n): bool => str_ends_with($n, 'ResultMsg')));
        $loadFailed = array_values(array_filter($carriers, static fn(string $n): bool => str_contains($n, 'LoadFailedMsg')));
        $succeeded = array_values(array_filter($carriers, static fn(string $n): bool => str_ends_with($n, 'SucceededMsg')));
        $complete = array_values(array_filter($carriers, static fn(string $n): bool => str_ends_with($n, 'CompleteMsg')));
        $ready = array_values(array_filter($carriers, static fn(string $n): bool => str_ends_with($n, 'ReadyMsg')));
        self::assertSame([], $resultish, '*ResultMsg retired by S-msg-13');
        self::assertSame([], $loadFailed, '*LoadFailedMsg retired by S-msg-13');
        self::assertSame(['RegisterSucceededMsg'], $succeeded, 'S-msg-13b kept RegisterSucceededMsg deliberately');
        self::assertSame(['DownloadCompleteMsg'], $complete, 'S-msg-13b docblock exception');
        self::assertSame(['PlayerReadyMsg'], $ready, 'S-msg-13b docblock exception');
    }

    public function testNoMsgFileImportsAScreenOrUiClass(): void
    {
        $imports = self::catalog()['imports'];
        $expected = array_combine(array_keys(self::UI_IMPORT_EXCEPTIONS), array_values(self::UI_IMPORT_EXCEPTIONS));
        ksort($imports);
        ksort($expected);
        self::assertSame(
            $expected,
            $imports,
            'src/Msg must stay renderer-free (S-msg-07); any change is a new exception here plus a docblock'
        );
    }

    public function testFailureTextIsReasonOutsideTheShrinkingMessageCohort(): void
    {
        $carriers = self::catalog()['carriers'];
        $offenders = [];
        foreach ($carriers as $name) {
            if (!str_ends_with($name, 'FailedMsg') || str_starts_with($name, 'Admin')) {
                continue;
            }
            if (in_array($name, self::ERROR_WORD_MESSAGE_COHORT, true)) {
                continue;
            }
            if (!in_array('reason', self::ctorParamNames($name), true)) {
                $offenders[] = $name;
            }
        }
        // Cohort membership requires NOT having reason yet (that is the
        // point of the list); a standardised member must leave it.
        $alreadyStandardised = array_values(array_filter(
            self::ERROR_WORD_MESSAGE_COHORT,
            static fn(string $n): bool => in_array('reason', self::ctorParamNames($n), true)
        ));
        self::assertSame([], $alreadyStandardised, 'cohort members already standardised onto reason');
        self::assertSame([], $offenders, 'non-admin FailedMsg without a reason parameter');
    }

    public function testAdminFailureCarriersUniformlyUseMessageWord(): void
    {
        $carriers = self::catalog()['carriers'];
        $offenders = [];
        foreach ($carriers as $name) {
            if (!str_ends_with($name, 'FailedMsg') || !str_starts_with($name, 'Admin')) {
                continue;
            }
            if (!in_array('message', self::ctorParamNames($name), true)) {
                $offenders[] = $name;
            }
        }
        self::assertSame([], $offenders, 'admin FailedMsg deviating from the uniform message word');
    }

    public function testNoCarrierDeclaresAnErrorProperty(): void
    {
        $offenders = [];
        foreach (self::catalog()['carriers'] as $name) {
            $reflection = new ReflectionClass('Phlix\\Console\\Msg\\' . $name);
            foreach ($reflection->getProperties() as $property) {
                if ($property->getName() === 'error' && $property->getDeclaringClass()->getName() === $reflection->getName()) {
                    $offenders[] = $name;
                }
            }
        }
        self::assertSame([], $offenders, '`error` is not the envelope word; reason/message are');
    }

    public function testPosterFamilyNeverSpeaksMediaId(): void
    {
        $offenders = [];
        foreach (self::POSTER_LOADED_FAMILY as $name) {
            if (in_array('mediaId', self::ctorParamNames($name), true)) {
                $offenders[] = $name;
            }
        }
        // mediaId belongs to the action/detail surfaces (toggles, downloads,
        // similar/trickplay); cell posters ride marker/imageId because a
        // render target is identified by what it labels, not by a row id.
        // The hero carriers are the named exception below [console-msg-001].
        self::assertSame([], $offenders, 'poster-family mediaId drift');
    }

    public function testHeroCarriersStampMediaId(): void
    {
        // Rot guard for the S-msg-001 stamp law: the hero arms' stacked-screen
        // guards compare this id, so a hero carrier that loses mediaId makes
        // the guard toothless — the stamp is required, not optional.
        $offenders = [];
        foreach (self::HERO_POSTER_LOADED_FAMILY as $name) {
            if (!in_array('mediaId', self::ctorParamNames($name), true)) {
                $offenders[] = $name;
            }
        }
        self::assertSame([], $offenders, 'hero-poster carrier missing its mediaId stamp');
    }

    public function testPlayerAsyncCarriersStampMediaId(): void
    {
        // Rot guard for the S-msg-009 stamp law: the player's trickplay and
        // sibling arms drop a carrier whose id is not the screen's own item,
        // so a stamped carrier that loses mediaId makes the guard toothless —
        // the stamp is required, not optional.
        $offenders = [];
        foreach (self::PLAYER_ASYNC_STAMPED as $name) {
            if (!in_array('mediaId', self::ctorParamNames($name), true)) {
                $offenders[] = $name;
            }
        }
        self::assertSame([], $offenders, 'player async carrier missing its mediaId stamp');
    }

    public function testNoNonAdminCarrierSpeaksMediaItemId(): void
    {
        $offenders = [];
        foreach (self::catalog()['carriers'] as $name) {
            if (str_starts_with($name, 'Admin')) {
                continue;
            }
            if (in_array('mediaItemId', self::ctorParamNames($name), true)) {
                $offenders[] = $name;
            }
        }
        // S-msg-004 swept the three carriers that had drifted onto the long
        // spelling (FavoriteRemoveDone, HistoryRemoveDone,
        // RecommendationDismissed) onto the `mediaId` word the rest of the
        // family already speaks; this arm reddens if any non-admin carrier
        // reintroduces it. Admin* mirrors hub-side port names and stays out
        // of the sweep, same exclusion as the reason/message arms.
        self::assertSame([], $offenders, 'non-admin carrier speaking mediaItemId');
    }

    public function testSupersessionStampSpeaksGeneration(): void
    {
        // Arm (e), supersession-stamp leg [review console-msg-006]: the stamp
        // whose job is "apply only if still the latest request" is one concept
        // and one word. S-msg-006 swept the two drifters (SearchDebouncedMsg
        // off `$seq`, DownloadTickMsg off `$epoch`); a new non-admin carrier
        // reviving either spelling must land on `generation` or be argued
        // into the tick-chain allowlist HERE with a finding token, never as a
        // silent red.
        $offenders = [];
        foreach (self::catalog()['carriers'] as $name) {
            if (str_starts_with($name, 'Admin')) {
                continue;
            }
            if (in_array($name, self::TICK_CHAIN_EPOCH_ALLOWLIST, true)) {
                continue;
            }
            $words = self::ctorParamNames($name);
            if (in_array('seq', $words, true) || in_array('epoch', $words, true)) {
                $offenders[] = $name;
            }
        }
        self::assertSame([], $offenders, 'non-admin supersession stamp spelled seq/epoch');

        // Rot guard: an allowlisted tick carrier that no longer speaks `epoch`
        // has been standardised and must leave the list (lists only shrink).
        $stale = array_values(array_filter(
            self::TICK_CHAIN_EPOCH_ALLOWLIST,
            static fn(string $n): bool => !in_array('epoch', self::ctorParamNames($n), true)
        ));
        self::assertSame([], $stale, 'allowlisted tick carriers no longer speaking epoch');

        $missing = array_values(array_filter(
            self::SUPERSESSION_STAMP_SWEPT,
            static fn(string $n): bool => !in_array('generation', self::ctorParamNames($n), true)
        ));
        self::assertSame([], $missing, 'S-msg-006 swept carrier missing its generation stamp');
    }

    public function testTranscodePrefixesStayOnTheirDocumentedSide(): void
    {
        // Arm (g) [review console-msg-019]: the transcode domain rides two
        // prefixes by adjudication — `Transcode*` belongs to the player,
        // `Transcoding*` to the admin console — and the Loaded/Failed/Done
        // pairing law is structurally blind to it (Started/Poll/Status answer
        // to no pairing grammar, so drift grows unnoticed). This census is
        // the teeth: the carrier set must equal the table EXACTLY (a new
        // carrier, a rename onto the Admin* side or a deletion updates the
        // table in the same commit), and every listed carrier's src consumer
        // set must be exactly its documented screen. Mutation teeth: planting
        // src/Msg/TranscodeLoadedMsg.php reddens the census assert; wiring
        // TranscodingLoadedMsg into any non-admin screen reddens the
        // consumer assert naming the pair.
        $catalog = self::catalog();
        $census = array_values(array_filter(
            $catalog['carriers'],
            static fn(string $n): bool => str_starts_with($n, 'Transcod')
        ));
        $documented = array_keys(self::TRANSCODE_DOMAIN_CONSUMERS);
        sort($documented);
        self::assertSame(
            $documented,
            $census,
            'Transcod* carrier census drifted from TRANSCODE_DOMAIN_CONSUMERS — the split is adjudicated in this file, so any change to the family updates the table in the same commit [review console-msg-019]'
        );
        $offenders = [];
        foreach (self::TRANSCODE_DOMAIN_CONSUMERS as $name => $screen) {
            $consumers = $catalog['consumers'][$name];
            if ($consumers !== [$screen]) {
                $offenders[] = $name . ' is consumed by [' . implode(', ', $consumers)
                    . '] but documented as the ' . $screen . ' side';
            }
        }
        self::assertSame([], $offenders, 'Transcode/Transcoding carriers wired outside their documented bounded context');
    }

    /**
     * @return list<string> constructor parameter names (empty when the class
     *                      has no constructor, e.g. pure marker envelopes)
     */
    private static function ctorParamNames(string $name): array
    {
        $reflection = new ReflectionClass('Phlix\\Console\\Msg\\' . $name);
        $constructor = $reflection->getConstructor();
        return $constructor === null ? [] : array_map(
            static fn($parameter): string => $parameter->getName(),
            $constructor->getParameters()
        );
    }
}
