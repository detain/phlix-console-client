<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use SugarCraft\Style\Bar\HelpBar;

/**
 * The single hint-bar composer for the console [phlix-console-screens-013].
 *
 * Before this class existed every screen hand-rolled its own HINT string and
 * sugar-style's HelpBar sat unused in the vendor tree; the same affordance
 * drifted into three back-key vocabularies ('q  back' / 'Esc  back' /
 * 'q/Esc  back'), a colon form ('Esc: Cancel') that lives nowhere else in the
 * chrome, and 'Enter' coexisting with the ⏎ glyph [phlix-console-screens-036].
 * Static bars also advertised keys the current state does not arm — the empty
 * Collections frame promising 'd  delete' [phlix-console-screens-057].
 *
 * HelpBar adoption: {@see bar()} renders through the vendored donor
 * {@see HelpBar} (vendor/sugarcraft/sugar-style/src/Bar/HelpBar.php) pinned to
 * the HOUSE FORMAT the chrome has always printed and that {@see Chrome::fitHint()}
 * relies on: a two-space gap between key and label, a six-space gap between
 * entries (whitespace runs are fitHint's drop units), no styling and no width
 * cap — width adaptation is Chrome's job, downstream of composition.
 *
 * House vocabulary (036):
 * - the back affordance is spelled `Esc  back` where only Escape is armed and
 *   `q/Esc  back` where both are — slash order fixed, a bare `q  back` is never
 *   legal because Escape is armed on every one of those screens;
 * - mid-action unwinding is `Esc  cancel` (the colon form is extinct);
 * - app-level exit keeps its own token `q  quit` (BrowseScreen), a different
 *   affordance from back;
 * - inside hint bars Enter is the ↵ (U+21B5) glyph — the denser-coverage
 *   arrow [phlix-console-screens-069]; the word 'Enter' belongs to the
 *   key-reference table and manual prose, which are not hint bars;
 * - a bar lists ONLY keys the current state arms (057): compose with
 *   {@see segments()} and let dead affordances drop out.
 *
 * S-screens-23 wraps the canonical strings produced here in Lang::t keys; this
 * class is the single choke point that wave (and the glyph-suppression census
 * of S-screens-20) builds on.
 */
final class Help
{
    /** Gap between a key token and its label inside one entry. */
    public const KEY_GAP = '  ';

    /** Gap between two entries — the whitespace run Chrome::fitHint drops on. */
    public const ENTRY_GAP = '      ';

    /**
     * The house Enter glyph for hint bars: ↵ (U+21B5). The old ⏎ (U+23CE)
     * renders as tofu or double-width in many terminal fonts and hint bars
     * are where users first meet it [phlix-console-screens-069].
     */
    public const ENTER = '↵';

    /** Canonical back affordance, Escape-only. */
    public const BACK = 'Esc  back';

    /** Canonical back affordance, both keys armed (slash order is law). */
    public const BACK_DUAL = 'q/Esc  back';

    /** Canonical mid-action unwind affordance. */
    public const CANCEL = 'Esc  cancel';

    /**
     * Canonical revoke affordance — spelled as a constant so per-state bars
     * (S-screens-21b) can compose it WITHOUT a static 'r  revoke' advert in
     * the screen source that the 057 census forbids on inert frames.
     */
    public const REVOKE = 'r  revoke';

    /**
     * Canonical retry affordance — spelled as a constant so the failed-load
     * bars (S-screens-45c) compose their hint from it instead of repeating a
     * whole-line 'r  retry' advert across three screen sources.
     */
    public const RETRY = 'r  retry';

    /**
     * Canonical refresh affordance — spelled as a constant so the admin bars
     * (S-cadmin-039 [finding console-admin-055]) compose 'r  refresh' from the
     * vocabulary instead of re-printing literal spacing the i18n ratchet has
     * to disclose per screen.
     */
    public const REFRESH = 'r  refresh';

    private function __construct()
    {
    }

    /**
     * Render key/label entries into one hint line through the vendor HelpBar.
     *
     * @param list<array{key:string,label:string}> $entries
     */
    public static function bar(array $entries): string
    {
        return (new HelpBar($entries, self::KEY_GAP, self::ENTRY_GAP))->render();
    }

    /**
     * Compose a hint from [label, isLive] segments — the contract
     * BrowseScreen::hintSegments() pioneered, now the shared one.
     *
     * Returns [bool $allLive, string $joined]: when every segment is live the
     * caller returns its canonical literal (byte-identical to the join), and
     * when any is dead only the live segments print. Segments arrive in the
     * house spelling, so the join is always valid {@see Chrome::fitHint()} input.
     *
     * @param list<array{0:string,1:bool}> $segments
     *
     * @return array{0:bool,1:string}
     */
    public static function segments(array $segments): array
    {
        $allLive = true;
        $live = [];
        foreach ($segments as [$label, $isLive]) {
            if ($isLive) {
                $live[] = $label;
            } else {
                $allLive = false;
            }
        }

        return [$allLive, implode(self::ENTRY_GAP, $live)];
    }
}
