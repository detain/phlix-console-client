# Phlix Console Client

A full-window terminal (TUI) client for Phlix — browse your media libraries,
view posters, explore series and episode detail, search, and play video
directly in your terminal.

## Overview

The console client connects to a Phlix server and renders posters and video
using terminal graphics protocols. It supports multiple render modes so it
works in both graphics-capable terminals (sixel, kitty, iTerm2) and any
terminal via Unicode/ANSI cell rendering.

**Key features:**

- Browse all library types: movies, TV shows, music, books, audiobooks, photos
- Poster grid with virtualized scrolling, filtering, and A–Z jump
- Continue-watching progress bar on a poster card for any title you have
  started — the bar appears under the title only when the server sent resume
  state for that item
- Series → season → episode drill-down with a breadcrumb trail
- Media detail screen with cast, a scrollable synopsis, and a "More Like This"
  rail of similar titles
- In-terminal video player with subtitle support and chapter markers
- In-player track pickers for the audio, subtitle, and chapter tracks an item
  exposes, plus a quality selector during transcoded playback
- SyncPlay watch groups: create or join a group from the player — the group's
  play / pause / seek commands drive your playback, with a live sync overlay
- In-player sleep timer (15 / 30 / 45 / 60 / 90 / 120 min presets; playback
  pauses when the countdown expires)
- Music and audiobook playback with progress saving
- Item downloads to disk from the media detail screen (`d`); book detail
  offers a copyable download URL to open in a browser or e-reader
- Full admin panel access (when signed in as admin)
- Command palette for quick actions
- Global search (`/`)
- Chromecast / DLNA / AirPlay / Roku casting

## Where does this fit? (server, hub, relay)

Phlix deployments have two kinds of backends and one channel between them:

- **Server** — your media server: the machine that holds the library and
  serves authentication, metadata and playback. The console connects to a
  server directly for everything it shows.
- **Hub** — an optional coordination server that links several servers and
  federates them with other people's hubs. A hub stores no media. The
  hub-facing screens spell out their direction: **Shared With Me** is
  incoming library shares (what other hubs have shared toward you),
  **Federation Shares** is outgoing ones (what your hub has shared away),
  and **Invite Links** mints the tokens that grant other people access.
