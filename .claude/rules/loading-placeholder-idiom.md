---
name: loading-placeholder-idiom
description: The ONE loading/placeholder idiom — Skeleton bars for a loading body, Skeleton block for an image slot — and the rule that no screen may hand-roll a third dialect.
paths:
  - src/Ui/Skeleton.php
  - src/Ui/Chrome.php
  - src/Screen/Shimmering.php
  - src/Screen/ShimmeringScreen.php
  - src/Screen/Loadable.php
  - src/Screen/BrowseScreen.php
  - src/Screen/DetailScreen.php
  - src/Screen/ParentalControlsScreen.php
  - src/Screen/PhotoViewerScreen.php
  - tests/Screen/SkeletonScreensTest.php
  - tests/Unit/Ui/SkeletonHeightSingleSourceTest.php
  - tests/Unit/Ui/PlaceholderIdiomSingleSourceTest.php
---

# One loading/placeholder idiom

Ruled by the owner decision `phlix-console-client__screens::S-screens-063`
(findings console-screens-065 + console-screens-066): the surface used to speak
"art loading" in four dialects — a hand-rolled spinner class, per-screen
`str_repeat('░')` blocks, bare `Loading …` caption lines, and the animated
shimmer skeleton. There is now ONE idiom with TWO arms, both owned by
`Phlix\Console\Ui\Skeleton`:

1. **Body arm — `Skeleton::bars($width, $lines, $phase, $theme)`.** A loading
   screen's whole content pane: the caption line (`Lang::t('<screen>.loading')`)
   over animated shimmer bars. The line budget comes ONLY from
   `Chrome::skeletonHeight()` with a named `Chrome::SKELETON_LEAD_*` tier
   (that law and its census are pinned by
   `SkeletonHeightSingleSourceTest`).
2. **Image-slot arm — `Skeleton::block($width, $lines)`.** The static dim `░`
   block that holds the exact rectangle where a poster, hero or photo will
   paint once its decode lands. Deliberately un-animated: a decode slot has no
   phase owner until the App ticks it, and a frozen block reads as a frame,
   not as motion stopped mid-sweep.

A screen that renders the body arm must be a shimmer host: `implements Loadable,
Shimmering` + `use ShimmeringScreen`, with `isLoading()` true EXACTLY while the
skeleton body renders. The App owns the clock — its gated single-chain ticker
(`App::maybeArmShimmer()`) advances the phase only while the top screen is a
loading `Loadable`, and hands it in transiently via `withShimmerPhase()`. A
screen that painted bars without reporting `isLoading()` renders a frozen
skeleton and lies about being done; a screen that reports `isLoading()` while
showing an error frame keeps a tick running over a dead frame.

## The ruled alternatives

- **Spinner: DELETED, not wired.** Finding console-screens-065 named
  `src/Screen/Spinner.php` as a zero-consumer seam. Measured at this tip the
  file does not exist and never did in this repository's history
  (`git log --all -- '*Spinner*'` is empty) — an earlier cumulative wave pruned
  it, and the word "spinner" survives only in prose. Zero dead seams is
  therefore already true; the idiom above is the only thing a new screen may
  reach for, so the seam cannot grow back.
- **Loading copy.** All three loading voices the finding counted (Browse,
  Detail, Parental) already rode `Lang::t()` keys in the single ellipsis
  dialect by the time this step ran — S-screens-036's sweep had folded the
  `'Loading …'` literals, and no `loading*` key in any catalog carries ASCII
  dots. What had NOT converged was the *rendering*, and that is what this step
  moved: `BrowseScreen`'s cold-boot/refresh row and
  `ParentalControlsScreen`'s three section rows now draw the body arm.
- **Catalog count.** The seat says "all 8 catalogs"; measured at this tip
  `resources/lang/` ships 7 (`en` + `es fr de it pt-br ja`), and
  `scripts/check-i18n-catalogs.php` + `tests/I18n/LocaleCatalogsTest` pin
  every locale against `en.php`. The key set is unchanged by this step, so
  parity holds by construction.

## Adding a loading screen

```php
final class MyScreen implements ..., Loadable, Shimmering
{
    use ShimmeringScreen;   // gives withShimmerPhase() + shimmerPhase()

    public function isLoading(): bool { /* true exactly while this renders */ }

    public function view(): string
    {
        if ($this->isLoading()) {
            return "\n  " . Lang::t('mine.loading') . "\n\n" . Skeleton::bars(
                $this->cols - 4,
                Chrome::skeletonHeight($this->rows),   // a named lead tier
                $this->shimmerPhase(),
                $this->theme(),
            );
        }
        // ...
    }
}
```

For a poster/hero/photo slot inside an otherwise-loaded frame, call
`Skeleton::block($w, $h)` — never `str_repeat('░', …)` in a screen: the glyph,
the faint style and the row math live once in `Skeleton`. The pins that keep
this honest are `tests/Unit/Ui/PlaceholderIdiomSingleSourceTest.php` (no
hand-rolled block, the named block consumers) and
`tests/Screen/SkeletonScreensTest.php` (every skeleton host renders bars AND
reports `isLoading()`).
