<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Msg;

use PHPUnit\Framework\TestCase;
use ReflectionClass;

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
 * (b) tests: every carrier is named somewhere under tests/ except the
 *     documented seed set (admin panels and the transcoding/next-up/similar/
 *     trickplay surfaces whose screens are exercised only end-to-end);
 * (c) grammar: fetches pair `<Domain>LoadedMsg` with `<Domain>FailedMsg` and
 *     actions end `<Verb>DoneMsg` — the nine S-msg-13b exceptions are
 *     allowlisted HERE (notably RegisterSucceededMsg, deliberately kept
 *     Succeeded by 13b and retired-pinned by the suffix census below);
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
 * Allowlists are living documents with rot guards: every entry is asserted
 * STILL-true today (a newly paired stem, newly tested class, or newly
 * reason-worded cohort member must be deleted from this file before it can
 * pass), so the lists only ever shrink.
 *
 * Mutation teeth (recorded in the landing commit): planting a fresh
 * src/Msg/ProbeMsg.php that nothing constructs turns arm (a) red; deleting a
 * grammar exception from the allowlist turns arm (c) red; adding a test that
 * mentions an allowlisted class turns the rot guard of arm (b) red.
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
        'FavoriteToggle',
        'FederationShares',
        'Library',
        'LikeToggle',
        'MusicArtists',
        'Music',
        'Photos',
        'PlaylistCreate',
        'RatingSet',
        'RecommendationDismiss',
        'SyncPlay',
        'WatchedToggle',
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
     * Carriers not named anywhere under tests/ (screen-level behaviour is
     * covered end-to-end elsewhere); seed from the measured catalog —
     * shrinking only, rot-guarded so covering one forces its deletion here.
     */
    private const UNTESTED_ALLOWLIST = [
        'AdminDuplicatesFailedMsg',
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
     * Memoised catalog; same shape as {@see self::catalog()}.
     *
     * @var array{carriers: list<string>, emitted: array<string,bool>, handled: array<string,bool>,
     *             mentioned: array<string,bool>, imports: array<string,list<string>>}|null
     */
    private static ?array $catalog = null;

    /**
     * @return array{carriers: list<string>, emitted: array<string,bool>, handled: array<string,bool>,
     *               mentioned: array<string,bool>, imports: array<string,list<string>>}
     */
    private static function catalog(): array
    {
        if (self::$catalog !== null) {
            return self::$catalog;
        }
        $root = dirname(__DIR__, 3);
        $names = MsgScanner::carriers($root . '/src/Msg');
        $srcFiles = MsgScanner::phpFiles($root . '/src');
        self::$catalog = [
            'carriers' => $names,
            'emitted' => MsgScanner::emittedMap($srcFiles, $root . '/src/Msg', $names),
            'handled' => MsgScanner::handledMap($srcFiles, $root . '/src/Msg', $names),
            'mentioned' => MsgScanner::mentionedMap(MsgScanner::phpFiles($root . '/tests'), $names),
            'imports' => MsgScanner::screenUiImports(MsgScanner::phpFiles($root . '/src/Msg')),
        ];
        return self::$catalog;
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
        $offenders = array_values(array_diff($unmentioned, self::UNTESTED_ALLOWLIST));
        self::assertSame([], $offenders, 'carriers with zero test-file mention');
    }

    public function testUntestedAllowlistEntriesAreGenuinelyUnmentioned(): void
    {
        // Rot guard: the moment a test names one of these classes, the
        // allowlist entry has to go (delete-step list hygiene, same law).
        $mentioned = self::catalog()['mentioned'];
        $nowCovered = array_values(array_filter(self::UNTESTED_ALLOWLIST, static fn(string $n): bool => $mentioned[$n]));
        self::assertSame([], $nowCovered, 'allowlisted classes that tests now mention');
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
