<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Screen\Themed;
use SugarCraft\Core\Util\Clamp;
use SugarCraft\Core\Util\Width;
use SugarCraft\Panels\SugarPanels;
use SugarCraft\NavStack\Breadcrumb;
use SugarCraft\NavStack\NavStack;

/**
 * The full-window app shell: a header, a bordered content region, and a status
 * line, composed with sugar-panels. Screens render their body into the middle.
 *
 * When a breadcrumb $trail is supplied (the App threads it through the screen
 * stack), the header shows it (Home › Movies › The Matrix) instead of the bare
 * title, truncating from the left to fit the width so the deepest crumbs stay
 * visible.
 *
 * An optional {@see Theme} tints two tokens: the " Phlix " brand (its accent) and
 * the status line (its muted colour). Under the default {@see Theme::nocturne()}
 * both styles are plain (zero SGR), so the rendered frame is byte-identical to
 * the pre-theme output — the breadcrumb / title portion is never tinted. The
 * theme is applied per render (the App hands the top {@see Themed} screen the
 * active theme just before it renders); sugar-panels's ANSI-aware placement keeps
 * the injected SGR aligned.
 *
 * The borderless status leaf CLIPS (it does not wrap), so a hint longer than
 * the leaf would vanish silently from the right — exactly where every hint in
 * the app parks its safety key (`Esc  back`, `q  quit`). {@see fitHint()}
 * adapts the hint to the width before it is rendered, keeping whole words at
 * both ends and marking the elision with ` … ` (M-CONSOLE-45).
 *
 * The hint status line is also the single GLYPH-FALLBACK consumption point
 * [phlix-console-screens-054, S-screens-20]: {@see Theme::glyphText()} maps
 * the hint (and the elision marker) onto ASCII substitutes only when
 * {@see Theme::glyphsSuppressed()} reports a non-Unicode locale, so legacy
 * LANG/C terminals see `Enter  open` instead of mojibake while every screen
 * keeps its Unicode HINT constant byte-ident for the docs census.
 */
final class Chrome
{
    /** The brand token (space-padded) the theme's accent colours. */
    private const BRAND = ' Phlix ';

    /** What sits between the brand and the title/breadcrumb (kept un-tinted). */
    private const BRAND_SEP = ' ·  ';

    /**
     * [review console__uxdesign, m46] The minimum geometry the frame can
     * honestly render: CHROME_HEIGHT (8) + one body row. Below it the old
     * behaviour was silent compression — `max(0, rows - 8)` plus the
     * screens' own `max(1, …)` flooring squeezed the body into negative
     * space with no explanation. `frame()` now short-circuits to a plain
     * resize notice instead; the app keeps running and heals on the next
     * WindowSizeMsg (the vendor re-flow law review M5 documented).
     */
    public const MIN_ROWS = self::CHROME_HEIGHT + 1;

    /** Minimum columns: outer border (2) + panel border (2) + readable head. */
    public const MIN_COLS = 20;

    /**
     * A frame too small to be honest — every line pre-clipped to the
     * geometry, no panels (they cannot be trusted below the floor), no
     * styling (the theme may not even be readable at these widths).
     */
    private static function tooSmallNotice(int $cols, int $rows): string
    {
        $budget = max(1, $cols - 1);

        $size = Lang::t('chrome.too_small_size', ['cols' => $cols, 'rows' => $rows, 'min_cols' => self::MIN_COLS, 'min_rows' => self::MIN_ROWS]);
        if (Width::string($size) > $budget) {
            // [review console__shell-048] below roughly a third of the floor
            // width the sentence loses its tail — including the minimum the
            // user is being asked to reach — to the ellipsis. Collapse to the
            // short numeric form (have < need) so every cols/rows/min digit
            // survives at low widths; locale-neutral by construction.
            $size = $cols . '×' . $rows . '<' . self::MIN_COLS . '×' . self::MIN_ROWS;
        }

        // [review console-shell-035] both arms spell the size with U+00D7 —
        // the fallback table, not the terminal, decides how it prints:
        // identity on a Unicode locale, 'x' on a plain one. One choke
        // point, exactly like the hint arm in frame().
        $size = Theme::glyphText($size);

        $lines = [
            Lang::t('chrome.too_small_title'),
            $size,
            Lang::t('chrome.too_small_resize'),
        ];

        $fit = static fn (string $line): string => Truncate::withEllipsis($line, $budget);

        return implode("\n", array_map($fit, array_slice($lines, 0, max(1, $rows))));
    }

