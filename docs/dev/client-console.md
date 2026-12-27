# Console Client Developer Guide

Estate jargon ("law", "SSOT", "posture", "rail", "PHAR-slot") is load-bearing
in this guide and in the guard-test docblocks; it is defined once in
[GLOSSARY.md](GLOSSARY.md). Review-step and finding ids are kept out of
explanatory prose here — they live on the CHANGELOG entries and the ledger
lines that cite them.

## Architecture Overview

The console client is a terminal TUI application built in PHP 8.3+. It uses the
[SugarCraft](https://sugarcraft.github.io/) component stack for rendering
(posters as sixel/kitty/iTerm2/half-block Unicode cells) and the
[SugarCraft/Video](https://sugarcraft.github.io/) video player for in-terminal
video playback.

```
┌─────────────────────────────────────────────────────────────────┐
│                       bin/phlix                                 │
│ CLI entrypoint: doctor, poster, frame, watch, run, version, help│
└──────────────────┬──────────────────────────────────────────────┘
                   │ builds object graph
                   ▼
┌─────────────────────────────────────────────────────────────────┐
│                          App.php                                │
│     Root command handler / message bus / screen stack manager   │
│     - Bootstraps the entry screen from persisted config         │
│     - Routes each Msg in a private dispatch(); what it does not │
│       claim itself goes to the top screen's update()            │
│     - Manages screen navigation (push/replace/pop)              │
└───────┬────────────────┬──────────────────────┬─────────────────┘
        │                │                      │
        ▼                ▼                      ▼
┌───────────────┐ ┌───────────────┐ ┌─────────────────────────────┐
│  AuthStore    │ │ MediaStore    │ │ LibrariesStore              │
│ (tokens)      │ │ (media items) │ │ (library list + metadata)   │
└───────┬───────┘ └───────┬───────┘ └──────────────┬──────────────┘
        │                 │                        │
        ▼                 ▼                        ▼
┌─────────────────────────────────────────────────────────────────┐
│                       ApiClient                                 │
│    Async, typed REST client for Phlix server                    │
│    - Bearer token auth with auto-refresh                        │
│    - Promise-based (React\Promise)                              │
│    - Typed DTOs for all responses                               │
└───────┬────────────────┬────────────────────────────────────────┘
        │                │
        ▼                ▼
┌───────────────┐ ┌───────────────┐ ┌─────────────────────────────┐
│ AdminClient   │ │ CastClient    │ │ HubClient                   │
│ (admin API)   │ │ (cast/devices)│ │ (multi-server hub)          │
└───────────────┘ └───────────────┘ └─────────────────────────────┘
```

The app follows the Elm architecture that SugarCraft's `Program` runtime
drives: one immutable model tree (the `App`), every input or async result is a
`Msg`, and `update()` returns the next model plus an optional `Cmd` (an async
effect). Screens are child models: `App` keeps a stack of frames
(`Route` + screen), hands every message it does not claim to the top screen's
`update()`, and composites overlays (command palette, toasts, now-playing bar,
shimmer ticks) above the top frame when it renders.

## Directory Structure

```
src/
├── App.php                 # Root application: screen stack + message routing
├── Capabilities.php        # Terminal capability detection
├── Route.php               # Enum of destinations the App can display
├── Api/
│   ├── ApiClient.php       # Main async REST client (auth, media, etc.)
│   ├── AuthError.php       # 401 auth error (triggers token refresh)
│   ├── ApiError.php        # Non-2xx API error
│   ├── AuthResult.php      # Login/register result (user + tokens)
│   ├── BrowserTransport.php # Default React-based HTTP transport
│   ├── Transport.php       # HTTP transport interface
│   ├── MediaQuery.php      # Media list query builder
│   ├── NetworkError.php    # Transport-level failure (no HTTP response)
│   ├── Admin/              # Admin API sub-client
│   ├── Cast/               # Cast (Chromecast/DLNA/AirPlay/Roku) client
│   ├── Hub/                # Multi-server hub relay client
│   ├── Dto/                # Typed Data Transfer Objects
│   │   ├── MediaItem.php, Library.php, Album.php, Book.php, Coerce.php, etc.
│   └── SyncPlay/           # SyncPlay (group watch) client
├── Screen/                 # All TUI screens (100 files) + their contracts
│   ├── Loadable.php        # Interface: screen is loading its first data
│   ├── Themed.php          # Interface: App may hand the theme to the screen
│   ├── ThemedScreen.php    # Trait: implements Themed (clone-mutate)
│   ├── Shimmering.php      # Interface: App may hand the shimmer phase over
│   ├── ShimmeringScreen.php # Trait: implements Shimmering (clone-mutate)
│   ├── HostsConfirmGate.php # Trait: screens holding an armed Ui/ConfirmGate
│   ├── GateBusyStates.php  # Trait: busy/error rotations for gate hosts
│   ├── Breadcrumbed.php    # Interface: screen joins the header crumb trail
│   ├── Teardownable.php    # Interface: screen releases external resources
│   ├── ReleasesGridArt.php # Trait: the one poster-session teardown latch + gate
│   ├── ReleasesSweepArt.php # Trait: its grid-sweep release body (5 grid screens)
│   ├── CapturesSlash.php   # Marker: screen keeps its own `/` key
│   ├── BrowseScreen.php    # Home: poster rails + sidebar (Tab / Shift-Tab focus)
│   ├── RailStack.php       # Browse rails viewport: cursor/scroll + fit math
│   ├── LibraryScreen.php   # Virtualized poster grid for one library
│   ├── LoginScreen.php, RegisterScreen.php, ServerScreen.php
│   ├── DetailScreen.php    # Media detail: poster, metadata, cast, "More Like This"
│   ├── PlayerScreen.php    # In-terminal video player
│   ├── SearchScreen.php    # Global search results grid
│   ├── MusicScreen.php, AlbumScreen.php
│   ├── AudiobooksScreen.php, AudiobookDetailScreen.php
│   ├── BooksScreen.php, BookDetailScreen.php
│   ├── PhotosScreen.php, PhotoAlbumScreen.php, PhotoViewerScreen.php
│   ├── SettingsScreen.php, StatsScreen.php
│   └── Admin*.php          # 23 admin screens (menu, users, plugins, logs, …)
├── Config/
│   ├── Config.php          # App config (servers, theme, prefs)
│   ├── TokenStore.php      # Persistent token storage (JSON file)
│   ├── TokenBundle.php     # Access + refresh token holder
│   └── ServerEntry.php     # Multi-server hub entry
├── Media/
│   ├── PosterLoader.php    # Fetches + tiles poster images per mode
│   ├── MosaicFactory.php   # Creates Mosaic renderers per mode
│   └── ...                 # Card factories (book/photo/poster) + trickplay cache
├── Download/
│   ├── DownloadService.php # Downloads media files from signed URLs (`d` key)
│   ├── DownloadResult.php  # Result of a successful download operation
│   └── DownloadException.php
├── Spike/
│   ├── PosterSpike.php     # Phase-0 proof: render an image to the terminal
│   └── VideoSpike.php      # Phase-0 proof: probe + decode first N frames
├── Store/
│   ├── AuthStore.php       # Sign in/out, token refresh, session
│   ├── LibrariesStore.php  # Library list store
│   ├── MediaStore.php      # Media items store
│   └── ...                 # Per-area stores (Favorites, Books, Music, …)
├── Audio/
│   ├── MusicSession.php    # Audio playback session (ffplay/mpv)
│   ├── AudiobookSession.php # Audiobook with position saving
│   └── NowPlayingSession.php # Persistent now-playing bar
├── Ui/
│   ├── Chrome.php          # Shared frame: header, bordered body, hint line
│   ├── FilterBar.php       # Sort/filter bar for grids
│   ├── CommandPalette.php  # Ctrl-K / `:` palette modal
│   └── ...                 # Reusable UI components
├── I18n/
│   ├── ExceptionSentences.php # User-facing sentences for API/network exceptions
│   ├── Lang.php            # i18n wrapper (Lang::t(), Lang::_())
│   ├── Locale.php          # Env locale resolution (LC_ALL → LC_MESSAGES → LANG → catalog code)
│   └── SyncPlayErrors.php  # Watch-group (SyncPlay) wire error codes → syncplay.* keys
├── Msg/                    # Message classes (internal events, ~280 files)
│   ├── LoginDoneMsg.php, LoginFailedMsg.php
│   ├── OpenDetailMsg.php, PlayRequestedMsg.php, etc.
```

There is no `src/SugarCraft/` tree: SugarCraft is consumed as vendored
libraries, and local patches to them are catalogued in
`docs/vendor-patches.md`.

## Key Classes

### `App` (`src/App.php`)

The root application object: an immutable Elm model holding the screen stack,
the toast queue, the command palette, the theme, and the App-owned audio
session. The App — not the screens — owns navigation and routing.

**Key methods:**

- `App::boot(Config $config, AuthStore $auth, ApiClient $api, LibrariesStore $libraries, MediaStore $media, PosterLoader $posters, ?\Closure $audioFactory = null): self` — Factory that builds the full object graph and picks the entry screen (server setup when no server is configured, otherwise the restore/auth chain). Returns the App itself (never nullable).
- `app->update(Msg $msg): array{App, ?\Closure}` — The Elm update. Routes the message through the private `dispatch()` router: auth transitions, opens, ticks, back/quit, and global keys are claimed here; everything else (unhandled keys, async results) is delegated to the top screen's `update()`.
- The main event loop is SugarCraft's `Program`: `bin/phlix` runs `(new Program(App::boot(...)))->run()`. There is no `App::run()` method.

### `ApiClient` (`src/Api/ApiClient.php`)

Async, typed REST client. All API calls go through here. Returns
`React\Promise\PromiseInterface` — never throws synchronously.

**Key features:**

- Attaches `Authorization: Bearer <token>` to all authed requests.
- Auto-refreshes and retries once on 401.
- Shares a single in-flight refresh across concurrent callers.
- Fires `onTokenChanged` callback on token changes.

### Screen contracts

There is **no base screen class**. Every screen is a `final class` that
implements SugarCraft's `Model` interface (or the `Phlix\Console\Screen`
marker interfaces that extend it) and `use`s traits for shared behavior. The
established idiom for mutable view state is clone-mutate: `private` fields,
`with*()` copies; `readonly` for stable collaborators.

| Contract | Kind | Role |
| --- | --- | --- |
| `SugarCraft\Core\Model` | interface | Required: `init(): ?\Closure`, `update(Msg $msg): array{Model, ?\Closure}`, `view(): string\|View`, `subscriptions(): ?Subscriptions` |
| `SubscriptionCapable` | trait | Supplies `subscriptions()` — `use`d by every shipped screen |
| `Loadable` | interface | Extends `Model`; declares `isLoading(): bool` — while the top screen reports loading, the App runs a gated shimmer tick and stops the moment it finishes |
| `Themed` | interface | Extends `Model`; `withTheme(Theme): static` — the App hands the active theme to the top screen just before render |
| `ThemedScreen` | trait | Implements `Themed` once (clone-mutate, Nocturne default); screens get theming by `use`-ing it |
| `Shimmering` | interface | Extends `Model`; `withShimmerPhase(int): static` — the App drives the loading-skeleton phase |
| `ShimmeringScreen` | trait | Implements `Shimmering` (phase field + clone-mutate) |
| `Breadcrumbed` | interface | Extends `Model`; `crumbLabel()` + `withCrumbs(list<string>)` — joins the header trail (Home › Movies › …); auth screens skip it |
| `Teardownable` | interface | `teardown(): void`, idempotent — releases external resources (the player's ffmpeg/ffplay subprocesses, a grid screen's poster-session image-layer placements via `ReleasesGridArt`); the App calls it on pop/quit |
| `CapturesSlash` | marker | Screen keeps its own `/` key; the App does not hijack it into global search |

Every screen renders through a `view()` method returning the frame (an ANSI
string, or a `View` for cursor control). The runtime line-diffs each frame and
repaints only the changed rows (`Program::renderFrame`). Screens compose their
output through `Chrome::frame($title, $body, $hint, $cols, $rows, $trail, $theme)`
for the shared header/body-frame/hint layout. The frame fits the hint to the
terminal width itself (`Chrome::fitHint`): past the borderless status leaf's
capacity (`cols - 2` cells) whole words from both ends are kept and the dropped
middle is marked ` … `, so the trailing safety keys (`Esc  back`, `q  quit`)
stay readable on narrow terminals — screens pass their full hint and never
pre-truncate.

### `Config` (`src/Config/Config.php`)

App configuration, persisted to `config.json` under `Config::dir()`
(`$XDG_CONFIG_HOME/phlix`, else `~/.config/phlix`).

Every saved document leads with a `schema` version marker
(`Config::SCHEMA_VERSION`, currently `1`): files written before the marker
existed load as v1, and a marker higher than the client understands is
refused loud — defaults plus a `config.load.schema_too_new` disclosure, the
file left untouched. The refusal also convicts the write seam: `save()` on a
schema-refused instance (or any `with*` copy derived from it, which is how
the setup wizard reaches it) throws instead of publishing its defaults over
the newer document. There is no silent down-migration in either direction.

**Key fields (readonly promoted properties):**

- `servers` — list of `ServerEntry` (multi-server; the legacy single-server
  shape is migrated on load)
- `activeServerId` — which server `run` connects to
- `theme` — `'nocturne'` | `'daylight'` | `'midnight'` (or an installed
  plugin theme slug; unknown falls back to Nocturne via `Theme::byName()`)
- `slideshowInterval` — photo/album slideshow seconds

`servers` and `activeServerId` are device-local — the roster is never sent to
or received from the server. The only keys in the server round-trip are
`theme` and `slideshow_interval`: `withServerSettings()` merges the GET
`/api/v1/users/me/settings` response over the local values at boot — a server
theme wins only when it names a theme this client resolves (the built-in trio
or a server-catalogue id; anything else is dropped at the gate, never
persisted) — and
`App::saveSettings()` fires the best-effort PUT of exactly those two keys.
(The server's `updateSettings` allowedFields currently omits
`slideshow_interval`, so that one round-trips local-only; the local JSON
always holds the full union.)

### `TokenStore` (`src/Config/TokenStore.php`)

File-based token persistence. Reads/writes `token.json`, keyed by server id;
bundles found in the legacy flat single-token format are migrated under the
`legacy` server id on load.

Auth carrier provenance (internal — not cited in the user manual): the console
is a headless device-class client and never a cookie-credentialed browser
session — it has no cookie jar. Tokens travel on the HTTP API as an
`Authorization` header and on the SyncPlay socket as the two-entry `bearer`
subprotocol; that carrier shape is permanent for device-class clients, not a
stopgap awaiting cookie custody (estate cookie-auth design, COOKIE-DESIGN
§2.1/§4.6, owner ruling D6c, 2026-11-05).

### `PosterLoader` (`src/Media/PosterLoader.php`)

Fetches poster images for a media item and tiles them using the active
render mode (half-block, sixel, etc.). Caches tiled images on disk per
mode, so switching modes re-tiles but a subsequent run is instant.

## How to Add a New Screen

A screen is (1) a `Model` class in `src/Screen/`, (2) an `Open…Msg` message
class in `src/Msg/`, and (3) one `dispatch()` arm plus one private `open…()`
helper in `App.php`. Screens never touch the App directly: they *return*
messages via `Cmd::send(...)`, and the runtime feeds them back into
`App::update()`.

### Step 1: Create the screen class

```php
<?php

// src/Screen/MyNewScreen.php — new file

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\MyDto;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\MyNewLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Model;
use SugarCraft\Core\SubscriptionCapable;

/**
 * Worked example modeled on src/Screen/RecommendationsScreen.php: fetch once
 * on init, render through the shared Chrome, Esc returns. A grid screen with a
 * loading skeleton would additionally `implements Loadable, Shimmering, Themed`
 * and `use ThemedScreen, ShimmeringScreen;` — see BooksScreen.php.
 */
final class MyNewScreen implements Model, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;

    private bool $loading = false;
    private ?string $data = null;

    public function __construct(
        private readonly ApiClient $api,
        private readonly int $cols = 80,
        private readonly int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        $this->loading = true;

        // A Cmd::promise's promise RESOLVES TO A MSG — the runtime delivers it
        // back through update(), which is how async results reach a screen.
        return Cmd::promise(fn (): PromiseInterface => $this->api->myEndpoint('example')
            ->then(static fn (MyDto $dto): Msg => new MyNewLoadedMsg($dto->name))
            ->catch(static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t('auth.session_expired'))
                : ShowToastMsg::error('Failed: ' . $e->getMessage())));
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        return match (true) {
            $msg instanceof KeyMsg => $this->handleKey($msg),
            $msg instanceof MyNewLoadedMsg => $this->onLoaded($msg->data),
            default => [$this, null],
        };
    }

    public function view(): string
    {
        $body = $this->data !== null
            ? "\n\n  {$this->data}\n"
            : "\n\n  Loading...\n";

        return Chrome::frame('My New Screen', $body, 'Esc  back', $this->cols, $this->rows, [], $this->theme());
    }

    /** @return array{self, null} */
    private function onLoaded(string $data): array
    {
        $this->loading = false;
        $this->data = $data;

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            // Esc does NOT pop the stack itself: the screen emits
            // NavigateBackMsg and the App's router pops (popScreen()).
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        return [$this, null];
    }
}
```

Notes on the contract (all derived from shipped code):

- `Loadable` is an **interface** declaring `isLoading(): bool`, not a trait —
  a screen cannot `use` it. Implement it only when the screen has a "first
  batch still fetching" state worth a shimmer; the App watches `isLoading()`
  and gates the animation tick itself (there is no `load()` hook — fetches
  are issued from `init()`/`update()` via `Cmd::promise`).
- `ThemedScreen` and `ShimmeringScreen` are **traits** that satisfy the
  `Themed`/`Shimmering` interfaces; the App supplies theme/phase to the top
  screen before each render via clone-mutate `with*()` copies.
- Mutable view state is `private` non-readonly and copied via `with*()`;
  injected collaborators are `readonly` promoted properties.

### Step 2: Register the message and the open handler in `App.php`

First the message classes in `src/Msg/` (plain value objects — copy an
existing one; `OpenStatsMsg` is the minimal shape):

```php
<?php

// src/Msg/OpenMyNewMsg.php — new file

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/** Open the "My New" screen — the App pushes a MyNewScreen onto the stack. */
final readonly class OpenMyNewMsg implements Msg
{
}
```

```php
<?php

// src/Msg/MyNewLoadedMsg.php — new file

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/** Async result consumed by MyNewScreen (the promise from its init()). */
final readonly class MyNewLoadedMsg implements Msg
{
    public function __construct(
        public string $data,
    ) {
    }
}
```

Name the destination on the `Route` enum (`src/Route.php` — a plain enum of
screens the App can display; there are no URLs):

```php
    case MyNew;
```

Then add the routing: one `instanceof` arm in the App's **private**
`dispatch()` router, and a private `open…()` helper that constructs the
screen with its dependencies, pushes the frame, and runs its `init()` cmd —
the exact shape every `open…()` in `App.php` has (see `openStats()`):

```php
// in dispatch():
if ($msg instanceof OpenMyNewMsg) {
    return $this->openMyNew();
}

// the opener:
/** @return array{App, ?\Closure} */
private function openMyNew(): array
{
    $screen = new MyNewScreen($this->api, $this->cols, $this->rows);

    return [$this->push(Route::MyNew, $screen), $screen->init()];
}
```

Back-navigation needs no work: the App's router already turns
`NavigateBackMsg` into `popScreen()` (which never empties the stack and calls
`teardown()` on the discarded frame if it is `Teardownable`).

### Step 3: Navigate to the screen

`dispatch()` is private to the App and unreachable from screens — a screen
opens the new screen by **returning a send command**, which the runtime feeds
back through `App::update()`:

```php
// inside the source screen's update()/handleKey():
return [$this, Cmd::send(new OpenMyNewMsg())];
```

Two other shipped producers of `Open…Msg`:

- the command palette — add `new PaletteAction('My New', new OpenMyNewMsg())`
  to the App's palette action list;
- App-side handlers — they call the private opener directly, e.g.
  `return $this->openMyNew();`.

### Step 4: Key bindings

Keys are handled in two places only:

- **Global keys** live in `App::dispatch()` and run BEFORE any screen sees
  them (Ctrl-C interrupt, Ctrl-K / `:` palette, `/` global search — skipped
  while the top screen `implements CapturesSlash`). Add a global key there.
- **Screen keys** live in the screen's `update()`/`handleKey()`: switch on
  `$msg->rune` for characters and `$msg->type` (`SugarCraft\Core\KeyType`)
  for named keys (Escape, arrows…). Return `Cmd::send(...)` to navigate or
  show a toast.

## Adding a New API Endpoint

### Step 1: Add the method to `ApiClient`

```php
/**
 * Fetch something.
 *
 * @return PromiseInterface<MyDto>
 */
public function myEndpoint(string $id): PromiseInterface
{
    return $this->authed('GET', '/api/v1/myendpoint/' . rawurlencode($id))
        ->then(static fn (array $data): MyDto => MyDto::fromArray(Coerce::map($data['item'] ?? null)));
}
```

(`authed()` is `ApiClient`'s private bearer-attaching, 401-refreshing request
helper; every typed endpoint method funnels through it.)

### Step 2: Create the DTO

```php
<?php

// src/Api/Dto/MyDto.php — new file

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

final class MyDto
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            id: Coerce::str($data['id'] ?? null),
            name: Coerce::str($data['name'] ?? null),
        );
    }
}
```

## Testing Strategy

```sh
vendor/bin/phpunit    # or: composer test
```

Tests live flat under `tests/` (`phpunit.xml.dist` points its suite at
`<directory>tests</directory>`) — screens in `tests/Screen/`, the shared
docs-truth pins in `tests/Docs/`. The video-decode tests self-skip when
ffmpeg is unavailable; the poster test synthesizes its own image with `gd`
and runs unconditionally.

### Static analysis

```sh
composer phpstan      # or: vendor/bin/phpstan analyse
```

PHPStan level 9 of 10 is enforced in CI for `src/`. There is no baseline
file and no `ignoreErrors` in either config; `src/` carries a single inline
`property.onlyWritten` suppression, catalogued with its per-site reason in
README.md ("Static analysis") and pinned against the tree by
`tests/Docs/StaticAnalysisClaimsDocsTest.php`. `tests/` is analysed separately
via `phpstan-tests.neon`.

### PHP CodeSniffer (PSR-12)

```sh
composer cs           # src/ via phpcs.xml + tests/ via phpcs-tests.xml
composer cs:fix       # phpcbf over the same two standards
```

### End-to-end / TUI testing

The TUI itself is not fully automated in the test suite. Manual testing with
`bin/phlix run --selftest` checks the full object graph wiring.

### Selftest

```sh
bin/phlix run --selftest
```

Runs without a TTY: verifies config loading, DI container wiring, and HTTP
reachability against the configured server.

### SyncPlay SPEC conformance vectors

The watch-party protocol has exactly one contract — the versioned
`phlix-syncplay` repo: `SPEC.md` is the wire law, `@phlix/syncplay` its
reference TypeScript implementation. The console (and roku) speak it through
hand ports, so the port layer is pinned to the SPEC TEXT, not to itself:
`tests/Unit/Api/SyncPlay/SpecConformanceTest.php` carries the §9 (server-derived
identity, echo-suppression scope, host-only command set) and §10 (reconnect
state-loss, ping pacing, pong ladder, advisory trust, recovery sequence)
golden vectors, each row citing its SPEC section; the §5 time-estimator
vectors already live in `TimeSyncTest`. Behavior-cure pins
(`SyncPlayYourIdAdoptionTest`, `SyncPlayPongValidationTest`,
`SyncPlayPlaybackCommandSelfEchoTest`, `SyncPlayHostGateRefusalTest`, …) stay
the unit layer; the conformance layer is the drift tripwire. Vectors the SPEC
mandates that the port does not implement (post-leave membership latch,
stale-replay stamp watermark) are recorded as named gap/divergence rows there
and in `docs/dev/syncplay-port-convergence.md`, which also carries the
extract-a-package vs vectors-only ADR (recommended: vectors-only) and the
map of which estate clients these vectors could later guard.

## Coding Standards

- **PSR-12** coding standard (enforced via PHP CodeSniffer: `phpcs.xml` for
  `src/`, `phpcs-tests.xml` for `tests/`)
- **PHPStan level 9** (strict types, no mixed, no nullable returns unless documented)
- All user-facing strings routed through `Lang::t()` / `Lang::_()` for i18n
- **Diagnostic-surface exemption:** two opt-in maintainer
  surfaces stay English and are deliberately **not** routed through `Lang`:
  the metrics HUD (`App::metricsLines()` — labels `Mem`, `Term`, `Route`,
  `Depth`, `Theme`, `Audio`, with the `idle`/`music`/`audiobook` `(paused)`
  audio states) and the doctor report headers (`Capabilities::report()` —
  'Phlix console — terminal capabilities', 'Render protocol', 'Protocol
  source', 'Color profile', 'TERM', 'Inside tmux', 'Supported image
  protocols:'). They name technical identifiers and protocol values that
  bug reports quote byte-for-byte to a maintainer, so translating them
  would put a locale between the reporter and the reader. If such a line
  ever grows prose a member reads by default, it has left the diagnostic
  surface and the routing rule applies again — the doctor report's two
  closing sentences are exactly that case and left the exemption:
  `doctor.survey_only` and `doctor.probe_hint`
  ride the catalog in all seven locales, routed whole-sentence through
  `Lang::t()` and re-wrapped by `Capabilities::report()` to the column
  the hand-set English held (en renders byte-identically), and
  `phlix doctor` installs the env locale chain before printing them.
  Catalog prose values follow
  one sentence-casing law: a value that renders as a standalone sentence
  or table description starts upper-case; mid-sentence interpolations
  (`parental.label_*`, `kind_*`), placeholders, shortcut legends and
  dropdown option labels stay lower-case unless the language demands
  otherwise (`keys.row.seek_cast_fast` was the post-rotation outlier,
  cured in all six Latin catalogs).
- User-facing account vocabulary is **sign in / sign out** everywhere: the
  catalogs (`auth.*`), the command-palette labels in `App::staticActions()`,
  and the docs all spell it the same way — do not mix in "log out"/"log in"
  for surfaces the user reads
- Docblocks where the contract is not obvious from the signature —
  types and names carry the rest (measured coverage is nowhere near
  "all public methods", so the guide no longer claims it)
- No `var_dump`, `print_r`, or debug output
- Promises are React\Promise — never `yield` (no async/await syntax)
- A Cmd returns `?Msg` or an `AsyncCmd` (`Cmd::promise`) — never a `\Generator`; the Program does not drive generators

## Debugging

### Render a single poster to see the raw ANSI output

```sh
bin/phlix poster /path/to/image.jpg 40 --mode=halfblock | cat -v
```

(`--mode` accepts `auto`, `halfblock`, `quarterblock`, `ascii`, `ansi256`,
`truecolor`, `sixel`, `kitty`, `iterm2`; `run`/`poster` additionally
resolve the sugar-image aliases `half`, `ansi`, `quarter` and the external
`chafa` renderer, which `frame` rejects as a usage error — its renderers
are sugar-video's, which know only the nine canonical names. Forms:
`--mode=NAME`, `--mode NAME`, or a bare NAME as the last argument to
run/poster/frame.)

### Trace message dispatch

Add `error_log()` in `App.php`'s `dispatch()` arms temporarily.

### Check terminal capabilities

```sh
bin/phlix doctor
```

### Environment variables

There is no request-tracing env var. The `PHLIX_*` variables the client reads
are `PHLIX_SERVER_URL` (server override for `run`) and
`PHLIX_POSTER_CACHE_ENTRIES` (disk-cache size). The `watch` relay entrypoint
additionally reads `PHLIX_HUB_URL`, `PHLIX_HUB_SERVER_ID`, `PHLIX_HUB_TOKEN`,
and `PHLIX_RELAY_TOKEN`. `NO_MOTION` or `PHLIX_NO_ANIMATION` set to any non-empty value
other than `0`/`false`/`no`/`off` (trimmed, case-insensitive) freezes the loading-skeleton
shimmer into a static placeholder (`Ui\Motion`); `NO_MOTION=false` still animates. The
pair has a persisted twin: `"no_motion": true` in `config.json` (`Config::$noMotion`,
honoured by the App's shimmer gate and outranking the env pair). Inside
`src/`, `PHLIX_POSTER_CONCURRENCY` caps
concurrent poster fetches (`PosterLoader::concurrencyLimit()`, default 6)
and `PHLIX_DOWNLOAD_DIR` sets the download target directory
(`DownloadService::resolveDownloadDir()`, default `~/Downloads`).
`PHLIX_SYNCPLAY_WS_SCHEME` (`ws` or `wss`) forces the SyncPlay WebSocket dial
scheme, overriding the https/http inference — the escape hatch for a
plaintext-only :8097 worker; it takes precedence over the `syncplay_ws_scheme`
config knob (`SyncPlayService`). `PHLIX_TLS_CA_BUNDLE` pins a CA
bundle file for TLS verification (`BrowserTransport::ENV_TLS_CA_BUNDLE`; the env
value beats the constructor parameter — the explicit-TLS-pin leg of f66d58d).
`PHLIX_ADMIN_DEADLINE_SECONDS` sets the per-request deadline (seconds) the admin
rails are built with (`AdminClientFactory::ENV_DEADLINE_SECONDS`, default 30;
a stalled admin request now rejects with a typed
timeout before the loop watchdog ends the spinner, and `0` removes the
client-side bound). `PHLIX_ERROR_LOG_MAX_BYTES` caps the size of the boot
redirect's error log (`App::redirectErrorLogOffTty()`, default 1048576);
a log past the cap is truncated on boot to its
newest complete lines under a rotation banner. To see
API traffic, log temporarily in `BrowserTransport.php`.

## Backlog

- **Quick-connect pairing (connect by code).** The server's keyboardless
  sign-in family — `POST /api/v1/auth/quick-connect/initiate`,
  `GET /api/v1/auth/quick-connect/{code}/status`,
  `POST /api/v1/auth/quick-connect/{code}/approve`,
  `POST /api/v1/auth/quick-connect/{code}/token`, plus
  `GET /api/v1/auth/identities` — is advertised by the vendored route
  manifest (`tests/fixtures/server-route-manifest.json`) but has zero
  callers in `src/`. The flow is a web/TV-surface affordance today: a code
  is shown on the unsigned-in device and approved from a signed-in
  companion. A console implementation (code display at the sign-in prompt,
  or a companion approve screen) is the natural join path for a terminal
  with no comfortable keyboard, but it is unfunded; the gap is disclosed in
  `docs/clients/console.md` ("Connect by code — web/TV only today") and
  honestly noted in `src/Api/ApiClient.php`. This row is the deliberately-
  deferred documentation branch of finding phlix-console-once-063; building
  the flow needs an owner funding decision, not just an executor.
- **User-side Live TV screen (watching).** The only Live TV surface today is
  the admin management screen (`src/Screen/AdminLiveTvScreen.php`): tuners,
  channels, guide, recording schedules and series rules. Listing recordings
  is not playing them — no console caller consumes the server's user-side
  stream routes. The server side already exists: the vendored route manifest
  (`tests/fixtures/server-route-manifest.json`) advertises
  `GET /livetv/recording/{id}/stream` and the
  `/livetv/timeshift/{sessionId}/...` stream/segment routes. A user screen
  (channel list, guide browse, recording playback) would build on those.
  This row is the deliberately-unfunded watch branch of finding
  phlix-console-once-023; the scope is documented in
  `docs/clients/console.md` (Administration keys).

## Resources

- [SugarCraft docs](https://sugarcraft.github.io/)
- [ReactPHP](https://reactphp.org/) — async PHP primitives
- [PHPStan](https://phpstan.org/) — static analysis
- [PHPUnit](https://phpunit.de/) — testing
