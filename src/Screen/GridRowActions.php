<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\PlayRequestedMsg;
use Phlix\Console\Msg\ShowToastMsg;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Msg;

/**
 * The `p` / `w` pair over a highlighted poster-grid ROW [review
 * console-once-025]. Both runes already belonged to the DETAIL LEAF — the
 * screen you reach only after `↵` opens the card — so playing one episode or
 * marking it watched cost a rail detour: open, act, back. A screen `use`s this
 * trait to hand those two keys to whatever sits under its grid cursor instead.
 *
 * The row's own card is a LIST shape, and `MediaItem::$streamUrl` is a
 * detail-endpoint field the list shape never carries, so neither action can
 * ride the card. Both resolve the row through {@see MediaStore::item()} — the
 * same TTL-cached detail seam the leaf loads through — and act on the resolved
 * item. Pressing `↵` on the same row afterwards is then served from that cache.
 *
 * `p` sends the resolved item to {@see PlayRequestedMsg} exactly as the leaf's
 * arm does, and answers a row with no playable source (a season, a series)
 * with the player's own no-source sentence rather than silence — the same
 * no-dead-key law [review console-screens-030] the leaf's `p` and `C` arms
 * follow. `w` reads the resolved item's watched flag, POSTs the opposite, and
 * patches the caches the grid refetches from, so the next read of this
 * library's pages is already right.
 *
 * Requires the using class to define:
 *     private function patchRowWatched(string $mediaId, bool $watched): void
 * (which stores the flipped flag lands on — the detail screen keeps the
 * favorites rail in step too, a library grid has no rail to keep).
 *
 * Composes {@see TranslatesAuthErrors} itself (trait-of-trait, legal since
 * PHP 5.4 and tolerated when the host composes it directly too): a 401
 * mid-action answers with the session-expired sentence instead of toasting
 * a generic failure over a dead session, which is the law every other
 * action arm in the client follows [step S-screens-021].
 */
trait GridRowActions
{
    use TranslatesAuthErrors;

    /**
     * `p` on a highlighted row: resolve it and direct-play it.
     *
     * The command is returned, never a notice: whether the row is playable is
     * only knowable once the detail shape lands.
     */
    private function playCursorRowCmd(string $mediaId): \Closure
    {
        return Cmd::promise(fn () => $this->media->item($mediaId)->then(
            static function (MediaItem $row): Msg {
                if ($row->streamUrl === null) {
                    return ShowToastMsg::warning(Lang::t('player.no_playable_source'));
                }

                return new PlayRequestedMsg($row);
            },
            static fn (\Throwable $e): Msg => ShowToastMsg::error(
                self::expiredSentenceOr($e, 'grid_row.load_failed'),
            ),
        ));
    }

    /**
     * `w` on a highlighted row: resolve it and flip its watched state.
     *
     * The optimistic half the leaf keeps for itself is impossible here — the
     * card carries no watched marker to flip — so the toast names the state
     * the server agreed to instead.
     */
    private function toggleCursorRowWatchedCmd(string $mediaId): \Closure
    {
        return Cmd::promise(fn () => $this->media->item($mediaId)->then(
            /** @return \React\Promise\PromiseInterface<Msg> */
            function (MediaItem $row) use ($mediaId): \React\Promise\PromiseInterface {
                $toWatched = !$row->watched;
                $api = $this->media->api();

                return ($toWatched ? $api->markWatched($mediaId) : $api->markUnwatched($mediaId))->then(
                    function (bool $_) use ($mediaId, $toWatched): Msg {
                        $this->patchRowWatched($mediaId, $toWatched);

                        $key = $toWatched ? 'grid_row.marked_watched' : 'grid_row.marked_unwatched';

                        return ShowToastMsg::success(Lang::t($key));
                    },
                    static fn (\Throwable $e): Msg => ShowToastMsg::error(
                        self::expiredSentenceOr($e, 'grid_row.watch_failed'),
                    ),
                );
            },
            static fn (\Throwable $e): Msg => ShowToastMsg::error(
                self::expiredSentenceOr($e, 'grid_row.load_failed'),
            ),
        ));
    }
}