    /**
     * @param list<string> $trail breadcrumb labels, root-first; empty = bare title
     */
    public static function frame(string $title, string $body, string $hint, int $cols, int $rows, array $trail = [], ?Theme $theme = null): string
    {
        if ($cols < self::MIN_COLS || $rows < self::MIN_ROWS) {
            return self::tooSmallNotice($cols, $rows);
        }

        $theme ??= Theme::nocturne();

        // Glyph arm (S-screens-20/finding 054): map the hint BEFORE fitHint,
        // never after — an ASCII substitute can be WIDER than the glyph it
        // replaces, and the M-CONSOLE-45 budget law only holds if the final
        // string is what got measured. Identity on UTF-8 terminals, so the
        // existing golden surfaces are byte-untouched.
        $hint = Theme::glyphText($hint);

        $b = SugarPanels::new();

        // header = 1 fixed line, content = FILLS (flex/grow), status = 1 fixed line.
        // The content panel keeps its border (so the body width stays cols-4); the
        // header/status are borderless single lines, and a 1-row gap separates the
        // sections (sugar-panels draws an inter-panel divider on a borderless leaf's
        // only row at spacing 0, so use spacing 1 — the blank line reads as
        // breathing room). The content grows to fill everything left over.
        //
        // The accent colours ONLY the brand token; the separator + title/breadcrumb
        // stay plain. Under Nocturne brandStyle()/statusStyle() add no SGR, so this
        // concatenation reproduces the old ' Phlix  ·  ' . label header byte-for-byte.
        //
        // Sink law (M-CONSOLE-33 census): BRAND/BRAND_SEP are app constants and
        // $title/$trail are app literals or server text already sanitized at
        // DTO parse (Coerce::str law) — Chrome renders the app's OWN intentional
        // escapes and is deliberately not a re-escaping boundary.
        // [phlix-console-once-017 r1] that law decides WHAT the glyph map may
        // touch: the header's own joins (the brand separator, the breadcrumb
        // separator, the vendor elision/truncation markers) fall back through
        // the table, while $title/$trail bytes ride untouched — sweeping the
        // composed label rewrote a media title's '½' to the badge's 'h'.
        // Identity on a Unicode locale, so the golden headers are byte-untouched.
        $headerText = $theme->brandStyle()->render(self::BRAND)
            . Theme::glyphText(self::BRAND_SEP)
            . self::headerLabel($title, $trail, $cols);
        $header = $b->leaf($headerText)->withBorder(false)->withMinHeight(1);
        // The frame's own borders are app chrome, and they are the one box
        // every screen draws [review console-once-017 r1, major]: sugar-panels
        // defaults a bordered node to ROUNDED runes (U+256D..2570), which no
        // post-composition sweep keyed — so the routed inner widgets degraded
        // to '+---+' while the frame around them mojibaked. Hand the border
        // seam the arm's border set instead of mapping the composed frame:
        // the vendor then measures and draws ASCII runes on a plain terminal,
        // and the body it frames stays server bytes.
        $frameBorder = Theme::frameBorder();
        $content = $b->leaf($body)->withBorder(true)->withBorderStyle($frameBorder)->withGrow();
        $status = $b->leaf(
            $theme->statusStyle()->render(' ' . self::fitHint($hint, $cols))
        )->withBorder(false)->withMinHeight(1);

        $root = $b->vertical($header, $content, $status)->withSpacing(1)->withBorderStyle($frameBorder);

        return PanelRender::plain($b->render($root, max(1, $cols), max(1, $rows)));
    }

