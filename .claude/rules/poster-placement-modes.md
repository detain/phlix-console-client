---
name: poster-placement-modes
description: How PosterLoader hands posters to screens in inline vs overlay render modes, and the digest dedupe that keeps the ImageLayer bounded.
paths:
  - src/Media/PosterLoader.php
  - src/Screen/PosterAccept.php
  - src/Screen/**/*.php
  - tests/Media/PosterLoaderTest.php
  - tests/Screen/PosterCardCallSiteTest.php
---

# Poster placement: inline vs overlay

`PosterLoader::load()` resolves to a `PosterLoadResult`:

- inline modes (`halfblock` / `quarterblock` / `ascii` / `ansi256` / `truecolor`) —
  `marker` *is* the poster text and `imageId` is `null`.
- overlay modes (`sixel` / `kitty` / `iterm2`) — `marker` is a placeholder block and
  `imageId` identifies the placement returned by `PosterLoader::imageLayer()`.

The branch on both halves must happen before the result is stored on a card, and
overlay mode must hand `withImage()` the **pixel bytes** from the layer, never the
marker. That branch lives once in the `PosterAccept` trait
(`src/Screen/PosterAccept.php`); screens store a loaded poster through it and never
re-inline the logic:

```php
$newCard = $this->acceptPoster($card, $marker, $imageId);
// trait-internal: overlay with a live placement -> withImage(bytes, imageId);
// inline -> withPoster(marker); evicted overlay id -> degrade to the marker text
```

Calling `withPoster()` in an overlay mode throws the `imageId` away, so the runtime
never paints (or clears) the placement. `tests/Screen/PosterCardCallSiteTest.php` pins
that `withImage()` receives real bytes. The consumer list lives in the `PosterAccept`
trait docblock (single source); this file deliberately does not duplicate it.

## Digest dedupe

`PosterLoader::present()` keys placements by `hash('xxh3', $bytes . ':' . $width . ':' . $height)`
and reuses the cached `marker` / `imageId` for identical bytes. Without it the `ImageLayer`
grows unbounded and every poster redraws each frame. Place bytes only through
`present()` — never call `ImageLayer::placeTracked()` from a screen.

```sh
vendor/bin/phpunit tests/Media/PosterLoaderTest.php tests/Screen/LibraryScreenTest.php
```
