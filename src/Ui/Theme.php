<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use InvalidArgumentException;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\I18n\Lang;
use SugarCraft\ColorProfile\DetectionChain;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;

/**
 * A named color theme for the app shell. T1 kept it to two color tokens:
 *
 *   - {@see $accent} — the brand / active-emphasis color (the " Phlix " token in
 *     the header). `null` means "no color" → the terminal's default foreground.
 *   - {@see $muted}  — the status-hint color. `null` means "no color".
 *
 * The default theme, {@see nocturne()}, carries `null` for both, so every styled
 * surface renders BYTE-IDENTICALLY to the pre-theme plain output: a fresh
 * {@see Style::new()} adds zero SGR (verified — `Style::new()->render($s) === $s`),
 * so {@see brandStyle()} / {@see statusStyle()} are true no-ops under Nocturne.
 * That identity is what lets the whole theme be threaded through the chrome
 * without changing the look of the current (monochrome) UI.
 *
 * The non-default themes ({@see daylight()}, {@see midnight()}) carry hex accents
 * tuned for light / dark terminals; their style factories call
 * {@see Style::resolveProfile()} so a truecolor accent downgrades to 256 / ANSI
 * per the terminal's capability.
 *
 * ## Color suppression — the vendor detection chain (S-shell-09)
 *
 * The colour verdict is no longer hand-rolled env logic: {@see detection()}
 * runs sugar-colorprofile's {@see DetectionChain} ONCE per process and caches
 * the answer. The canonical ladder gains CLICOLOR / CLICOLOR_FORCE /
 * FORCE_COLOR handling on top of the no-color.org `NO_COLOR` rule the client
 * already honoured. {@see colorSuppressed()} reports chain levels `none` and
 * `ascii` as colour-free, plus ONE console add-on the vendor ladder does not
 * carry: ncurses' fallback name `TERM=unknown` (an uninformative terminal
 * type is suppressed here exactly like `dumb` is by the chain itself).
 * Suppression is color-only, exactly as the conventions specify: bold,
 * faint and reverse attributes survive, so emphasis and selection stay
 * visible on terminals that render color poorly or not at all.
 *
 * An unset/empty `TERM` rides the vendor CP-10 colorless floor: the ladder's
 * step-14 default answers LEVEL_ASCII (source `fallback:default`), so colour
 * drops — the S-shell-09 "safe ANSI fallback keeps colour" degrade is
 * retired. The app stays BOOTABLE, though: the full-window addressing check
 * is separate and narrower — {@see basicTerminal()} is the `bin/phlix run`
 * refusal predicate only, keyed on the NAMED basic terms (`dumb`/`unknown`
 * still cannot address a screen; unset/empty may try — colorless output kept
 * decorated by bold/reverse is not escape garbage). `PHX_TERMINAL` overrides
 * `TERM`
 * for the whole detection (both arms — colour and run-gate — share the one
 * cached verdict, so they can never disagree), and {@see forceColor()} is
 * the in-process `--force-color` seam feeding chain step 1.
 *
 * ## Glyph suppression — the ASCII fallback map (S-screens-20, finding 054)
 *
 * Colour degradation got a verdict in S-shell-09; glyph degradation had
 * none. On a LANG/C terminal (no Unicode charset) the return-symbol /
 * arrow / middle-dot / ellipsis / play-glyph vocabulary the hint bars
 * carry renders as mojibake or replacement boxes. The sugar-shell side of
 * the finding is out of this client's reach, so the map lives app-local
 * here — one table ({@see GLYPH_FALLBACKS}) consulted by the hint
 * composer ({@see Chrome::frame()} / {@see Chrome::fitHint()}) through
 * {@see glyphText()}. Screens NEVER rewrite their own HINT constants for
 * this (the docs census parses those literals from source); the fallback
 * is a render-time substitution at the single composition choke point.
 *
 * The verdict reads the POSIX charset chain (LC_ALL, then LC_CTYPE, then
 * LANG) and demands POSITIVE evidence of non-Unicode before suppressing:
 * the exact 'C'/'POSIX' locale, or a locale that names an explicit
 * non-UTF-8 codeset ('en_US.ISO-8859-1'). Unset/empty values and bare
 * language tags keep the full glyphs — the exact symmetry of the 043
 * colour law (absence of information is not a suppression signal; an
 * ASCII-by-default verdict would rewrite the chrome of every UTF-8
 * terminal whose login never exported a locale). PHX_GLYPHS is the
 * owner knob mirroring PHX_TERMINAL: 'ascii' forces the fallbacks,
 * 'unicode' pins the full glyphs; any other value is ignored. Like the
 * colour arm, the verdict is read once per process and cached;
 * {@see resetGlyphs()} is the test seam.
 *
 * ## Content-widget roles (M-CONSOLE-48)
 *
 * Beyond the two chrome tokens, widgets (rating stars, badges, card titles,
 * the clear-rating danger mark, cast-avatar backgrounds) take their colors
 * from {@see widgetStyle()} / {@see avatarStyle()} — the ONLY legal home of
 * color hexes in src/ is the palette tables below. Four widgets used to
 * hardcode raw truecolor (`#ffffff` card titles included), so they rendered
 * identically under every theme and illegibly on light terminals; a drift
 * pin (ThemePaletteSoleSourceTest) censuses src/ for hex literals outside
 * this file and keeps that bypass class permanently red. Nocturne carries
 * the historical hexes verbatim so the default theme stays byte-identical
 * to the pre-palette emission — with ONE disclosed exception: the badge is
 * lifted from `#0066cc` to `#5fafff` (CON-23), because the default theme
 * is what dark terminals run and the old blue failed AA there (3.77:1 on
 * #000000, 2.99:1 on #1e1e1e); Daylight remaps every role that was
 * illegible on a light field (dark gold, its own accent, terminal-default
 * title, dark red) and swaps the avatar ramp for pastel backgrounds.
 *
 * ## Name vs. id — the wire law
 *
 * `$name` is the human-readable label the picker renders; `$id` is the canonical
 * lowercase wire identifier. Since phlix-server's S85-era strict theme
 * validation (UserRepository::validateThemeId), PUT /api/v1/users/me/settings
 * accepts ONLY an id in BuiltInThemes::IDS ('nocturne'/'daylight'/'midnight')
 * or an enabled plugin theme slug — anything else, display names included,
 * answers 400. Every settings sync therefore sends {@see $id} and never
 * {@see $name}.
 *
 * ## Style-graph memoization (S-shell-032)
 *
 * The style factories below mint a fresh immutable {@see Style} graph on
 * every call, and the App's per-frame chrome path reaches them each
 * repaint. Graphs are now memoized per (ambient colour profile,
 * suppression verdict, palette inputs) scope: N frames rebuild each node
 * exactly once and a hit hands back the identical Style — safe to share
 * because Style is immutable (every fluent setter clones). The fail-loud
 * role/slot guards still run BEFORE the memo, so a bad call is convicted
 * on every call, never served from cache. {@see resetStyleGraph()} and
 * {@see styleGraphBuilds()} are the test seams mirroring the detection
 * cache law.
 *
 * ## Fallback disclosure (S-shell-10, finding 014)
 *
 * Since the estate theme-registry work the server accepts built-in ids AND
 * enabled plugin theme slugs on the settings wire, so a member living on
 * 'emerald-abyss' on the web lands on plain Nocturne here with nothing
 * saying why. {@see byName()} still returns Nocturne (the never-crash-the-
 * boot law stands) but RECORDS the unknown id, and {@see fallbackDisclosure()}
 * renders the one-line localized note ('theme.plugin_only', carried by all
 * seven catalogs) for the surface applying the theme to print. Empty/unset
 * values stay silent — a theme was never chosen there, not hidden by a
 * plugin. The upstream rider (finding 056) publishes the built-in id list
 * as a shared constant; the tripwire pin lives in
 * ThemePaletteSoleSourceTest, naming the other two copies.
 */