    /**
     * Chrome height overhead around the content body: root border (2) + two
     * spacing gaps (2) + header line (1) + status line (1) + content-panel
     * border (2) = 8. Kept in sync with {@see frame()}'s layout.
     */
    private const CHROME_HEIGHT = 8;

    /**
     * The one error-line renderer [CON-12/CON-45/CON-42]: wire-reason text is
     * unbounded server data, so it is cut to the content panel's display-cell
     * budget ($cols - 6) with a trailing ellipsis and voiced in the theme's
     * danger role. Returns the text only (no indent or newline); callers own
     * placement. Multi-line input is flattened to its first line so one error
     * can never steal body rows.
     */
    public static function errorLine(string $message, int $cols, ?Theme $theme = null): string
    {
        $first = preg_split('/\R/u', trim($message), 2);
        $line = Truncate::withEllipsis($first === false ? $message : (string) $first[0], $cols - 6);
        if ($line === '') {
            return '';
        }

        return ($theme ?? Theme::nocturne())->widgetStyle(Theme::ROLE_DANGER)->render($line);
    }

    /**
     * Cells the frame spends on the body's surrounds: outer border (2) +
     * content-panel border (2) = 4. Kept in sync with {@see frame()}'s layout
     * (the same arithmetic its `cols - 4` body leaf is built from).
     */
    private const BODY_INSET = 4;

    /**
     * [review phlix-console-admin-026] The one BODY-LINE clamp: a composed
     * status/header/tab/row line is fitted to the content panel's cell budget
     * (`cols - BODY_INSET`) AT BUILD TIME, before any renderer places it.
     *
     * Every admin screen composes such lines out of catalog prose plus server
     * text (a friendly name, a source URL, an ack sentence, a version pair) and
     * hands them to {@see frame()} as body. A line longer than the panel wraps,
     * and the wrap costs a body row the screen's own viewport math never
     * budgeted for — the table under it loses a row and the selected row can
     * fall off the frame. The in-group precedent is AdminMetricsScreen's
     * private clampLine; this is that law hoisted to the one place that owns
     * frame geometry, so the ten screens that had no copy cannot drift apart
     * the way the per-screen truncators of M-CONSOLE-47 already did.
     *
     * Multi-line input is clamped LINE BY LINE: a composed block (a source list
     * plus its per-source error legs, a hint plus its note) keeps every leg and
     * loses only the tails that overhang — a whole-string budget would delete
     * every leg after the first.
     *
     * The cut rides the house {@see Truncate} choke (grapheme- and
     * East-Asian-aware, announced with the house '…'), and a line that already
     * fits comes back BYTE-IDENTICAL, so wide-terminal goldens are untouched.
     */
    public static function clampLine(string $line, int $cols): string
    {
        $budget = max(1, $cols - self::BODY_INSET);

        if (!str_contains($line, "\n")) {
            return Truncate::withEllipsis($line, $budget);
        }

        return implode("\n", array_map(
            static fn (string $leg): string => Truncate::withEllipsis($leg, $budget),
            explode("\n", $line),
        ));
    }

    /**
     * How many body lines the content panel shows at a given terminal height.
     *
     * The content panel now FILLS the frame (sugar-panels flex/grow), so the
     * body is a deterministic `rows - CHROME_HEIGHT` — no probing. This equals EXACTLY
     * the number of body lines {@see frame()} displays at or above
     * {@see MIN_ROWS}; below it frame() short-circuits to the m46 resize
     * notice and shows no body at all. A screen that windows a scrolling
     * body (a grid, a table viewport) sizes it to THIS value (less any
     * in-content header lines of its own) so its rows fill the panel and the
     * selected row is never clipped; callers floor their own viewport so a 0
     * here is safe.
     */
    public static function bodyHeight(int $rows): int
    {
        return Clamp::nonNeg($rows - self::CHROME_HEIGHT);
    }

    /**
     * [review phlix-console-admin-054] The lead lines the STANDARD loading
     * preamble reserves before the skeleton bars: two blanks, the caption, one
     * blank (`"\n\n  " . $caption . "\n\n"`). The group norm — twenty of the
     * twenty-nine former hand-offset `Skeleton::bars()` sites sit on it, so
     * {@see skeletonHeight()} defaults here.
     */
    public const SKELETON_LEAD_STANDARD = 4;

