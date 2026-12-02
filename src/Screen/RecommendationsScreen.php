<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\AuthError;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\RecommendationDismissFailedMsg;
use Phlix\Console\Msg\RecommendationDismissedMsg;
use Phlix\Console\Msg\RecommendationsFailedMsg;
use Phlix\Console\Msg\RecommendationsLoadedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Ui\RecommendationCard;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;

/**
 * Displays personalized "For You" recommendations.
 *
 * Fetches from GET /api/v1/me/recommendations and displays
 * recommendation cards in a scrollable list.
 */
final class RecommendationsScreen implements Model, Teardownable, CapturesSlash, Themed, TakesModifierChords, Loadable, Shimmering
{
    use SubscriptionCapable;
    use RetriesFailedLoad;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use SelectsNext;
    use SelectsPrevious;
    use WindowedList;

    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const LOAD_FAILED_KEY = 'recommendations.load_failed';

    /** @var list<RecommendationCard> */
    private array $items = [];
    private int $selectedIndex = 0;
    private bool $loading = true;
    private ?string $error = null;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly ApiClient $api,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return Cmd::promise(function (): \React\Promise\PromiseInterface {
            return $this->api->send('GET', '/api/v1/me/recommendations', ['limit' => 20])->then(
                function (array $data): Msg {
                    /** @var list<array<string, mixed>> $recommendations */
                    $recommendations = [];
                    if (isset($data['recommendations']) && is_array($data['recommendations'])) {
                        foreach ($data['recommendations'] as $item) {
                            if (is_array($item)) {
                                $recommendations[] = $item;
                            }
                        }
                    }

                    return new RecommendationsLoadedMsg($recommendations);
                },
                static fn (\Throwable $e): Msg => $e instanceof AuthError
                    ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                    : new \Phlix\Console\Msg\RecommendationsFailedMsg(Lang::t(self::LOAD_FAILED_KEY)),
            );
        });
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
        if ($msg instanceof RecommendationsLoadedMsg) {
            return [$this->withLoaded($msg), null];
        }
        if ($msg instanceof RecommendationsFailedMsg) {
            return [$this->withError($msg->reason), null];
        }
        if ($msg instanceof RecommendationDismissedMsg) {
            return [$this->withDismissed($msg), null];
        }
        if ($msg instanceof RecommendationDismissFailedMsg) {
            // Non-fatal: just show the error and keep the current view.
            return [$this->withError($msg->reason), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(
            Lang::t('recommendations.title'),
            $this->body(),
            $this->error !== null ? Lang::t('recommendations.error_hint') : Lang::t('recommendations.hint'),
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

        if ($msg->type === KeyType::Char && ($msg->rune === 'x' || $msg->rune === 'X')) {
            return $this->dismissSelected();
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function openSelected(): array
    {
        if (!isset($this->items[$this->selectedIndex])) {
            return [$this, null];
        }

        $item = $this->items[$this->selectedIndex];

        return [$this, Cmd::batch(
            Cmd::send(new NavigateBackMsg()),
            Cmd::send(new OpenDetailMsg($item->id(), $item->title())),
        )];
    }

    /** @return array{self, ?\Closure} */
    private function dismissSelected(): array
    {
        if (!isset($this->items[$this->selectedIndex])) {
            return [$this, null];
        }

        $item = $this->items[$this->selectedIndex];

        return [$this, Cmd::promise(function () use ($item): \React\Promise\PromiseInterface {
            return $this->api->dismissRecommendation($item->id())->then(
                static function (bool $_) use ($item): RecommendationDismissedMsg {
                    return new RecommendationDismissedMsg($item->id());
                },
                static function (\Throwable $e): \Phlix\Console\Msg\RecommendationDismissFailedMsg {
                    return new RecommendationDismissFailedMsg(
                        $e instanceof AuthError
                            ? Lang::t(self::SESSION_EXPIRED_KEY)
                            : Lang::t('recommendations.dismiss_failed'),
                    );
                },
            );
        })];
    }

    /**
     * Applies a load result: the raw rows coerce to cards and the
     * loading/error flags clear. Plain-VO consumption per
     * docs/dev/client-console.md Step 2.
     */
    private function withLoaded(RecommendationsLoadedMsg $msg): self
    {
        return $this
            ->withLoading(false)
            ->withError(null)
            ->withItems(array_map(
                static fn (array $row): RecommendationCard => RecommendationCard::fromArray($row),
                $msg->recommendations,
            ));
    }

    /**
     * Applies an optimistic dismissal: filter the item out, then clamp the
     * selection into the surviving range.
     */
    private function withDismissed(RecommendationDismissedMsg $msg): self
    {
        $filtered = [];
        foreach ($this->items as $item) {
            if ($item->id() !== $msg->mediaItemId) {
                $filtered[] = $item;
            }
        }

        $next = $this->withItems($filtered);

        $count = count($filtered);
        if ($count === 0) {
            return $next->withSelectedIndex(0);
        }

        if ($next->selectedIndex >= $count) {
            return $next->withSelectedIndex($count - 1);
        }

        return $next;
    }

    private function body(): string
    {
        if ($this->loading) {
            return "\n\n  " . Lang::t('recommendations.loading') . "\n\n" . Skeleton::bars($this->cols - 4, max(1, Chrome::bodyHeight($this->rows) - 4), $this->shimmerPhase(), $this->theme());
        }
        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme());
        }
        if ($this->items === []) {
            return "\n\n  " . Lang::t('recommendations.empty');
        }

        [$visible, $offset] = $this->listWindow($this->items, rowsPerItem: 2);

        $cards = [];
        $titleWidth = min(50, max(1, $this->cols - 4));
        foreach ($visible as $relative => $item) {
            $prefix = $offset + $relative === $this->selectedIndex ? '▶ ' : '  ';
            $cards[] = $prefix . $item->render($this->theme(), $titleWidth);
        }

        return "\n\n" . implode("\n", $cards);
    }

    // ---- clone-mutate ----------------------------------------------------

    /** @param list<RecommendationCard> $items */
    public function withItems(array $items): self
    {
        $next = clone $this;
        $next->items = $items;

        return $next;
    }

    public function withLoading(bool $loading): self
    {
        $next = clone $this;
        $next->loading = $loading;

        return $next;
    }

    public function withError(?string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->loading = false;

        return $next;
    }

    public function withSelectedIndex(int $index): self
    {
        $next = clone $this;
        $next->selectedIndex = $index;

        return $next;
    }

    /**
     * @param list<string> $trail
     */
    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors ------------------------------------------------------

    /** @return list<RecommendationCard> */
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

    public function crumbLabel(): string
    {
        return Lang::t('recommendations.crumb');
    }
}
