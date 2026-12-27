<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen\Detail;

use Phlix\Console\Api\Dto\CastMember;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaRatings;
use Phlix\Console\Api\Dto\Rating;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Screen\DetailScreen;
use Phlix\Console\Ui\DisplayCells;
use Phlix\Console\Ui\ListWindow;
use Phlix\Console\Ui\RatingBadge;
use Phlix\Console\Ui\Theme;
use SugarCraft\Core\Util\Width;
use SugarCraft\Markdown\Renderer;
use SugarCraft\Style\Style;

/**
 * The metadata seam of {@see DetailScreen} [step S-screens-022]: everything
 * the leaf mode paints beside the hero — the header block (title, meta line,
 * genres, crew, cast chips), the "More Like This" rail, the scrolled markdown
 * synopsis and the one-line actions notice — plus the leaf's reaction state
 * (favorite/watched/like flags and their in-flight revert slots), the ratings
 * object with its optimistic-set math, the similar rail's selection, the
 * synopsis scroll offset and the play notice.
 *
 * Before the extraction the screen hand-carried twelve loose fields and the
 * whole column composition; the seat's finding is that a screen keeps
 * composition only. The clone-mutate idiom rides unchanged: every `withX()`
 * returns a fresh seam, and the screen replaces its `$metadata` slot on the
 * successor frame.
 *
 * The RowMemoized memo itself stays on the screen (its rowBuildCount() seam
 * is the screen's pin witness): {@see column()} is the builder the memo
 * caches, and the key's law — data version, geometry, theme id — lives at
 * {@see DetailScreen::metadataColumn()} exactly as [S-screens-017] minted it.
 * Every write to the column's inputs still advances the screen's rowsVersion,
 * so nothing here can serve stale pixels.
 *
 * Behavior is byte-identical to the code it replaces, including the label
 * budgets: the cast row bills the chip's ACTUAL cells [review
 * console-screens-027], the meta line cuts to the column width with the
 * vendor scorer, and the similar run windows around the cursor (ListWindow).
 */
final class DetailMetadata
{
    /** [review console-screens-027] Display-cell cap on the avatar chip's initials. */
    private const INITIALS_MAX_CELLS = 4;

    private const PLAY_NOTICE_KEY = 'detail.play_notice';

    /** @var list<MediaItem>|null Similar items (null = not loaded). */
    private ?array $similar = null;

    private int $similarSelectedIndex = 0;

    private int $synopsisScroll = 0;

    private bool $playNotice = false;

    private ?MediaRatings $ratings = null;

    /** @var ?MediaRatings The ratings before the last optimistic rating set (for revert). */
    private ?MediaRatings $previousRatings = null;

    private ?bool $isFavorited = null;

    private ?bool $isWatched = null;

    private ?int $likeLevel = null;

    /** @var ?bool Favorite flag before an in-flight favorite toggle (null = none pending). */
    private ?bool $favoriteRevert = null;

    /** @var ?bool Watched flag before an in-flight watched toggle (null = none pending). */
    private ?bool $watchedRevert = null;

    /** @var ?int Like level before an in-flight like toggle (null = none pending). */
    private ?int $likeRevert = null;

    // Rendered synopsis markdown, and the [wrap width, overview] it was produced from.
    private ?string $synopsisCache = null;

    /** @var array{0:int,1:string}|null */
    private ?array $synopsisCacheKey = null;

    /**
     * @param string $mediaId the item this column describes — the ratings math
     *                        stamps it onto the user rating it mints
     */
    public function __construct(private readonly string $mediaId)
    {
    }

    // ---- reaction state (the optimistic-toggle slots) -------------------

    /** A fresh server load: authoritative flags, every in-flight slot dropped [review console__screens-024]. */
    public function withServerState(bool $isFavorited, bool $isWatched, int $likeLevel): self
    {
        $next = clone $this;
        $next->isFavorited = $isFavorited;
        $next->isWatched = $isWatched;
        $next->likeLevel = $likeLevel;
        $next->favoriteRevert = null;
        $next->watchedRevert = null;
        $next->likeRevert = null;

        return $next;
    }

    /** The displayed favorite flag (null until the item or a toggle set it). */
    public function isFavorited(): ?bool
    {
        return $this->isFavorited;
    }

    /** The favorite flag before an in-flight toggle (null = none pending). */
    public function favoriteRevert(): ?bool
    {
        return $this->favoriteRevert;
    }

