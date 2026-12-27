<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen\Detail;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\DetailFailedMsg;
use Phlix\Console\Msg\DetailLoadedMsg;
use Phlix\Console\Msg\DetailPosterLoadedMsg;
use Phlix\Console\Msg\DownloadCompleteMsg;
use Phlix\Console\Msg\DownloadFailedMsg;
use Phlix\Console\Msg\DownloadTickMsg;
use Phlix\Console\Msg\FavoriteToggleDoneMsg;
use Phlix\Console\Msg\FavoriteToggleFailedMsg;
use Phlix\Console\Msg\LikeToggleDoneMsg;
use Phlix\Console\Msg\LikeToggleFailedMsg;
use Phlix\Console\Msg\MissingEpisodesFailedMsg;
use Phlix\Console\Msg\MissingEpisodesLoadedMsg;
use Phlix\Console\Msg\PlaylistChoicesLoadedMsg;
use Phlix\Console\Msg\RatingSetFailedMsg;
use Phlix\Console\Msg\RatingSetMsg;
use Phlix\Console\Msg\RatingsLoadedMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\SimilarFailedMsg;
use Phlix\Console\Msg\SimilarLoadedMsg;
use Phlix\Console\Msg\WatchedToggleDoneMsg;
use Phlix\Console\Msg\WatchedToggleFailedMsg;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Msg;

/**
 * The async round-trip families of {@see \Phlix\Console\Screen\DetailScreen}
 * [owner ruling 74, step S-screens-022 fix r1]: the item-detail arm, the
 * reaction-echo arm and the download progress/terminal arm.
 *
 * These three dispatchers are the seat's last unextracted law. What they own
 * is not composition but the *supersession* rules the review history
 * discovered one finding at a time: the App routes every resolved message to
 * the TOP screen on the stack, so each arm must first decide whether the
 * result belongs to THIS frame at all [review console__screens-001]; the
 * server echo outranks an optimistic flip and clears only its own kind's
 * revert slot, never a slot a stacked toggle owns [review
 * console__screens-024]; a tick from a dead generation is dropped and not
 * re-armed [step S-console-once-16]; a watched flip patches the caches
 * instead of nuking every stored page [review console__screens-063]. That
 * law was being paid for in a 2,212-line file, which is the "loose god-class
 * state" the -024 finding names.
 *
 * The bodies moved here VERBATIM from the screen — the reason a concern trait
 * is the right seam and a value object is not: these arms write three
 * different leaf slots, the memo version and two caches in one breath, and
 * they hand results back to the frame's own composition (`onLoaded`,
 * `withHero`, `withMissingEpisodes`). The three value objects the same step
 * extracted ({@see DetailMetadata}, {@see DetailPickers},
 * {@see DownloadState}) stay the state's owners; this trait is the dispatch
 * that decides which of them moves.
 *
 * Requires the using class to define, exactly as the screen does today:
 *     private readonly string $id;                  the frame's media id
 *     private readonly MediaStore $media;           the watched-flag patch target
 *     private readonly FavoritesStore $favorites;   the invalidate/patch target
 *     private DetailMetadata $metadata;             the leaf reaction/ratings/rail slot
 *     private DetailPickers $pickers;               the overlay-list slot
 *     private DownloadState $downloads;             the download chain's state
 *     private int $rowsVersion;                     the [S-screens-017] memo stamp
 *     private function onLoaded(MediaItem $item): array
 *     private function withHero(string $ansi, ?int $imageId, ?string $digest): self
 *     private function withError(?string $error): self
 *     private function withMetadata(DetailMetadata $metadata): self
 *     private function withPickers(DetailPickers $pickers): self
 *     private function withDownloads(DownloadState $downloads): self
 *     private function onSimilar(string $mediaId, array $items): array
 *     private function withMissingEpisodes(MissingEpisodesLoadedMsg $msg): array
 *
 * The three arms stay disjoint by message class, so composing them back into
 * the screen's update() chain cannot reorder a decision: the family split is
 * the [step S-screens-05] law this trait preserves, one file down.
 */