    /** Lead tier for bodies whose caption carries a single leading blank. */
    public const SKELETON_LEAD_SPACED = 3;

    /**
     * Lead tier at the minimal reserve (2) — the Photos/Library/Books/Search
     * loading bodies open on the caption line itself. The MusicArtists /
     * Audiobooks / ArtistAlbums trio carries a leading blank but kept its
     * legacy −2 at the swap: this API preserves every screen's reserve
     * byte-for-byte, so normalizing that trio's extra line is rendering
     * tuning named here as follow-up debt, not part of the centralization.
     */
    public const SKELETON_LEAD_CAPTION = 2;

    /**
     * [phlix-console-client__screens::S-screens-063] Lead tier for a loading
     * body that opens on a GREETING above the caption (BrowseScreen: the
     * `browse.welcome` line, then the blank, then the caption, then the blank
     * the bars draw under). The caption and its two surrounding blanks are the
     * standard three, plus the greeting line and its leading blank.
     */
    public const SKELETON_LEAD_GREETING = 5;

    /**
     * [phlix-console-client__screens::S-screens-063] Lead tier for a loading
     * body framed by chrome on BOTH sides (ParentalControlsScreen: the section
     * tab row and its blank above, the blank and the status row below), with
     * the standard caption preamble between. Measured against the screen's own
     * table budget — {@see \Phlix\Console\Screen\ParentalControlsScreen}'s
     * viewportRows() has always reserved the same eight lines.
     */
    public const SKELETON_LEAD_TABBED = 8;

    /**
     * The one skeleton body-height budget: how many lines
     * {@see Skeleton::bars()} may draw once the screen's loading-preamble lead
     * lines are reserved, floored at 1. This replaces the per-screen
     * `max(1, bodyHeight() − N)` magic offsets that drifted across the
     * surface [review phlix-console-admin-054]; the floor rides the vendored
     * {@see Clamp} the repo had never imported [review phlix-console-admin-033].
     *
     * Each call site keeps the reserve its hand-rolled offset carried at the
     * swap — widening or tightening any screen's lead is now a tuning change
     * made here, in one place, instead of a re-magicked screen.
     */
    public static function skeletonHeight(int $rows, int $lead = self::SKELETON_LEAD_STANDARD): int
    {
        return Clamp::int(self::bodyHeight($rows) - $lead, 1, PHP_INT_MAX);
    }

    /**
     * Cells a hint loses to the frame's outer border (1 per side) — measured at
     * HEAD (M-CONSOLE-45): the borderless status leaf shows exactly `cols - 2`
     * hint cells; the 60-col probe rendered 58 and clipped the rest silently.
     */
    private const HINT_INSET = 2;

    /**
     * Padded marker left where middle words were elided — the omission
     * signal. The ellipsis it carries is Chrome's OWN glyph, so fitHint
     * routes it through {@see Theme::GLYPH_FALLBACKS} at composition time
     * [S-screens-20]: an ASCII terminal gets the padding-preserving ' ... '
     * form and the budget is measured from whatever string is actually
     * joined.
     */
    private const HINT_GAP = ' … ';

