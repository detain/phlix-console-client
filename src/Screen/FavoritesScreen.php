<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\FavoriteRemoveDoneMsg;
use Phlix\Console\Msg\FavoriteRemoveFailedMsg;
use Phlix\Console\Msg\FavoritesFailedMsg;
use Phlix\Console\Msg\FavoritesLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\CursorList;
use Phlix\Console\Ui\Skeleton;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Width;

/**
 * Displays the user's favorited media items.
 *
 * Fetches from GET /api/v1/users/me/favorites via {@see FavoritesStore}
 * and displays items in a scrollable list with a favorite marker (♥).
 */
final class FavoritesScreen implements Model, Teardownable, Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use LoadState;
    use RetriesFailedLoad;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use SelectsNext;
    use SelectsPrevious;
    use WindowedList;
    use TranslatesAuthErrors;


    /** @var list<MediaItem> */
    private array $items = [];
    private int $selectedIndex = 0;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly FavoritesStore $favorites,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->favorites->page()->then(
            static function (\Phlix\Console\Api\Dto\MediaPage $page): FavoritesLoadedMsg {
                return new FavoritesLoadedMsg($page->items);
            },
            static fn (\Throwable $e): Msg => self::expiredOr($e, new FavoritesFailedMsg(Lang::t('errors.load_failed_favorites'))),
        ));
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return [$this->resizedTo($msg->cols, $msg->rows), null];
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof FavoritesLoadedMsg) {
            $next = clone $this;
            $next->items = $msg->items;
            $next->loading = false;
            $next->error = null;

            return [$next, null];
        }
        if ($msg instanceof FavoritesFailedMsg) {
            return [$this->withError($msg->reason), null];
        }
        if ($msg instanceof FavoriteRemoveDoneMsg) {
            return [$this->withRemoved($msg), null];
        }
        if ($msg instanceof FavoriteRemoveFailedMsg) {
            // Non-fatal: show the error and keep the current list [CON-44 shape].
            return [$this->withError($msg->reason), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(
            Lang::t('palette.favorites'),
            $this->body(),
            $this->error !== null ? Lang::t('favorites.error_hint') : Lang::t('favorites.hint'),
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
    }

    public function teardown(): void
    {
        // Nothing to tear down - no external resources held.
    }

    public function crumbLabel(): string
    {
        return Lang::t('palette.favorites');
    }

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        // 'r' retries a failed load [CON-44]: the error hint publishes it, so the
        // arm must exist. Inert otherwise.
        if ($this->error !== null && $msg->type === KeyType::Char && ($msg->rune === 'r' || $msg->rune === 'R')) {
            return $this->retryLoad();
        }

        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            return $this->selectPrev();
        }

        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            return $this->selectNext();
        }

        if ($msg->type === KeyType::Enter) {
            return $this->openSelected();
        }

        // [S-console-once-21] `f` unfavorites the row under the cursor — the
        // same toggle DetailScreen offers, now reachable from the list.
        if ($msg->type === KeyType::Char && ($msg->rune === 'f' || $msg->rune === 'F')) {
            return $this->unfavSelected();
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function unfavSelected(): array
    {
        if (!isset($this->items[$this->selectedIndex])) {
            return [$this, null];
        }

        $id = $this->items[$this->selectedIndex]->id;

        return [$this, Cmd::promise(
            fn (): \React\Promise\PromiseInterface => $this->favorites->api()->removeFavorite($id)->then(
                fn (bool $_): FavoriteRemoveDoneMsg => new FavoriteRemoveDoneMsg($id),
                static fn (\Throwable $e): Msg => self::expiredOr($e, new FavoriteRemoveFailedMsg(Lang::t('favorites.remove_failed'))),
            ),
        )];
    }

    /**
     * Optimistic removal of one favorite: filter it out, clamp the selection,
     * and invalidate the shared store so every other surface re-reads [CON-44].
     */
    private function withRemoved(FavoriteRemoveDoneMsg $msg): self
    {
        $filtered = [];
        foreach ($this->items as $item) {
            if ($item->id !== $msg->mediaId) {
                $filtered[] = $item;
            }
        }

        $this->favorites->invalidate();

        $next = clone $this;
        $next->items = $filtered;

        $count = count($filtered);
        if ($count === 0) {
            $next->selectedIndex = 0;

            return $next;
        }

        if ($next->selectedIndex >= $count) {
            $next->selectedIndex = $count - 1;
        }

        return $next;
    }

    /** @return array{self, ?\Closure} */
    private function openSelected(): array
    {
        if (!isset($this->items[$this->selectedIndex])) {
            return [$this, null];
        }

        $item = $this->items[$this->selectedIndex];

        return [$this, Cmd::send(new OpenDetailMsg($item->id, $item->name))];
    }

    private function body(): string
    {
        if ($this->loading) {
            return "\n\n  " . Lang::t('favorites.loading') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows), $this->shimmerPhase(), $this->theme());
        }
        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme());
        }
        if ($this->items === []) {
            return "\n\n  " . Lang::t('favorites.empty');
        }

        $lines = $this->listWindow($this->items, $this->renderItem(...));

        return "\n\n" . implode("\n", $lines);
    }

    private function renderItem(MediaItem $item): string
    {
        // The row composes '  ♥  Type  Year' after the name, so the name gets
        // the seam's label budget minus the 24-cell tail this screen reserves
        // for it [S-screens-032]: the same cols-4-interior-minus-cursor law the
        // other lists bill, with the layout floor replacing this screen's bare
        // subtraction, which went negative (and blanked every name) on a narrow
        // terminal. The cut stays on the vendor Width [S-screens-058].
        $name = Width::truncate($item->name, CursorList::labelBudget($this->cols, 24));
        $year = $item->year !== null ? (string) $item->year : '';
        $type = ucfirst($item->type);

        return "{$name}  ♥  {$type}" . ($year !== '' ? "  {$year}" : '');
    }

    public function withSelectedIndex(int $index): self
    {
        $next = clone $this;
        $next->selectedIndex = $index;

        return $next;
    }

    /** @param list<string> $trail */
    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    /** @return list<MediaItem> */
    public function items(): array
    {
        return $this->items;
    }

    public function selectedIndex(): int
    {
        return $this->selectedIndex;
    }
}
