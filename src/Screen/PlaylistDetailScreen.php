<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\PlaylistAddChoicesLoadedMsg;
use Phlix\Console\Msg\PlaylistDetailFailedMsg;
use Phlix\Console\Msg\PlaylistDetailLoadedMsg;
use Phlix\Console\Msg\PlaylistItemAddedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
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
 * `a` adds a title: the candidates come from GET /api/v1/media scoped to the
 * playlist's own library (read back off the list row), `Enter` fires the real
 * POST /api/v1/collections/{id}/items/{media_id}, and the members re-read
 * again — the add half of the pair ships under the same server-truth law
 * [S-console-once-14c].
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

    private const HINT = 'q/Esc  back      ↑↓  navigate      ⏎  open      a  add      r  remove';
    /** Failed-load hint: names only keys the error state arms [CON-44]. */
    private const ERROR_HINT = 'r  retry      q/Esc  back';
    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    /** Composed context for a failed add — same shape as the remove sentence [CON-44]. */
    private const ADD_FAILED_CONTEXT = 'Add failed';
    private const ADD_LOAD_FAILED_KEY = 'playlist.add_load_failed';
    private const LOAD_FAILED = 'Could not load the playlist.';
    private const EMPTY = 'This playlist is empty.';

    /** @var list<MediaItem> */
    private array $items = [];
    private int $selectedIndex = 0;
    private bool $loading = true;
    private ?string $error = null;
    /** @var list<MediaItem>|null Open add picker: the library candidates. */
    private ?array $addChoices = null;
    private int $addChoice = 0;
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
            return [$this->withError($msg->reason), null];
        }
        if ($msg instanceof PlaylistAddChoicesLoadedMsg) {
            // The picker state lands with the resolved load, never before
            // [S-console-once-14c]; an empty list still opens the honest
            // notice rather than silently swallowing the key.
            $next = clone $this;
            $next->addChoices = $msg->items;
            $next->addChoice = 0;

            return [$next, null];
        }
        if ($msg instanceof PlaylistItemAddedMsg) {
            $next = clone $this;
            $next->loading = true;
            $next->error = null;

            // The re-read rides the add arm — server truth, never a
            // locally-appended row [S-console-once-14c, phlix-console-screens-005].
            return [
                $next,
                Cmd::batch(
                    Cmd::send(ShowToastMsg::success(str_replace('{name}', $msg->name, Lang::t('playlist.added')))),
                    $this->init(),
                ),
            ];
        }

        return [$this, null];
    }

    public function view(): string
    {
        $hint = match (true) {
            $this->error !== null => self::ERROR_HINT,
            // The open picker speaks for itself [S-console-once-14c].
            $this->addChoices !== null => Lang::t('playlist.add_picker_hint'),
            default => self::HINT,
        };

        return Chrome::frame(
            $this->playlistName !== '' ? $this->playlistName : 'Playlist',
            $this->body(),
            $hint,
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
    }

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // While the add picker is open it captures every keystroke — the
        // back key cannot escape out from under it [S-console-once-14c].
        if ($this->addChoices !== null) {
            return $this->handleAddPickerKey($msg);
        }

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

        // 'a' on a loaded list arms the add picker: the playlist's library
        // is read back off the list row, the candidates ride GET
        // /api/v1/media [S-console-once-14c].
        if ($msg->type === KeyType::Char && $msg->rune === 'a' && !$this->loading && $this->error === null) {
            return $this->armAdd();
        }

        return [$this, null];
    }

    /**
     * 'a' arm: re-read the user's playlists to find this one's library (the
     * detail envelope carries no library), then page its top-level titles.
     * A playlist missing from the list, or a failed library read, toasts the
     * curated sentence — the picker state never lands before its fetch
     * resolves [S-console-once-14c].
     *
     * @return array{self, ?\Closure}
     */
    private function armAdd(): array
    {
        return [$this, Cmd::promise(function (): \React\Promise\PromiseInterface {
            return $this->api->getPlaylists()->then(
                function (array $rows): Msg|\React\Promise\PromiseInterface {
                    $libraryId = null;
                    foreach ($rows as $row) {
                        if ($row['id'] === $this->playlistId && $row['library_id'] !== '') {
                            $libraryId = $row['library_id'];
                            break;
                        }
                    }

                    if ($libraryId === null) {
                        return ShowToastMsg::error(Lang::t(self::ADD_LOAD_FAILED_KEY));
                    }

                    return $this->api->media(MediaQuery::forLibrary($libraryId))->then(
                        static fn (MediaPage $page): PlaylistAddChoicesLoadedMsg => new PlaylistAddChoicesLoadedMsg($page->items),
                        fn (\Throwable $e): Msg => $e instanceof AuthError
                            ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                            : ShowToastMsg::error(Lang::t(self::ADD_LOAD_FAILED_KEY)),
                    );
                },
                static fn (\Throwable $e): Msg => $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    : ShowToastMsg::error(Lang::t(self::ADD_LOAD_FAILED_KEY)),
            );
        })];
    }

    /**
     * Drive the open add picker: ↑/↓ (j/k) move, Enter fires the real
     * membership POST and the members re-read, Esc dismisses silently.
     * Other keys are inert while it is open [S-console-once-14c].
     *
     * @return array{self, ?\Closure}
     */
    private function handleAddPickerKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            $next = clone $this;
            $next->addChoices = null;
            $next->addChoice = 0;

            return [$next, null];
        }

        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            $next = clone $this;
            $next->addChoice = max(0, $this->addChoice - 1);

            return [$next, null];
        }

        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            $next = clone $this;
            $next->addChoice = min(max(0, count((array) $this->addChoices) - 1), $this->addChoice + 1);

            return [$next, null];
        }

        if ($msg->type === KeyType::Enter) {
            $choice = $this->addChoices[$this->addChoice] ?? null;
            if ($choice === null) {
                return [$this, null];
            }

            $next = clone $this;
            $next->addChoices = null;
            $next->addChoice = 0;

            // The continuation stays a legal command message, never a raw
            // promise (S-admin-01 dispatch class under strict_types).
            return [
                $next,
                Cmd::promise(function () use ($choice): \React\Promise\PromiseInterface {
                    return $this->api->addPlaylistItem($this->playlistId, $choice->id)->then(
                        static fn (bool $_): PlaylistItemAddedMsg => new PlaylistItemAddedMsg($choice->name),
                        static fn (\Throwable $e): Msg => $e instanceof AuthError
                            ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                            : new PlaylistDetailFailedMsg(ExceptionSentences::composed(self::ADD_FAILED_CONTEXT, $e, 'playlist')),
                    );
                }),
            ];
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
        if ($this->addChoices !== null) {
            return $this->addPickerBody();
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

    /**
     * The add picker's body: the library's titles with a cursor, or the
     * honest empty notice when the library offers nothing to add.
     */
    private function addPickerBody(): string
    {
        $lines = [Lang::t('playlist.add_picker_title'), ''];

        $choices = (array) $this->addChoices;
        if ($choices === []) {
            $lines[] = Lang::t('playlist.add_empty_notice');
        }

        foreach ($choices as $index => $choice) {
            $prefix = $index === $this->addChoice ? '▶ ' : '  ';
            $lines[] = $prefix . Width::truncate($choice->name ?: 'Unnamed', $this->cols - 6);
        }

        return "\n\n  " . implode("\n  ", $lines);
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