final readonly class Theme
{
    /**
     * @param string  $name   human-readable name (shown in the T2 picker) — UI-only, never sent on the wire
     * @param string  $id     canonical lowercase wire id, the ONLY theme value the
     *                        server accepts on PUT /api/v1/users/me/settings
     *                        (phlix-server's BuiltInThemes::IDS — 'nocturne',
     *                        'daylight', 'midnight' — or a plugin theme slug);
     *                        the display name is NOT a valid wire value
     * @param ?string $accent brand / emphasis color as hex (`#rrggbb`), or null for the terminal default
     * @param ?string $muted  status-hint color as hex, or null for the terminal default
     * @param bool    $isCatalogRow server-catalogue ghost-row marker: a row merged from
     *                        {@see setServerCatalog()} carries no palette this client can
     *                        render — the picker shows it disabled ({@see pickerLabel()})
     *                        and {@see byName()} forces the plugin-only disclosure when
     *                        one is selected [S-shell-020, finding console-shell-020]
     */
    public function __construct(
        public string $name,
        public string $id,
        public ?string $accent = null,
        public ?string $muted = null,
        public bool $isCatalogRow = false,
    ) {
    }

    /**
     * The colour-environment variables {@see DetectionChain} consults, read
     * through the house env doctrine (getenv() is the one true process-
     * environment read — PosterLoader/DownloadService) into the chain's
     * hermetic map. A non-empty injected map is a COMPLETE replacement per
     * the vendor Env rule, so this list is the full ladder vocabulary.
     */
    private const DETECTION_KEYS = [
        'CLICOLOR_FORCE',
        'FORCE_COLOR',
        'NO_COLOR',
        'CLICOLOR',
        'TERM',
        'COLORTERM',
        'TERM_PROGRAM',
        'WT_SESSION',
        'GOOGLE_CLOUD_SHELL',
        'TMUX',
        'STY',
    ];

    /**
     * The one mutable state in this readonly class: [cached chain verdict,
     * --force-color flag]. Held in a by-ref static local (not a static
     * property — a readonly class forbids default-valued statics outright).
     *
     * @return array{0: ?DetectionChain, 1: bool}
     */
    private static function &detectionState(): array
    {
        static $state = [null, false];

        return $state;
    }

    /**
     * Run the vendor detection ladder ONCE and cache it (finding 025's
     * "call DetectionChain once, cache the verdict"). Every colour and
     * run-gate question in the estate answers from this single object.
     */
    public static function detection(): DetectionChain
    {
        $state = &self::detectionState();

        if ($state[0] instanceof DetectionChain) {
            return $state[0];
        }

        $env = [];
        foreach (self::DETECTION_KEYS as $key) {
            $value = getenv($key);
            if ($value !== false) {
                $env[$key] = $value;
            }
        }

        // TERM is ALWAYS present in the map — unset normalises to '' — which
        // serves two laws at once: the house doctrine (getenv() is the one
        // true read; a non-empty injected map is the chain's complete
        // replacement, so a stale $_ENV snapshot can never leak in), and the
        // 043 degrade identity (unset and empty are the same uninformative
        // signal, both riding the CP-10 colorless floor).
        $env['TERM'] = getenv('TERM') ?: '';

        // Console knob (finding 043): PHX_TERMINAL overrides TERM for the
        // whole detection — the run-gate and the colour arm share it.
        $termOverride = getenv('PHX_TERMINAL');
        if (is_string($termOverride) && $termOverride !== '') {
            $env['TERM'] = $termOverride;
        }

        // --force-color feeds chain step 1 without mutating the real
        // environment (subprocesses must inherit the honest picture).
        if ($state[1] === true) {
            $env['CLICOLOR_FORCE'] = '1';
        }

        $chain = DetectionChain::detect($env);
        $state[0] = $chain;

        return $chain;
    }

    /**
     * In-process seam for `phlix run --force-color`: pins chain step 1 for
     * every subsequent verdict. Idempotent; clears the cache so a verdict
     * taken before the flag is not served stale.
     */
    public static function forceColor(bool $forced = true): void
    {
        $state = &self::detectionState();
        $state[1] = $forced;
        $state[0] = null;
    }

    /**
     * Test seam mirroring the vendor Probe::_reset() semantics (the name is
     * PSR1-compliant here because src/ is inside the phpcs corpus): drops the
     * cached verdict and the forced flag so a suite may re-arrange the
     * environment between assertions without leaking either.
     */
    public static function resetDetection(): void
    {
        $state = &self::detectionState();
        $state = [null, false];
    }

    /**
     * Whether every styled surface here renders COLOR-FREE: the vendor chain
     * answered `none` (NO_COLOR present, CLICOLOR=0, TERM=dumb, forced-off
     * FORCE_COLOR) or `ascii` (no colour vocabulary at all).
     *
     * [PLATE row 11 / vendor CP-10, measured rotation]: the console's old
     * `TERM=unknown` add-on is discharged — the vendor ladder itself now
     * floors ANY uninformative TERM name (unset, empty, 'unknown', and every
     * unfamiliar family) onto the colorless rung, so the add-on's whole domain
     * is the chain's own answer. sugar-colorprofile is the fleet colour SSOT
     * (CP-22); re-forking its verdict here was always the thing being retired.
     *
     * Suppression is colour-only by law: bold, faint and reverse attributes
     * survive (the class docblock; pinned by ThemeColorSuppressionTest).
     */
    public static function colorSuppressed(): bool
    {
        $level = self::detection()->level();

        return $level === DetectionChain::LEVEL_NONE || $level === DetectionChain::LEVEL_ASCII;
    }

    /**
     * Machine-readable reason for the current {@see colorSuppressed()}
     * verdict — the chain's own source string ('env:NO_COLOR',
     * 'env:TERM=dumb', 'env:CLICOLOR=0', 'env:FORCE_COLOR', ...). Since the
     * vendor CP-10 floor the level alone no longer distinguishes an explicit
     * suppression leg from the colorless default; the SOURCE does
     * ('fallback:default' names the floor). Meaningful only while suppressed.
     */
    public static function colorSuppressionReason(): string
    {
        return self::detection()->source();
    }

    /**
     * The glyph fallback SOURCE TABLE [phlix-console-screens-054]: every
     * non-ASCII glyph in the app's hint/chrome vocabulary mapped to its
     * pure-ASCII substitute, applied by {@see glyphText()} only when
     * {@see glyphsSuppressed()} says the terminal cannot render Unicode.
     * This constant is the single place these literals are spelled for the
     * fallback path — hint composition rewrites through the table, never
     * through scattered per-site pairs.
     *
     * The table covers the finding's full vocabulary: the four literals its
     * acceptance names (return symbol U+23CE, light shade U+2591, black
     * heart suit U+2665, black right-pointing triangle U+25B6) plus the
     * restart arrow (U+21BA), the four navigation arrows (U+2190..2193),
     * the middle dot (U+00B7), the ellipsis (U+2026) and the en dash
     * (U+2013) the census found in shipped hint text, plus the
     * multiplication sign (U+00D7) Chrome's collapsed too-small size
     * notice spells [review console-shell-035] — the size warning is
     * chrome vocabulary too, and the one line a shrunken terminal is
     * guaranteed to read must not garble there. The house Enter glyph
     * moved to U+21B5 (↵, denser font coverage) at
     * phlix-console-screens-069, so both Enter marks are keyed: U+21B5 for
     * the swept hint bars and U+23CE for the src/Ui widget (the rating
     * picker's confirm bar) that still spells the old one. strtr consults the
     * keys longest-match-first per position, so single-codepoint entries
     * compose safely in any adjacency.
     *
     * [phlix-console-once-017] extends the same table from the hint sweep to
     * the widget/box vocabulary it left unrouted: the rating badge's star
     * trio (U+2605 filled, U+2606 empty, U+00BD half), the single
     * right-pointing angle quotation mark (U+203A) the header breadcrumb and
     * the palette prompt spell, and the light box-drawing sextet
     * (U+250C/2510/2514/2518 corners, U+2500 rule, U+2502 post) the metrics
     * and SyncPlay overlays frame their boxes with and the scrubber ticks
     * chapter boundaries with — the scrubber's solid fill (U+2588) rides the
     * same bar string as its already-keyed U+2591 shade, and the palette's
     * end-of-filter caret (U+258F) rides the composed QuickPick frame. Every
     * one of these substitutes is exactly one cell wide, so the routed
     * surfaces keep their width budgets on the ASCII arm too — the
     * degradation is uniform, never a re-flow (the S-screens-20
     * map-before-fit law in the widget form).
     *
     * [phlix-console-once-017 r1] the review measured that the app-wide
     * frame still leaked: sugar-panels draws ROUNDED corners (U+256D..2570),
     * keyed nowhere, so the light sextet above could not sweep a vendor
     * frame — the frame border is now handed {@see frameBorder()} at
     * composition, and the rounded quartet rides here as the backstop for
     * any composed surface mapped after the fact. The palette's overflow
     * sibling (U+22EF) and its position-marker arrow (U+2195) join the
     * caret: both are emitted by the vendor's own chrome, and both get
     * one-cell forms because the palette box is mapped post-composition.
     *
     * @var array<string, string>
     */
    public const GLYPH_FALLBACKS = [
        "\u{23CE}" => 'Enter', // legacy Enter token (rating picker confirm bar)
        "\u{21B5}" => 'Enter', // the house Enter glyph in hint bars [screens-069]
        "\u{21BA}" => 'Restart', // resume/start-over affordance mark
        "\u{2665}" => '+', // favorite marker (the classic ASCII plus)
        "\u{25B6}" => '>', // play / selection marker
        "\u{2591}" => '-', // light-shade skeleton and empty-bar fill
        "\u{2191}" => '^', // up arrow
        "\u{2193}" => 'v', // down arrow
        "\u{2190}" => '<', // left arrow
        "\u{2192}" => '>', // right arrow
        "\u{00B7}" => '-', // middle dot separator
        "\u{2026}" => '...', // ellipsis (also Chrome's hint-elision gap)
        "\u{2013}" => '-', // en dash separator
        "\u{00D7}" => 'x', // multiplication sign (collapsed size notice) [console-shell-035]
        "\u{2605}" => '*', // rating badge filled star [console-once-017]
        "\u{2606}" => '-', // rating badge empty star [console-once-017]
        "\u{00BD}" => 'h', // rating badge half star [console-once-017]
        "\u{203A}" => '>', // angle quote (breadcrumb join, palette prompt) [console-once-017]
        "\u{250C}" => '+', // box-drawing light down-and-right [console-once-017]
        "\u{2510}" => '+', // box-drawing light down-and-left [console-once-017]
        "\u{2514}" => '+', // box-drawing light up-and-right [console-once-017]
        "\u{2518}" => '+', // box-drawing light up-and-left [console-once-017]
        "\u{2500}" => '-', // box-drawing light horizontal [console-once-017]
        "\u{2502}" => '|', // box-drawing light vertical (also the scrubber chapter tick) [console-once-017]
        "\u{2588}" => '#', // full block (scrubber / bar filled cell) [console-once-017]
        "\u{258F}" => '|', // left one-eighth block (palette end-of-filter caret) [console-once-017]
        "\u{256D}" => '+', // rounded upper-left (sugar-panels' default corner) [console-once-017 r1]
        "\u{256E}" => '+', // rounded upper-right [console-once-017 r1]
        "\u{256F}" => '+', // rounded lower-right [console-once-017 r1]
        "\u{2570}" => '+', // rounded lower-left [console-once-017 r1]
        "\u{22EF}" => '.', // midline horizontal ellipsis (palette filter-overflow dots) [console-once-017 r1]
        "\u{2195}" => '^', // up-down arrow (palette showing-position marker) [console-once-017 r1]
    ];

    /**
     * The box/palette CHROME vocabulary: the subset of {@see GLYPH_FALLBACKS}
     * a vendor-drawn frame may carry — the light box-drawing sextet, the
     * rounded corner quartet sugar-panels actually paints, the palette
     * caret, its overflow dots and the position-marker arrow. Every
     * substitute is one display cell wide, so {@see chromeText()} may run
     * AFTER a vendor measured the frame it sweeps (the composed palette
     * box keeps its exact display width on the ASCII arm). The
     * CONTENT-reading substitutes (stars, the half mark, the multiplication
     * sign, en dash, ellipsis, angle quote) are deliberately NOT in this
     * set: server/user bytes riding a composed surface — a media title
     * containing `½` — must survive byte-identical on an ASCII terminal
     * [review console-once-017 r1, minor].
     */
    private const CHROME_GLYPHS = [
        "\u{250C}", "\u{2510}", "\u{2514}", "\u{2518}", "\u{2500}", "\u{2502}",
        "\u{256D}", "\u{256E}", "\u{256F}", "\u{2570}",
        "\u{258F}", "\u{22EF}", "\u{2195}",
    ];

    /**
     * The locale variables the glyph verdict consults, in POSIX charset
     * precedence (LC_ALL overrides LC_CTYPE overrides LANG). Language
     * alone says nothing about the codeset, so LC_MESSAGES (which the i18n
     * catalog chain reads) is deliberately NOT here.
     */
    private const GLYPH_LOCALE_KEYS = ['LC_ALL', 'LC_CTYPE', 'LANG'];

    /**
     * The one glyph state: the cached suppression verdict. By-ref static
     * local, the same idiom {@see detectionState()} uses (a readonly class
     * forbids default-valued static properties outright).
     *
     * @return array{0: ?bool}
     */
    private static function &glyphState(): array
    {
        static $state = [null];

        return $state;
    }

    /**
     * Whether this terminal's locale vocabulary carries Unicode: the
     * counterpart to {@see colorSuppressed()} on the GLYPH dimension. True
     * only on POSITIVE evidence of a non-Unicode charset — the exact 'C'
     * or 'POSIX' locale, or a locale naming an explicit non-UTF-8 codeset.
     * Unset/empty values and bare language tags resolve to false (keep the
     * glyphs), mirroring the 043 colour law that absence of information is
     * never a suppression signal; the run gate already refuses the genuinely
     * line-mode `dumb`/`unknown` terminals through {@see basicTerminal()}.
     * `PHX_GLYPHS` is the owner override: 'ascii' forces the fallbacks,
     * 'unicode' pins the full glyphs, anything else is ignored. The verdict
     * is computed once per process and cached exactly like the colour chain.
     */
    public static function glyphsSuppressed(): bool
    {
        $state = &self::glyphState();

        if ($state[0] !== null) {
            return $state[0];
        }

        $verdict = self::detectGlyphSuppression();
        $state[0] = $verdict;

        return $verdict;
    }

    /**
     * Drop the cached glyph verdict — the test seam mirroring
     * {@see resetDetection()}, so a suite may re-arrange the locale
     * environment between assertions without leaking either.
     */
    public static function resetGlyphs(): void
    {
        $state = &self::glyphState();
        $state = [null];
        unset($state);
    }

    /**
     * Render $text with the ASCII {@see GLYPH_FALLBACKS} substitute for
     * every mapped glyph when the terminal lacks Unicode, and BYTE-IDENTICAL
     * to the input otherwise — including the whole-map substitution loop the
     * fallback pins run, so a table entry can never sit inert. The hint
     * composer in Chrome calls this at the single choke point; screens keep
     * their Unicode HINT constants and the docs census keeps parsing them.
     */
    public static function glyphText(string $text): string
    {
        if ($text === '' || !self::glyphsSuppressed()) {
            return $text;
        }

        return strtr($text, self::GLYPH_FALLBACKS);
    }

    /**
     * The border set a vendor-drawn frame should use: the app's rounded
     * default on a Unicode terminal (byte-identical to sugar-panels' own
     * draw-time fallback, so every golden frame is untouched), and
     * {@see Border::ascii()} — '+', '-', '|' at the SAME one-cell geometry
     * — when {@see glyphsSuppressed()} reports a non-Unicode locale.
     * Handing it at the border seam (before the vendor measures) means a
     * frame never emits a box-drawing byte an ASCII terminal would
     * mojibake, and no composed frame has to be swept afterwards — the
     * body text inside it stays server bytes [review console-once-017 r1,
     * major]. Call sites: Chrome::frame(), the vendor-bordered src/Ui
     * modals and the App's insecure-banner splice.
     */
    public static function frameBorder(): Border
    {
        return self::glyphsSuppressed() ? Border::ascii() : Border::rounded();
    }

    /**
     * Render $text through the chrome-only subset of the table — the
     * POST-COMPOSITION map for a vendor-drawn box (the palette frame).
     * Identity whenever the terminal has Unicode, exactly like
     * {@see glyphText()}; unlike it, it never touches content-reading
     * substitutes, so labels and typed filter text inside the swept box
     * survive byte-identical on an ASCII terminal. Every entry it maps is
     * one cell wide (pinned in the suite), which is what makes running it
     * after the vendor's width math safe.
     */
    public static function chromeText(string $text): string
    {
        if ($text === '' || !self::glyphsSuppressed()) {
            return $text;
        }

        /** @var ?array<string, string> $map */
        static $map = null;
        if ($map === null) {
            $map = array_intersect_key(self::GLYPH_FALLBACKS, array_flip(self::CHROME_GLYPHS));
        }

        return strtr($text, $map);
    }

    /**
     * The uncached ladder: owner knob first, then the first non-empty
     * variable in {@see GLYPH_LOCALE_KEYS} decides — the chain does not
     * union, exactly like POSIX itself. No evidence at all keeps Unicode.
     */
    private static function detectGlyphSuppression(): bool
    {
        $knob = getenv('PHX_GLYPHS');
        if (is_string($knob) && $knob !== '') {
            $mode = strtolower($knob);
            if ($mode === 'ascii') {
                return true;
            }
            if ($mode === 'unicode') {
                return false;
            }
            // Any other value is not a verdict — fall through to the chain.
        }

        foreach (self::GLYPH_LOCALE_KEYS as $variable) {
            $value = getenv($variable);
            if (!is_string($value) || $value === '') {
                continue;
            }

            return !self::localeCarriesUnicode($value);
        }

        return false;
    }

    /**
     * Positive-evidence charset read: 'C'/'POSIX' is the canonical
     * non-Unicode pair; a codeset suffix naming anything but UTF-8 (in any
     * of its common spellings) suppresses; 'C.UTF-8' and every UTF-8 shape
     * carry the glyphs; a bare language tag (no codeset claimed, '@modifier'
     * alone) makes no non-Unicode claim, so it keeps them.
     */
    private static function localeCarriesUnicode(string $locale): bool
    {
        $lower = strtolower(trim($locale));

        if ($lower === 'c' || $lower === 'posix') {
            return false;
        }

        if (preg_match('/utf-?8/', $lower) === 1) {
            return true;
        }

        // Strip the @modifier, then ask whether a codeset was named at all.
        $base = (string) preg_replace('/@.*$/', '', $lower);
        if (preg_match('/\.[^.]+$/', $base) === 1) {
            return false; // an explicit non-UTF-8 codeset, e.g. iso-8859-1
        }

        return true; // bare language tag — no charset claim, no suppression
    }

    /**
     * Whether the detected terminal cannot ADDRESS a full-screen app: the
     * literal `dumb` (line-mode) or ncurses' `unknown` fallback — read
     * through {@see detection()}, so PHX_TERMINAL and --force-color apply
     * here exactly as they do to the colour arm.
     *
     * This is the `bin/phlix run` refusal predicate (finding 043 narrowed
     * it): an unset/empty TERM is NO LONGER a refusal — those boot on the
     * CP-10 colorless floor instead of being locked out (colour drops,
     * decoration survives). Colour questions go to {@see colorSuppressed()},
     * never here.
     */
    public static function basicTerminal(): bool
    {
        $term = strtolower(self::detection()->term());

        return $term === 'dumb' || $term === 'unknown';
    }

    /**
     * A ready style for the " Phlix " brand token. Under Nocturne (accent null)
     * this is a plain {@see Style::new()} that renders text unchanged (zero SGR),
     * keeping the header byte-identical to today. Otherwise it carries the accent
     * foreground, profile-resolved for the terminal. Under {@see colorSuppressed()}
     * the color is dropped — same zero-SGR identity as Nocturne.
     */
    public function brandStyle(): Style
    {
        return self::styleMemo('brand|' . ($this->accent ?? '-'), function (): Style {
            if ($this->accent === null || self::colorSuppressed()) {
                return Style::new();
            }

            return Style::new()->fg(Color::hex($this->accent))->resolveProfile();
        });
    }

    /**
     * A ready style for the status-hint line. Null muted → plain (unchanged)
     * style; otherwise the muted foreground, profile-resolved. Under
     * {@see colorSuppressed()} the color is dropped (plain style).
     */
    public function statusStyle(): Style
    {
        return self::styleMemo('status|' . ($this->muted ?? '-'), function (): Style {
            if ($this->muted === null || self::colorSuppressed()) {
                return Style::new();
            }

            return Style::new()->fg(Color::hex($this->muted))->resolveProfile();
        });
    }

    /** Role token: filled rating stars and match-score emphasis. */
    public const ROLE_STAR = 'star';

    /** Role token: the "Because You Watched" recommendation badge. */
    public const ROLE_BADGE = 'badge';

    /** Role token: recommendation-card title text. */
    public const ROLE_TITLE = 'title';

    /** Role token: the clear-rating (danger) mark. */
    public const ROLE_DANGER = 'danger';

    /**
     * Content-widget palette: theme id => role => [hex|null, bold]. A null hex
     * means "terminal default" (daylight's title — the one text whose whole job
     * was contrast, honestly degraded rather than recolored).
     *
     * Nocturne carries the four widgets' historical hexes verbatim (M48 zero-
     * golden law: default-theme emission stays byte-identical) EXCEPT the
     * badge — a disclosed golden move (CON-23): the historical `#0066cc`
     * measured 3.77:1 on #000000 and 2.99:1 on #1e1e1e, below the 4.5:1 AA
     * body-text floor on the dark fields the default theme actually runs on,
     * so it takes Midnight's lift `#5fafff` (9.06:1 on #000000, 7.19:1 on
     * #1e1e1e; ThemeMutedContrastTest re-measures and pins both dark themes).
     * Daylight maps every role illegible on light terminals; Midnight's badge
     * sits on its accent `#5fafff`, the same lift Nocturne now carries.
     *
     * @var array<string, array<string, array{?string, bool}>>
     */
    private const ROLE_COLORS = [
        'nocturne' => [
            self::ROLE_STAR => ['#ffcc00', true],
            self::ROLE_BADGE => ['#5fafff', true],
            self::ROLE_TITLE => ['#ffffff', false],
            self::ROLE_DANGER => ['#ff6666', true],
        ],
        'daylight' => [
            self::ROLE_STAR => ['#7a5c00', true],
            self::ROLE_BADGE => ['#005f87', true],
            self::ROLE_TITLE => [null, false],
            self::ROLE_DANGER => ['#a40000', true],
        ],
        'midnight' => [
            self::ROLE_STAR => ['#ffcc00', true],
            self::ROLE_BADGE => ['#5fafff', true],
            self::ROLE_TITLE => ['#ffffff', false],
            self::ROLE_DANGER => ['#ff6666', true],
        ],
    ];

    /**
     * Cast-avatar background ramp: theme id => six hues, slot-picked by
     * crc32(member name) — the historical order is preserved on the dark
     * postures, daylight swaps in pastels so the dimmed initials keep a
     * readable field on light terminals.
     *
     * @var array<string, list<string>>
     */
    private const AVATAR_RAMPS = [
        'nocturne' => ['#ff0000', '#00ff00', '#ffff00', '#0000ff', '#ff00ff', '#00ffff'],
        'daylight' => ['#ffcccc', '#ccffcc', '#ffffcc', '#ccccff', '#ffccff', '#ccffff'],
        'midnight' => ['#ff0000', '#00ff00', '#ffff00', '#0000ff', '#ff00ff', '#00ffff'],
    ];

    /**
     * The ready style for a content-widget role: the role's attributes (bold
     * when it carries emphasis, reverse for an interactive cursor) plus the
     * theme's hex for it, profile-resolved exactly like {@see brandStyle()}.
     * A null role hex renders attribute-only (terminal default color) — and
     * under {@see colorSuppressed()} every role renders that way: attributes
     * kept, color dropped.
     *
     * Unknown theme id or unknown role is a programming error — fail loud at
     * the boundary rather than silently render someone's stale guess (the
     * preset list and these tables drift-check pin themselves in tests).
     */
    public function widgetStyle(string $role, bool $reversed = false): Style
    {
        // The fail-loud boundary stays OUT of the memo: an unknown role is a
        // programming error on EVERY call, not a cacheable value. The key
        // carries the resolved palette bytes (not the theme id) so two
        // instances sharing an id but not a palette can never collide.
        [$hex, $bold] = $this->widgetRole($role);

        return self::styleMemo(
            'widget|' . ($hex ?? '-') . '|' . ($bold ? 'bold' : '-') . '|' . ($reversed ? 'rev' : '-'),
            function () use ($hex, $bold, $reversed): Style {
                $style = Style::new();
                if ($bold) {
                    $style = $style->bold();
                }
                if ($reversed) {
                    $style = $style->reverse();
                }
                if ($hex !== null && !self::colorSuppressed()) {
                    $style = $style->fg(Color::hex($hex));
                }

                return $style->resolveProfile();
            },
        );
    }

    /**
     * The raw palette hex for a content-widget role (null = terminal default),
     * before any profile resolution or color suppression — the token the
     * contrast pins measure. Same fail-loud boundary as {@see widgetStyle()}.
     */
    public function widgetHex(string $role): ?string
    {
        return $this->widgetRole($role)[0];
    }

    /**
     * @return array{?string, bool}
     */
    private function widgetRole(string $role): array
    {
        $palette = self::ROLE_COLORS[$this->id]
            ?? (self::isRecognizedCatalogId($this->id) ? self::ROLE_COLORS['nocturne'] : null)
            ?? throw new InvalidArgumentException("Theme '{$this->id}' has no widget palette");

        return $palette[$role]
            ?? throw new InvalidArgumentException("Unknown widget color role '{$role}'");
    }

    /**
     * A cast-avatar chip style: the dimmed initials look the widgets shipped
     * with, on the theme's ramp slot ($slot is the historical crc32 of the
     * member name — the call site keeps the slotting, the theme keeps the hues).
     * Under {@see colorSuppressed()} the chip keeps its faint attribute and
     * loses only the colored field.
     */
    public function avatarStyle(int $slot): Style
    {
        if ($slot < 0) {
            throw new InvalidArgumentException("Avatar slot {$slot} must be non-negative");
        }

        $ramp = self::AVATAR_RAMPS[$this->id]
            ?? (self::isRecognizedCatalogId($this->id) ? self::AVATAR_RAMPS['nocturne'] : null)
            ?? throw new InvalidArgumentException("Theme '{$this->id}' has no avatar ramp");

        // Keyed on the picked hue, not the slot: a cast row is a handful of
        // ramp slots, so the graph stays tiny while the per-member crc32
        // slotting law at the call site is untouched.
        $hex = $ramp[$slot % count($ramp)];

        return self::styleMemo('avatar|' . $hex, function () use ($hex): Style {
            $style = Style::new()->faint();
            if (!self::colorSuppressed()) {
                $style = $style->bg(Color::hex($hex));
            }

            return $style->resolveProfile();
        });
    }

    /**
     * The memoized style graph: [scope-keyed Style cache, build counter].
     * A by-ref static local, the same idiom {@see detectionState()} uses
     * (a readonly class forbids default-valued static properties outright).
     * [S-shell-032]
     *
     * @return array{0: array<string, Style>, 1: int}
     */
    private static function &styleGraphState(): array
    {
        static $state = [[], 0];

        return $state;
    }

    /**
     * The cache scope that invalidates every memoized graph: the ambient
     * profile {@see Style::new()} bakes in (null resolves to TrueColor,
     * exactly like the vendor factory) plus the colour-suppression verdict
     * the builders consult. A {@see resetDetection()} that CHANGES the
     * verdict lands on a different scope, so the memo can never serve a
     * stale look across an environment move.
     *
     * @return non-empty-string
     */
    private static function styleGraphScope(): string
    {
        $profile = Style::defaultProfile() ?? ColorProfile::TrueColor;

        return $profile->name . '|' . (self::colorSuppressed() ? 'mono' : 'color');
    }

    /**
     * Shared graph node: build once per (scope, key) and hand back the
     * identical immutable {@see Style} on every later call [S-shell-032].
     */
    private static function styleMemo(string $key, \Closure $build): Style
    {
        $state = &self::styleGraphState();
        $scoped = self::styleGraphScope() . '|' . $key;

        if (!isset($state[0][$scoped])) {
            $state[1]++;
            $state[0][$scoped] = $build();
        }

        return $state[0][$scoped];
    }

    /** Test seam: how many style graphs have actually been built. */
    public static function styleGraphBuilds(): int
    {
        return self::styleGraphState()[1];
    }

    /**
     * Test seam mirroring {@see resetDetection()}: drop the memoized style
     * graph and its build counter.
     */
    public static function resetStyleGraph(): void
    {
        $state = &self::styleGraphState();
        $state = [[], 0];
        unset($state);
    }

    /**
     * The identity / default theme: no chrome colors, so the app renders exactly
     * as it did before the theme system existed — except the recommendation
     * badge, lifted to `#5fafff` for dark-field AA (CON-23; see ROLE_COLORS).
     */
    public static function nocturne(): self
    {
        return new self('Nocturne', 'nocturne', null, null);
    }

    /** Accent + muted tuned for LIGHT terminals (deep teal on a light field). */
    public static function daylight(): self
    {
        return new self('Daylight', 'daylight', '#005f87', '#6b6b6b');
    }

    /**
     * Accent + muted tuned for DARK terminals (bright blue on a dark field).
     * The muted grey clears WCAG AA on every common dark backdrop: measured
     * 5.19:1 on #1e1e1e, 5.11:1 on #1e1e2e, 5.84:1 on #11111b, 6.54:1 on
     * #000000 (the pre-lift #6c7086 sat at 3.41:1 on #1e1e1e — below the
     * 4.5:1 body-text floor; ThemeMutedContrastTest re-measures and pins it).
     */
    public static function midnight(): self
    {
        return new self('Midnight', 'midnight', '#5fafff', '#8a8fa3');
    }

    /**
     * Every preset, in picker order (Nocturne first as the default).
     *
     * These three ids are the built-in theme vocabulary copied at three
     * sites in the estate — here, phlix-server's BuiltInThemes::IDS (the
     * value UserRepository::validateThemeId accepts, plugin slugs aside)
     * and phlix-ui's preset list. The console-leg tripwire is
     * ThemePaletteSoleSourceTest [S-shell-10/finding 056]: do not invent a
     * fourth local source of truth; when the upstream rider publishes the
     * shared constant, every copy swaps to it together.
     *
     * @return list<self>
     */
    public static function all(): array
    {
        $themes = [self::nocturne(), self::daylight(), self::midnight()];
        // One local source of truth for the built-in vocabulary: the trio's
        // ids are DERIVED from the presets above, not re-listed [review
        // console__shell S-shell-034, finding 056 local half]. When the
        // upstream rider publishes the shared constant, this derivation and
        // the estate copies (phlix-server BuiltInThemes::IDS, phlix-ui
        // presets) swap to it together; ThemePaletteSoleSourceTest reddens
        // any drift meanwhile.
        $seen = array_fill_keys(array_map(static fn (self $t): string => $t->id, $themes), true);

        // Server-catalog entries merge in AFTER the built-in trio, in server
        // order, deduped by id — the /api/v1/themes response lists the built-ins
        // too, and a second 'Nocturne' row in the picker would be a lie the
        // widget cannot verify. [phlix-console-once-026, S-console-once-19]
        // Each merged row carries the ghost-row marker: it has no palette this
        // client can render, so the picker shows it disabled and selecting one
        // forces the plugin-only disclosure [S-shell-020, finding console-shell-020].
        foreach (self::catalogState() as $entry) {
            if (isset($seen[$entry['id']])) {
                continue;
            }
            $seen[$entry['id']] = true;
            $themes[] = new self($entry['name'], $entry['id'], null, null, true);
        }

        return $themes;
    }

    /**
     * The label this theme occupies in the settings picker. Built-in presets
     * label themselves with their display name (unchanged bytes); a server-
     * catalogue ghost row — a plugin theme with no palette the console can
     * render — labels itself with the name plus a localized disabled marker,
     * so the row is visibly not a working choice instead of a silent no-op
     * that paints the Nocturne look and says nothing. [S-shell-020]
     */
    public function pickerLabel(): string
    {
        return $this->isCatalogRow
            ? Lang::t('theme.picker_disabled', ['name' => $this->name])
            : $this->name;
    }

    /**
     * The server theme catalog (S-console-once-19 / phlix-console-once-026):
     * the ui-theme slugs the connected server advertises on
     * `GET /api/v1/themes`, normalized to `list<array{id: string, name: string}>`
     * with lowercase ids. A by-ref static local, the same idiom
     * {@see fallbackState()} uses (a readonly class forbids default-valued
     * static properties outright). Empty catalog = the historic built-in-only
     * world: every picker and resolver behaves exactly as it did before this
     * seam existed, which is the honest degrade when the fetch fails or no
     * server is wired.
     *
     * @return list<array{id:string,name:string}>
     */
    private static function &catalogState(): array
    {
        static $entries = [];

        return $entries;
    }

    /**
     * Replace the server theme catalog wholesale (one fetch = one truth — a
     * stale union across servers would resurrect another host's themes).
     * Rows without a usable id are dropped; a missing name degrades to the id
     * so the picker can always render something. The ApiClient already shaped
     * the rows; this seam normalizes casing and re-validates defensively
     * because a process-wide catalog is exactly where a junk row would poison
     * every screen. [phlix-console-once-026, S-console-once-19]
     *
     * @param list<array<array-key, mixed>> $entries junk rows are the accepted
     *                               input here by design — the re-validation
     *                               arms above are the point of the seam
     *                               (tests convict the idless/blank-name drops).
     */
    public static function setServerCatalog(array $entries): void
    {
        $normalized = [];
        foreach ($entries as $entry) {
            // Coerce (not cast): the seam accepts junk by design — an array-
            // valued id used to TypeError here, it now drops like an idless row.
            $id = strtolower(trim(Coerce::str($entry['id'] ?? null)));
            if ($id === '') {
                continue;
            }
            $name = trim(Coerce::str($entry['name'] ?? null));
            $normalized[] = ['id' => $id, 'name' => $name === '' ? $id : $name];
        }

        $state = &self::catalogState();
        $state = $normalized;
        unset($state);
    }

    /** Drop the server catalog — the test seam, mirroring {@see resetDetection()}. */
    public static function resetServerCatalog(): void
    {
        $state = &self::catalogState();
        $state = [];
        unset($state);
    }

    /**
     * The normalized catalog as currently set (picker-relevant copy).
     *
     * @return list<array{id:string,name:string}>
     */
    public static function serverCatalogEntries(): array
    {
        return self::catalogState();
    }

    /**
     * Is $id (already-lowercase) a theme the server catalog recognized? The
     * palette-degrade gate below: recognized plugin themes borrow Nocturne's
     * widget palette (safe default-deny colors, honest chrome), while an id no
     * catalog ever carried keeps the historic fail-loud throw — the
     * sole-source contract in ThemePaletteSoleSourceTest stays armed.
     */
    private static function isRecognizedCatalogId(string $id): bool
    {
        foreach (self::catalogState() as $entry) {
            if ($entry['id'] === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fallback-disclosure recorder for the most recent {@see byName()}
     * call: the trimmed unknown id when that call resolved a NON-EMPTY value
     * no built-in preset matches, otherwise null. A by-ref static local, the
     * same idiom {@see detectionState()} uses (a readonly class forbids
     * default-valued static properties outright).
     *
     * PROCESS-GLOBAL, not per-call state [finding console-shell-025]: the
     * slot holds exactly one last-write-wins verdict for the whole process,
     * so ANY byName() anywhere overwrites it. Callers that mean to disclose
     * THEIR OWN resolution must read {@see fallbackDisclosure()} immediately
     * after their own byName() — that adjacency is the coupling, and it is
     * the caller's duty to keep it.
     *
     * @return array{0: ?string}
     */
    private static function &fallbackState(): array
    {
        static $state = [null];

        return $state;
    }

    /**
     * Resolve a preset from any persisted theme string (case-insensitive): a
     * canonical wire id ('midnight' — what the server stores and echoes back on
     * GET /api/v1/users/me/settings) or a legacy display name ('Midnight' — what
     * pre-wire-id client versions wrote into the local config). An unknown /
     * fossil / null-ish value (e.g. a pre-S85 'phlix-dark' row surviving on the
     * server) falls back to {@see nocturne()} so a stale or hand-edited config
     * can never crash the boot.
     *
     * The fallback is no longer silent for anything except an unset/blank
     * value [S-shell-10/finding 014]: a non-empty miss is exactly the shape
     * of a server-side plugin theme id, so it is recorded for
     * {@see fallbackDisclosure()} while the returned theme stays Nocturne.
     * A HIT on a server-catalogue ghost row is the same story wearing a
     * recognisable face [S-shell-020, finding console-shell-020]: the row
     * exists, but its palette is one the console cannot render, so selecting
     * it records the id too — the plugin-only disclosure fires instead of a
     * silent Nocturne no-op.
     */
    public static function byName(string $name): self
    {
        $trimmed = trim($name);
        $needle = strtolower($trimmed);
        $state = &self::fallbackState();
        $state[0] = null;

        foreach (self::all() as $theme) {
            if ($theme->id === $needle || strtolower($theme->name) === $needle) {
                if ($theme->isCatalogRow) {
                    $state[0] = $trimmed;
                }

                return $theme;
            }
        }

        if ($needle !== '') {
            $state[0] = $trimmed;
        }

        return self::nocturne();
    }

    /**
     * The unknown theme id recorded by the most recent {@see byName()} call,
     * or null when that call matched a built-in preset or resolved a blank
     * (never-chosen) value. Raw-trimmed display casing preserved so the
     * disclosure names exactly what the server carries.
     */
    public static function lastFallbackId(): ?string
    {
        return self::fallbackState()[0];
    }

    /**
     * The one-line localized note explaining a plugin-only theme id that
     * this client cannot render ('theme.plugin_only', interpolated with the
     * unknown id) — null when there is nothing to disclose. The surface
     * APPLYING a resolved theme prints this exactly once; it never changes
     * the theme verdict itself.
     */
    public static function fallbackDisclosure(): ?string
    {
        $id = self::lastFallbackId();

        return $id === null ? null : Lang::t('theme.plugin_only', ['id' => $id]);
    }
}
