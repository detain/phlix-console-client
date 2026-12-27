<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen\Detail;

use Phlix\Console\Api\Dto\ShuffleResult;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\Msg\CastRequestedMsg;
use Phlix\Console\Msg\DownloadCompleteMsg;
use Phlix\Console\Msg\PlayRequestedMsg;
use Phlix\Console\Msg\ShufflePlayDoneMsg;
use Phlix\Console\Msg\ShufflePlayFailedMsg;
use Phlix\Console\Msg\ShufflePlayMode;
use Phlix\Console\Screen\TranslatesAuthErrors;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * The leaf key bindings of {@see \Phlix\Console\Screen\DetailScreen} [owner
 * ruling 74, step S-screens-022 fix r1]: the play/shuffle/cast family, the
 * reaction family (`r`/`a`/`f`/`w`/`l`/`j`) and the signed-download launch.
 *
 * Three laws live in this dispatch and nowhere else in the client:
 *
 *  - a key pressed before the item lands is INERT, never a null-item action —
 *    the `r` arm additionally answers a FAILED load with the retry the error
 *    frame's hint promises [review m47], because advertising a dead key is the
 *    defect that finding named;
 *  - a no-source item answers `p` and `C` with the SAME notice [review
 *    console-screens-030]: the hint bar advertises both, so a bare return made
 *    the press a silent dead end;
 *  - the `d` chain is one-at-a-time [review console-screens-023] and BOTH of
 *    its legs carry rejection handlers [review console-screens-023 r1: issue
 *    1a] — a downloadMedia() rejection that escaped Cmd::promise stranded the
 *    busy marker and dead-keyed 'd' until restart, so both arms funnel through
 *    the frame's downloadTerminalMsg().
 *
 * The bodies moved here VERBATIM; the state they mutate stays with the value
 * objects that own it ({@see DetailMetadata} for the optimistic flips,
 * {@see DownloadState} for the chain), and the actions that are frame
 * composition (open a picker, retry a load, fire a toggle) remain the
 * screen's own methods, called through the trait-composition contract below.
 *
 * Requires the using class to define:
 *     private readonly string $id;                    the frame's media id
 *     private readonly MediaStore $media;             the shuffle/download API seam
 *     private readonly DownloadService $downloadService  the 'd' transfer
 *     private ?MediaItem $item;                       the loaded leaf
 *     private ?string $error;                         the failed-load line
 *     private DetailMetadata $metadata;               the leaf reaction slot
 *     private DownloadState $downloads;               the download chain's state
 *     private int $rowsVersion;                       the [S-screens-017] memo stamp
 *     private function withMetadata(DetailMetadata $metadata): self
 *     private function withDownloads(DownloadState $downloads): self
 *     private function retryLoad(): array
 *     private function openRatingPicker(): array
 *     private function openPlaylistPicker(): array
 *     private function toggleFavorite(): array
 *     private function toggleWatched(): array
 *     private function toggleLike(int $target): array
 *     private function downloadTerminalMsg(string $mediaId, \Throwable $e): Msg
 */
trait DetailLeafKeys
{
    use TranslatesAuthErrors;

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
            $next = $this->withMetadata($this->metadata->withPlayNotice(true));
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
            $next = $this->withMetadata($this->metadata->withPlayNotice(true));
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
            if ($this->downloads->busy()) {
                return [$this, null];
            }

            $mediaId = $this->id;
            $downloadService = $this->downloadService;
            $downloads = $this->downloads->launch();

            $next = $this->withDownloads($downloads);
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
                                $this->downloads->progress()->report($bytes, $total);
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
                $downloads->tickCmd(),
            )];
        }
        return null;
    }
}
