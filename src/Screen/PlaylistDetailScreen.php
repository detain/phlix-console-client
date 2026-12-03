<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\PlaylistDetailFailedMsg;
use Phlix\Console\Msg\PlaylistDetailLoadedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Api\ApiClient;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Width;

/**
 * The membership screen for one playlist or collection.
 *
 * Fetches its titles from GET /api/v1/collections/{id} via
 * {@see ApiClient::getPlaylist()} and lists them. `⏎` opens a title's media
 * detail; `r` removes the selected title from the list with a real
 * DELETE /api/v1/collections/{id}/items/{media_id} and re-reads the members,
 * so the post-removal view is the server's truth [S-console-once-14].
 */
final class PlaylistDetailScreen implements Model, Teardownable, Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use SelectsNext;
    use SelectsPrevious;
    use WindowedList;

    private const HINT = 'q  back      ↑↓  navigate      ⏎  open      r  remove';
    /** Failed-load hint: names only keys the error state arms [CON-44]. */
    private const ERROR_HINT = 'r  retry      q/Esc  back';
    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const LOAD_FAILED = 'Could not load the playlist.';
    private const EMPTY = 'This playlist is empty.';

    /** @var list<MediaItem> */
    private array $items = [];
    private int $selectedIndex = 0;
    private bool $loading = true;
    private ?string $error = null;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly ApiClient $api,
        private readonly string $playlistId,
        private readonly string $playlistName,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return Cmd::promise($this->membersPromise());
    }

    private function membersPromise(): \Closure
    {
        return fn (): \React\Promise\PromiseInterface => $this->api->getPlaylist($this->playlistId)->then(
            static function (array $items): PlaylistDetailLoadedMsg {
                return new PlaylistDetailLoadedMsg($items);
            },
            static function (\Throwable $e): PlaylistDetailFailedMsg|SessionExpiredMsg {
                return $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    : new PlaylistDetailFailedMsg(self::LOAD_FAILED);
            },
        );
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
        if ($msg instanceof PlaylistDetailLoadedMsg) {
            $next = clone $this;
            $next->items = $msg->items;
            $next->loading = false;
            $next->error = null;

            return [$next, null];
        }
        if ($msg instanceof PlaylistDetailFailedMsg) {
            return [$this->withError($msg->message), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(
            $this->playlistName !== '' ? $this->playlistName : 'Playlist',
            $this->body(),
            $this->error !== null ? self::ERROR_HINT : self::HINT,
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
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

        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            return $this->selectPrev();
        }

        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            return $this->selectNext();
        }

        if ($msg->type === KeyType::Enter) {
            return $this->openSelected();
        }

        // Failed load: 'r' is the retry the error hint publishes [CON-44].
        if ($this->error !== null && $msg->type === KeyType::Char && $msg->rune === 'r') {
            $next = clone $this;
            $next->error = null;
            $next->loading = true;

            return [$next, $this->init()];
        }

        // 'r' on a loaded list removes the selected title with a real
        // membership call, then re-reads the members [S-console-once-14].
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return $this->removeSelected();
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function removeSelected(): array
    {
        if (!isset($this->items[$this->selectedIndex])) {
            return [$this, null];
        }

        $mediaId = $this->items[$this->selectedIndex]->id;
        $next = clone $this;
        $next->loading = true;
        $reload = $this->membersPromise();

        // The continuation stays a legal command message, never a raw
        // promise (S-admin-01 dispatch class under strict_types).
        return [
            $next,
            Cmd::promise(function () use ($mediaId, $reload): \React\Promise\PromiseInterface {
                return $this->api->removePlaylistItem($this->playlistId, $mediaId)->then(
                    function () use ($reload): \React\Promise\PromiseInterface {
                        return $reload();
                    },
                    static function (\Throwable $e): PlaylistDetailFailedMsg|SessionExpiredMsg {
                        return $e instanceof AuthError
                            ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                            : new PlaylistDetailFailedMsg(ExceptionSentences::composed('Remove failed', $e, 'playlist'));
                    },
                );
            }),
        ];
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
            // Same affordance as the grid screens [review console__uxdesign,
            // M-CONSOLE-76]: a live shimmer skeleton, not a static line.
            return "\n\n  Loading playlist…\n\n" . Skeleton::bars($this->cols - 4, max(1, Chrome::bodyHeight($this->rows) - 4), $this->shimmerPhase(), $this->theme());
        }
        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme());
        }
        if ($this->items === []) {
            return "\n\n  " . self::EMPTY;
        }

        [$visible, $offset] = $this->listWindow($this->items);

        $lines = [];
        foreach ($visible as $relative => $item) {
            $prefix = $offset + $relative === $this->selectedIndex ? '▶ ' : '  ';
            $lines[] = $prefix . $this->renderItem($item);
        }

        return "\n\n" . implode("\n", $lines);
    }

    private function renderItem(MediaItem $item): string
    {
        $name = Width::truncate($item->name ?: 'Unnamed', $this->cols - 4);

        return "{$name}";
    }

    public function withSelectedIndex(int $index): self
    {
        $next = clone $this;
        $next->selectedIndex = $index;

        return $next;
    }

    public function withError(?string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->loading = false;

        return $next;
    }

    /** @param list<string> $trail */
    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    public function teardown(): void
    {
        // Nothing to tear down - no external resources held.
    }

    public function crumbLabel(): string
    {
        return 'Playlist';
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

    public function isLoading(): bool
    {
        return $this->loading;
    }

    public function error(): ?string
    {
        return $this->error;
    }
}