trait DetailItemMessages
{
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

            return [$this->withPickers($this->pickers->openPlaylistPicker($msg->playlists)), null];
        }
        if ($msg instanceof RatingsLoadedMsg) {
            // Drop ratings for a different stacked DetailScreen; fetchRatings stamps
            // the requested id onto the DTO so this comparison has teeth [review console__screens-001].
            if ($msg->ratings->itemId !== $this->id) {
                return [$this, null];
            }

            $next = $this->withMetadata($this->metadata->withRatings($msg->ratings));
            $next->rowsVersion++; // [S-screens-017] the meta line's badges ride the ratings

            return [$next, null];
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
            $next = $this->withMetadata($this->metadata->withFavorite($msg->isFavorite, null));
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
            $next = $this;
            if ($this->metadata->favoriteRevert() !== null) {
                $next = $this->withMetadata($this->metadata->withFavorite($this->metadata->favoriteRevert(), null));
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
            $next = $this->withMetadata($this->metadata->withWatched($msg->isWatched, null));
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
            $next = $this;
            if ($this->metadata->watchedRevert() !== null) {
                $next = $this->withMetadata($this->metadata->withWatched($this->metadata->watchedRevert(), null));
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
            $next = $this->withMetadata($this->metadata->withLike($msg->likeLevel, null));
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
            $next = $this;
            if ($this->metadata->likeRevert() !== null) {
                $next = $this->withMetadata($this->metadata->withLike($this->metadata->likeRevert(), null));
                $next->rowsVersion++; // [S-screens-017] metadata-memo invalidation
            }

            return [$next, Cmd::send(ShowToastMsg::error($msg->reason))];
        }
        if ($msg instanceof RatingSetMsg) {
            // Optimistic update already applied; clear the revert snapshot.
            if ($this->metadata->previousRatings() !== null) {
                return [$this->withMetadata($this->metadata->withPreviousRatings(null)), null];
            }

            return [$this, null];
        }
        if ($msg instanceof RatingSetFailedMsg) {
            // A sibling screen's rating failure must not revert THIS screen's snapshot [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            // Revert the optimistic update and show a toast.
            $next = $this;
            if ($this->metadata->previousRatings() !== null) {
                $next = $this->withMetadata(
                    $this->metadata->withRatings($this->metadata->previousRatings())->withPreviousRatings(null)
                );
                $next->rowsVersion++; // [S-screens-017] the reverted badge recomposes
            }

            return [$next, Cmd::send(ShowToastMsg::error(Lang::t('detail.rating_save_failed') . $msg->reason))];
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
            if (!$this->downloads->acceptsTick($msg->mediaId, $msg->generation)) {
                return [$this, null];
            }

            $next = $this->withDownloads($this->downloads->sampled());
            $next->rowsVersion++; // [S-screens-017] the sampled bytes ride the actions line

            return [$next, $this->downloads->tickCmd()];
        }
        if ($msg instanceof DownloadCompleteMsg) {
            // Ignore a download result for a different stacked DetailScreen [review console__screens-001].
            if ($msg->mediaId !== $this->id) {
                return [$this, null];
            }

            // The terminal result releases the busy marker so 'd' works
            // again [review console-screens-023], and the chain ends with
            // the marker: the seam resets the live counter and the last
            // sampled reading so no late tick or re-render can show stale
            // bytes, and returns the generation to its start so a late tick
            // from the dead chain stays inert [step S-console-once-16].
            $next = $this->withDownloads($this->downloads->released());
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
            // locked out by the dead chain [review console-screens-023]. The
            // seam clears the counter, the sampled reading and the generation
            // with it [step S-console-once-16].
            $next = $this->withDownloads($this->downloads->released());
            $next->rowsVersion++; // [S-screens-017] the actions line returns to the hint

            return [$next, Cmd::send(ShowToastMsg::error(Lang::t('detail.download_failed', ['reason' => $msg->reason])))];
        }
        return null;
    }
}
