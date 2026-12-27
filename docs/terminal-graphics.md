# Terminal Graphics

Phlix console client renders images in the terminal using several graphics
protocols, each with different capabilities and terminal support.

## Supported Protocols

| Protocol | Terminal Support | Animation | Transparency | Max Colours |
|----------|-----------------|-----------|--------------|------------|
| **Half-block** (cell) | All (any UTF-8 locale) | No | No | 16.7M (24-bit) |
| **SIXEL** (DEC) | xterm, Mintty, mlterm, iTerm2 | Yes | Yes | 4096 |
| **iTerm2** | iTerm2 only | Yes | Yes | 16.7M (24-bit) |
| **Kitty** | Kitty, some terminals | Yes | Yes | 16.7M (24-bit) |

## How It Works

1. **Image source** — A poster arrives as a sugar-image `ImageSource`.
   `Phlix\Console\Media\MosaicFactory` maps the chosen render mode to a
   `SugarCraft\Image\Mosaic` backend, and `Phlix\Console\Media\PosterLoader`
   fetches, renders and disk-caches each poster through that mosaic in one
   upstream call.
2. **Protocol encoding** — `Mosaic::render()` emits the backend's native
   terminal output: `SixelRenderer`, `Iterm2Renderer` and `KittyRenderer`
   produce escape-sequence blobs for the graphics protocols, while the
   cell-based renderers (`HalfBlockRenderer`, `QuarterBlockRenderer`,
   `AsciiRenderer` — ANSI256 and TrueColor are tinted ASCII ramps) produce
   coloured characters, one terminal line per cell row.
3. **Overlay vs inline** — Graphics-protocol output is an opaque blob
   (`Mosaic::isInline()` is false), so `PosterLoader` hands it to
   sugar-image's `ImageLayer`: the text layout reserves marker blocks and
   the runtime paints the real bytes on top. Cell-mode output is inline
   text that composes directly into rails and grids.

## Protocol Details

### SIXEL (DEC Standard Graphics)

SIXEL encodes images as a series of 6-pixel-tall "decks" (attribute blocks).
Each deck is transmitted as a bitmap with a colour palette index. The sequence
is wrapped in a DCS (Device Control String) with ST (String Terminator).

```
ESC P p ... p ESC \
```

- **Strengths**: Widest terminal support among graphics protocols, built into
  DEC terminals since the 1980s.
- **Limitations**: 6-pixel row granularity, limited colour depth on older
  emulators.

### iTerm2 Inline Images

iTerm2's protocol embeds base64-encoded image data directly in the terminal
stream as an OSC (Operating System Command) string — the `ESC ]` introducer
with the 1337 vendor suffix (the vendored renderer calls it "OSC 1337"):

```
ESC ]1337;File=name=...;size=...;inline=1:base64data ESC \
```

- **Strengths**: True 24-bit colour, animation support, no external tools
  needed when images are pre-encoded.
- **Limitations**: iTerm2-specific — does not work in other terminals.

### Kitty Terminal Graphics Protocol

The Kitty protocol is a binary protocol designed for high-performance terminal
graphics. It supports incremental rendering, animation, and compositing. Its
transmissions ride inside an APC (Application Program Command) string — the
`ESC _` introducer with the `G` subtype — which is why ordinary CSI parsers
never see them (the vendored renderer says "chunked APC sequences"):

```
ESC _ G ... ESC \
```

- **Strengths**: Most capable protocol — animation, transparency, partial
  updates, built-in caching.
- **Limitations**: Requires Kitty or a compatible terminal (some features
  work in other terminals via fallbacks).

## Architecture

```
                      ┌──────────────────────────────┐
                      │    bin/phlix — CLI argv      │
                      │  --mode=… / --mode … / bare  │
                      └──────────────┬───────────────┘
                                     │ parsed from CLI argv →
                                     │ consumed in buildContainer
                                     │ (mode string; no screen yet)
                      ┌──────────────▼───────────────┐
                      │        MosaicFactory         │
                      │     forPosterGrid($mode)     │
                      │  (mode → backend policy)     │
                      └──────────────┬───────────────┘
                                     │ builds
                      ┌──────────────▼───────────────┐
                      │   SugarCraft\Image\Mosaic    │
                      │ ImageSource → terminal bytes │
                      └──────────────┬───────────────┘
                                     │ encodes through
        ┌──────────────┬─────────────┼─────────────┬───────────────┐
        ▼              ▼             ▼             ▼               ▼
   SixelRenderer  Iterm2Renderer  KittyRenderer  HalfBlock /     AsciiRenderer
                                             QuarterBlock     (ANSI256/TrueColor
                                             Renderer           are tinted ramps)
```

The `Mosaic` is held by `PosterLoader`, which every poster consumer shares —
the rails and grids of `DetailScreen`, `PhotosScreen`, `BrowseScreen` and
friends. `PlayerScreen` sits *downstream* of this diagram, not above it:
`App` opens the player with
`PlayerScreen::productionFactory($this->posters->protocol(), $this->posters->cellSize())`,
so the video reel mirrors the poster mode and graphics-mode frames decode at
the terminal's measured cell pixel size.

## Testing

Graphics output is tested against the protocol bytes a terminal would
actually receive. The earlier hand-made "decoder" doubles were removed because
they replayed canned frames and proved nothing about the wire
format:

- `tests/Graphics/PosterGraphicsStreamTest.php` renders real poster mosaics
  for each graphics mode (`sixel`, `kitty`, `iterm2`) and decodes the
  emitted escape sequences with sugar-testing's protocol streams
  (`SixelStream`, `KittyStream`, `Iterm2Stream`), proving the bytes are
  well-formed, speak the requested protocol, and carry the intended raster
  and cell geometry.
- `tests/Ui/PosterRenderTest.php` covers the full pipeline — MediaItem →
  PosterCard → PosterLoader → Mosaic — for each protocol/mode combination.

## Fallback Strategy

Detection is delegated wholesale: the `Capabilities` class asks sugar-image's
`Mosaic::auto()` what the terminal can render and reports the answer — it
issues no terminal queries of its own. The probing machinery lives vendor-side
(`SugarCraft\Image\Detect::probe()`): environment variables first, then a DA1
device-attributes query (`ESC [ c`) to fill the gaps the env table leaves
(chiefly sixel on xterm-compatible terminals), with XTWINOPS replies for cell
geometry.

`Mosaic::auto()` never throws, and its protocol precedence is
kitty → iterm2 → sixel → chafa (explicit opt-in only) → symbols → halfblock:
chafa is never auto-selected, and for a text-capable terminal the practical
floor is the `symbols` tier, the last rung above `halfblock` in that ladder.
The app itself does not follow
`Mosaic::auto()` for posters: the unforced default is the half-block cell
renderer, and the video reel resolves the same unforced verdict through the
shared `RenderCapability` decision — one capability answer feeding both
seats, never a second probe on the default path [finding
console-playback-049]. The other cell modes
(`quarterblock`, `ascii`, and its `ansi256`/`truecolor` tinted ramps) are
explicit `--mode` picks at launch, not stages of an automatic fallback ladder.
