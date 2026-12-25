---
name: poster-url-resolution
description: How screens resolve relative poster/artwork URLs before loading them, and the API-side flags that make posters resolvable.
paths:
  - src/Screen/**/*.php
  - src/Api/MediaQuery.php
  - src/Api/Dto/MediaItem.php
  - tests/Screen/**/*.php
---

# Poster / artwork URL resolution

Signed artwork URLs from the API arrive **relative** (no scheme), so a
`parse_url(..., PHP_URL_SCHEME)` check on the raw value silently drops every
poster. Always resolve first, then scheme-check, then load. The canonical
implementation is the `PosterFetchPolicy` trait (`src/Screen/PosterFetchPolicy.php`):
`fetchableUrl()` resolves then scheme-checks (null = drop), and at the grid seam
`fetchablePosterUrl()` / `isFillablePoster()` wrap it:

```php
$url = $this->fetchableUrl($rawPosterUrl);  // resolve, then scheme-check; null = missing poster
if ($url === null) {
    continue;
}
$cmds[] = $this->loadCover($i, $url);       // pass the RESOLVED url to PosterLoader
```

- Do **not** re-inline the resolve → scheme-check branch — use the trait.
- Do **not** call `resolveUrl()` again inside the `Cmd::promise()` closure — the loader gets an already-absolute URL.
- The consumer list lives in the `PosterFetchPolicy` trait docblock (single source);
  this file deliberately does not duplicate it.

## API side

- `MediaQuery::forLibrary()` sets `topLevel=1` so library rails/grids get
  series/season posters instead of episode stills. A `parentId` drill-down query
  must **not** set it.
- `MediaItem::fromContinueWatching()` prefers the top-level re-minted
  `poster_url` and falls back to `metadata.poster_url`.
- `MediaItem::$cast` / `$crew` come from `Coerce::castList()` / `Coerce::crewList()`
  (null when the API omits them); each member's `profileUrl` is relative like any
  other artwork URL — `src/Screen/DetailScreen.php` draws initials-based ANSI
  avatars for the `Cast` list instead of loading it.

## Tests

Assert real resolve-and-load behavior — no skipped or vacuous assertions. Use a real
local HTTP server for the relative case and deterministic scheduled-load counts for
empty/malformed/non-http URLs.

```sh
vendor/bin/phpunit tests/Screen tests/Api
```