- **Relay** — the WebSocket tunnel a hub uses to reach your server without
  a public address. The console is on the receiving end of it: `bin/phlix
  watch` runs on a server, listens on the relay, and prints the play request
  the TUI would open (see [Hub relay consumer (`watch`)](#hub-relay-consumer-watch)).

The player's **SyncPlay watch groups** are unrelated to all of this: they
talk to your server's own sync endpoint, not to a hub.

## Installation

> Front door first: the repository [README](../../README.md#install) carries the
> same install steps in the short form GitHub readers arrive at; this section is
> the manual's full version. The pages are not word-identical — they are
> maintained against the same scripts, so a changed install step changes on
> both pages in the same commit.

Step 0 before either route below: **You need PHP 8.3+ with `ext-gd`,
`ext-mbstring`, `ext-intl`, `ext-json` and `ext-ffi` installed** (plus
`ext-curl` for the `doctor` / `run --selftest` reachability probes and
`watch`'s hub relay-token mint; the enforced set with reasons is in the
README's [Requirements](../../README.md#requirements)). The published PHAR
ships no extension preflight: the baked box check is disabled in
`box.json`, though composer's PHP-version `platform_check.php` still ships
inside it and enforces the 8.3 floor. A missing extension therefore surfaces
as a runtime failure of the feature that needs it rather than a refusal to
start — see
[The PHAR exits immediately about missing requirements](#the-phar-exits-immediately-about-missing-requirements)
below.

**OS support:** `ext-pcntl` is **POSIX-only**; the optional `posix`
extension rides the same platforms, so a source install requires Linux,
macOS or WSL. On Windows the supported posture is the published PHAR or a
source install inside WSL — bare-Windows `composer install` is not
supported.

### PHAR (for end users)

There are two download paths and the durable one is preferred:

- **Versioned release (preferred).** Every push of a `v*.*.*` tag publishes an
  immutable GitHub Release, so the assets sit at a permanent
  `https://github.com/detain/phlix-console-client/releases/download/vX.Y.Z/phlix.phar`
  URL (plus `SHA256SUMS`). No version tag has been cut yet — until the first
  one lands, this path has nothing to download.
- **Rolling `latest` (what works today).** CI publishes a **rolling pre-built
  PHAR** of the tip of `master` on every push, carried as an asset of the
  GitHub Release tagged `latest` — marked **prerelease**, and mutable by
  design: each master push verifies the fresh artifacts, then deletes and
  republishes `latest` around the new commit. GitHub's `/releases/latest`
  shortlink deliberately excludes prereleases, so `releases/latest/download/...`
  URLs **404** — download from the `latest` **tag** path instead.

The commands below are verified against the live rolling release; swap
`latest/` for `vX.Y.Z/` once a versioned release exists:

```sh
# Download the rolling master-build PHAR (tag path — not releases/latest)
curl -fsSL https://github.com/detain/phlix-console-client/releases/download/latest/phlix.phar -o phlix.phar

# Fetch the checksums file (the asset is named SHA256SUMS, no .txt)
curl -fsSL https://github.com/detain/phlix-console-client/releases/download/latest/SHA256SUMS -o SHA256SUMS

# Verify BEFORE installing — run it in the directory the download landed in
# (Linux; on macOS use `shasum -a 256 -c SHA256SUMS`)
sha256sum -c SHA256SUMS

# Only once that passes: make it executable
chmod +x phlix.phar

# Run it (first run prompts for server URL)
./phlix.phar run

# Or install to PATH
sudo mv phlix.phar /usr/local/bin/phlix
phlix run
```

Verification is ordered, not optional: `sha256sum -c SHA256SUMS` checks the files
named in `SHA256SUMS` **in the current directory**. Running it after `chmod` /
`sudo mv` therefore verifies a file that is no longer where it was downloaded
(it fails with "No such file") — by then the unverified PHAR is already
installed.

**PHAR requirements:**

- PHP ≥ 8.3 with ext-gd, ext-mbstring, ext-intl, ext-ffi, ext-json (composer
  enforces these at install; a PHAR skips that check, so at runtime they are
  on you). `ext-ffi` is a hard runtime dependency: sugar-pty drives the
  terminal through it, so without it the client dies at boot. ext-curl additionally powers the `doctor` / `run --selftest`
  reachability probes and `watch`'s hub relay-token mint (without it `watch`
  needs an explicit relay token via env or `--relay-token-stdin`). `ext-pcntl` is composer-enforced (soft
  only in PHAR): every pcntl call is `function_exists()`-guarded, so a PHAR
  on a PHP without it still runs but loses the exit-signal teardown (ffplay/
  ffmpeg children can outlive a `kill` or a closed terminal) and Ctrl-Z
  suspend. `posix` is optional (Ctrl-Z suspend, fork-based test harness).
- ffmpeg + ffprobe (video frame extraction)
- ffplay or mpv (for audio playback)
- A terminal with sixel/kitty/iTerm2 support (or `--mode=halfblock` fallback)

### Building the PHAR from source

`scripts/build-phar.sh` resolves the `box` binary from `PATH`, falling back to
a pinned, digest-verified download, so no separate box install step is needed
(`humbug/box` is deliberately *not* a composer dependency: its `replace` of
symfony/polyfill-php80 double-claims the root dedupe entry and would make
dev-inclusive installs of the lock fail):

```sh
composer install
./scripts/build-phar.sh
# Output: build/phlix.phar
# Building needs phar.readonly=0 (CI sets it); box reports a clear error
# if your PHP has it enabled.
```

### Composer (for development)

Clone over HTTPS (no SSH key needed) and run from the checkout:

```sh
git clone https://github.com/detain/phlix-console-client.git
cd phlix-console-client
composer install
bin/phlix run    # needs a real TTY; first run asks for your server URL
```

(Examples below run `bin/phlix …`, the checkout layout; a PATH-installed PHAR
takes the same commands as `phlix …`. `composer install` enforces the Step 0
PHP version and extensions at the platform check, so a source install reports
a missing piece there rather than at boot.)

## Configuration

### Config directory

The client stores configuration in:

- `$XDG_CONFIG_HOME/phlix/` whenever `XDG_CONFIG_HOME` is set — on every platform
- otherwise `~/.config/phlix/` — the home anchor is `HOME`, or `%USERPROFILE%`
  on Windows when `HOME` is unset

If none of `XDG_CONFIG_HOME`, `HOME` or `USERPROFILE` resolves, the console
refuses to fall back to the shared system temp directory: `Config::dir()`
throws a `RuntimeException` ("No config home: none of XDG_CONFIG_HOME, HOME or
USERPROFILE resolves, and the console refuses to fall back to the shared temp
dir — bearer credentials do not belong there"). There is deliberately no
temp fallback. The old `sys_get_temp_dir()` leg minted the whole credential
vault (config, tokens, device id) inside world-reachable `/tmp` under
env-stripped invocations (cron, some systemd units, container shells). The
absence of a home anchor is now a loud refusal naming the three settable
anchors, not a silent downgrade.

Within that directory:

| File | Purpose |
| --- | --- |
| `config.json` | `schema` (the document version marker every save writes; a file written before the marker existed loads as version 1, and one marked HIGHER than this client understands is refused loud — defaults plus a boot/doctor warning, the file left untouched and never down-migrated on load), server entries, active server, theme, slideshow interval, `syncplay_ws_scheme` (explicit `ws`/`wss` override for the SyncPlay dial; unset infers from the server URL), `no_motion` (boolean — the persisted twin of the `NO_MOTION`/`PHLIX_NO_ANIMATION` reduced-motion opt-out; `true` freezes the loading-skeleton shimmer, and beats the environment pair when set), `pending_revocations` (retry queue for token revocations whose local delete landed but whose server revoke was never confirmed — drained at next boot; each row names its bearer by a SHA-256 `token_ref` fingerprint and NEVER the bearer itself, so a config backup cannot leak a live credential — the secret stays in `token.json` and the drain resolves it from there, parking a raw legacy row's bearer on first honour; a row whose vault secret is already gone is dropped at boot with a warning. Each row also carries an `added_at` epoch, a timestamp-less legacy row is stamped at first sight, and rows older than the disclosed 30-day window are dropped at boot with a warning) — render mode is NOT stored here; it is chosen per invocation with `--mode` (see Render modes) |
| `token.json` | Auth tokens (access + refresh, keyed by server id), plus the parked bearer behind each queued `pending_revocations` row (its own `revocations` section, present only while something is queued) |
| `posters/` | Poster image cache (tiled per render mode) |

Token custody is **device-class by design, not a deferred step**: the
console is a headless device-class client and never a cookie-credentialed
browser session — it has no cookie jar. The tokens in `token.json` travel on
the HTTP API as an `Authorization` header and on the SyncPlay socket as the
two-entry `bearer` subprotocol (see `ws_port` below): that carrier shape is
permanent for device-class clients, not a stopgap awaiting cookie custody.

#### Server entries (`config.json` → `servers[]`)

| Key | Default | Description |
| --- | --- | --- |
| `id` | generated | Opaque 32-hex entry identifier |
| `label` | `Server` | Name shown in the server switcher |
| `url` | — | API base URL (e.g. `https://host:8096` or, on a LAN, `http://192.168.1.20:8096` — the HTTP worker) |
| `hub_id` | unset | Hub this server belongs to (relay/remote features) |
| `ws_port` | `8097` | Dedicated SyncPlay WebSocket port: the client dials `ws(s)://{host}:{ws_port}/api/v1/syncplay/ws` — the group is addressed inside the join frames, never in the dial URL — and carries the JWT in the `Sec-WebSocket-Protocol: bearer, <jwt>` handshake header (never in the URL). Keep the stock `8097` — the `:8096` HTTP worker never upgrades WebSockets. The `:8097` worker may serve plaintext only; if a `wss://` dial (https server URL) fails at the TLS layer, set the top-level `syncplay_ws_scheme` knob to `ws` — or `PHLIX_SYNCPLAY_WS_SCHEME=ws` — to force the scheme. |

#### Insecure (`http://`) servers

An `http://` URL stays accepted — LAN and dev servers are a real user's
reality — but it is never silent: the setup and add-server forms warn while you
type one, saving one fires a warning toast, saved entries carry a `⚠` mark in
the server switcher, and the Sign-up screen repeats the exposure where the
password is about to be typed. While an `http://` server is active, every
ordinary frame carries an `⚠ insecure http` banner on its top border — the
banner is the single owner of that warning, so the Login screen shows it only
there, not again in its body. Login
passwords and session tokens on such a connection travel unencrypted; prefer
`https://` anywhere the wire is not wholly under your control.

### Environment variables

Every variable below is read from the process environment (`getenv`). A
`PHLIX_*` one, where it exists, takes precedence over the stored `config.json`
value; the un-prefixed colour and glyph knobs at the foot of the table are
terminal conventions the client honours rather than phlix settings, and they
have no `config.json` counterpart at all — `NO_MOTION` is the exception that
proves the rule: it keeps its env spelling AND gained a persisted twin
(`"no_motion": true`, where the file knob outranks the env pair). The
diagnostics commands probe over
HTTP with fixed timeouts (10 s in `doctor`, 20 s in `run --selftest`).

| Variable | Default | Description |
| --- | --- | --- |
| `PHLIX_SERVER_URL` | from config | Override the server URL (useful for CI/testing). An env-overridden run is **roster-UNBOUND**: it is attributed to no `config.json` server entry, so it never reads and never writes that entry's keyed token slot — a token you hold for the roster server is not reused here, and you must log in against the env URL. Whatever credential the run does obtain lands in the single unattributed legacy slot in `token.json`, which every unbound run shares **regardless of URL**: two different `PHLIX_SERVER_URL` values get one slot, not one each, so a bundle minted for the first is offered to the second and a rejected token there retires it for both |
| `PHLIX_POSTER_CACHE_ENTRIES` | `16384` | Max poster cache entries |
| `PHLIX_POSTER_CONCURRENCY` | `6` | Max posters fetched simultaneously |
| `PHLIX_DOWNLOAD_DIR` | `~/Downloads` | Where downloads are saved (`~`, `$VAR` and `${VAR}` are expanded) |
| `PHLIX_ERROR_LOG_MAX_BYTES` | `1048576` | Size cap (bytes) for the diagnostics error log the client writes under its log directory at every boot: a log past the cap is truncated to its newest complete lines under a rotation banner, and the result never exceeds the cap. A value that is not a positive integer falls back to the default |
| `PHLIX_HUB_URL` | — | `watch`: hub base URL (preferred over `--hub`) |
| `PHLIX_HUB_SERVER_ID` | — | `watch`: hub-side server id — the id the hub assigns your server when it pairs (list yours with `GET /api/v1/me/servers` on the hub; preferred over `--server-id`) |
| `PHLIX_HUB_TOKEN` | — | `watch`: hub user access token used to mint relay tokens (the `--hub-token` flag was removed) |
| `PHLIX_RELAY_TOKEN` | — | `watch`: ready-made relay token, skips minting (the `--relay-token` flag was removed) |
| `PHLIX_SYNCPLAY_WS_SCHEME` | from config | Force the SyncPlay WebSocket dial scheme (`ws` or `wss`), overriding the https/http inference and the `syncplay_ws_scheme` config value; a malformed value refuses to start the service rather than dial silently |
| `NO_MOTION` / `PHLIX_NO_ANIMATION` | unset | Reduced-motion opt-out — either variable set to any non-empty value other than `0`, `false`, `no` or `off` stops the loading-skeleton shimmer everywhere: every skeleton renders as a static placeholder and the app never arms the animation tick. `NO_MOTION` is the community-standard name and `PHLIX_NO_ANIMATION` its `PHLIX_`-namespaced twin; the same opt-out persists in `config.json` as `no_motion: true` (the file knob outranks the environment pair — see the reduced-motion note under "Accessibility and basic terminals") |
| `FORCE_COLOR` | unset | Colour force declaration, chain step 2 (chalk/support-colors convention): a non-empty `true`/`yes`/`on` or a number `>=3` pins truecolor, `2` pins ansi256, `1` pins ansi, and any other spelling (`0`, `false`, `off`, …) asks for the colorless rung — colour dropped, decoration kept. An empty value is treated as unset. It outranks `NO_COLOR`: this is an active "give me colour anyway", `NO_COLOR` a passive preference |
| `CLICOLOR_FORCE` | unset | Colour force declaration, chain step 1 — the highest env leg there is. Set to any non-empty value other than `0` and the client renders truecolor whatever else the environment claims, `NO_COLOR` and `TERM=dumb` included. `phlix run --force-color` feeds this same leg in-process without mutating the real environment, so a child process never inherits a dishonest picture |
| `PHX_TERMINAL` | unset | Override `TERM` for the whole detection — the colour arm and the `run` basic-terminal gate share one verdict, so `PHX_TERMINAL=xterm-256color` both restores colour and clears a `TERM=dumb` refusal, while `PHX_TERMINAL=dumb` reproduces one on a machine that has none. An empty value is ignored and the real `TERM` stands. Read once per process and cached with the colour chain |
| `PHX_GLYPHS` | unset | Owner override for the glyph ladder, read before any locale variable: `ascii` forces the ASCII substitutes for every mapped glyph (`↵` → `Enter`, ` … ` → ` ... `), `unicode` pins the real glyphs whatever the locale claims, and any other value is ignored so the `LC_ALL` → `LC_CTYPE` → `LANG` ladder decides. Read once per process and cached (see the character-set note under "Render modes") |

## Languages

The interface ships seven catalogs: English (`en`), German (`de`), Spanish
(`es`), French (`fr`), Italian (`it`), Japanese (`ja`) and Brazilian
Portuguese (`pt-br`). The locale is picked at launch from the environment
chain `LC_ALL` → `LC_MESSAGES` → `LANG`, so

```bash
LC_ALL=de_DE.UTF-8 phlix run
```

runs the German UI. Region and encoding suffixes are normalized
(`pt_BR.UTF-8` → `pt-br`), anything unsupported falls back to English, and a
locale that lags the English catalog degrades per key to English rather than
rendering blanks.

Coverage is **partial**, and the split is by surface, not by language:
the catalogs carry the media **detail** screens, the player hint line, the
grid filter bar, the "For You" recommendations, the SyncPlay error sentences
and the shared error/session arms (an expired sign-in localizes everywhere it
can strike), the sign-in, registration, settings and server-management
screens (`auth.*`, `settings.*`, `server.*` keys), and the body/count/loading
lines of the browsable and playable surfaces — the library grid and search
localize their loading, item-count and toast copy, while the playlists,
favorites and watch-history screens localize the shared session/error
sentences. The frame titles and footer key hints of those browse screens are
not catalog keys and still render English. Still-rendered-English surfaces:
the album and photo-album screens, the hub-sharing screens (shared-with-me,
invite links, federation shares) and the typed-confirm prompts; on the
localized surfaces a few field labels and hints still predate their screen's
full conversion. The authoritative per-screen list lives in [the i18n
guide](../i18n.md) under "Remaining Screens".

The contributor-side story (adding screens, adding locales)
is in [the i18n guide](../i18n.md).

## Usage

### Starting the client

```sh
# From source
bin/phlix run

# From PHAR
./phlix.phar run

# Force a specific render mode
bin/phlix run --mode=sixel
```

The first run asks for your Phlix server URL, then presents a sign-in prompt.
On subsequent runs the stored tokens are used automatically. If you don't have
an account on that server yet, press `s` at the sign-in prompt to open the
**Register** form and sign up in place (username, email, password — sent to
`POST /api/v1/auth/register`); a server that requires approval reports your
account as pending, and one with signups disabled says so.

**First sign-up on a brand-new server wins the admin election:** the server's
first registered account becomes an active admin automatically, whatever its
signup mode is, and every later self-service sign-up then waits for that
admin's approval (the shipped default). So when you set up a fresh server,
register from here first — see step 2 of the server quickstart,
[Create the admin account](https://github.com/detain/phlix-server/blob/master/docs/user/quickstart.md#2-create-the-admin-account).

**Connect by code — web/TV only today.** Other Phlix surfaces offer a
quick-connect pairing flow for keyboardless sign-in: the unsigned-in device
shows a short code and a companion where you are already signed in approves
it (the server's `/api/v1/auth/quick-connect*` family). The terminal does
**not** implement that flow — neither the code display nor the companion
approve leg — so the console signs in only with username/email and password
(or `s` to register, above). This is a documented gap, not a hidden one;
the backlog row in the developer guide tracks it.

### Command inventory

| Command | What it does |
| --- | --- |
| `run [--mode=NAME] [--selftest] [--force-color]` | Launch the full-window app (needs a TTY). `--selftest` walks the wiring ladder headless and exits — config loaded, object graph wired (container build, boot, player factory), server reachable over HTTP, response JSON decoded. There is no renderer rung. `--force-color` pins full colour and bypasses the basic-TERM start refusal; it takes no value — `--force-color=…` is a usage error (exit 2). See [Accessibility and basic terminals](#accessibility-and-basic-terminals). |
| `watch [--hub URL] [--server-id ID] [--hub-token-stdin \| --relay-token-stdin] [--once] [--timeout SECS]` | Consume hub-relay `play_media` deliveries, headless (see below). `--hub-token-stdin` reads a hub user access token from STDIN and `--relay-token-stdin` a ready-made relay token; they are the only flag carriers for a secret (the argv forms `--hub-token` / `--relay-token` were removed — CWE-214), at most one of them may be given, and neither takes a value. |
| `doctor [--probe]` | Print terminal, extension (gd/intl/mbstring/ffi/json/curl/pcntl), ffmpeg/ffprobe/ffplay/mpv PATH, colour, config and server diagnostics; `--probe` opts into the live DA1/XTWINOPS terminal query (writes escape sequences to the terminal); also names the token and poster-cache paths to remove. On Windows each candidate is probed with every PATHEXT suffix, so an `ffmpeg.exe` on PATH reports as found. |
| `poster <image> [w] [h]` | Render one image at a cell size and exit — graphics-protocol probe. |
| `frame <video\|gif> [n] [cols] [rows]` | Decode N video frames to ANSI and exit. |
| `version` (`-V` / `--version`) | Print the client version stamp. |
| `help` (`-h` / `--help`) | Print the full usage text. |

Exit codes: `0` success, `1` runtime failure (unreachable server, bad
token, playback error), `2` usage error (unknown command or mode — `help`
and `version` never exit 2, they are the recovery path).

### Hub relay consumer (`watch`)

`bin/phlix watch` connects to the hub relay and prints delivered
`play_media` requests — the play request the TUI would open (`phlix run` is
the playback surface) — headless, no TTY required. It needs
the hub URL, the hub-side server id, and a token (a ready-made relay token,
or a hub user access token it exchanges for one on each connect).

Bearer/JWT secrets have a carrier ladder, safest first:

```sh
# 1. Environment (preferred — invisible to ps(1))
PHLIX_HUB_URL=https://hub.example PHLIX_HUB_SERVER_ID=srv-7 \
PHLIX_HUB_TOKEN="$TOKEN" bin/phlix watch

# 2. STDIN (for scripts/wrappers that already hold the token)
bin/phlix watch --hub https://hub.example --server-id srv-7 \
    --relay-token-stdin < /run/secrets/relay_token

# 3. Literal argv (--hub-token / --relay-token) — REMOVED: exits 2 with a
#    migration hint. Use 1 or 2.
```

Why the ladder exists (CWE-214): a secret passed as a command-line
argument is visible in `ps(1)` / `/proc/<pid>/cmdline` to every local user
for the whole life of the process, and stays in shell history. The
`--hub-token` / `--relay-token` flags were therefore removed: passing one
is rejected with a usage error (exit 2) naming the env and STDIN
replacements. (`--hub-token-stdin` / `--relay-token-stdin` read the
whole of STDIN as the token, trailing newline trimmed.)

`--once` is the one-shot form of the same consumer: `watch` waits for a single
`play_media` command, prints it, and exits; `--timeout SECS` (default 30)
bounds that wait. Exit codes: 0 = a command was received and printed, 1 = the run ended
without one (the connection failed, or a `--once` wait timed out), 2 = usage
error (bad flag or value).

### Render modes

Render modes control how posters and images are displayed. The mode is a
per-invocation choice — the `--mode` flag at launch (see Usage). It is never
stored in `config.json` and does not persist across launches:

**Cell modes** (tile as coloured text — work in any terminal that speaks UTF-8):

| Mode | Description |
| --- | --- |
| `halfblock` | 24-bit colour half-block characters (▀). Last-resort fallback when no graphics protocol answers. |
| `quarterblock` | Denser quarter-block characters (▘▝▖▗) |
| `ascii` | Monochrome character ramp |
| `ansi256` | 256-colour character ramp |
| `truecolor` | 24-bit-colour character ramp |

**Graphics modes** (real images — require terminal support):

| Mode | Description |
| --- | --- |
| `sixel` | Sixel protocol (most compatible graphics mode) |
| `kitty` | Kitty protocol |
| `iterm2` | iTerm2 inline images |

The tables list canonical names. `auto` — also the default when no mode is
given — means different things per command: `run` and `poster` resolve it to
the universal half-block cell renderer with **no terminal probe** (the safe
default; graphics protocols are an explicit `--mode=sixel`/`--mode=kitty`/
`--mode=iterm2` away), while `frame` probes the terminal through sugar-video
and picks the best mode it detects. `run` and `poster` additionally resolve
the sugar-image aliases `half`/`ansi` (≡ `halfblock`), `quarter`
(≡ `quarterblock`) and `chafa`; `frame` renders through sugar-video's own
vocabulary and takes the nine canonical names only — it rejects those four
aliases in `--mode` form (exit 2), and a bare trailing name outside its set
is never consumed as a mode — the token stays a plain argument and the command
silently keeps its default mode. Forms:
`--mode=NAME`, `--mode NAME`, or a bare `NAME` as the final argument to
`run`/`poster`/`frame` — the bare form counts only names that command accepts.

A note on the character set: "universal" above means colour and protocol
reach, not glyph reach. The UI's punctuation vocabulary — the Enter mark
(`↵`, and the legacy `⏎` the catalogs still carry), the arrows (`↑↓←→`),
the favorite `♥`, the play/selection `▶`, the resume `↺`, the `·`/`–`
separators, the middle-elision ` … ` and the skeleton fill `░` — is
non-ASCII, and it is not left to the terminal's mercy: on a locale that
positively reports no Unicode the hint composer substitutes an ASCII form
for every one of them (`↵  open` arrives as `Enter  open`, ` … ` as
` ... `). The size notice of the too-small frame (`12×4<20×9`) rides the
same table, so a plain terminal reads `12x4<20x9`. The substitutes live in
one table, `Theme::GLYPH_FALLBACKS` (fourteen entries), consulted at the
single composition choke point in `Chrome` — screens keep their Unicode
hint constants, and on a Unicode terminal the bytes emitted are identical
to the source.

The locale is a ladder, not a demand. `PHX_GLYPHS` is read first: `ascii`
forces the substitutes, `unicode` pins the real glyphs whatever the
environment claims, and any other value is ignored. Otherwise the first
non-empty of `LC_ALL`, `LC_CTYPE`, `LANG` decides — POSIX precedence, not
a union — and suppression requires POSITIVE evidence of a non-Unicode
charset: the exact `C`/`POSIX` locale, or a locale naming an explicit
non-UTF-8 codeset (`en_US.ISO-8859-1`). Unset or empty values, a bare
language tag (`de_DE`) and `C.UTF-8` all keep the full glyphs, so no
locale setting is required to run the client — a UTF-8 locale is simply
the case where the ladder never fires. The verdict is read once per
process and cached, exactly like the colour chain.

What the table does not carry: the poster block ramp (`▀ ▘▝▖▗`), which is
mode-switched rather than locale-switched — `--mode=ascii` renders the
**poster ramp** in pure ASCII — and the rating stars (`★☆½`), the
breadcrumb and command-palette separator `›` and the box-drawing overlay
borders (`┌ ─ │ └`), which still follow the terminal's character set.
Residual coverage of those glyphs is a tracked follow-up.[^glyph-residual]

```sh
# List what your terminal supports
bin/phlix doctor

# Same, but actively query the terminal (writes escape sequences to it)
bin/phlix doctor --probe

# Force halfblock mode explicitly
bin/phlix run --mode=halfblock

# Render a single image at 40 cells wide
bin/phlix poster /path/to/poster.jpg 40
```

### Accessibility and basic terminals

The client settles every colour question through the sugar-colorprofile
detection chain, which reads a whole ladder of terminal-convention variables
(`CLICOLOR_FORCE`, `FORCE_COLOR`, `NO_COLOR`, `CLICOLOR`, `TERM`, `COLORTERM`,
`TERM_PROGRAM`, `WT_SESSION`, `GOOGLE_CLOUD_SHELL`, `TMUX`, `STY`) once per
process before any colour is emitted, and honours the verdict across every
styled surface (header brand, status hints, rating stars, badges, danger
marks, cast-avatar fields). The full precedence ladder is in the environment
table above; the two suppression signals an accessibility-minded operator
reaches for, and the `TERM` cases that decide whether `phlix run` starts at
all, are these:

| Signal | Effect |
| --- | --- |
| `NO_COLOR` set to **any non-empty value** | Colour drops out entirely — text and layout unchanged. A literal `NO_COLOR=0` still disables (the convention is presence-based; an empty value does **not** disable). |
| `TERM=dumb` or `TERM=unknown` | **`phlix run` refuses to start** (exit 2, `Error: phlix run needs a full-screen terminal (TERM=dumb)`, with the fix and the `phlix run --selftest` headless hint); `--force-color` pins full colour and overrides the refusal. Wherever the styling layer is reached outside the full-window app, these two names suppress colour too. Set `TERM` to your terminal's real type (e.g. `TERM=xterm-256color phlix run`). |
| `TERM` unset or empty | Not refused — the sugar-colorprofile detection chain floors the missing name onto its colorless default (level `ascii`, source `fallback:default`), so `phlix run` starts with colour dropped while bold/faint/reverse decoration survives. |

`NO_COLOR` suppression is colour-only by design: the structural attributes —
**bold** emphasis, faint avatar initials, reverse-video selection cursor —
survive, so what is selected and what is emphasized stays visible without any
palette. The default theme (Nocturne) keeps all **chrome** colourless — the
header brand and status hints emit plain text — while **content widgets**
(rating stars, recommendation badges, card titles, the clear-rating mark,
cast-avatar backgrounds) carry the historical palette. Under `NO_COLOR` those
widget colours drop to attribute-only output too (the bold emphasis on stars,
badges and the danger mark survives). The honest statement about assistive
tech is narrower: a screen reader consumes the character grid, not the
styling, so on the plain text tiers it reads the same labels and layout with
or without a palette — while every surviving cue (hue, bold, reverse video)
remains a visual signal it never receives. The graphics poster tiers are
visual-only by nature: `halfblock` shading and the sixel/kitty/iTerm2
protocols paint posters as block glyphs or inline-image escapes that carry no
readable text at all. A basic `TERM` is different: a line-mode
terminal cannot interpret the full-window renderer's cursor-positioning and
alternate-screen stream. Dropping colour alone would still leave escape
garbage on screen, which is why `phlix run` refuses the terminal names that
cannot address a screen outright rather than painting a degraded screen. The
refusal covers exactly two: `TERM=dumb` (line-mode terminals — Emacs
`M-x shell`, `ed`-style linters, some `screen` sessions) and `TERM=unknown`
(ncurses' fallback name); `--force-color` pins full colour and overrides the
refusal. An unset or empty `TERM` — what minimal containers and misconfigured
multiplexers hand you, what the ncurses convention treats as the most basic
terminal — is deliberately not in the refusal set: the sugar-colorprofile
detection chain floors it onto the vendor CP-10 colorless default, so the app
starts with colour dropped while the structural attributes survive. `NO_COLOR` never triggers that
refusal — it is a colour preference, not a statement about what the terminal
can draw.

- Live window resizing is handled: the terminal's size-change signal re-flows
  every screen in the stack — including the ones you have navigated away
  from, the command palette, and open overlays (rating picker, track lists,
  SyncPlay modal) — so a resized window never needs a restart. When a poster
  grid grows, the newly revealed cells are fetched immediately rather than
  sitting blank until the next keypress.
- Small and basic setups:
  - The interface is designed for at least **80×24**. Below that it degrades:
    the body area is `rows − 8` lines deep (floored at zero) and the status
    hint line is fitted by whole-word middle elision (` … ` marks the gap)
    while each hint's safety key — `q  quit`, `Esc  back` — stays anchored at
    the end. Below the hard floor of **20×9** the frame is replaced by a plain
    notice, `Terminal too small. Have W×H — Phlix needs at least 20×9.` plus
    `Resize the window to continue.`; the app keeps running and redraws as
    soon as the window grows back.
  - Posters never need colour or graphics protocols: `bin/phlix doctor`
    reports what your terminal supports, and `bin/phlix run --mode=ascii`
    renders posters as a monochrome character ramp on any terminal.
- Themes are chosen on the **Settings** screen and follow your account; an
  unknown stored value falls back to Nocturne rather than failing. A theme the
  connected server advertises but the console cannot render (a plugin theme)
  still appears in the picker — marked as a disabled plugin theme — and
  selecting it discloses that it is plugin-only rather than silently painting
  Nocturne. The two
  non-default themes exist for terminals the default palette cannot serve:
  **Daylight** remaps every role that is illegible on a light background
  (Nocturne's pale text and badges vanish there), and **Midnight** adds a
  bright-blue accent and a muted status grey tuned for dark terminals. Both
  dark themes draw the recommendation badge in the same light blue `#5fafff`,
  which clears the WCAG AA 4.5:1 contrast floor on black and near-black
  backgrounds (the older `#0066cc` did not).
- Loading grids animate: a shimmer band sweeps the skeleton at about 8
  frames per second. The heartbeat is armed only while the top screen is
  actually loading and stops the moment it is not, so an idle screen is
  perfectly still. The sweep is a position animation, not a colour one:
  `NO_COLOR` removes its palette but the band still moves while a list
  loads. A reduced-motion opt-out ships: set `NO_MOTION` or
  `PHLIX_NO_ANIMATION` to any non-empty value other than `0`/`false`/`no`/
  `off` and the shimmer never runs — every skeleton renders as a static
  placeholder and the app does not arm the tick at all. The same refusal
  persists: set `"no_motion": true` in `config.json` and the shimmer stays
  frozen on every later boot without any environment variable — the file
  knob outranks the env pair, while either env opt-out still works on its
  own.

### Keybindings

Paste works everywhere text can be typed: the client arms bracketed-paste
mode, so the terminal hands over the whole blob in one envelope and the
client replays it as keystrokes into the focused input. Invisible control
characters (anything Unicode classes as `Other`/`Control`) are dropped in
the replay — a pasted secret with a stray `\r`/ANSI remnant cannot smuggle
commands through an input field. Newlines and tabs in the blob are dropped
too — a multi-line clipboard flattens into one continuous run of keystrokes
and will never press Enter for you.

#### Navigation

| Key | Action |
| --- | --- |
| `↑↓←→` | Move focus / scroll |
| `j` / `k` | Next / previous row on the **list** screens — the vim aliases of `↑`/`↓` (favorites, playlists and playlist membership, collections, recommendations, watch history, device sessions, shared with me, invite links, federation shares, the help overlay, and several admin lists). Poster grids take the two letters for something else, and that split is deliberate, not an oversight: on a library grid `j` and `k` are letters, so they jump the A–Z rail like every other letter, and on the search screen every letter types into the query — move those grids with `↑`/`↓`. On a detail screen `j` is thumbs-down (Watching & ratings below). Where any screen differs from this row, its own hint line and its entry in Screen-specific keys below are authoritative.[^keybinding-authority] |
| `PgUp` / `PgDn` | Page up / down a poster grid (library, search, photos, albums, books, detail rails, admin logs) |
| `Home` / `End` | Jump to the first / last item in a grid |
| `Enter` | Open selected item |
| `Esc` | Go back / dismiss |
| `Tab` | Switch focus (e.g., sidebar ↔ poster grid on home) |
| `Ctrl-C` | Quit |
| `A–Z` | Jump to a letter in a grid (A–Z rail — live only while the grid is sorted by name in ascending order; if another sort or a descending order is active, a press answers with a notice explaining why) |
| `R` | Refresh — re-fetch the home rails (on the home screen only `R` works; a library grid answers `r` too) |
| `s` | Shuffle-play the focused card (home rails, library grids, media detail) |
| `p` | Play the focused card directly (library grids, and the season/episode grid on a series or season detail) — the row is resolved to its signed stream and handed to the player without opening its detail first; a row with no playable source (a series or season card) answers with the no-source notice instead of vanishing. The letter spends its A–Z bucket, like `s` and `c` do.[^grid-letter-keys] |
| `w` | Toggle watched on the focused card (library grids, and the child grid on a series or season detail) — writes `POST /api/v1/media/{id}/watched` or `/unwatched` and patches the cached pages, so the grid's next read agrees with the server. The letter spends its W bucket, like `s` does.[^grid-letter-keys] |
| `c` | Clear the grid filter when one is set; otherwise jump to the letter C (like any letter key) (library grids) |
| `u` / `n` | Jump to the Up Next rail (home; both letter cases accepted) |
| `[` / `]` | Page the Most Watched rail (home, while it is focused) |
| `q` | Quit the home browse view |

#### Search and commands

| Key | Action |
| --- | --- |
| `/` | Global search (or filter within a grid) — once you're signed in; on the sign-in and server-pick forms it types as characters |
| Filter bar keys | While the library filter bar is open: `Tab` cycles to the next field (shift-`Tab` back), `←`/`→` change the focused field's value, `c` clears all filters, `Esc` closes the bar (applied filters stay) |
| `Ctrl-K` or `:` | Open command palette — same sign-in gate as `/`; pressing `Ctrl-K` again closes it |
| `PgUp` / `PgDn` / `Home` / `End` (in the palette) | While the command palette is open: scroll the action list one page per keypress, or jump to the first / last action |
| `?` | In-app key reference (scrollable; `Esc`/`q`/`?` close it) — same sign-in gate as `/`; also the palette's **Keyboard shortcuts** action. It renders every table in this chapter up to Administration keys, and tests/Ui/KeyReferenceTest cross-checks the two in both directions, so they cannot drift; the admin surface stays out of the overlay — each admin screen advertises its own keys in its hint line and the Administration keys table below is its reference |

#### Media playback

| Key | Action |
| --- | --- |
| `p` | Play media item (opens the in-terminal player) |
| `Space` | Play / pause (in player) |
| `←` / `→` | Seek ±10 seconds |
| `0–9` | Seek to percentage (0 = 0%, 5 = 50%, etc.) |
| `[` / `]` | Adjust playback speed |
| `m` | Cycle render mode in player |
| `s` | Skip intro/outro (if markers are set) |
| `o` | Start over |
| `c` | Toggle captions |
| `a` | Audio-track picker (when the item exposes audio tracks) |
| `S` | Subtitle-track picker (shift; when the item has subtitle tracks — lowercase `s` stays skip intro/outro) |
| `C` | Chapter picker (shift; when the item has chapters — lowercase `c` stays toggle captions) |
| `v` | Quality selector (opens when the active transcode advertises an ABR ladder; without one — direct-play and legacy items — the press answers with a "Nothing available for this item." toast) |
| `n` / `p` | Next / previous episode |
| `w` | "For You" recommendations (opens the recommendations screen) |
| `y` | SyncPlay modal (create or join a group; while naming a new group, `p` toggles the public/private label) |
| `l` | Leave the SyncPlay watch group (transport-independent: works while the stream is still loading or after it died; outside a group it is a no-op) |
| `z` | Sleep-timer picker (presets 15/30/45/60/90/120 min; playback pauses when the countdown expires) |
| `f` | Toggle player chrome |
| `r` | Retry a failed prepare (on the error frame: re-runs prepare from the saved position; transient failures re-offer the title instead of dropping back to the library) |
| `q` or `Esc` | Back / close player |

Transport keys are inert until the stream is up — `q`/`Esc` always close the
player. While a picker or modal is open it captures every keystroke:
`↑`/`↓` move, `Enter` picks (or confirms), `q`/`Esc` dismisses (the SyncPlay
modal steps back to the group list before closing when you are mid-creation).

#### Media detail

| Key | Action |
| --- | --- |
| `p` | Play this title in the in-terminal player |
| `C` | Cast to Chromecast/DLNA/AirPlay/Roku (on detail screen) |
| `r` | Rate — opens the star picker (over a failed load this key instead triggers the retry shown on the error frame; the full `r`/`F`/`w`/`l`/`j` loop is in Watching & ratings below) |
| `u` | Search external subtitles for this title (candidates reported as a toast) |
| `s` | Shuffle-play from this title (the footer spells it `s shuffle`; home rails and grids carry the same key) |
| `d` | Download this title to disk (saved to the download directory — see Downloads below) |
| `a` | Add this title to a playlist — opens a picker over your lists (`GET /api/v1/collections`); `Enter` fires `POST /api/v1/collections/{id}/items/{media_id}` |

#### Watching & ratings

The core daily loop — rate, favorite, mark watched, thumbs — lives in the
detail screen footer (`detail.hint`) and the home hints. All of it is written
to your account on the server; nothing stays device-local.

| Key | Action |
| --- | --- |
| `r` | Rate — opens the star picker: `←`/`→` or `1`–`6` choose (`1` clears, `2`–`6` give 1–5 stars = ratings 2/4/6/8/10), `Enter` confirms, `Esc` cancels |
| `F` | Toggle favorite (detail screen; the footer spells it shift-case) |
| `w` | Toggle watched — the manual completion mark (on the detail screen; in the player `w` opens "For You" recommendations) |
| `l` | Thumbs up — like level +2; pressing again at +2 clears it to 0 |
| `j` | Thumbs down — like level −2; pressing again at −2 clears it to 0 |
| `a` | Home rails — cycle the watch filter All → Watched → Unwatched → ♥ Favorites; the current mode shows in the rails hint as `filter(…)` |
| `H` | Home sidebar — open watch history (both letter cases accepted) |
| `P` | Home sidebar — open playlists (both letter cases accepted) |

The detail-screen toggles and the rating are optimistic: the screen flips
immediately and reverts if the server round-trip fails. What the server
stores per user: `POST`/`DELETE /api/v1/media/{id}/favorite`,
`POST /api/v1/media/{id}/watched` and `/unwatched`,
`PUT /api/v1/media/{id}/like` (a signed level from −2 to +2), and
`POST /api/v1/media/{id}/ratings` (clear via `DELETE` on the singular
`/rating`).

Where it surfaces back: the home **Continue Watching** and **Up Next** rails
read your own positions (the player reports progress while you watch); the
♥ Favorites rail the `a` filter swaps in is served from
`GET /api/v1/users/me/favorites`; the history screen that `H` opens reads
`GET /api/v1/users/me/recently-watched` — and both screens now act on what
they show: `d` removes the highlighted history row and `D` clears the whole
list (type the word `clear` to confirm), `f` unfavorites the highlighted
favorite. All three write `DELETE /api/v1/users/me/history…` or
`/api/v1/media/{id}/favorite` against the ACTIVE PROFILE only.
**Most Watched** is a server-wide
trending rail, not a personal one. The "For You" recommendations (`GET
/api/v1/me/recommendations`) build from your watching — with nothing to
show yet, the screen says so.

#### Screen-specific keys

Navigation, search, palette and playback keys are covered above; these are the
keys each individual screen adds, consolidated from the handlers (the
[Screens](#screens) table keeps the prose descriptions):

| Screen | Keys |
| --- | --- |
| All screens | `Ctrl-Z` suspends the client to the background; resume it with `fg`. `ext-pcntl` is composer-enforced (soft only in PHAR); the optional `posix` extension is needed too (see **PHAR requirements** above; a PHAR on a PHP build missing either has no suspend) |
| Photos → viewer | `←`/`→` previous/next photo (no wrap; manual paging resets the slideshow countdown), `i` EXIF panel on/off, `s` start/stop the slideshow, `Esc` back |
| Cast — device list | `↑`/`↓` select, `Enter` start casting, `r` rescan for devices, `q`/`Esc` leave |
| Cast — transport (session live) | `Space` play/pause, `r` refresh status, `x` stop the session (when the device allows stopping), `←`/`→` seek ±10 s (`Shift`+arrow: ±60 s, when the device allows seeking), `Esc` back to the device list |
| Music / Audiobooks | `↑`/`↓` select, `Enter` play; on the album track table `Space` pauses/resumes and `n`/`p` skip to the next/previous track; in Audiobooks `Space` pauses/resumes and `r` resumes the last chapter from your saved spot; from anywhere else, pause/resume and stop are palette actions (the palette carries no next/previous) |
| Collections / Playlists | `↑`/`↓` (or `j`/`k`) select, `Enter` opens the membership screen, `d` delete (type the word `delete` to confirm), `n` creates a playlist (pick a library, type a name); on the membership screen `↵` opens a title, `a` adds one and `r` removes one from the list |
| Playlist membership | `↑`/`↓` (or `j`/`k`) select, `↵` opens the title's detail, `a` adds a title from the playlist's library (the server list is re-read after), `r` removes it from the list (the server list is re-read after), `q`/`Esc` back |
| Servers | `↑`/`↓` select, `Enter` switch to it, `a` add one manually, `h` reload the list from the saved config, `r` remove |
| Settings | Move between the fields per the on-screen hints; `s` opens **Servers**, `d` opens **Device sessions**, `l` signs out (both letter cases accepted) |
| Recommendations | `↑`/`↓` (or `j`/`k`) navigate, `Enter` opens, `x`/`X` dismiss a suggestion, `q`/`Q`/`Esc` back |
| Favorites | `↑`/`↓` (or `j`/`k`) navigate, `Enter` opens, `f` unfavorites the selected item (the list is re-read after), `q`/`Q`/`Esc` back |
| Watch history | `↑`/`↓` (or `j`/`k`) navigate, `Enter` opens, `d` removes the selected entry, `D` clears the whole list (type the word `clear` to confirm), `q`/`Q`/`Esc` back |
| Device sessions | `↑`/`↓` (or `j`/`k`) navigate, `r` revokes the selected sign-in session (type the word `revoke` to confirm), `q`/`Q`/`Esc` back |

#### Administration keys

Admin screens hang off the **Admin** entry in the command palette,
which opens the section menu. Each row is the keys the screen itself advertises in
its footer hint, consolidated from the handlers; `r` (refresh) and `Esc` (back)
are the floor under every one of them and are listed anyway because some
screens add their own back aliases:

| Admin screen | Keys |
| --- | --- |
| Menu | `↑`/`↓` select, `Enter` open |
| Dashboard | `r` refresh |
| Users | `c` create, `E` edit, `P` profiles for the selected user, `f` filter, `a` approve, `d` disable, `x` delete, `j` reject, `m` toggle admin, `p` reset password, `r` refresh — `d`/`j`/`p` arm and want `y` to confirm (`n`/`Esc` cancel); the security-state mutations `x` and `m` arm the typed tier (type the word `delete` / `admin` — a reflex `y` only fills the buffer, `Esc` cancels); create/edit forms: `Tab`/`↑`/`↓` fields, `Enter` save |
| User Profiles | `c` create, `E` edit, `x` delete (wants `y`), `p` set PIN, `k` clear PIN (wants `y`), `r` refresh; forms: `Tab`/`↑`/`↓` fields, `Enter` save |
| Watch History | `u` filter by user, `r` refresh |
| Settings | `↑`/`↓` select a setting, `e` or `Enter` edit, `r` refresh; the editor takes `Enter` to save |
| Transcoding | `↑`/`↓` select, `e` or `Enter` edit tone-mapping, `r` refresh; the editor takes `Enter` to save |
| Libraries | `c` create, `u` update, `d` delete, `p` prune, `M` clear metadata, `A` clear artwork, `D` delete-all, `s` scan, `R` rescan, `m` match, `h` history, `r` refresh — the destructive ones want `y`; the history overlay takes `↑`/`↓`, `r`, and `h`/`Esc` to close; create/update forms take `↑`/`↓` and `Enter` |
| Plugins | `e` enable/disable, `D` detail/settings, `C` catalog, `x` uninstall (wants `y`), `i` install from URL (`Enter` installs), `r` refresh |
| Plugin Catalog | `↑`/`↓` select, `Enter` or `i` install, `a` add source, `x` remove source (wants `y`), `r` refresh |
| Plugin Detail | `↑`/`↓` select a setting, `e` or `Enter` edit (`Enter` saves), `r` refresh |
| Plugin Updates | `a` toggle auto-update, `c` set channel (then `s` stable / `d` dev), `u` arms the apply — type the word `update` and press `Enter`, `Esc` cancels |
| Auth Providers | `e` toggle, `r` refresh |
| Backup | `c` create, `x` delete (wants `y`), `R` restore (wants `y`), `s` upload to S3, `e` schedule, `r` refresh; the label field takes `Enter` to create, the schedule form `Enter` to save |
| Logs | `Tab` focus, `↑`/`↓`/`PgUp`/`PgDn` move, `Enter` open an entry, `r` refresh, `f` follow (a repeating refresh that pins the viewport to the newest row; the first `Esc` while following stops following instead of leaving), `q`/`Esc` back |
| Metrics | `r` refresh |
| Dlna | `s` start / `t` stop (the hint shows whichever fits the server's state), `r` refresh |
| Remote Access | `↑`/`↓` switch panel, `r` refresh; per panel — Hub: `p` pair or `u` unenroll; Subdomain: `c` claim or `x` release; Relay: `e` enable, `d` disable, `p` ping; Port-forward: `e` enable, `d` disable, `c` open the candidates overlay (`↑`/`↓` scroll, `r` refresh, `c`/`Esc` close) — the severing rails (`u` unenroll, `x` release, relay/port-forward `d` disable) arm and want `y`, `n`/`Esc` cancels; enables, claim, ping and the wizard fire on the keypress |
| Server Restart | `r` arms the restart — type the word `restart` and press `Enter` to send the signal, `Esc` cancels |
| Duplicates | `Enter` view a group, `r` refresh; inside a group `m` arms a merge — type the survivor's exact name to confirm, `Esc` cancels |
| Filesystem | `↑`/`↓` select, `Enter` enter a directory, `←` go to the parent, `r` refresh |
| Webhooks | `r` refetches (the list itself is read-only here) |
| Live TV | `Tab` or `←`/`→` switch section, `↑`/`↓` select, `r` refresh, then per section — Tuners: `s` scan, `e` toggle enabled, `E` rename, `x` delete (wants `y`); Channels: `e` toggle enabled, `E` rename; Guide: `g` refresh the guide, `R` record the selected program, `S` record its whole series (only offered when the program carries a series id), both wanting `y`; Recordings: `x` delete (wants `y`), `u` flip upcoming/all; Rules: `E` edit, `x` delete (wants `y`) — rename/edit forms take `Enter` to save |

**Live TV on the console is admin-manage scope, not a watch surface.** The
screen above sets up and maintains the server's recorder — scan and rename
tuners, enable and rename channels, refresh the EPG, schedule recordings from
the guide, and list, filter, and delete recordings and series rules. Listing
recordings is not playing them: there is no user-side Live TV screen, no
channel or guide browsing for regular users, and no playback of recordings or
timeshift streams (the server advertises `/livetv/recording/{id}/stream` and
its timeshift routes, but the console has no caller for them). Live watching
and recording playback are deferred to the server's web portal.

**Server maintenance tasks are web-portal only.** The server's admin Tasks
page offers the one-off maintenance runs — queue a storage snapshot, reap
stale scan jobs, fail wedged transcodes, delete orphaned stats rows, merge
duplicate paths — over its `/api/v1/admin/maintenance/...` routes. The
console deliberately binds none of them, and its Filesystem screen above is
a directory browser, not a maintenance surface. Run those tasks from the
server's web portal.

### Downloads

On the media detail screen, `d` downloads the focused item to disk: the client
requests a signed URL from the server and saves the file into the download
directory. The download is fire-and-forget by documented choice: further presses
are ignored. While bytes are in flight the footer shows a live byte-count
heartbeat — an in-progress marker until the first sample lands, then the
downloaded bytes against the declared total with a percentage, refreshed
roughly four times a second. When the server declares no total, the count
stays open-ended. Exactly one toast reports the terminal result
(completion or failure). There is no cancel key: navigating away does not
stop the transfer, which finishes into the download directory as if you had
stayed; the progress observer keeps counting after you leave, only the
footer heartbeat loses its screen. Downloads are private by construction
— the directory is
created `0700` and files land `0600` (a directory that already exists
keeps its own permissions) — a hostile or broken response is bounded by
a 64 GiB ceiling, and partial files are cleaned up when a transfer fails.
The save location is `PHLIX_DOWNLOAD_DIR` (see the environment table
above; defaults to `~/Downloads`).

Books are not downloaded in-terminal: the book detail screen shows the signed
download URL as copyable text with a hint to open it in a browser or e-reader.

### Screens

While a music or audiobook session is live, the bottom row of every screen is
taken by a persistent **Now-Playing bar** — track or chapter title, artist or
album, position — and the audio keeps playing (and stays controllable) as you
navigate. The bar itself is display-only: transport (Resume playback / Pause
playback / Stop playback) rides the command palette, which is why it works
from any screen.

Every screen renders into the same shell — a borderless header line, a
bordered content region, and a bottom status row:

```text
 Phlix  ·  Home › Movies › The Matrix      ← header (brand · title/breadcrumb)
┌────────────────────────────────────────┐
│                                        │
│   the screen's body — rails, poster    │   ← bordered content region
│   grid, table, hero art, …             │     (`rows − 8` lines deep)
│                                        │
└────────────────────────────────────────┘
 p play · / search · Esc back             ← status hint row (replaced by the
                                             Now-Playing bar while audio plays)
```

The breadcrumb replaces the plain title as you drill in (truncating from the
left so the deepest, most relevant crumb survives), toasts float over the body
without moving it, and a screen's own keys are consolidated under
[Screen-specific keys](#screen-specific-keys) in Keybindings.

| Screen | Description |
| --- | --- |
| **Home** | Library rails + sidebar, tab between them |
| **Library** | Virtualized poster grid for a single library |
| **Detail** | Hero poster, metadata, genres, crew, cast, and a scrollable synopsis; a "More Like This" rail of similar titles loads in the background and appears when the server has them |
| **Series** | Not a screen of its own — `Enter` on a series opens nested **Detail** screens in container mode: a seasons grid, then each season's episodes grid, with breadcrumbs tracking the drill-down |
| **Music** | Album list → track table; Enter plays |
| **Music Artists** | Artist list → that artist's albums; Enter opens (palette → Music Artists) |
| **Audiobooks** | List → chapter table; Enter plays, `r` resumes |
| **Books** | Cover grid → detail with download URL |
| **Photos** | Album covers → thumbnail grid → fullscreen viewer |
| **Player** | In-terminal video player with scrubber and controls |
| **Cast** | Casting target list — Chromecast/DLNA/AirPlay/Roku — opened with `C` on a detail screen (works on streamable items) |
| **Search** | Global debounced search over virtualized results grid |
| **Command palette** | (its Keyboard shortcuts action, like the `?` key, opens the scrollable in-app key reference) Fuzzy-ranked actions: Search, Home, Settings, Keyboard shortcuts, Watch History, Favorites, Photos, Books, Audiobooks, Music Artists, Music Albums, Recommendations, Playlists, Collections, Servers, Shared With Me, Invite Links, Federation Shares, Device Sessions, Show metrics / Hide metrics, Sign out, Quit — plus a `Go to <library>` jump per library, Stats and Admin when signed in as an admin, and Resume playback / Pause playback and Stop playback while a music or audiobook session is live, Next track / Previous track while a music session is live. `↑`/`↓` move one action, `PgUp`/`PgDn` scroll a page, `Home`/`End` jump to the ends, typing fuzzy-filters, `Enter` runs the highlighted action, `Esc` closes |
| **Admin** | Admin menu over the server: dashboard, users, auth providers, backups, plugins (install / catalog / edit / updates), logs, metrics, server settings, transcoding, libraries, filesystem, DLNA, port-forward candidates, server restart, live TV, parental profiles and controls, watch history, webhooks, duplicates |
| **Settings** | Theme selection, photo slideshow interval; `s` opens **Servers**, `d` opens **Device Sessions**, `l` signs out |
| **Stats** | Read-only server statistics screen — admin accounts only: the palette gates it behind the same `is_admin` check as **Admin**, since the data comes from the server's admin stats API. Playback totals and storage snapshot sums render in the shared chrome with humanized byte counts; a failed fetch shows its reason in the frame with `r` to retry. The live metrics HUD is separate, toggled by the palette's Show/Hide metrics actions |
| **Server Setup** | The first-run server-URL form — `Enter` connects, `Esc` quits |
| **Login** | Sign-in form — `Tab` moves fields, `Enter` signs in, `s` opens **Register**, `Esc` quits |
| **Register** | Sign-up form (username, email, password); on success you are signed straight in |
| **Collections** | Your collections; `Enter` opens the membership screen — its titles, with add/remove wired to the server — `d` deletes one (typed `delete` confirms), `n` creates a new playlist (pick a library, type a name) |
| **Playlists** | Your playlists — the same server-side list as Collections (`GET /api/v1/collections`), with the same keys: `Enter` opens the membership screen, `d` deletes (typed `delete` confirms), `n` creates a new playlist (pick a library, type a name) |
| **Favorites** | Everything you favorited (`F` toggles on a detail screen); `Enter` opens |
| **Recently Watched** | Your watch history — `H` on the home sidebar or the palette's Watch History action; `Enter` opens the recorded item's detail screen |
| **Recommendations** | "For You" — personal suggestions built from your watching (`GET /api/v1/me/recommendations`); opened with `w` in the player. Navigate with `↑`/`↓` (or `j`/`k`), `Enter` opens, `x`/`X` dismisses a suggestion, `q`/`Q`/`Esc` goes back |
| **Servers** | Multi-server switcher — `Enter` switches the active server, `a` adds one manually (inline URL + label form; blank label falls back to the host), `h` refreshes the list from the saved config, `r` removes; opened from the palette or Settings |
| **Shared With Me** | Incoming federation share offers (`GET /api/v1/me/federation/library-shares/incoming`) — `↑`/`↓` (or `j`/`k`) move the cursor, `a` accepts and `r` rejects the selected offer (each answer toasts and re-reads the list from the hub), `q`/`Q`/`Esc` goes back |
| **Invite Links** | Hub invite links — lists the links you created with permission/usage counters (`↑↓` cursor); `c` mints one for the hub's single registered server (a hub with zero or several registered servers stops with a clear message — mint those from the web portal), `r` revokes the selected link; the plaintext token/URL appears only in the create response |
| **Federation Shares** | Outgoing federation shares (`GET /api/v1/me/federation/library-shares/outgoing`) — libraries your hub has shared to peers, listed with peer, permission and status; `↑`/`↓` (or `j`/`k`) move the cursor, `r` revokes the selected share (the hub deletes it, then the list re-reads), `q`/`Q`/`Esc` goes back |
| **Device Sessions** | Sign-in device sessions (`GET /api/v1/auth/sessions`) — devices holding an active session on your account, with the server's own `current` mark shown as "(this device)"; `↑`/`↓` (or `j`/`k`) move the cursor, `r` revokes the selected session (type the word `revoke` to confirm; the revocation DELETEs `/api/v1/auth/sessions/{id}` on the server, then the list re-reads), `q`/`Q`/`Esc` goes back; opened from the palette or Settings |

## Troubleshooting

### `php: command not found`

Both install routes run through the `php` binary — the `bin/phlix` launcher is
a `#!/usr/bin/env php` script and the PHAR boots the same way — so PHP must be
installed and on your PATH first. You need PHP 8.3+ with the required
extensions (the set and reasons: the README's
[Requirements](../../README.md#requirements)). Install PHP for your distro or
platform, confirm with `php -v`, then re-run the install step.

### The PHAR exits immediately about missing requirements

The published PHAR has **no boot-time requirements check** — humbug/box's
baked platform checker is disabled in `box.json` so the runtime
`function_exists()` guards stay reachable, and the exclusion of `ext-pcntl`
(once a tracked open item[^pcntl-exclusion]) is moot with the whole check off.
So a
missing extension produces no tidy refusal message at startup; it fails where
the extension is used: without `ext-ffi` the client dies at boot (sugar-pty
drives the terminal through it), absent `ext-gd` kills poster/graphics
rendering, absent `ext-intl`/`ext-mbstring` breaks text and locale paths, a
PHP without `ext-pcntl` simply loses the exit-signal teardown and Ctrl-Z
suspend, and the `doctor` / `run --selftest` probes plus `watch`'s
relay-token mint fail without `ext-curl`. Install the needed extension
(packaged per-distro, e.g. `apt install php8.3-gd`), or run from a checkout —
where `composer install` reports the gap up front at its platform check.

### "Composer autoloader not found"

Run `composer install` in the project directory.

### "needs a TTY" / blank screen on `phlix run`

`bin/phlix run` requires an interactive terminal. If you're running over SSH,
use `ssh -t user@host 'bin/phlix run'` or a terminal multiplexer (tmux, screen).

### "needs a full-screen terminal" on `phlix run`

Your terminal is interactive, but `TERM` is `dumb` or `unknown` — the two
terminal names that cannot address the full-window app (see
[Accessibility and basic terminals](#accessibility-and-basic-terminals)). The
refusal no longer fires for an unset or empty `TERM`: those boot colorless on
the vendor CP-10 colorless floor instead. Typical sources of the refusing
names: Emacs `M-x shell` (`dumb`) and the ncurses fallback name (`unknown`).
Set your terminal's real type, e.g. `TERM=xterm-256color bin/phlix run`;
`--force-color` overrides the refusal when the name understates a capable
terminal; for a headless wiring check use `bin/phlix run --selftest`, which
never needs a terminal.

### Running inside a container

The repo ships no Dockerfile — the client is a plain PHP CLI (or the `latest`
PHAR) and needs nothing but PHP 8.3+ with the required extensions. If you run
it inside a container yourself: `watch` is the container-native mode — headless
by design, no TTY, and tokens travel via environment variables (see the bearer
ladder above), so it works under `docker run -i` and as an entrypoint. The
full TUI (`run`) needs an interactive terminal attached
(`docker run -it`), a UTF-8 locale set explicitly (`LANG=C.UTF-8` is the usual
choice in slim images — see the character-set note under Render modes), and
realistic expectations: the graphics protocols (sixel/kitty/iTerm2) rarely
survive the `docker exec`/SSH emulation chain, so the default `halfblock` cell
mode is the right choice there. Persist your config and poster cache by
mounting a volume and pointing `XDG_CONFIG_HOME` at it.

### No graphics / all text

Your terminal likely doesn't support the selected graphics protocol. Try:

```sh
bin/phlix doctor
# Shows which protocols your terminal supports
bin/phlix run --mode=halfblock
# Force text-cell mode
```

### Posters not showing in graphics mode

1. Check `bin/phlix doctor` — if it doesn't list sixel/kitty/iTerm2 as
   supported, your terminal doesn't support those protocols.
2. Use `--mode=halfblock` as a fallback.
3. Ensure the `posters/` cache directory is writable.

### Video playback fails

- **HEVC/AV1 direct play:** Ensure ffmpeg is installed and the stream is
  compatible. The player falls back to server-side transcoding if direct play
  isn't possible.
- **"No playable file" errors:** Some media items lack a direct stream URL.
  The player attempts transcode fallback automatically.

### Token expired / session expired

`phlix doctor` prints the exact `Token path` in use — delete that file and
run `bin/phlix run` to re-authenticate. (Do not hardcode `~/.config/phlix/`:
the directory follows `XDG_CONFIG_HOME` — see Configuration above — so a
fixed path deletes nothing, or worse, the wrong tree.)

### Slow poster loading

The first run fetches and tiles all posters for the selected render mode.
Subsequent runs are cached in the poster cache directory — `phlix doctor`
prints its exact, already-expanded location on a line of its own
(`Poster cache directory: …`; by default `~/.config/phlix/posters/`). To clear
the cache, parse that line directly:

```sh
rm -rf "$(bin/phlix doctor | sed -n 's/^Poster cache directory: //p')"
bin/phlix run
```

### PHP segfaults or memory errors

On very large libraries the client can hit PHP's memory limit (or the poster
cache grows unwieldy). Two levers, and they are different levers: cap the
poster cache to shrink what gets held, and raise the memory limit to give PHP
more room:

```sh
PHLIX_POSTER_CACHE_ENTRIES=8192 bin/phlix run   # half the default 16384 cached tiles
php -d memory_limit=512M bin/phlix run          # raise PHP's memory ceiling
```

Or persist the limit in your `php.ini`: `memory_limit = 512M`.

## Getting help

- **Issues:** https://github.com/detain/phlix-console-client/issues
- **Discussions:** https://github.com/detain/phlix-console-client/discussions

[^glyph-residual]: Tracked as internal review step S-cononce-017.
[^keybinding-authority]: Review record console-once-047.
[^grid-letter-keys]: Review record console-once-025.
[^pcntl-exclusion]: Formerly tracked as internal review step S-console-once-42.