    /**
     * Fit a status hint to the terminal width by dropping WHOLE whitespace-run
     * delimited words from the middle (M-CONSOLE-45).
     *
     * Every hint in the app parks its safety-relevant key at the END
     * (`Esc  back`, `q  quit`, `Esc cancel`, `Esc done`), and the borderless
     * status leaf right-clips — so the old behavior deleted exactly the tokens
     * a stuck user needs, with no signal. The fit keeps a run of whole words
     * from the front and a run of whole words from the back (the tail capped at
     * half the usable budget, so both ends keep a share) joined by
     * {@see HINT_GAP} — composed through {@see Theme::glyphText()} so the
     * marker itself survives an ASCII-only locale. A hint that already fits
     * is returned BYTE-IDENTICAL, so
     * wide-terminal rendering — and the Docs pins that read the shipped hint
     * constants for their key tables — is untouched. Widths too degenerate for
     * two word-runs plus the marker fall back to the canonical display-width
     * {@see Width::truncateMiddle()} (grapheme + East-Asian aware; never this
     * repo's forbidden codepoint counting). A hint with no whitespace to elide
     * at all takes the same fallback: word granularity is undefined for it.
     */
    public static function fitHint(string $hint, int $cols): string
    {
        $budget = $cols - self::HINT_INSET;
        if ($hint === '' || Width::string($hint) <= $budget) {
            return $hint;
        }

        // The elision marker rides the glyph map (see HINT_GAP's doc), and
        // every width below is measured from the string the terminal will
        // actually see — on ASCII terminals the join spells ' ... ' and the
        // budget still holds (M-CONSOLE-45).
        $gap = Theme::glyphText(self::HINT_GAP);
        $gapWidth = Width::string($gap);
        if ($budget <= $gapWidth) {
            return Width::truncateMiddle($hint, $budget);
        }

        /** @var list<string> $parts words at even indices, whitespace runs at odd */
        $parts = preg_split('/(\s+)/', $hint, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (count($parts) < 3) {
            return Width::truncateMiddle($hint, $budget);
        }

        $usable = $budget - $gapWidth;
        $tailBudget = intdiv($usable, 2);

        // Tail: whole words from the end, so the safety key always survives.
        $tail = $parts[count($parts) - 1];
        $tailWidth = Width::string($tail);
        if ($tailWidth > $usable) {
            return Width::truncateMiddle($hint, $budget);
        }
        for ($k = count($parts) - 3; $k >= 0; $k -= 2) {
            $width = $tailWidth + Width::string($parts[$k]) + Width::string($parts[$k + 1]);
            if ($width > $tailBudget) {
                break;
            }
            $tail = $parts[$k] . $parts[$k + 1] . $tail;
            $tailWidth = $width;
        }

        // Head: whole words from the front with whatever budget the tail left.
        $headBudget = $usable - $tailWidth;
        $head = '';
        $headWidth = 0;
        for ($k = 0; $k <= count($parts) - 2; $k += 2) {
            $width = $headWidth + Width::string($parts[$k]) + ($head === '' ? 0 : Width::string($parts[$k - 1]));
            if ($width > $headBudget) {
                break;
            }
            $head .= ($head === '' ? '' : $parts[$k - 1]) . $parts[$k];
            $headWidth = $width;
        }

        return $head . $gap . $tail;
    }

    /**
     * @param list<string> $trail
     */
    private static function headerLabel(string $title, array $trail, int $cols): string
    {
        // Reserve the " Phlix  ·  " prefix (~11 cols) and a small margin.
        $maxWidth = max(10, $cols - 14);

        // The elision marker is Chrome's own glyph (Truncate::ELLIPSIS) and
        // rides the table; the cut itself stays at the house clip so the
        // title's bytes are never swept [review console-once-017 r1, minor].
        // Identity on a Unicode terminal — the mapped marker IS '…' there —
        // and clipCells reserves the marker's real width on the ASCII arm
        // (' ... ' is 3 cells, so the title loses 3, not 1).
        $marker = Theme::glyphText(Truncate::ELLIPSIS);

        if ($trail === []) {
            // A bare title is server/user text on several screens (a library
            // name, a media title) — it gets the SAME budget law the crumb
            // path already pays, or it pushes the header line past the frame.
            return Width::clipCells($title, $maxWidth, $marker);
        }

        // The vendor joins crumbs with NavStack::SEPARATOR and marks elided
        // crumbs with NavStack::TRUNCATOR — both breadcrumb CHROME, so they
        // are routed at composition and the vendor measures the row with
        // whatever bytes it will actually draw. The titles themselves are
        // server text and pass through untouched.
        return (new Breadcrumb())
            ->setMaxWidth($maxWidth)
            ->withSeparator(Theme::glyphText(NavStack::SEPARATOR))
            ->withTruncator(Theme::glyphText(NavStack::TRUNCATOR))
            ->renderTitles($trail);
    }
}