    public function withFavorite(?bool $value, ?bool $revert): self
    {
        $next = clone $this;
        $next->isFavorited = $value;
        $next->favoriteRevert = $revert;

        return $next;
    }

    public function isWatched(): ?bool
    {
        return $this->isWatched;
    }

    public function watchedRevert(): ?bool
    {
        return $this->watchedRevert;
    }

    public function withWatched(?bool $value, ?bool $revert): self
    {
        $next = clone $this;
        $next->isWatched = $value;
        $next->watchedRevert = $revert;

        return $next;
    }

    public function likeLevel(): ?int
    {
        return $this->likeLevel;
    }

    public function likeRevert(): ?int
    {
        return $this->likeRevert;
    }

    public function withLike(?int $value, ?int $revert): self
    {
        $next = clone $this;
        $next->likeLevel = $value;
        $next->likeRevert = $revert;

        return $next;
    }

    // ---- ratings --------------------------------------------------------

    public function ratings(): ?MediaRatings
    {
        return $this->ratings;
    }

    public function withRatings(?MediaRatings $ratings): self
    {
        $next = clone $this;
        $next->ratings = $ratings;

        return $next;
    }

    /** The ratings snapshot an in-flight optimistic set would revert to (null = none). */
    public function previousRatings(): ?MediaRatings
    {
        return $this->previousRatings;
    }

    public function withPreviousRatings(?MediaRatings $previous): self
    {
        $next = clone $this;
        $next->previousRatings = $previous;

        return $next;
    }

    /** Enter on the picker, clear arm: the user rating drops out of the ratings. */
    public function clearedUserRating(): self
    {
        if ($this->ratings?->userRating() === null) {
            return $this;
        }

        return $this->withRatings($this->withoutUserRating($this->ratings));
    }

    /** Enter on the picker, set arm: the score lands optimistically. */
    public function ratedOptimistically(int $score): self
    {
        return $this->withRatings($this->withOptimisticUserRating($this->ratings, $score));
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
            mediaItemId: $this->mediaId,
            source: 'user',
            type: 'user',
            score: (float) $score,
            votes: null,
        );

        $newRatings = $withoutUser !== null ? $withoutUser->ratings : [];
        $newRatings[] = $userRating;

