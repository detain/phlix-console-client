<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen\Detail;

use Phlix\Console\Api\Dto\ShuffleResult;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\ShufflePlayDoneMsg;
use Phlix\Console\Msg\ShufflePlayFailedMsg;
use Phlix\Console\Msg\ShufflePlayMode;
use Phlix\Console\Screen\TranslatesAuthErrors;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Gallery\PosterGrid;

/**
 * The container-mode key dispatch of {@see \Phlix\Console\Screen\DetailScreen}
 * [owner ruling 74, step S-screens-022 fix r1].
 *
 * A series/season frame is a grid, so its keystrokes are the grid's cursor
 * moves plus four row affordances. The law this seam owns is which of those
 * acts on the CURSOR rather than the item: `↵` opens the focused child's
 * detail (so series → season → episode is nested DetailScreens on the stack),
 * and `p` / `w` act on the child under the cursor [review console-once-025] —
 * both runes belonged to the leaf alone, so playing one episode or marking it
 * watched used to cost Enter, the key, then Back: the rail detour the finding
 * names. `s` shuffle-plays the container's children.
 *
 * The eight cursor shapes (←/→/↑/↓, PageUp/PageDown, Home/End) resolve through
 * the grid's own navigation, and a move that did not move the cursor changes
 * nothing — the `=== $grid` identity test is what keeps a no-op keystroke from
 * re-sweeping the poster keep-set. A real move hands the new grid to the
 * frame's `afterChildGridChange()`, which owns the release/paging protocol.
 *
 * The body moved here VERBATIM. The row actions themselves are already
 * single-sourced in the screen-layer concern the frame composes
 * ({@see \Phlix\Console\Screen\GridRowActions}), and the grid/sweep
 * bookkeeping in {@see \Phlix\Console\Screen\GridSweep}; this seam is only the
 * dispatch between them.
 *
 * Requires the using class to define:
 *     private readonly string $id;                    the frame's media id
 *     private readonly MediaStore $media;             the shuffle API seam
 *     private ?MediaItem $item;                       the loaded container
 *     private function playCursorRowCmd(string $mediaId): \Closure
 *     private function toggleCursorRowWatchedCmd(string $mediaId): \Closure
 *     private function afterChildGridChange(PosterGrid $grid): array
 */
trait DetailContainerKeys
{
    use TranslatesAuthErrors;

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
}
