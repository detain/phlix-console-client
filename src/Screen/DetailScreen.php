<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\CastMember;
use Phlix\Console\Api\Dto\CrewMember;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaRatings;
use Phlix\Console\Api\Dto\Rating;
use Phlix\Console\Api\Dto\ShuffleResult;
use Phlix\Console\Api\Dto\SubtitleSearchCandidate;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\Download\DownloadException;
use Phlix\Console\Download\DownloadProgress;
use Phlix\Console\Download\DownloadService;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PosterCardFactory;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\CastRequestedMsg;
use Phlix\Console\Msg\ChildPosterLoadedMsg;
use Phlix\Console\Msg\ChildrenFailedMsg;
use Phlix\Console\Msg\ChildrenLoadedMsg;
use Phlix\Console\Msg\DetailFailedMsg;
use Phlix\Console\Msg\DetailLoadedMsg;
use Phlix\Console\Msg\DetailPosterLoadedMsg;
use Phlix\Console\Msg\DownloadCompleteMsg;
use Phlix\Console\Msg\DownloadFailedMsg;
use Phlix\Console\Msg\DownloadTickMsg;
use Phlix\Console\Msg\FavoriteToggleFailedMsg;
use Phlix\Console\Msg\FavoriteToggleDoneMsg;
use Phlix\Console\Msg\LikeToggleFailedMsg;
use Phlix\Console\Msg\LikeToggleDoneMsg;
use Phlix\Console\Msg\MissingEpisodesFailedMsg;
use Phlix\Console\Msg\MissingEpisodesLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\PlaylistChoicesLoadedMsg;
use Phlix\Console\Msg\PlayRequestedMsg;
use Phlix\Console\Msg\RatingSetFailedMsg;
use Phlix\Console\Msg\RatingSetMsg;
use Phlix\Console\Msg\RatingsLoadedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShufflePlayDoneMsg;
use Phlix\Console\Msg\ShufflePlayFailedMsg;
use Phlix\Console\Msg\ShufflePlayMode;
use Phlix\Console\Msg\SimilarFailedMsg;
use Phlix\Console\Msg\SimilarLoadedMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\SubtitleDownloadedMsg;
use Phlix\Console\Msg\SubtitleSearchFailedMsg;
use Phlix\Console\Msg\SubtitleSearchLoadedMsg;
use Phlix\Console\Msg\WatchedToggleFailedMsg;
use Phlix\Console\Msg\WatchedToggleDoneMsg;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\MediaRange;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Ui\Bytes;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\DisplayCells;
use Phlix\Console\Ui\KeyRune;
use Phlix\Console\Ui\ListWindow;
use Phlix\Console\Ui\RatingBadge;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Ui\Truncate;
use Phlix\Console\Ui\UserRatingPicker;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\ImageOverlay;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SequenceMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Gallery\PosterGrid;
use SugarCraft\Markdown\Renderer;
use SugarCraft\Style\Layout;
use SugarCraft\Style\Style;

/**
 * A single item's detail, in one of two modes decided by the loaded item:
 *
 * - **Leaf** (movie / episode): a hero poster beside its metadata (title,
 *   year / rating / runtime, genres, director, cast) and a {@see Renderer
 *   sugar-markdown} rendered, ↑/↓-scrollable synopsis, plus a Play entry-point:
 *   `p` direct-plays the item's signed `stream_url` via the sugar-video player
 *   (a {@see \Phlix\Console\Msg\PlayRequestedMsg} the App turns into a
 *   PlayerScreen). An item with no signed source shows a brief notice instead.
 * - **Container** (series / season): a header plus a 2-D virtualized grid of the
 *   item's children (the seasons of a series, the episodes of a season), fetched
 *   by `parentId`. Enter opens the focused child's detail — so series → season →
 *   episode is just nested DetailScreens on the stack.
 *
 * The full item (leaf carries the signed `stream_url`) is fetched via
 * {@see MediaStore::item()}; posters render asynchronously so the screen appears
 * instantly with placeholders. Async child messages are tagged with the owning
 * `parentId` so a late result can't land on a *different* DetailScreen stacked
 * above. Stable collaborators are readonly; mutable view state is private and
 * copied via clone-mutate (the established screen idiom).
 */
final class DetailScreen implements Breadcrumbed, Teardownable, Loadable, Shimmering, Themed
{
    use PosterAccept;
    use ReleasesGridArt;
    use SubscriptionCapable;
    use ThemedScreen;
    use LoadState;
    use ShimmeringScreen;
    use PosterFetchPolicy;
    use ResolvesUrls;
    use TranslatesAuthErrors;
    use RowMemoized;
    use GridRowActions;

    private const HERO_WIDTH = 26;
    private const HERO_HEIGHT = 16;
    private const COL_GAP = 3;
    /** Below this many columns the hero poster is dropped and the metadata column takes the full panel width. */
    private const NARROW_COLS = 55;
    private const PAGE_LIMIT = 50;
    /**
     * [S-screens-024] Body rows the open pickers spend before their list:
     * the "\n\n" lead costs 2, the title + blank line cost 2. The candidate
     * run windows into what the panel has left (ListWindow idiom).
     */
    private const PICKER_LEAD_ROWS = 4;
    /** [review console-screens-027] Display-cell cap on the avatar chip's initials: two graphemes can score four conservative cells (CJK/emoji clusters bill 2 apiece), and the chip box must stay bounded. */
    private const INITIALS_MAX_CELLS = 4;
    private const PLAY_NOTICE_KEY = 'detail.play_notice';
    private const DOWNLOAD_BUSY_KEY = 'detail.download_busy';
    private const DOWNLOAD_PROGRESS_KEY = 'detail.download_progress';
    private const DOWNLOAD_PROGRESS_OPEN_KEY = 'detail.download_progress_open';
    /** Heartbeat period for sampling the live byte counter into the view. */
    private const DOWNLOAD_TICK_SECONDS = 0.25;
    private const HINT_KEY = 'detail.hint';
    private const CONTAINER_HINT_KEY = 'detail.container_hint';
    private const LOADING_HINT_KEY = 'detail.loading_hint';

    /** [review m47] The failed-load frame names its own retry affordance. */
    private const ERROR_HINT_KEY = 'detail.error_hint';

    private ?MediaItem $item = null;
    private bool $loaded = false;
    /** @var list<string> */
    private array $crumbs = [];

    // Leaf mode.
    private ?string $heroAnsi = null;
    /**
     * [review console-msg-002] The live overlay placement id embedded behind the
     * hero, null in inline mode and when the placement had already been evicted
     * at delivery (the marker text paints in those cases).
     */
    private ?int $heroImageId = null;
    /** The hero's image-layer window digest (overlay mode), for release. */
    private ?string $heroDigest = null;
    private bool $playNotice = false;
    private int $synopsisScroll = 0;
    private ?MediaRatings $ratings = null;
    private ?UserRatingPicker $ratingPicker = null;
    /** @var ?list<array{id: string, name: string, library_id?: string}> Playlists offered by the 'a' add-to-playlist picker (null = closed). */
    private ?array $playlistChoices = null;
    private int $playlistChoice = 0;
    /** @var ?list<SubtitleSearchCandidate> Candidates offered by the 'u' subtitle picker (null = closed). */
    private ?array $subtitleCandidates = null;
    private int $subtitleCandidate = 0;
    private ?bool $isFavorited = null;
    private ?bool $isWatched = null;
    private ?int $likeLevel = null;
    /** @var ?bool Favorite flag before an in-flight favorite toggle (null = none pending). */
    private ?bool $favoriteRevert = null;
    /** @var ?bool Watched flag before an in-flight watched toggle (null = none pending). */
    private ?bool $watchedRevert = null;
    /** @var ?int Like level before an in-flight like toggle (null = none pending). */
    private ?int $likeRevert = null;
    /** @var ?MediaRatings The ratings before the last optimistic rating set (for revert). */
    private ?MediaRatings $previousRatings = null;
    // Container mode (null until a loaded item proves to be a series/season).
    private ?PosterGrid $childGrid = null;
    private ?MediaQuery $childQuery = null;
    private bool $childLoaded = false;
    /** The child grid's sweep/ownership protocol state [phlix-console-screens-012]. */
    private GridSweep $childSweep;

    // Rendered synopsis markdown, and the [wrap width, overview] it was produced from.
    private ?string $synopsisCache = null;
    /** @var array{0:int,1:string}|null */
    private ?array $synopsisCacheKey = null;

    // Leaf mode: similar / More Like This.
    /** @var list<MediaItem>|null */
    private ?array $similar = null;
    private int $similarSelectedIndex = 0;

    // Container mode (series/season): missing episodes report.
    private ?MissingEpisodesLoadedMsg $missingEpisodes = null;

    // Download service for media downloads: built ONCE in the constructor.
    // The lazy getter that used to memoize it mutated $this from outside the
    // update() path, breaking the file's immutability-in-getters posture —
    // the service is a cheap value holder (browser + dir + limits), so the
    // screen simply owns it from construction [review console-screens-023].
    private readonly DownloadService $downloadService;

    /**
     * Whether a download chain is in flight for this item. Set by the 'd'
     * press, cleared by this item's own terminal message. Without it every
     * press queued another downloadMedia → download pair, stacking duplicate
     * chains and duplicate terminal toasts [review console-screens-023].
     */
    private bool $downloadBusy = false;

    /**
     * [step S-console-once-16] Download progress state. The epoch is a
     * generation stamp: each press of 'd' opens a new one, and a tick or
     * terminal carrying an older generation is inert. downloadBytes and
     * downloadTotalBytes are the last sampled reading — refreshed from the
     * live counter ($downloadProgress) by the render-loop heartbeat, never
     * written from the transfer callbacks themselves.
     */
    private int $downloadEpoch = 0;

    private int $downloadBytes = 0;

    private ?int $downloadTotalBytes = null;

    /** The live byte counter the download service writes into. */
    private readonly DownloadProgress $downloadProgress;

    public function __construct(
        private readonly string $id,
        private readonly string $name,
        private readonly MediaStore $media,
        private readonly FavoritesStore $favorites,
        private readonly PosterLoader $posters,
        private readonly string $baseUrl,
        private int $cols = 80,
        private int $rows = 24,
    ) {
        $this->downloadService = new DownloadService(serverBase: $this->baseUrl);
        $this->downloadProgress = new DownloadProgress();
        $this->childSweep = GridSweep::start();
    }

    public function init(): \Closure
    {
        return $this->fetchItem();
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        // [phlix-console-client__screens::S-screens-041] A torn-down frame
        // drops every late message: an item/child/poster fetch in flight when
        // teardown() ran would re-record digests the teardown just released
        // (the PlayerScreen console-playback-029 idiom). The download terminal
        // pair is exempt — fire-and-forget is the documented choice [step
        // S-playback-37]: the transfer completes with its durability
        // unchanged and its terminal still releases the busy marker on
        // delivery, exactly as it did before this gate existed.
        if (
            $this->artTornDown()
            && !$msg instanceof DownloadCompleteMsg
            && !$msg instanceof DownloadFailedMsg
        ) {
            return [$this, null];
        }
        if ($msg instanceof WindowSizeMsg) {
            return $this->onResize($msg->cols, $msg->rows);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }

        // Per-family handlers [step S-screens-05]: each owns one message
        // family from the former single chain; families are disjoint by
        // message class, so chain order cannot change behavior.
        return $this->handleItemMsg($msg)
            ?? $this->handleChildMsg($msg)
            ?? $this->handleToggleMsg($msg)
            ?? $this->handleShuffleMsg($msg)
            ?? $this->handleDownloadMsg($msg)
            ?? $this->handleSubtitleMsg($msg)
            ?? [$this, null];
    }