        return new MediaRatings(
            $this->mediaId,
            $newRatings,
            $ratings?->aggregateScore,
        );
    }

    // ---- play notice ------------------------------------------------------

    public function withPlayNotice(bool $on): self
    {
        $next = clone $this;
        $next->playNotice = $on;

        return $next;
    }

    public function showsPlayNotice(): bool
    {
        return $this->playNotice;
    }

    // ---- similar rail -----------------------------------------------------

    public function hasSimilar(): bool
    {
        return $this->similar !== null && $this->similar !== [];
    }

    /** @param list<MediaItem> $items */
    public function withSimilar(array $items): self
    {
        $next = clone $this;
        $next->similar = $items;
        $next->similarSelectedIndex = 0;

        return $next;
    }

    /** The rail cursor by delta (-1 left, +1 right), wrapping at both ends. */
    public function movedSimilar(int $delta): self
    {
        if (!$this->hasSimilar()) {
            return $this;
        }

        $count = count((array) $this->similar);

        $next = clone $this;
        $next->similarSelectedIndex = match (true) {
            $delta < 0 => $this->similarSelectedIndex > 0 ? $this->similarSelectedIndex - 1 : $count - 1,
            $delta > 0 => $this->similarSelectedIndex < $count - 1 ? $this->similarSelectedIndex + 1 : 0,
            default => $this->similarSelectedIndex,
        };

        return $next;
    }

    /** The item under the rail cursor, or null when the rail is empty or the index is stale. */
    public function selectedSimilar(): ?MediaItem
    {
        if (!$this->hasSimilar()) {
            return null;
        }

        return $this->similar[$this->similarSelectedIndex] ?? null;
    }

    // ---- synopsis scroll ----------------------------------------------------

    public function synopsisScroll(): int
    {
        return $this->synopsisScroll;
    }

    public function withSynopsisScroll(int $scroll): self
    {
        $next = clone $this;
        $next->synopsisScroll = $scroll;

        return $next;
    }

    // ---- rendering ----------------------------------------------------------

    /**
     * The leaf metadata column: header block, scrolled synopsis, the optional
     * "More Like This" section, and the one-line actions notice. The screen's
     * memo caches this builder [S-screens-017]; the geometry and theme the
     * frame composes under ride in as parameters so a resize or re-theme
     * recomposes and nothing else can serve stale pixels.
     */
    public function column(MediaItem $item, int $width, int $bodyHeight, Theme $theme, DownloadState $downloads): string
    {
        $header = $this->leafHeaderLines($item, $width, $theme);
        // The actions row carries one live state notice at a time: a refused
        // play/cast first, otherwise the in-flight download marker so the
        // silent waiting period after 'd' says so out loud [review console-screens-023].
        $actions = $this->playNotice
            ? Lang::t(self::PLAY_NOTICE_KEY)
            : ($downloads->busy() ? $downloads->statusLine() : Lang::t('detail.actions_hint'));

        // Check if similar items should be rendered (non-empty).
        $hasSimilar = $this->hasSimilar();
        // CU-047: the section may spend only what the panel still has once the
        // header, the one-line synopsis floor and the section's own title/hint
        // and blanks are paid for (H + 1 + 1 + 1 + (S+2) + 1 + 1 <= BH).
        $maxSimilarItems = max(1, $bodyHeight - count($header) - 7);
        $similarSection = $hasSimilar ? $this->renderSimilarSection($width, $maxSimilarItems) : [];
        $similarLines = count($similarSection);

        // The synopsis fills whatever room remains, scrollable with ↑/↓.
        // Account for similar section if present (blank above + similar lines + blank below).
        $reserved = count($header) + 3; // a blank above + a blank + the actions line below
        if ($hasSimilar) {
            $reserved += $similarLines + 2; // +2 for the blank lines above and below similar
        }
        $synopsisRows = max(1, $bodyHeight - $reserved);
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
     * Shared by column() and synopsisMaxScroll() so the rows the scroll clamp
     * reserves can never drift from what the body actually draws [review
     * console-screens-033].
     *
     * @return list<string>
     */
    private function leafHeaderLines(MediaItem $item, int $width, Theme $theme): array
    {
        $accent = Style::new()->bold();

        $lines = [$accent->render(Width::truncate($item->name, $width))];
        $lines[] = $this->metaLine($item, $width, $theme);

        if ($item->genres !== []) {
            $lines[] = Width::truncate(implode(', ', $item->genres), $width);
        }
        $lines = $this->appendCrewLines($lines, $item, $width);
        $lines = $this->appendCastLines($lines, $item, $width, $theme);

        return $lines;
    }

    /**
     * The title's meta line: type (or S/E stamp), year, content rating,
     * runtime, the loaded TMDB/IMDb badges, and the favorite/watched/like
     * markers — each pending glyph trailing '…' while its toggle is in
     * flight [review console__screens-024].
     */
    public function metaLine(MediaItem $item, int $width, Theme $theme): string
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
                    $rendered = $badge->render($theme);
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

        return Width::truncate(implode('  ·  ', $parts), $width);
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
    public function appendCastLines(array $lines, MediaItem $item, int $width, Theme $theme): array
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
            $avatar = $this->avatarForCastMember($member, $theme);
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
    private function avatarForCastMember(CastMember $member, Theme $theme): string
    {
        $initials = $this->initials($member->name);
        return $theme->avatarStyle(crc32($member->name))->render(" {$initials} ");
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
    public function initials(string $name): string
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

    /**
     * Bottom bound for the synopsis scroll: rendered content rows minus the
     * viewport rows, derived from the same header/similar blocks the leaf
     * body draws. Pinning the offset here means scrolling past the end can
     * never accumulate invisible drift [review console-screens-033].
     */
    public function synopsisMaxScroll(MediaItem $item, int $width, int $bodyHeight, Theme $theme): int
    {
        $overview = $item->overview;
        if ($overview === null || trim($overview) === '') {
            return 0;
        }

        try {
            $rendered = $this->renderSynopsis($overview, $width);
        } catch (\Throwable) {
            // synopsisWindow() falls back to a single truncated line.
            return 0;
        }
        $contentRows = count(explode("\n", rtrim($rendered, "\n")));

        $headerCount = count($this->leafHeaderLines($item, $width, $theme));
        $reserved = $headerCount + 3; // a blank above + a blank + the actions line below
        if ($this->hasSimilar()) {
            $maxSimilarItems = max(1, $bodyHeight - $headerCount - 7);
            $reserved += count($this->renderSimilarSection($width, $maxSimilarItems)) + 2;
        }
        $viewportRows = max(1, $bodyHeight - $reserved);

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
}