    /**
     * Item-detail message family (detail/poster/playlist-choices/ratings/
     * similar/missing-episodes round-trips), extracted from the former
     * update() chain [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleItemMsg(Msg $msg): ?array
    {
        if ($msg instanceof DetailLoadedMsg) {
            // Ignore a detail result for a different stacked DetailScreen (the App
            // routes resolved messages to the TOP screen — [review console__screens-001]).
            if ($msg->item->id !== $this->id) {
                return [$this, null];
            }

            return $this->onLoaded($msg->item);
        }
        if ($msg instanceof DetailPosterLoadedMsg) {
            // Ignore a hero that resolved for a different stacked DetailScreen —
            // the same guard the DetailLoadedMsg arm runs above: fetchHero stamps
            // the requested id onto the carrier [review console-msg-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            return [$this->withHero($msg->marker, $msg->imageId, $msg->digest), null];
        }
        if ($msg instanceof DetailFailedMsg) {
            return [$this->withError($msg->reason), null];
        }
        if ($msg instanceof PlaylistChoicesLoadedMsg) {
            // 'a' resolved with nothing to choose: notice, and the picker
            // never opens [S-console-once-14].
            if ($msg->playlists === []) {
                return [$this, Cmd::send(ShowToastMsg::info(Lang::t('detail.no_playlists_notice')))];
            }

            $next = clone $this;
            $next->playlistChoices = $msg->playlists;
            $next->playlistChoice = 0;

            return [$next, null];
        }
        if ($msg instanceof RatingsLoadedMsg) {
            // Drop ratings for a different stacked DetailScreen; fetchRatings stamps
            // the requested id onto the DTO so this comparison has teeth [review console__screens-001].
            if ($msg->ratings->itemId !== $this->id) {
                return [$this, null];
            }

            return [$this->withRatings($msg->ratings), null];
        }
        if ($msg instanceof SimilarLoadedMsg) {
            return $this->onSimilar($msg->mediaId, $msg->items);
        }
        if ($msg instanceof SimilarFailedMsg) {
            // Silently ignore similar failures — similar items are non-critical.
            return [$this, null];
        }
        if ($msg instanceof MissingEpisodesLoadedMsg) {
            // Ignore a report for a different stacked DetailScreen [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            return $this->withMissingEpisodes($msg);
        }
        if ($msg instanceof MissingEpisodesFailedMsg) {
            // Silently ignore missing-episodes failures — the row simply won't show.
            return [$this, null];
        }
        return null;
    }

    /**
     * Child-grid message family (children/posters/failed), extracted from
     * the former update() chain [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleChildMsg(Msg $msg): ?array
    {
        if ($msg instanceof ChildrenLoadedMsg) {
            return $this->onChildren($msg->parentId, $msg->range);
        }
        if ($msg instanceof ChildPosterLoadedMsg) {
            return [$this->onChildPoster($msg->parentId, $msg->index, $msg->marker, $msg->imageId, $msg->digest), null];
        }
        if ($msg instanceof ChildrenFailedMsg) {
            // Only a failure that blocked the first child load is surfaced.
            return [$msg->parentId === $this->id && !$this->childLoaded ? $this->withError($msg->reason) : $this, null];
        }
        return null;
    }

    /**
     * Reaction-echo message family (favorite/watched/like/rating
     * confirm-and-fail round-trips), extracted from the former update()
     * chain [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleToggleMsg(Msg $msg): ?array
    {
        if ($msg instanceof FavoriteToggleDoneMsg) {
            // Ignore a toggle result for a different stacked DetailScreen [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            // Invalidate caches so lists show fresh favorite status.
            $this->favorites->invalidate();

            // Apply the authoritative server echo (it outranks the optimistic
            // flip) and clear only this kind's pending slot — never a slot
            // another kind's stacked toggle owns [review console__screens-024].
            $next = clone $this;
            $next->isFavorited = $msg->isFavorite;
            $next->favoriteRevert = null;
            $next->rowsVersion++; // [S-screens-017] metadata-memo invalidation

            return [$next, null];
        }
        if ($msg instanceof FavoriteToggleFailedMsg) {
            // A sibling screen's failure must not revert THIS screen's optimistic state [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            // Revert the optimistic flip from this kind's own snapshot —
            // the shared slot used to let a stacked watched/like toggle
            // clobber it, reverting the wrong flag on any failure
            // [review console__screens-024].
            $next = clone $this;
            if ($this->favoriteRevert !== null) {
                $next->isFavorited = $this->favoriteRevert;
                $next->favoriteRevert = null;
                $next->rowsVersion++; // [S-screens-017] metadata-memo invalidation
            }

            return [$next, Cmd::send(ShowToastMsg::error($msg->reason))];
        }
        if ($msg instanceof WatchedToggleDoneMsg) {
            // Ignore a toggle result for a different stacked DetailScreen [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            // Targeted patch: flip just this item in the caches instead of
            // nuking every stored page — the whole-store invalidate forced a
            // refetch of every cached rail for one watched checkmark
            // [review console__screens-063].
            $this->media->patchWatched($msg->mediaId, $msg->isWatched);
            $this->favorites->patchWatched($msg->mediaId, $msg->isWatched);

            // Apply the authoritative server echo and clear only this kind's
            // pending slot [review console__screens-024].
            $next = clone $this;
            $next->isWatched = $msg->isWatched;
            $next->watchedRevert = null;
            $next->rowsVersion++; // [S-screens-017] metadata-memo invalidation

            return [$next, null];
        }
        if ($msg instanceof WatchedToggleFailedMsg) {
            // A sibling screen's failure must not revert THIS screen's optimistic state [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            // Revert the optimistic flip from this kind's own snapshot — a
            // shared slot let a stacked favorite/like toggle feed this arm
            // the WRONG flag value [review console__screens-024].
            $next = clone $this;
            if ($this->watchedRevert !== null) {
                $next->isWatched = $this->watchedRevert;
                $next->watchedRevert = null;
                $next->rowsVersion++; // [S-screens-017] metadata-memo invalidation
            }

            return [$next, Cmd::send(ShowToastMsg::error($msg->reason))];
        }
        if ($msg instanceof LikeToggleDoneMsg) {
            // Ignore a toggle result for a different stacked DetailScreen [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            // Apply the authoritative server echo and clear only this kind's
            // pending slot [review console__screens-024].
            $next = clone $this;
            $next->likeLevel = $msg->likeLevel;
            $next->likeRevert = null;
            $next->rowsVersion++; // [S-screens-017] metadata-memo invalidation

            return [$next, null];
        }
        if ($msg instanceof LikeToggleFailedMsg) {
            // A sibling screen's failure must not revert THIS screen's optimistic state [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            // Revert the optimistic flip from this kind's own snapshot —
            // previousItem->likeLevel could have been captured by a favorite
            // or watched press instead [review console__screens-024].
            $next = clone $this;
            if ($this->likeRevert !== null) {
                $next->likeLevel = $this->likeRevert;
                $next->likeRevert = null;
                $next->rowsVersion++; // [S-screens-017] metadata-memo invalidation
            }

            return [$next, Cmd::send(ShowToastMsg::error($msg->reason))];
        }
        if ($msg instanceof RatingSetMsg) {
            // Optimistic update already applied; clear the revert snapshot.
            if ($this->previousRatings !== null) {
                $next = clone $this;
                $next->previousRatings = null;

                return [$next, null];
            }

            return [$this, null];
        }
        if ($msg instanceof RatingSetFailedMsg) {
            // A sibling screen's rating failure must not revert THIS screen's snapshot [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            // Revert the optimistic update and show a toast.
            $next = clone $this;
            if ($this->previousRatings !== null) {
                $next->ratings = $this->previousRatings;
                $next->previousRatings = null;
                $next->rowsVersion++; // [S-screens-017] the reverted badge recomposes
            }

            return [$next, Cmd::send(ShowToastMsg::error(Lang::t('detail.rating_save_failed') . $msg->reason))];
        }
        return null;
    }

    /**
     * Shuffle round-trip message family, extracted from the former update() chain [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleShuffleMsg(Msg $msg): ?array
    {
        if ($msg instanceof ShufflePlayDoneMsg) {
            // Ignore a shuffle result for a different stacked DetailScreen [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            $count = count($msg->result->shuffledIds);

            return [$this, Cmd::send(ShowToastMsg::success(Lang::t('detail.shuffled', ['count' => $count])))];
        }
        if ($msg instanceof ShufflePlayFailedMsg) {
            // Ignore a shuffle failure for a different stacked DetailScreen [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            // Shuffle failure is non-critical; just show a toast.
            return [$this, Cmd::send(ShowToastMsg::error($msg->reason))];
        }
        return null;
    }

    /**
     * Download progress/terminal message family, extracted from the former update() chain [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleDownloadMsg(Msg $msg): ?array
    {
        if ($msg instanceof DownloadTickMsg) {
            // Sample the live counter into the view [step S-console-once-16].
            // A tick from a dead generation, another stacked screen, or a
            // chain that already ended (terminal released the marker) is
            // dropped — and, crucially, not re-armed, so stale chains die.
            if (!$this->downloadBusy || $msg->mediaId !== $this->id || $msg->generation !== $this->downloadEpoch) {
                return [$this, null];
            }

            $next = clone $this;
            $next->downloadBytes = $this->downloadProgress->bytes();
            $next->downloadTotalBytes = $this->downloadProgress->totalBytes();
            $next->rowsVersion++; // [S-screens-017] the sampled bytes ride the actions line

            return [$next, $this->downloadTickCmd($this->downloadEpoch)];
        }
        if ($msg instanceof DownloadCompleteMsg) {
            // Ignore a download result for a different stacked DetailScreen [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            // The terminal result releases the busy marker so 'd' works
            // again [review console-screens-023].
            $next = clone $this;
            $next->downloadBusy = false;

            // The chain ends with the marker: clear the live counter and the
            // last sampled reading so no late tick or re-render can show stale
            // bytes [step S-console-once-16].
            $this->downloadProgress->reset();
            $next->downloadBytes = 0;
            $next->downloadTotalBytes = null;
            $next->downloadEpoch = 0;
            $next->rowsVersion++; // [S-screens-017] the actions line returns to the hint

            // Show download completed successfully.
            return [$next, Cmd::send(ShowToastMsg::success(Lang::t('detail.download_complete', ['filename' => $msg->filename, 'size' => $msg->sizeFormatted(), 'path' => $msg->filepath])))];
        }
        if ($msg instanceof DownloadFailedMsg) {
            // Ignore a download failure for a different stacked DetailScreen [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            // A failure releases the marker too — the next press must not be
            // locked out by the dead chain [review console-screens-023].
            $next = clone $this;
            $next->downloadBusy = false;

            // The chain ends with the marker: clear the live counter and the
            // last sampled reading so no late tick or re-render can show stale
            // bytes [step S-console-once-16].
            $this->downloadProgress->reset();
            $next->downloadBytes = 0;
            $next->downloadTotalBytes = null;
            $next->downloadEpoch = 0;
            $next->rowsVersion++; // [S-screens-017] the actions line returns to the hint

            return [$next, Cmd::send(ShowToastMsg::error(Lang::t('detail.download_failed', ['reason' => $msg->reason])))];
        }
        return null;
    }

    /**
     * Subtitle-search round-trip message family, extracted from the former update() chain [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleSubtitleMsg(Msg $msg): ?array
    {
        if ($msg instanceof SubtitleSearchLoadedMsg) {
            // Ignore if this result is for a different DetailScreen (user navigated away).
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }
            if ($msg->candidates === []) {
                return [$this, Cmd::send(ShowToastMsg::info(Lang::t('detail.no_subtitles_notice')))];
            }

            // The search found files: open the candidate picker so one can be
            // downloaded (the old count-only toast was a dead end).
            $next = clone $this;
            $next->subtitleCandidates = $msg->candidates;
            $next->subtitleCandidate = 0;

            return [$next, null];
        }
        if ($msg instanceof SubtitleDownloadedMsg) {
            // Ignore if this result is for a different DetailScreen (user navigated away).
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            return [$this, Cmd::send(ShowToastMsg::success(Lang::t('detail.subtitle_downloaded')))];
        }
        if ($msg instanceof SubtitleSearchFailedMsg) {
            // Ignore if this result is for a different DetailScreen (user navigated away).
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            return [$this, Cmd::send(ShowToastMsg::error(Lang::t('detail.subtitle_search_failed', ['reason' => $msg->reason])))];
        }
        return null;
    }

    public function view(): string
    {
        $frame = $this->baseFrame();

        // While the rating picker is open it captures every keystroke (the
        // handleKey arm below), so it must ride over the very frame it
        // captured from — an invisible capture mode was the R-CONSOLE-18
        // display defect. The dim + centred box idiom mirrors the
        // PlayerScreen overlay menus (render($background, ...)).
        if ($this->ratingPicker !== null) {
            return $this->ratingPicker->render($frame, $this->theme());
        }

        return $frame;
    }

    /** The screen's own frame (error / loading / container / leaf); overlays composite over this in view(). */
    private function baseFrame(): string
    {
        if ($this->error !== null) {
            // Wire-reason text is server data [review M-CONSOLE-70/M15]:
            // budget it to the content panel or it wraps and steals a body row.
            // [review m47] the error frame shows r-retry too — the plain
            // loading hint over a failed load promised an escape-only dead end.
            return Chrome::frame(
                $this->headerTitle(),
                "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()),
                Lang::t(self::ERROR_HINT_KEY),
                $this->cols,
                $this->rows,
                $this->crumbs,
                $this->theme(),
            );
        }
        if (!$this->loaded || $this->item === null) {
            // [S-screens-035] the bare-text loading line is gone: the flagship
            // detail shimmer-matches its siblings (BookDetail/AudiobookDetail)
            // with Skeleton bars across the content panel, animated by the
            // App's gated shimmer tick now that this screen is Shimmering.
            return Chrome::frame($this->headerTitle(), "\n  " . Lang::t('detail.loading') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows), $this->shimmerPhase(), $this->theme()), Lang::t(self::LOADING_HINT_KEY), $this->cols, $this->rows, $this->crumbs, $this->theme());
        }
        if ($this->playlistChoices !== null) {
            return $this->playlistPickerFrame();
        }
        if ($this->subtitleCandidates !== null) {
            return $this->subtitlePickerFrame();
        }
        if ($this->childGrid !== null) {
            return $this->containerView($this->item, $this->childGrid);
        }

        $column = $this->metadataColumn($this->item);
        if ($this->isNarrow()) {
            // [CON-46] No room for hero + column side by side: the poster is
            // decorative, so stack just the column at full panel width rather
            // than letting the join clip it silently.
            $body = $column;
        } else {
            $hero = $this->heroAnsi ?? $this->heroPlaceholder();
            $body = Layout::joinHorizontalWithSpacing(0.0, self::COL_GAP, $hero, $column);
        }

        return Chrome::frame($this->headerTitle(), $body, Lang::t(self::HINT_KEY), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // While the rating picker is open it captures every keystroke.
        if ($this->ratingPicker !== null) {
            return $this->handleRatingPickerKey($this->ratingPicker, $msg);
        }

        // While the add-to-playlist picker is open it captures every keystroke.
        if ($this->playlistChoices !== null) {
            return $this->handlePlaylistPickerKey($msg);
        }

        // While the subtitle candidate picker is open it captures every keystroke.
        if ($this->subtitleCandidates !== null) {
            return $this->handleSubtitlePickerKey($msg);
        }

        if ($msg->type === KeyType::Escape) {
            return $this->handleEscapeKey();
        }
        if ($this->childGrid !== null) {
            return $this->handleContainerKey($msg, $this->childGrid);
        }

        // Per-family key handlers [step S-screens-05]: each owns one leaf
        // binding family from the former single chain; key shapes are disjoint.
        return $this->handlePlaybackKey($msg)
            ?? $this->handleReactionKey($msg)
            ?? $this->handleDownloadKey($msg)
            ?? $this->handleSubtitleKey($msg)
            ?? $this->handleScrollKey($msg)
            ?? $this->handleSimilarKey($msg)
            ?? [$this, null];
    }

    /**
     * Escape: tear down this screen's tracked art, then navigate back
     * (body of the former Escape arm [step S-screens-05]).
     *
     * @return array{self, ?\Closure}
     */
    private function handleEscapeKey(): array
    {
        // Leaving tears down the art this screen tracked (hero + child-grid
        // posters) through the shared Teardownable arm [phlix-console-client__
        // screens::S-screens-041]: the same idempotent release the App's pop,
        // quit and stack-replace paths drive, so the Esc door and those doors
        // cannot drift apart. The latch also drops any late fetch result the
        // dying frame might still be sent before the App drains the Cmd.
        //
        // An in-flight download is NOT cancelled here: fire-and-forget is the
        // documented choice [step S-playback-37] — the transfer completes
        // with its durability unchanged and its terminal message still
        // releases the busy marker on delivery. Since step S-console-once-16
        // the transfer carries a live progress observer and a ~4 Hz footer
        // heartbeat while this screen is mounted; navigating away stops
        // neither the transfer nor the byte counting — it only unmounts
        // the footer that renders them.
        $this->teardown();

        return [$this, Cmd::send(new NavigateBackMsg())];
    }

    /**
     * Play / shuffle / cast leaf bindings, extracted from the former handleKey() chain [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handlePlaybackKey(KeyMsg $msg): ?array
    {
        // Leaf: Play → direct-play the signed stream via the player; synopsis scroll.
        if ($msg->type === KeyType::Char && ($msg->rune === 'p' || $msg->rune === 'P')) {
            if ($this->item !== null && $this->item->streamUrl !== null) {
                return [$this, Cmd::send(new PlayRequestedMsg($this->item))];
            }
            // No signed stream on this item → nothing to direct-play.
            $next = clone $this;
            $next->playNotice = true;
            $next->rowsVersion++; // [S-screens-017] the notice replaces the actions hint

            return [$next, null];
        }
        // Leaf: s → shuffle-play this item's children (or the item itself if leaf).
        if ($msg->type === KeyType::Char && ($msg->rune === 's' || $msg->rune === 'S')) {
            if ($this->item === null) {
                return [$this, null];
            }

            $mediaId = $this->id;

            return [$this, Cmd::promise(fn () => $this->media->api()->shufflePlay($mediaId)->then(
                static fn (ShuffleResult $result): Msg => new ShufflePlayDoneMsg(
                    $mediaId,
                    $result,
                    ShufflePlayMode::fromWire($result->mode)
                ),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new ShufflePlayFailedMsg($mediaId, ExceptionSentences::sentence($e, 'detail-screen'))
                ),
            ))];
        }
        // Leaf: Cast → send the signed stream to a discovered device (mirrors `p`).
        // A press with no stream URL now shows the SAME no-source notice 'p'
        // does [review console-screens-030]: the hint bar always advertises
        // cast, so a bare return made it a silent dead keypress.
        if ($msg->type === KeyType::Char && $msg->rune === 'C') {
            if ($this->item !== null && $this->item->streamUrl !== null) {
                return [$this, Cmd::send(new CastRequestedMsg($this->item))];
            }

            // No signed stream on this item → nothing to cast; notice, not silence.
            $next = clone $this;
            $next->playNotice = true;
            $next->rowsVersion++; // [S-screens-017] the notice replaces the actions hint

            return [$next, null];
        }
        return null;
    }

    /**
     * Rating, playlist-picker, favorite, watched and like leaf bindings,
     * extracted from the former handleKey() chain [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleReactionKey(KeyMsg $msg): ?array
    {
        // Leaf: r → open the user rating picker. [review m47] The picker
        // needs an item to rate: over a FAILED load r/R is the retry the
        // error frame's hint promises; while still loading it is inert —
        // previously it opened a picker for a null item either way.
        if ($msg->type === KeyType::Char && ($msg->rune === 'r' || $msg->rune === 'R')) {
            if ($this->error !== null) {
                return $this->retryLoad();
            }

            if ($this->item === null) {
                return [$this, null];
            }

            return $this->openRatingPicker();
        }
        // Leaf: a → add this title to one of the user's playlists: opens a
        // picker over GET /api/v1/collections; Enter fires the real
        // POST /api/v1/collections/{id}/items/{media_id} [S-console-once-14].
        if ($msg->type === KeyType::Char && $msg->rune === 'a') {
            if ($this->item === null) {
                return [$this, null];
            }

            return $this->openPlaylistPicker();
        }
        // Leaf: F → toggle favorite (optimistic update, revert on failure).
        if ($msg->type === KeyType::Char && ($msg->rune === 'f' || $msg->rune === 'F')) {
            return $this->toggleFavorite();
        }
        // Leaf: w → toggle watched (optimistic update, revert on failure).
        if ($msg->type === KeyType::Char && ($msg->rune === 'w' || $msg->rune === 'W')) {
            return $this->toggleWatched();
        }
        // Leaf: l → thumbs up (optimistic update, revert on failure).
        // Pressing when already at +2 toggles back to 0.
        if ($msg->type === KeyType::Char && ($msg->rune === 'l' || $msg->rune === 'L')) {
            return $this->toggleLike(2);
        }
        // Leaf: j → thumbs down (optimistic update, revert on failure).
        // Pressing when already at -2 toggles back to 0.
        if ($msg->type === KeyType::Char && ($msg->rune === 'j' || $msg->rune === 'J')) {
            return $this->toggleLike(-2);
        }
        return null;
    }

    /**
     * Signed-download launch leaf binding, extracted from the former handleKey() chain [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleDownloadKey(KeyMsg $msg): ?array
    {
        // Leaf: d → fetch a signed download URL and download the media item.
        if ($msg->type === KeyType::Char && ($msg->rune === 'd' || $msg->rune === 'D')) {
            if ($this->item === null) {
                return [$this, null];
            }

            // One chain at a time [review console-screens-023]: while a
            // download is in flight further presses are ignored, so repeated
            // 'd' taps cannot stack duplicate chains (and duplicate toasts).
            if ($this->downloadBusy) {
                return [$this, null];
            }

            $mediaId = $this->id;
            $downloadService = $this->downloadService;
            $epoch = $this->downloadEpoch + 1;
            $this->downloadProgress->reset();

            $next = clone $this;
            $next->downloadBusy = true;
            $next->downloadEpoch = $epoch;
            $next->downloadBytes = 0;
            $next->downloadTotalBytes = null;
            $next->rowsVersion++; // [S-screens-017] the busy marker replaces the actions hint

            // Get signed URL, then download the file. The progress seam is
            // now wired: the service reports live bytes into the shared holder
            // and a batched heartbeat samples that counter into the view at
            // ~4 Hz [step S-console-once-16]. What stays terminal-toast-only
            // is the start/end notice model [step S-playback-37]: navigation
            // away still issues no cancel — the transfer completes with its
            // durability unchanged and its terminal message still lands.
            // The observer watches throughout; the unwatched part is only
            // the footer heartbeat, which loses its mounted screen on
            // navigate-away. The docs' Downloads section records that
            // shape [review S-console-once-16 r1], and DetailScreenTest
            // pins both halves.
            //
            // Both legs of the chain carry rejection handlers [review
            // console-screens-023 r1: issue 1a]. The r1 commit handled only
            // the download leg: a downloadMedia() rejection (network down,
            // 404, 5xx — the most common real-world failures) escaped
            // Cmd::promise, the Program dispatched a generic ExceptionMsg
            // that neither terminal arm consumes, and the marker set above
            // stranded forever — 'd' stayed dead-keyed until restart. Both
            // legs now funnel through downloadTerminalMsg(), which always
            // resolves to a Msg this screen releases (or, for AuthError, an
            // ordered pair that releases before navigating).
            return [$next, Cmd::batch(
                Cmd::promise(fn () => $this->media->api()->downloadMedia($mediaId)
                    ->then(function (string $url) use ($mediaId, $downloadService): \React\Promise\PromiseInterface {
                        // Start the actual download. The DownloadService handles filename
                        // extraction, private-file modes, and cleanup on failure; the live
                        // observer reports bytes into the shared holder, and the tick
                        // chain carries them to the view [step S-console-once-16].
                        return $downloadService->download(
                            $url,
                            $mediaId,
                            function (int $bytes, ?int $total): void {
                                $this->downloadProgress->report($bytes, $total);
                            },
                        )->then(
                            function (\Phlix\Console\Download\DownloadResult $result) use ($mediaId): Msg {
                                return new DownloadCompleteMsg(
                                    $mediaId,
                                    $result->path,
                                    $result->filename,
                                    $result->size,
                                );
                            },
                            fn (\Throwable $e): Msg => $this->downloadTerminalMsg($mediaId, $e),
                        );
                    }, function (\Throwable $e) use ($mediaId): Msg {
                        return $this->downloadTerminalMsg($mediaId, $e);
                    })),
                $this->downloadTickCmd($epoch),
            )];
        }
        return null;
    }

    /**
     * Subtitle-search leaf binding, extracted from the former handleKey() chain [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleSubtitleKey(KeyMsg $msg): ?array
    {
        // Leaf: U → search for external subtitles for this media item.
        if ($msg->type === KeyType::Char && ($msg->rune === 'u' || $msg->rune === 'U')) {
            if ($this->item === null) {
                return [$this, null];
            }

            $mediaId = $this->id;

            return [$this, Cmd::promise(fn () => $this->media->api()->searchSubtitles($mediaId)->then(
                static function (array $candidates) use ($mediaId): Msg {
                    return new SubtitleSearchLoadedMsg($mediaId, $candidates);
                },
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new SubtitleSearchFailedMsg($mediaId, ExceptionSentences::sentence($e, 'detail-screen'))
                ),
            ))];
        }
        return null;
    }

    /**
     * Drive the open subtitle candidate picker: ↑/↓ (j/k) move, Enter
     * downloads the highlighted candidate via POST /subtitles/download and,
     * on success, resolves to SubtitleDownloadedMsg so the player can refresh
     * its track list; Esc dismisses. Other keys are inert while it is open.
     *
     * @return array{self, ?\Closure}
     */
    private function handleSubtitlePickerKey(KeyMsg $msg): array
    {
        $candidates = (array) $this->subtitleCandidates;

        if ($msg->type === KeyType::Escape) {
            $next = clone $this;
            $next->subtitleCandidates = null;
            $next->subtitleCandidate = 0;

            return [$next, null];
        }

        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            $next = clone $this;
            $next->subtitleCandidate = max(0, $this->subtitleCandidate - 1);

            return [$next, null];
        }

        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            $next = clone $this;
            $next->subtitleCandidate = min(max(0, count($candidates) - 1), $this->subtitleCandidate + 1);

            return [$next, null];
        }

        if ($msg->type === KeyType::Enter) {
            $choice = $candidates[$this->subtitleCandidate] ?? null;
            $next = clone $this;
            $next->subtitleCandidates = null;
            $next->subtitleCandidate = 0;

            if ($choice === null) {
                return [$next, null];
            }

            $mediaId = $this->id;

            return [
                $next,
                Cmd::promise(function () use ($choice, $mediaId): \React\Promise\PromiseInterface {
                    return $this->media->api()->downloadSubtitle(
                        $mediaId,
                        $choice->provider,
                        $choice->downloadId,
                        $choice->language,
                        $choice->format !== '' ? $choice->format : null,
                    )->then(
                        fn (string $_): Msg => new SubtitleDownloadedMsg($mediaId),
                        static fn (\Throwable $e): Msg => ShowToastMsg::error(self::expiredSentenceOr($e, 'detail.subtitle_download_failed')),
                    );
                }),
            ];
        }

        return [$this, null];
    }

    private function subtitlePickerFrame(): string
    {
        $candidates = (array) $this->subtitleCandidates;
        $viewport = max(1, Chrome::bodyHeight($this->rows) - self::PICKER_LEAD_ROWS);
        $offset = ListWindow::offset(count($candidates), $this->subtitleCandidate, $viewport);

        $lines = [Lang::t('detail.subtitle_picker_title'), ''];
        foreach (array_slice($candidates, $offset, $viewport, true) as $index => $candidate) {
            $prefix = $index === $this->subtitleCandidate ? '▶ ' : '  ';
            // [S-screens-024] The composed row pays the "  " body indent and
            // the 2-cell cursor OUTSIDE this cut, so the label budget is
            // cols-8 against the cols-4 content interior [S-screens-006 law];
            // the old cols-4 budget composed cols-2 cells into the leaf,
            // which word-wrapped the cursor row. The run windows around the
            // cursor (ListWindow idiom) so a candidate list longer than the
            // panel never walks into clipped rows.
            $lines[] = $prefix . Width::truncate($this->subtitleCandidateLabel($candidate), max(1, $this->cols - 8));
        }

        return Chrome::frame(
            $this->headerTitle(),
            "\n\n  " . implode("\n  ", $lines),
            Lang::t('detail.subtitle_picker_hint'),
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
    }

    /**
     * Human label for one search candidate: the provider's file name when it
     * knows one, else the language (format in parentheses when declared).
     */
    private function subtitleCandidateLabel(SubtitleSearchCandidate $candidate): string
    {
        if ($candidate->name !== '') {
            return $candidate->name;
        }

        return $candidate->format !== '' ? $candidate->language . ' (' . $candidate->format . ')' : $candidate->language;
    }

    /**
     * Synopsis-scroll leaf bindings, extracted from the former handleKey() chain [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleScrollKey(KeyMsg $msg): ?array
    {
        if ($msg->type === KeyType::Up) {
            return [$this->scrollSynopsis(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->scrollSynopsis(1), null];
        }
        return null;
    }

    /**
     * Similar-rail navigation leaf bindings, extracted from the former handleKey() chain [step S-screens-05].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleSimilarKey(KeyMsg $msg): ?array
    {
        // Leaf: ←/→ navigate the similar items list.
        if (($msg->type === KeyType::Left || $msg->type === KeyType::Right) && $this->similar !== null && $this->similar !== []) {
            return $this->navigateSimilar($msg->type === KeyType::Left ? -1 : 1);
        }
        // Leaf: Enter opens the selected similar item.
        if ($msg->type === KeyType::Enter && $this->similar !== null && $this->similar !== []) {
            return $this->openSimilar();
        }
        return null;
    }

    /** @return array{self, ?\Closure} */
    private function handleContainerKey(KeyMsg $msg, PosterGrid $grid): array
    {
        if ($msg->type === KeyType::Enter) {
            $card = $grid->cursorCard();

            return $card !== null
                ? [$this, Cmd::send(new OpenDetailMsg($card->id, $card->title))]
                : [$this, null];
        }

        // Container row: p / w act on the child under the cursor [review
        // console-once-025]. Both belonged to the leaf alone, so playing one
        // episode or marking it watched meant Enter into it, the key, then
        // Back — the rail detour the finding names. The row action resolves
        // the child through the shared GridRowActions seam.
        if ($msg->type === KeyType::Char && ($msg->rune === 'p' || $msg->rune === 'P')) {
            $card = $grid->cursorCard();

            return $card !== null
                ? [$this, $this->playCursorRowCmd($card->id)]
                : [$this, null];
        }
        if ($msg->type === KeyType::Char && ($msg->rune === 'w' || $msg->rune === 'W')) {
            $card = $grid->cursorCard();

            return $card !== null
                ? [$this, $this->toggleCursorRowWatchedCmd($card->id)]
                : [$this, null];
        }

        // Container: s → shuffle-play this container's children.
        if ($msg->type === KeyType::Char && ($msg->rune === 's' || $msg->rune === 'S')) {
            if ($this->item === null) {
                return [$this, null];
            }

            $mediaId = $this->id;

            return [$this, Cmd::promise(fn () => $this->media->api()->shufflePlay($mediaId)->then(
                static fn (ShuffleResult $result): Msg => new ShufflePlayDoneMsg(
                    $mediaId,
                    $result,
                    ShufflePlayMode::fromWire($result->mode)
                ),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new ShufflePlayFailedMsg($mediaId, ExceptionSentences::sentence($e, 'detail-screen'))
                ),
            ))];
        }

        $moved = match ($msg->type) {
            KeyType::Left => $grid->left(),
            KeyType::Right => $grid->right(),
            KeyType::Up => $grid->up(),
            KeyType::Down => $grid->down(),
            KeyType::PageUp => $grid->pageUp(),
            KeyType::PageDown => $grid->pageDown(),
            KeyType::Home => $grid->home(),
            KeyType::End => $grid->end(),
            default => $grid,
        };

        if ($moved === $grid) {
            return [$this, null];
        }

        return $this->afterChildGridChange($moved);
    }

    // ---- rating picker -------------------------------------------------

    /**
     * Open the user rating picker, pre-selecting the current user rating if set.
     *
     * @return array{self, ?\Closure}
     */
    private function openRatingPicker(): array
    {
        // A rating save is in flight — its result may still revert the
        // optimistic value, so reopening the picker on top of it is inert
        // [review console__screens-024].
        if ($this->previousRatings !== null) {
            return [$this, null];
        }

        $currentUserRating = $this->ratings?->userRating()?->score;
        $next = clone $this;
        $next->ratingPicker = UserRatingPicker::open($currentUserRating !== null ? (int) $currentUserRating : null, $this->cols, $this->rows);

        return [$next, null];
    }

    /**
     * 'a' on a loaded leaf: read the user's playlists so the picker can
     * offer them. The picker state lands with the resolved message, never
     * before [S-console-once-14].
     *
     * @return array{self, ?\Closure}
     */
    private function openPlaylistPicker(): array
    {
        return [$this, Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->media->api()->getPlaylists()->then(
            static fn (array $playlists): Msg => new PlaylistChoicesLoadedMsg($playlists),
            static fn (\Throwable $e): Msg => ShowToastMsg::error(self::expiredSentenceOr($e, 'detail.playlist_load_failed')),
        ))];
    }

    /**
     * Drive the open add-to-playlist picker: ↑/↓ (j/k) move, Enter adds the
     * title to the highlighted playlist with a real membership call, Esc
     * dismisses. Other keys are inert while it is open.
     *
     * @return array{self, ?\Closure}
     */
    private function handlePlaylistPickerKey(KeyMsg $msg): array
    {
        $choices = (array) $this->playlistChoices;

        if ($msg->type === KeyType::Escape) {
            $next = clone $this;
            $next->playlistChoices = null;
            $next->playlistChoice = 0;

            return [$next, null];
        }

        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            $next = clone $this;
            $next->playlistChoice = max(0, $this->playlistChoice - 1);

            return [$next, null];
        }

        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            $next = clone $this;
            $next->playlistChoice = min(max(0, count($choices) - 1), $this->playlistChoice + 1);

            return [$next, null];
        }

        if ($msg->type === KeyType::Enter) {
            $choice = $choices[$this->playlistChoice] ?? null;
            $next = clone $this;
            $next->playlistChoices = null;
            $next->playlistChoice = 0;

            if ($choice === null) {
                return [$next, null];
            }

            $mediaId = $this->id;

            return [
                $next,
                Cmd::promise(function () use ($choice, $mediaId): \React\Promise\PromiseInterface {
                    return $this->media->api()->addPlaylistItem((string) $choice['id'], $mediaId)->then(
                        function (bool $_) use ($choice): Msg {
                            $label = $choice['name'] !== '' ? $choice['name'] : $choice['id'];

                            return ShowToastMsg::success(Lang::t('detail.added_to_playlist', ['name' => $label]));
                        },
                        static fn (\Throwable $e): Msg => ShowToastMsg::error(self::expiredSentenceOr($e, 'detail.add_to_playlist_failed')),
                    );
                }),
            ];
        }

        return [$this, null];
    }

    private function playlistPickerFrame(): string
    {
        $choices = (array) $this->playlistChoices;
        $viewport = max(1, Chrome::bodyHeight($this->rows) - self::PICKER_LEAD_ROWS);
        $offset = ListWindow::offset(count($choices), $this->playlistChoice, $viewport);

        $lines = [Lang::t('detail.playlist_picker_title'), ''];
        foreach (array_slice($choices, $offset, $viewport, true) as $index => $playlist) {
            $prefix = $index === $this->playlistChoice ? '▶ ' : '  ';
            $label = $playlist['name'] !== '' ? $playlist['name'] : $playlist['id'];
            // [S-screens-024] cols-8: the "  " indent and the '▶ ' cursor are
            // composed outside this cut against the cols-4 interior; the run
            // windows around the cursor like the subtitle picker.
            $lines[] = $prefix . Width::truncate($label, max(1, $this->cols - 8));
        }

        return Chrome::frame(
            $this->headerTitle(),
            "\n\n  " . implode("\n  ", $lines),
            Lang::t('detail.playlist_picker_hint'),
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
    }

    /**
     * Drive the open rating picker: ←/→ move, 1-6 select, Enter confirm, Esc dismiss.
     *
     * @return array{self, ?\Closure}
     */
    private function handleRatingPickerKey(UserRatingPicker $picker, KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            $next = clone $this;
            $next->ratingPicker = null;

            return [$next, null];
        }
        if ($msg->type === KeyType::Left) {
            $next = clone $this;
            $next->ratingPicker = $picker->left();

            return [$next, null];
        }
        if ($msg->type === KeyType::Right) {
            $next = clone $this;
            $next->ratingPicker = $picker->right();

            return [$next, null];
        }
        // Number keys 1-6 directly select a position — absolutely, never
        // relative to the pre-seeded or arrow-moved cursor [review M14]. The
        // gate is single-codepoint and compares codepoints, never bytes
        // [review CONSOLE-SCREENS-PHP-007]: the old range compare admitted a
        // pasted "12" (and any rune with a trailing selector or combining
        // mark), which `(int)` then truncated to its leading digit — the
        // shortcut acted on a digit nobody pressed.
        $slot = $msg->type === KeyType::Char ? KeyRune::digitIndex($msg->rune, '1', '6') : null;
        if ($slot !== null) { // '1' → 0 = clear, '6' → 5 = five stars
            $next = clone $this;
            // resizedTo keeps the box at current window dims; toCursor lands
            // the selection where the key says, whatever the cursor was on.
            $next->ratingPicker = $picker->resizedTo($this->cols, $this->rows)->toCursor($slot);

            return [$next, null];
        }
        if ($msg->type === KeyType::Enter) {
            return $this->applyRatingSelection($picker);
        }

        return [$this, null];
    }

    /**
     * Apply the rating selection: optimistically update the model and send the API request.
     *
     * @return array{self, ?\Closure}
     */
    private function applyRatingSelection(UserRatingPicker $picker): array
    {
        $next = clone $this;
        $next->ratingPicker = null;

        $rating = $picker->selectedRating();
        $isClearing = $picker->isClearing();

        // Capture the previous ratings for potential revert
        $previousRatings = $this->ratings;
        $next->previousRatings = $previousRatings;

        // Optimistically update the model
        if ($isClearing) {
            $next->ratings = $this->ratings?->userRating() !== null
                ? $this->withoutUserRating($this->ratings)
                : $this->ratings;
        } else {
            $next->ratings = $this->withOptimisticUserRating($this->ratings, $rating ?? 0);
        }
        $next->rowsVersion++; // [S-screens-017] the optimistic badge recomposes

        // Build the API promise
        $id = $this->id;
        $apiPromise = $isClearing
            ? $this->media->api()->deleteMediaRating($id)
            : $this->media->api()->setMediaRating($id, (float) $rating);

        return [
            $next,
            Cmd::promise(fn () => $apiPromise->then(
                // Type-as-error [review console__msg-005]: a falsy boundary result is a
                // failure, never a success-claiming RatingSetMsg — route it to the
                // failed arm with an app-supplied sentence so the handler reverts and
                // toasts instead of silently blessing it.
                static fn (bool $result): Msg => $result
                    ? new RatingSetMsg()
                    : new RatingSetFailedMsg($id, Lang::t('detail.rating_save_unconfirmed')),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new RatingSetFailedMsg($id, ExceptionSentences::sentence($e, 'detail-screen'))
                ),
            )),
        ];
    }

    /**
     * Remove the user rating from the ratings object.
     */
    private function withoutUserRating(?MediaRatings $ratings): ?MediaRatings
    {
        if ($ratings === null) {
            return null;
        }

        $filtered = array_filter(
            $ratings->ratings,
            static fn (Rating $r): bool => !($r->source === 'user' && $r->type === 'user'),
        );

        return new MediaRatings($ratings->itemId, array_values($filtered), $ratings->aggregateScore);
    }

    /**
     * Add or update the user rating optimistically in the ratings object.
     */
    private function withOptimisticUserRating(?MediaRatings $ratings, int $score): MediaRatings
    {
        // Remove existing user rating if present
        $withoutUser = $this->withoutUserRating($ratings);

        // Create a new user rating
        $userRating = new Rating(
            id: 0,
            mediaItemId: $this->id,
            source: 'user',
            type: 'user',
            score: (float) $score,
            votes: null,
        );

        $newRatings = $withoutUser !== null ? $withoutUser->ratings : [];
        $newRatings[] = $userRating;

        return new MediaRatings(
            $this->id,
            $newRatings,
            $ratings?->aggregateScore,
        );
    }

    /**
     * Toggle the favorite state of the current item (optimistic update).
     *
     * @return array{self, ?\Closure}
     */
    private function toggleFavorite(): array
    {
        if ($this->item === null) {
            return [$this, null];
        }

        // A favorite toggle is already in flight — a second press must not
        // clobber the first one's revert snapshot [review console__screens-024].
        if ($this->favoriteRevert !== null) {
            return [$this, null];
        }

        $next = clone $this;
        $wasFavorited = $this->isFavorited ?? false;
        $next->isFavorited = !$wasFavorited;
        // Per-kind revert snapshot: only the favorite failure arm reads it,
        // so a stacked watched/like toggle can no longer overwrite it.
        $next->favoriteRevert = $wasFavorited;
        $next->rowsVersion++; // [S-screens-017] metadata-memo invalidation

        $id = $this->id;
        $apiPromise = !$wasFavorited
            ? $this->media->api()->addFavorite($id)
            : $this->media->api()->removeFavorite($id);

        return [
            $next,
            Cmd::promise(fn () => $apiPromise->then(
                static fn (bool $_): Msg => new FavoriteToggleDoneMsg($id, !$wasFavorited),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new FavoriteToggleFailedMsg($id, ExceptionSentences::sentence($e, 'detail-screen'))
                ),
            )),
        ];
    }

    /**
     * Toggle the watched state of the current item (optimistic update).
     *
     * @return array{self, ?\Closure}
     */
    private function toggleWatched(): array
    {
        if ($this->item === null) {
            return [$this, null];
        }

        // A watched toggle is already in flight — a second press must not
        // clobber the first one's revert snapshot [review console__screens-024].
        if ($this->watchedRevert !== null) {
            return [$this, null];
        }

        $next = clone $this;
        $wasWatched = $this->isWatched ?? false;
        $next->isWatched = !$wasWatched;
        // Per-kind revert snapshot: only the watched failure arm reads it.
        $next->watchedRevert = $wasWatched;
        $next->rowsVersion++; // [S-screens-017] metadata-memo invalidation

        $id = $this->id;
        $apiPromise = !$wasWatched
            ? $this->media->api()->markWatched($id)
            : $this->media->api()->markUnwatched($id);

        return [
            $next,
            Cmd::promise(fn () => $apiPromise->then(
                static fn (bool $_): Msg => new WatchedToggleDoneMsg($id, !$wasWatched),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new WatchedToggleFailedMsg($id, ExceptionSentences::sentence($e, 'detail-screen'))
                ),
            )),
        ];
    }

    /**
     * The row-`w` seam [review console-once-025]: patch the flipped flag into
     * both caches the grids refetch from, so the child grid's next read and
     * the favorites rail agree with the server without a whole-store
     * invalidate (the targeted-patch law of the leaf's WatchedToggleDoneMsg
     * arm above [review console__screens-063]).
     */
    private function patchRowWatched(string $mediaId, bool $watched): void
    {
        $this->media->patchWatched($mediaId, $watched);
        $this->favorites->patchWatched($mediaId, $watched);
    }

    /**
     * Toggle the like state of the current item (optimistic update).
     *
     * When $target is 2 (thumbs up) and the current level is already 2,
     * the toggle sets it back to 0. Same for -2 (thumbs down).
     * Otherwise, sets the like level to $target.
     *
     * @param int $target The target like level, either 2 (thumbs up) or -2 (thumbs down)
     * @return array{self, ?\Closure}
     */
    private function toggleLike(int $target): array
    {
        if ($this->item === null) {
            return [$this, null];
        }

        // A like toggle is already in flight — a second press must not clobber
        // the first one's revert snapshot [review console__screens-024].
        if ($this->likeRevert !== null) {
            return [$this, null];
        }

        $currentLevel = $this->likeLevel ?? 0;

        // Toggle to 0 if already at the target level, otherwise set to target.
        $newLevel = $currentLevel === $target ? 0 : $target;

        $next = clone $this;
        $next->likeLevel = $newLevel;
        // Per-kind revert snapshot: only the like failure arm reads it.
        $next->likeRevert = $currentLevel;
        $next->rowsVersion++; // [S-screens-017] metadata-memo invalidation

        $id = $this->id;
        $apiPromise = $this->media->api()->setLike($id, $newLevel);

        return [
            $next,
            Cmd::promise(fn () => $apiPromise->then(
                static fn (bool $_): Msg => new LikeToggleDoneMsg($id, $newLevel),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new LikeToggleFailedMsg($id, ExceptionSentences::sentence($e, 'detail-screen'))
                ),
            )),
        ];
    }

    /**
     * Navigate the similar items selection by delta (-1 for left, +1 for right).
     *
     * @return array{self, ?\Closure}
     */
    private function navigateSimilar(int $delta): array
    {
        if ($this->similar === null || $this->similar === []) {
            return [$this, null];
        }

        $count = count($this->similar);

        $next = clone $this;
        $next->similarSelectedIndex = match (true) {
            $delta < 0 => $this->similarSelectedIndex > 0 ? $this->similarSelectedIndex - 1 : $count - 1,
            $delta > 0 => $this->similarSelectedIndex < $count - 1 ? $this->similarSelectedIndex + 1 : 0,
            default => $this->similarSelectedIndex,
        };
        $next->rowsVersion++; // [S-screens-017] the rail's ▶ cursor rides INSIDE the column

        return [$next, null];
    }

    /**
     * Open the currently selected similar item's detail.
     *
     * @return array{self, ?\Closure}
     */
    private function openSimilar(): array
    {
        if ($this->similar === null || $this->similar === []) {
            return [$this, null];
        }

        $index = $this->similarSelectedIndex;
        if (!isset($this->similar[$index])) {
            return [$this, null];
        }

        $item = $this->similar[$index];

        return [$this, Cmd::batch(
            Cmd::send(new OpenDetailMsg($item->id, $item->name)),
        )];
    }

    private function scrollSynopsis(int $delta): self
    {
        $item = $this->item;
        $scroll = $this->synopsisScroll + $delta;
        // Bottom clamp [review console-screens-033]: pin the offset at the last
        // page (contentRows - viewportRows) so scrolling past the end cannot
        // accumulate invisible drift that burns ↑ presses before the pane
        // visibly moves. Only the leaf body paints the synopsis, so a
        // container's scroll state stays top-clamped as before.
        if ($item !== null && !$item->isContainer()) {
            $scroll = min($scroll, $this->synopsisMaxScroll($item));
        }
        $scroll = max(0, $scroll);
        if ($scroll === $this->synopsisScroll) {
            return $this;
        }
        $next = clone $this;
        $next->synopsisScroll = $scroll;
        $next->rowsVersion++; // [S-screens-017] the scrolled window is part of the column

        return $next;
    }

    /** @return array{self, ?\Closure} */
    private function onResize(int $cols, int $rows): array
    {
        $next = clone $this;
        $next->cols = $cols;
        $next->rows = $rows;

        // A composited overlay must track the frame it rides on; a stale box
        // width on a shrunk terminal is a torn render (PlayerScreen applies
        // the same law to its overlay menus).
        if ($this->ratingPicker !== null) {
            $next->ratingPicker = $this->ratingPicker->resizedTo($cols, $rows);
        }

        if ($this->childGrid !== null) {
            $grid = $this->childGrid->withViewport(GridSweep::fitCols($cols), $next->containerGridRows());

            return $next->afterChildGridChange($grid);
        }

        return [$next, null];
    }

    // ---- data: the item ------------------------------------------------

    private function fetchItem(): \Closure
    {
        return Cmd::promise(fn () => $this->media->item($this->id)->then(
            static fn (MediaItem $item): Msg => new DetailLoadedMsg($item),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new DetailFailedMsg(Lang::t('detail.load_failed'))),
        ));
    }

    /** @return array{self, ?\Closure} */
    private function onLoaded(MediaItem $item): array
    {
        $next = clone $this;
        $next->item = $item;
        $next->loaded = true;
        $next->loading = false;
        $next->isFavorited = $item->isFavorite;
        $next->isWatched = $item->watched;
        $next->likeLevel = $item->likeLevel;
        // Fresh server truth supersedes any in-flight optimistic flip; the
        // revert snapshots drop so a late result cannot overwrite what just
        // loaded — the rating slot included, since a RatingSetFailedMsg for
        // the same id would otherwise restore the pre-reload snapshot over
        // the freshly loaded ratings [review console__screens-024].
        $next->favoriteRevert = null;
        $next->watchedRevert = null;
        $next->likeRevert = null;
        $next->previousRatings = null;
        // An open picker overlays data it was seeded from; the load replaces
        // that data, so the overlay drops with the rest of the pending state.
        $next->ratingPicker = null;
        // [S-screens-017] The item and its reaction state are the metadata
        // column's row-source data: a fresh load advances the memo version.
        $next->rowsVersion++;

        if ($item->isContainer()) {
            $grid = GridSweep::newGrid()
                ->withViewport(GridSweep::fitCols($this->cols), $next->containerGridRows());
            $end = GridSweep::windowEnd($grid);

            $next->childGrid = $grid;
            $next->childQuery = new MediaQuery(parentId: $this->id, limit: self::PAGE_LIMIT);
            $next->childSweep = $this->childSweep->withFreshWindow($grid);

            $childCmd = $next->fetchChildren(0, $end);
            $missingCmd = $next->fetchMissingEpisodes();

            return [$next, Cmd::batch($childCmd, $missingCmd)];
        }

        // Leaf: ratings and similar are content-driven — they must never be gated on
        // artwork availability [review console__screens-002]. The hero poster rides
        // along in the batch only when there is one to fetch (Cmd::batch drops nulls).
        $posterCmd = ($item->posterUrl !== null && $item->posterUrl !== '') ? $next->fetchHero($item->posterUrl) : null;
        $ratingsCmd = $next->fetchRatings();
        $similarCmd = $next->fetchSimilar();

        // Build a batch with all commands.
        $cmd = Cmd::batch($posterCmd, $ratingsCmd, $similarCmd);
        return [$next, $cmd];
    }

    private function fetchHero(string $url): ?\Closure
    {
        $fetchable = $this->fetchableUrl($url);
        if ($fetchable === null) {
            // Empty, malformed or non-http(s) hero URL - silently keep the placeholder,
            // treated the same as a missing poster.
            return null;
        }

        $id = $this->id;

        return Cmd::promise(fn () => $this->posters->load($fetchable, self::HERO_WIDTH, self::HERO_HEIGHT)->then(
            // Stamp the requested id at the request boundary [review console-msg-001]:
            // the App routes resolved messages to the TOP screen, so the hero arm's
            // stacked-screen guard needs to know which item this fetch asked for.
            static fn (\Phlix\Console\Media\PosterLoadResult $result): Msg => new DetailPosterLoadedMsg($id, $result->marker, $result->imageId, $result->digest),
            static fn (\Throwable $e): ?Msg => null, // a broken poster keeps the placeholder
        ));
    }

    private function fetchRatings(): \Closure
    {
        $id = $this->id;

        return Cmd::promise(fn () => $this->media->ratings($id)->then(
            // Stamp the requested id at the request boundary: the server's ratings
            // envelope carries no item id, yet this fetch knows which item it asked
            // for — the id makes the stacked-screen guard on the RatingsLoadedMsg
            // arm effective [review console__screens-001].
            static fn (MediaRatings $ratings): Msg => new RatingsLoadedMsg(
                new MediaRatings($id, $ratings->ratings, $ratings->aggregateScore),
            ),
            static fn (\Throwable $e): ?Msg => null, // ratings failure renders nothing
        ));
    }

    private function fetchSimilar(): \Closure
    {
        $id = $this->id;

        return Cmd::promise(fn () => $this->media->api()->similar($id)->then(
            static function (array $items) use ($id): Msg {
                return new SimilarLoadedMsg($id, $items);
            },
            static fn (\Throwable $e): Msg => new SimilarFailedMsg(
                $id,
                self::expiredSentenceOr($e, 'detail.similar_load_failed'),
            ),
        ));
    }

    private function fetchMissingEpisodes(): \Closure
    {
        $id = $this->id;

        return Cmd::promise(fn () => $this->media->api()->missingEpisodes($id)->then(
            static function (array $report) use ($id): Msg {
                return new MissingEpisodesLoadedMsg(
                    $id,
                    $report['missing_episodes'],
                    $report['total_expected'] ?? null,
                    $report['total_existing'] ?? null,
                );
            },
            static fn (\Throwable $e): Msg => new MissingEpisodesFailedMsg(
                $id,
                self::expiredSentenceOr($e, 'detail.missing_episodes_load_failed'),
            ),
        ));
    }

    // ---- data: the children grid (container mode) ----------------------

    private function fetchChildren(int $start, int $end): \Closure
    {
        $parentId = $this->id;
        $query = $this->childQuery ?? new MediaQuery(parentId: $parentId, limit: self::PAGE_LIMIT);

        return Cmd::promise(fn () => $this->media->ensureRange($query, $start, $end)->then(
            static fn (MediaRange $range): Msg => new ChildrenLoadedMsg($parentId, $range),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new ChildrenFailedMsg($parentId, Lang::t('detail.children_load_failed'))),
        ));
    }

    /** @return array{self, ?\Closure} */
    private function onChildren(string $parentId, MediaRange $range): array
    {
        if ($parentId !== $this->id || $this->childGrid === null) {
            return [$this, null]; // a result for a different stacked DetailScreen
        }

        $grid = $this->childLoaded ? $this->childGrid->withTotal($range->total) : $this->childGrid->withReset($range->total);
        $grid = $grid->withItems($this->childCards($range->items));

        $next = clone $this;
        $next->childGrid = $grid;
        $next->childLoaded = true;

        return [$next, $next->loadVisibleChildPosters($grid)];
    }

    private function onChildPoster(string $parentId, int $index, string $marker, ?int $imageId, ?string $digest = null): self
    {
        if ($parentId !== $this->id || $this->childGrid === null) {
            return $this;
        }
        $card = $this->childGrid->item($index);
        if ($card === null) {
            return $this;
        }

        $newCard = $this->acceptPoster($card, $marker, $imageId);

        $next = clone $this;
        $next->childGrid = $this->childGrid->withItem($index, $newCard);
        // The digest is whatever the producer stamped on the carrier — the same
        // release key the loader tracked at placement time, so the keep-set is
        // recorded without a second ImageLayer lookup [review console__screens-044].
        $next->childSweep = $this->childSweep->recordDigest($index, $digest);

        return $next;
    }

    /**
     * After the child grid's cursor/viewport moved: fetch the newly visible
     * window (if not already covered) and load posters for the cells on screen.
     *
     * @return array{self, ?\Closure}
     */
    private function afterChildGridChange(PosterGrid $grid): array
    {
        // Release child-grid image entries that left the visible window. The hero
        // is on screen for the whole container visit, so its digest (when set)
        // always joins the keep-set; child digests come from the sweep, populated
        // by onChildPoster as loads land.
        $childKeep = $this->childSweep->keepSet($grid);
        $digestsToKeep = $this->heroDigest !== null
            ? array_merge([$this->heroDigest], $childKeep)
            : $childKeep;
        $this->posters->releaseAllExcept($digestsToKeep);

        // Paged-grid eviction [phlix-console-client__screens::S-screens-003]:
        // the child grid's item map and its digest twin prune to the overscan
        // window before the sweep records the new dispatch; the hero digest
        // lives outside the sweep and stays kept.
        [$evicted, $grid] = $this->childSweep->evictOutsideWindow($grid);

        [$childSweep, $cmd] = $evicted->sweepVisible(
            $grid,
            fn (int $start, int $end): \Closure => $this->fetchChildren($start, $end),
            fn (): ?\Closure => $this->loadVisibleChildPosters($grid),
        );

        $next = clone $this;
        $next->childGrid = $grid;
        $next->childSweep = $childSweep;

        return [$next, $cmd];
    }

    /**
     * Batch poster loads for the loaded, poster-less child cells of the visible
     * window (widened by overscan) via the sugar-gallery seam. Transport policy
     * stays local in the fillability predicate ({@see PosterFetchPolicy}): a cell
     * whose poster URL does not resolve to an absolute http(s) target keeps its
     * skeleton and is never queued.
     */
    private function loadVisibleChildPosters(PosterGrid $grid): ?\Closure
    {
        $parentId = $this->id;

        return GridSweep::fillBatch(
            $grid,
            $this->isFillablePoster(...),
            function (int $index) use ($grid, $parentId): ?\Closure {
                $card = $grid->item($index);
                $url = $card !== null ? $this->fetchablePosterUrl($card) : null;
                if ($url === null) {
                    return null; // unreachable: the seam already applied the predicate
                }

                return Cmd::promise(fn () => $this->posters->load($url, GridSweep::CARD_WIDTH, GridSweep::POSTER_HEIGHT)->then(
                    function (\Phlix\Console\Media\PosterLoadResult $result) use ($parentId, $index): Msg {
                        // Stamp the digest at the producer, the hero path's shape:
                        // the load already resolved the release key, so the carrier
                        // rides with it and the screen never recomputes one
                        // [phlix-console-client__screens::S-screens-042].
                        return new ChildPosterLoadedMsg($parentId, $index, $result->marker, $result->imageId, $result->digest);
                    },
                    static fn (\Throwable $e): ?Msg => null, // a broken poster keeps its skeleton
                ));
            },
        );
    }

    /**
     * @param array<int, MediaItem> $items
     * @return array<int, \SugarCraft\Gallery\PosterCard>
     */
    private function childCards(array $items): array
    {
        $cards = [];
        foreach ($items as $index => $item) {
            $cards[$index] = PosterCardFactory::fromMediaItem($item);
        }

        return $cards;
    }

    // ---- rendering: container ------------------------------------------

    private function containerView(MediaItem $item, PosterGrid $grid): string
    {
        // The item name is already in the Chrome title bar, so the content header
        // is a single meta line (count · year · genres) — matching LibraryScreen's
        // one-line-plus-blank layout so the grid (incl. card titles) is not clipped.
        $parts = [$this->childLoaded ? $this->childKindLabel($grid->total()) : Lang::t('detail.loading_content')];
        if ($item->year !== null) {
            $parts[] = (string) $item->year;
        }
        if ($item->genres !== []) {
            $parts[] = implode(', ', $item->genres);
        }
        $header = Width::truncate(implode('   ·   ', $parts), max(1, $this->cols - 4));

        // Build the body lines: header, optional missing episodes row, blank, then grid.
        $lines = [$header];

        // "Missing Episodes" row — shown only when the report has loaded and is non-empty.
        // Same accessor the grid budget uses (containerGridRows), so the line the
        // body renders is always the line the viewport reserved [phlix-console-screens-022].
        $notice = $this->missingEpisodesNotice();
        if ($notice !== null) {
            $count = count($notice->missingEpisodes);
            // English counts get "1 episode" vs "N episodes"; the count is
            // interpolated so each locale can word this line naturally.
            $key = $count === 1 ? 'detail.missing_episodes_one' : 'detail.missing_episodes_many';
            $lines[] = Lang::t($key, ['count' => $count]);
        }

        $body = implode("\n", $lines) . "\n\n" . $grid->render(true);

        return Chrome::frame($this->headerTitle(), $body, Lang::t(self::CONTAINER_HINT_KEY), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    /** "3 seasons" for a series, "12 episodes" for a season, else "N items". */
    private function childKindLabel(int $count): string
    {
        $kind = match ($this->item?->type) {
            'series' => 'season',
            'season' => 'episode',
            default => 'item',
        };

        // The plural form comes from the catalog (not an appended 's') so each
        // locale inflects its own noun: de "2 Staffeln", ja "2 シーズン", it "3 stagioni".
        // Key names are spelled literally per catalog (COPY R-010) — the ternary
        // picks the form, no "detail.$kind" interpolation reaches Lang::t.
        return $count . ' ' . match ($kind) {
            'season' => Lang::t($count === 1 ? 'detail.season_one' : 'detail.season_many'),
            'episode' => Lang::t($count === 1 ? 'detail.episode_one' : 'detail.episode_many'),
            default => Lang::t($count === 1 ? 'detail.item_one' : 'detail.item_many'),
        };
    }

    // ---- rendering: leaf -----------------------------------------------

    /**
     * The leaf metadata column, memoized [S-screens-017 / finding
     * console-screens-019]: view() runs every frame, and every frame used to
     * recompose the whole header block, the cast avatars, the similar rail
     * and the synopsis window from scratch. The RowMemoized idiom keeps the
     * built column across re-frames — the rowBuildCount() seam pins that a
     * repeat view with no mutation Msg composes zero rows. The key carries
     * the data version (advanced at every write to the column's inputs: the
     * item, the ratings, the favorite/watched/like state and its pending
     * slots, the similar list and cursor, the synopsis scroll, the play
     * notice and the download status) plus the geometry and theme id the
     * builder reads directly — a resize or a re-theme recomposes, and nothing
     * else can serve stale pixels.
     */
    private function metadataColumn(MediaItem $item): string
    {
        $key = $this->rowsVersion . ':' . $this->columnWidth() . ':' . $this->bodyHeight() . ':' . $this->theme()->id;

        return $this->memoRowLine('metadata', $key, fn (): string => $this->composeMetadataColumn($item));
    }

    /** The column composition the memo caches — the law lives at {@see metadataColumn()}. */
    private function composeMetadataColumn(MediaItem $item): string
    {
        $width = $this->columnWidth();
        $header = $this->leafHeaderLines($item, $width);
        // The actions row carries one live state notice at a time: a refused
        // play/cast first, otherwise the in-flight download marker so the
        // silent waiting period after 'd' says so out loud [review console-screens-023].
        $actions = $this->playNotice
            ? Lang::t(self::PLAY_NOTICE_KEY)
            : ($this->downloadBusy ? $this->downloadStatusLine() : Lang::t('detail.actions_hint'));

        // Check if similar items should be rendered (non-empty).
        $hasSimilar = $this->similar !== null && $this->similar !== [];
        // CU-047: the section may spend only what the panel still has once the
        // header, the one-line synopsis floor and the section's own title/hint
        // and blanks are paid for (H + 1 + 1 + 1 + (S+2) + 1 + 1 <= BH).
        $maxSimilarItems = max(1, $this->bodyHeight() - count($header) - 7);
        $similarSection = $hasSimilar ? $this->renderSimilarSection($width, $maxSimilarItems) : [];
        $similarLines = count($similarSection);

        // The synopsis fills whatever room remains, scrollable with ↑/↓.
        // Account for similar section if present (blank above + similar lines + blank below).
        $reserved = count($header) + 3; // a blank above + a blank + the actions line below
        if ($hasSimilar) {
            $reserved += $similarLines + 2; // +2 for the blank lines above and below similar
        }
        $synopsisRows = max(1, $this->bodyHeight() - $reserved);
        $synopsis = $this->synopsisWindow($item, $width, $synopsisRows);

        $body = [...$header, '', ...$synopsis];
        if ($hasSimilar) {
            $body = [...$body, '', ...$similarSection];
        }
        $body = [...$body, '', $actions];

        return implode("\n", $body);
    }

    /**
     * The leaf panel's header block: title, meta line, genres, director, cast.
     * Shared by metadataColumn() and synopsisMaxScroll() so the rows the
     * scroll clamp reserves can never drift from what the body actually draws
     * [review console-screens-033].
     *
     * @return list<string>
     */
    private function leafHeaderLines(MediaItem $item, int $width): array
    {
        $accent = Style::new()->bold();

        $lines = [$accent->render(Width::truncate($item->name, $width))];
        $lines[] = $this->metaLine($item);

        if ($item->genres !== []) {
            $lines[] = Width::truncate(implode(', ', $item->genres), $width);
        }
        $lines = $this->appendCrewLines($lines, $item, $width);
        $lines = $this->appendCastLines($lines, $item, $width);

        return $lines;
    }

    /**
     * Render the "More Like This" section for leaf items.
     *
     * The item run is windowed around the ←/→ cursor (CU-047): an unwindows
     * section pushed the navigate hint off the panel bottom and the wrapping
     * cursor walked into clipped rows.
     *
     * @param int $maxItems item rows the section may show
     *
     * @return list<string>
     */
    private function renderSimilarSection(int $width, int $maxItems): array
    {
        if ($this->similar === null || $this->similar === []) {
            return [];
        }

        $accent = Style::new()->bold();
        $dim = Style::new()->faint();
        $selected = Style::new()->reverse();

        $lines = [];
        $lines[] = $accent->render(Lang::t('detail.more_like_this'));

        $offset = ListWindow::offset(count($this->similar), $this->similarSelectedIndex, $maxItems);

        foreach (array_slice($this->similar, $offset, $maxItems) as $relative => $item) {
            $isSelected = $offset + $relative === $this->similarSelectedIndex;
            $prefix = $isSelected ? '▶ ' : '  ';
            $yearStr = $item->year !== null ? (string) $item->year : '';
            $title = Width::truncate($item->name, max(1, $width - 20));
            $meta = $yearStr !== '' ? "  {$yearStr}" : '';

            if ($isSelected) {
                $lines[] = $selected->render($prefix . $title . $dim->render($meta));
            } else {
                $lines[] = $prefix . $title . $dim->render($meta);
            }
        }

        $lines[] = $dim->render(Lang::t('detail.similar_navigate_hint'));

        return $lines;
    }

    private function metaLine(MediaItem $item): string
    {
        $parts = [];
        if ($item->type === 'episode' && $item->seasonNumber !== null && $item->episodeNumber !== null) {
            $parts[] = sprintf('S%02dE%02d', $item->seasonNumber, $item->episodeNumber);
            if ($item->episodeTitle !== null && $item->episodeTitle !== '') {
                $parts[] = $item->episodeTitle;
            }
        } else {
            $parts[] = ucfirst($item->type);
        }
        if ($item->year !== null) {
            $parts[] = (string) $item->year;
        }
        if ($item->rating !== null && $item->rating !== '') {
            $parts[] = $item->rating;
        }
        $length = $this->lengthLabel($item);
        if ($length !== null) {
            $parts[] = $length;
        }

        // Append TMDB/IMDb rating badges if ratings have loaded.
        $ratings = $this->ratings;
        if ($ratings !== null) {
            foreach ($ratings->ratings as $rating) {
                if (in_array($rating->source, ['tmdb', 'imdb'], true) && $rating->type === 'average') {
                    $badge = new RatingBadge($rating->score);
                    $rendered = $badge->render($this->theme());
                    if ($rendered !== '') {
                        $parts[] = $rendered;
                    }
                }
            }
        }

        // Favorite marker: solid when favorited; while a favorite toggle is in
        // flight the glyph trails a marker whichever way the press flipped it
        // [review console__screens-024].
        if ($this->favoriteRevert !== null) {
            $parts[] = '♥…';
        } elseif ($this->isFavorited === true) {
            $parts[] = '♥';
        }

        // Watched marker, same pending treatment.
        if ($this->watchedRevert !== null) {
            $parts[] = '✓…';
        } elseif ($this->isWatched === true) {
            $parts[] = '✓';
        }

        // Like marker — pending shows the direction in flight (optimistic
        // value, falling back to the snapshot when the press cleared it).
        $likeLevel = $this->likeLevel ?? 0;
        if ($this->likeRevert !== null) {
            $pendingLevel = $likeLevel !== 0 ? $likeLevel : $this->likeRevert;
            $parts[] = $pendingLevel > 0 ? '👍…' : '👎…';
        } elseif ($likeLevel > 0) {
            $parts[] = '👍';
        } elseif ($likeLevel < 0) {
            $parts[] = '👎';
        }

        return Width::truncate(implode('  ·  ', $parts), $this->columnWidth());
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function appendCrewLines(array $lines, MediaItem $item, int $width): array
    {
        $crew = $item->crew;
        if ($crew === null || $crew === []) {
            return $lines;
        }
        // Show director first if present.
        foreach ($crew as $member) {
            if ($member->job !== null && strcasecmp($member->job, 'director') === 0) {
                $lines[] = Width::truncate(Lang::t('detail.directed_by') . $member->name, $width);
                return $lines;
            }
        }

        return $lines;
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function appendCastLines(array $lines, MediaItem $item, int $width): array
    {
        $cast = $item->cast;
        if ($cast === null || $cast === []) {
            return $lines;
        }
        $lines[] = '';
        $accent = Style::new()->bold();
        $dim = Style::new()->faint();
        $lines[] = $accent->render(Lang::t('detail.cast_label'));
        $maxShow = min(8, count($cast));
        for ($i = 0; $i < $maxShow; $i++) {
            $member = $cast[$i];
            $avatar = $this->avatarForCastMember($member);
            $role = $member->role !== null ? Lang::t('detail.cast_role', ['role' => $member->role]) : '';
            // [review console-screens-027] The chip is 2 + cells(initials) wide —
            // its pad spaces ride inside it — so a fixed $width - 3 budget
            // assumed a 2-cell chip and let the composed row land two cells
            // over the column (Layout pads to each column's max, and the
            // overflow wrapped the whole row). Bill the chip's ACTUAL cells and
            // cut with the conservative scorer, so CJK/emoji initials widen the
            // box but never the row.
            $nameBudget = max(1, $width - DisplayCells::string($avatar) - 1);
            $lines[] = $avatar . ' ' . DisplayCells::truncate($member->name . $role, $nameBudget);
        }
        if (count($cast) > $maxShow) {
            $remaining = count($cast) - $maxShow;
            $lines[] = $dim->render(Lang::t('detail.more_cast', ['count' => $remaining]));
        }

        return $lines;
    }

    /**
     * Render a minimal initials-based avatar for a cast member: the theme's
     * avatar ramp supplies the chip colour (slot = crc32 of the name, the
     * historical stable pick), so light terminals never get a saturated
     * dark-field palette (M-CONSOLE-48).
     */
    private function avatarForCastMember(CastMember $member): string
    {
        $initials = $this->initials($member->name);
        return $this->theme()->avatarStyle(crc32($member->name))->render(" {$initials} ");
    }

    /**
     * Extract a two-character initials abbreviation from a name.
     *
     * Grapheme-cluster cuts (DisplayCells::graphemes, the same splitter the
     * search field's backspace uses [review console__screens-052]) and
     * codepoint case folding (mb_strtoupper), never byte substr()/
     * strtoupper(): on UTF-8 names the byte pair split accented and non-Latin
     * characters into mojibake tails, and byte strtoupper corrupts them
     * outright (house idiom - see Truncate, FilterBar, SyncPlayModal). The
     * cut moved off mb_substr because codepoint slices still broke names
     * whose first visible letter is a cluster: 👨‍💻 lost the laptop to a
     * dangling ZWJ, e\u{0301} kept its accent without its letter.
     */
    private function initials(string $name): string
    {
        $trimmed = trim($name);
        $parts = preg_split('/\s+/', $trimmed);
        if ($parts === false || count($parts) === 1) {
            return $this->clampInitials(mb_strtoupper(implode('', array_slice(DisplayCells::graphemes($trimmed), 0, 2)), 'UTF-8'));
        }
        $first = DisplayCells::graphemes($parts[count($parts) - 1])[0] ?? '';
        $second = DisplayCells::graphemes($parts[0])[0] ?? '';

        return $this->clampInitials(mb_strtoupper($first . $second, 'UTF-8'));
    }

    /**
     * [review console-screens-027] Cap the chip's contents at
     * {@see self::INITIALS_MAX_CELLS} conservative cells. Two graphemes bill at
     * most four today (each cluster scores ≤ 2 under the vendor + reservation
     * scorer), so this is the chip's box law rather than a live cut — it keeps
     * a future splitter change from widening the avatar silently.
     */
    private function clampInitials(string $initials): string
    {
        return DisplayCells::truncate($initials, self::INITIALS_MAX_CELLS);
    }

    /** A human runtime — TMDB minutes if present, else the probed duration seconds. */
    private function lengthLabel(MediaItem $item): ?string
    {
        $minutes = $item->runtime ?? ($item->duration !== null ? intdiv($item->duration, 60) : null);
        if ($minutes === null || $minutes <= 0) {
            return null;
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return $h > 0 ? ($m > 0 ? "{$h}h {$m}m" : "{$h}h") : "{$m}m";
    }

    /**
     * Bottom bound for synopsisScroll: rendered content rows minus the
     * viewport rows, derived from the same header/similar blocks the leaf
     * body draws. Pinning the offset here means scrolling past the end can
     * never accumulate invisible drift [review console-screens-033].
     */
    private function synopsisMaxScroll(MediaItem $item): int
    {
        $overview = $item->overview;
        if ($overview === null || trim($overview) === '') {
            return 0;
        }

        $width = $this->columnWidth();
        try {
            $rendered = $this->renderSynopsis($overview, $width);
        } catch (\Throwable) {
            // synopsisWindow() falls back to a single truncated line.
            return 0;
        }
        $contentRows = count(explode("\n", rtrim($rendered, "\n")));

        $headerCount = count($this->leafHeaderLines($item, $width));
        $reserved = $headerCount + 3; // a blank above + a blank + the actions line below
        if ($this->similar !== null && $this->similar !== []) {
            $maxSimilarItems = max(1, $this->bodyHeight() - $headerCount - 7);
            $reserved += count($this->renderSimilarSection($width, $maxSimilarItems)) + 2;
        }
        $viewportRows = max(1, $this->bodyHeight() - $reserved);

        return max(0, $contentRows - $viewportRows);
    }

    /**
     * Render the overview as markdown→ANSI (sugar-markdown), word-wrapped to the
     * column, and return the scrolled window of $rows lines.
     *
     * @return list<string>
     */
    private function synopsisWindow(MediaItem $item, int $width, int $rows): array
    {
        $overview = $item->overview;
        if ($overview === null || trim($overview) === '') {
            return [Lang::t('detail.no_synopsis')];
        }

        try {
            $rendered = $this->renderSynopsis($overview, $width);
        } catch (\Throwable $e) {
            // Fallback to plain text on render failure.
            return [Width::truncate($overview, $width)];
        }
        $all = explode("\n", rtrim($rendered, "\n"));

        $max = max(0, count($all) - $rows);
        $offset = min($this->synopsisScroll, $max);

        return array_slice($all, $offset, $rows);
    }

    /**
     * Render the overview to ANSI once per (wrap width, overview) pair. view()
     * runs every frame, so re-parsing the markdown each time would dominate the
     * frame cost. The key includes the width because screens are cloned on
     * resize and the clone carries the cache from before the resize.
     */
    private function renderSynopsis(string $overview, int $width): string
    {
        $key = [$width, $overview];
        if ($this->synopsisCache === null || $this->synopsisCacheKey !== $key) {
            $this->synopsisCache = Renderer::ansi()->withWordWrap($width)->render($overview);
            $this->synopsisCacheKey = $key;
        }
        return $this->synopsisCache;
    }

    /** A dim placeholder block the exact size of the hero, shown until it loads. */
    private function heroPlaceholder(): string
    {
        $dim = Style::new()->faint();
        $row = $dim->render(str_repeat('░', self::HERO_WIDTH));

        return implode("\n", array_fill(0, self::HERO_HEIGHT, $row));
    }

    private function isNarrow(): bool
    {
        return $this->cols < self::NARROW_COLS;
    }

    private function columnWidth(): int
    {
        if ($this->isNarrow()) {
            return max(1, $this->cols - 4);
        }

        return max(20, $this->cols - 4 - self::HERO_WIDTH - self::COL_GAP);
    }

    private function bodyHeight(): int
    {
        // The metadata column is sized to the content panel so its actions line
        // stays visible even on short terminals; the fixed-height hero poster
        // beside it simply clips at the bottom when the panel can't fit it.
        return Chrome::bodyHeight($this->rows);
    }

    private function headerTitle(): string
    {
        return $this->item->name ?? $this->name;
    }

    // ---- immutable copies (clone-mutate) -------------------------------

    private function withHero(string $ansi, ?int $imageId = null, ?string $digest = null): self
    {
        // The inline/overlay branch .claude/rules/poster-placement-modes.md
        // demands, same shape as the PosterAccept trait and PhotoViewerScreen's
        // withImage [review console-msg-002]: on an overlay terminal the hero
        // embeds the live layer placement through a marker block sized to the
        // hero slot; inline modes — and an id whose placement was evicted
        // before delivery — paint the marker text as before. The digest
        // keep-set/release bookkeeping is unchanged either way.
        $embeds = $imageId !== null && !$this->posters->isInline()
            && isset($this->posters->imageLayer()[$imageId]);

        $next = clone $this;
        $next->heroAnsi = $embeds ? ImageOverlay::markerBlock($imageId, self::HERO_WIDTH, self::HERO_HEIGHT) : $ansi;
        $next->heroImageId = $embeds ? $imageId : null;
        $next->heroDigest = $digest;

        return $next;
    }


    /**
     * Retry a failed load [review m47]: drop the error frame (the loading
     * skeleton shows in its place) and re-dispatch the very fetch init()
     * runs. A transient server failure stops being a dead end.
     *
     * @return array{self, ?\Closure}
     */
    private function retryLoad(): array
    {
        $next = clone $this;
        $next->error = null;
        $next->loading = true;

        return [$next, $this->fetchItem()];
    }

    private function withRatings(MediaRatings $ratings): self
    {
        $next = clone $this;
        $next->ratings = $ratings;
        $next->rowsVersion++; // [S-screens-017] the meta line's badges ride the ratings

        return $next;
    }

    /**
     * Land the missing-episodes report: the notice row it may render has to be
     * paid for out of the grid's viewport budget, so a container that already
     * has its child grid re-derives the grid through the same resize law
     * [phlix-console-screens-022]. An empty report renders no notice and thus
     * reserves nothing; a leaf screen (no child grid) just stores the report.
     *
     * @return array{self, ?\Closure}
     */
    private function withMissingEpisodes(MissingEpisodesLoadedMsg $msg): array
    {
        $next = clone $this;
        $next->missingEpisodes = $msg;

        if ($next->childGrid === null || !$next->hasMissingEpisodesNotice()) {
            return [$next, null];
        }

        return $next->afterChildGridChange(
            $next->childGrid->withViewport(GridSweep::fitCols($next->cols), $next->containerGridRows())
        );
    }

    /** The report whose notice row renders above the child grid, if one renders. */
    private function missingEpisodesNotice(): ?MissingEpisodesLoadedMsg
    {
        $msg = $this->missingEpisodes;

        return ($msg !== null && !$msg->isEmpty()) ? $msg : null;
    }

    /** Whether the missing-episodes notice row renders above the child grid. */
    private function hasMissingEpisodesNotice(): bool
    {
        return $this->missingEpisodesNotice() !== null;
    }

    /**
     * Child-grid viewport rows: the shared grid budget minus every conditional
     * line the container body renders above it (the notice, once reported).
     */
    private function containerGridRows(): int
    {
        return GridSweep::fitRows($this->rows, $this->hasMissingEpisodesNotice() ? 1 : 0);
    }

    /**
     * @return array{self, ?\Closure}
     * @param list<MediaItem> $items
     */
    private function onSimilar(string $mediaId, array $items): array
    {
        // Ignore if this result is for a different DetailScreen (user navigated away).
        if ($mediaId !== $this->id) {
            return [$this, null];
        }

        $next = clone $this;
        $next->similar = $items;
        $next->similarSelectedIndex = 0;
        $next->rowsVersion++; // [S-screens-017] the rail section is part of the column

        return [$next, null];
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return $this->headerTitle();
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function isLoaded(): bool
    {
        return $this->loaded;
    }

    public function item(): ?MediaItem
    {
        return $this->item;
    }

    /**
     * The media id this frame is the detail of. App routes a terminal download
     * Msg by it [review console-screens-012], so the owning frame is
     * addressable without reaching into the private field. The word is the
     * family's, not a bare id [law .claude/rules/msg-property-names.md].
     */
    public function mediaId(): string
    {
        return $this->id;
    }


    public function hasHero(): bool
    {
        return $this->heroAnsi !== null;
    }

    /** [review console-msg-002] The hero's live overlay placement id; null in inline mode. */
    public function heroImageId(): ?int
    {
        return $this->heroImageId;
    }

    public function showsPlayNotice(): bool
    {
        return $this->playNotice;
    }

    /** Whether a download chain for this item is currently in flight. */
    public function isDownloadBusy(): bool
    {
        return $this->downloadBusy;
    }

    /**
     * [review console-screens-012] Re-show release, called by App when a pop
     * reveals this frame again. While it was covered its DownloadTickMsg went
     * to the covering screen, so the heartbeat stopped re-arming and the busy
     * marker plus the last sampled reading froze on a chain nobody can observe
     * any more. Drop both: 'd' is live on re-entry and the actions line is the
     * hint, not a stranded "Download in progress". The terminal pair is now
     * delivered by media id and clears this state itself, so this is the belt
     * for a chain whose terminal never landed at all; the generation goes to 0
     * so a late tick from the dead chain stays inert, exactly as the tick arm
     * requires.
     */
    public function releasedAfterCover(): self
    {
        if (!$this->downloadBusy) {
            return $this;
        }

        $this->downloadProgress->reset();

        $next = clone $this;
        $next->downloadBusy = false;
        $next->downloadBytes = 0;
        $next->downloadTotalBytes = null;
        $next->downloadEpoch = 0;
        $next->rowsVersion++; // [S-screens-017] the actions line returns to the hint

        return $next;
    }

    /**
     * Arm one render-loop heartbeat for the live download chain
     * [step S-console-once-16]. The tick re-arms from its own arm while the
     * chain is busy and simply stops once a terminal (or a supersede) drops
     * the marker — no loop references escape the screen.
     */
    private function downloadTickCmd(int $generation): \Closure
    {
        $mediaId = $this->id;

        return Cmd::tick(self::DOWNLOAD_TICK_SECONDS, static fn (): Msg => new DownloadTickMsg($mediaId, $generation));
    }

    /**
     * The busy hint with live bytes once a tick has sampled them
     * [step S-console-once-16]: a declared total renders a fraction, an
     * undeclared length falls back to the honest open-ended form.
     */
    private function downloadStatusLine(): string
    {
        if ($this->downloadBytes > 0) {
            if ($this->downloadTotalBytes !== null && $this->downloadTotalBytes > 0) {
                return Lang::t(self::DOWNLOAD_PROGRESS_KEY, [
                    'bytes' => Bytes::human($this->downloadBytes),
                    'total' => Bytes::human($this->downloadTotalBytes),
                    'percent' => (int) min(100, (int) floor($this->downloadBytes * 100 / $this->downloadTotalBytes)),
                ]);
            }

            return Lang::t(self::DOWNLOAD_PROGRESS_OPEN_KEY, ['bytes' => Bytes::human($this->downloadBytes)]);
        }

        return Lang::t(self::DOWNLOAD_BUSY_KEY);
    }

    /** @internal Test seam: the generation stamp of the live download chain. */
    public function downloadEpoch(): int
    {
        return $this->downloadEpoch;
    }

    /** @internal Test seam: the live byte counter the service writes into. */
    public function downloadProgress(): DownloadProgress
    {
        return $this->downloadProgress;
    }

    /**
     * Map a rejection from either leg of the 'd' download chain — the
     * signed-URL fetch or the file download — onto terminal Msgs this
     * screen's own DownloadCompleteMsg / DownloadFailedMsg arms consume to
     * release the downloadBusy marker [review console-screens-023 r1:
     * issues 1a/1b].
     *
     * AuthError is the special case. The naive mapping is a bare
     * SessionExpiredMsg — what the r1 commit's inner arm returned — but
     * App::dispatch() consumes SessionExpiredMsg globally (goLogin) before
     * the top-screen fallback ever offers it to this screen, so the marker
     * would strand in exactly the way issue 1b describes: any DetailScreen
     * instance still alive after the login round-trip would keep 'd'
     * dead-keyed. The return here is therefore an ordered pair — first a
     * DownloadFailedMsg (the screen's arm releases the marker and shows
     * the disclosure toast), then the SessionExpiredMsg that drives
     * navigation. Program::dispatch() intercepts SequenceMsg during
     * resolution and runs its cmds strictly one-after-another (contrast
     * BatchMsg's concurrent scheduling), so the release is guaranteed to
     * land before goLogin replaces the stack.
     *
     * Non-Auth failures carry a bare user-safe sentence in the reason
     * slot: the DownloadFailedMsg arm prepends "Download failed: " exactly
     * once [review M15: the old composition did it twice — arm AND
     * consumer each carried the clause].
     */
    private function downloadTerminalMsg(string $mediaId, \Throwable $e): Msg
    {
        if (self::isSessionExpired($e)) {
            // The choke point sessionExpired() inlines exactly the Lang::t()
            // translation SessionExpiredCopyTest scans every SessionExpiredMsg
            // construction for.
            return new SequenceMsg([
                Cmd::send(new DownloadFailedMsg($mediaId, self::expiredSentence())),
                Cmd::send(self::sessionExpired()),
            ]);
        }

        $reason = $e instanceof DownloadException
            ? $e->getMessage()
            : ExceptionSentences::sentence($e, 'detail-download');

        return new DownloadFailedMsg($mediaId, $reason);
    }

    /** Whether this detail rendered as a container (series/season) grid. */
    public function isContainer(): bool
    {
        return $this->childGrid !== null;
    }

    public function childGrid(): ?PosterGrid
    {
        return $this->childGrid;
    }

    /**
     * [phlix-console-client__screens::S-screens-041] The detail's art, released:
     * the hero sits outside the child sweep (its digest is a lone field, not a
     * sweep entry), so this screen overrides the concern's default body — the
     * targeted releases the Esc arm used to hand-roll, now driven by the one
     * teardown the App's pop/quit/replace walk shares. Both maps clear with
     * their placements: a surviving digest would pin dead art into the next
     * keep-set [phlix-console-screens-026 law, applied to the exit path].
     */
    protected function releaseGridArt(): void
    {
        if ($this->heroDigest !== null) {
            $this->posters->release($this->heroDigest);
            $this->heroDigest = null;
        }
        foreach ($this->childSweep->allDigests() as $digest) {
            $this->posters->release($digest);
        }

        $this->childSweep = $this->childSweep->withoutAllDigests();
    }
}
