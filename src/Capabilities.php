<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console;

use Phlix\Console\I18n\Lang;
use SugarCraft\Core\Util\Width;
use SugarCraft\Image\Mosaic;
use SugarCraft\Image\TermDb;
use SugarCraft\Image\TermInfo;
use SugarCraft\ColorProfile\Probe;

/**
 * Detects what the current terminal can render — the best image protocol
 * (sixel / kitty / iTerm2 / half-block) and the color depth — and turns it into
 * a human-readable report.
 *
 * Drives `phlix doctor` only [review console__tuispec i4]: this is a
 * capability survey, not the app's render-mode choice. The startup default is
 * NOT picked here — {@see \Phlix\Console\Media\MosaicFactory} maps null/auto
 * straight to the universal half-block cell renderer without probing (the
 * live DA1/XTWINOPS probe was RETIRED from every default path, CONSOLIDATED
 * M17: it misdetects on tmux/generic hosts and — on a real tty — writes query
 * bytes and buries the user under malformed lines).
 *
 * The probe lives on behind one explicit opt-in: {@see detect()} (and
 * `phlix doctor --probe`). The default {@see detectFromEnv()} reads ONLY
 * environment variables — it delegates the recognition itself to the
 * vendor's public chain-table API ({@see TermDb::snapshotEnv()} +
 * {@see TermDb::matchChain()}), the very rows the retired probe's private
 * env pass consulted [shell-003] — and writes nothing to the terminal,
 * flips no tty modes, and blocks on no replies [review console__tuispec #1 / CU-053].
 * {@see report()} always labels which stage produced the numbers.
 */
final class Capabilities
{
    /**
     * The live-probe survey: consults the env table AND (on an interactive
     * tty) issues DA1/XTWINOPS queries with the tty briefly in non-canonical
     * mode. NEVER call this on a default path — it exists for the explicit
     * `phlix doctor --probe` opt-in only.
     *
     * @return array{
     *   protocol: string, sixel: bool, kitty: bool, iterm2: bool,
     *   halfblock: bool, colorProfile: string, term: string, tmux: bool
     * }
     */
    public function detect(): array
    {
        $mosaic = Mosaic::auto();
        $cap = $mosaic->capability();

        return [
            'protocol'     => $mosaic->protocol(),
            'sixel'        => $cap->sixel,
            'kitty'        => $cap->kitty,
            'iterm2'       => $cap->iterm2,
            'halfblock'    => $cap->halfblock,
            'colorProfile' => Probe::colorProfile()->name,
            'term'         => (string) (getenv('TERM') ?: ''),
            'tmux'         => $cap->inTmux,
        ];
    }

    /**
     * The quiet survey: environment variables only — no terminal writes, no
     * tty mode changes, no query/reply waits. The recognition itself lives in
     * the vendor's public chain table ({@see TermDb}); this method only
     * flattens a {@see TermInfo} into the doctor-report shape, keeping the
     * vendor's Kitty → iTerm2 → Sixel precedence for the single protocol
     * label. The half-block fallback is always available.
     *
     * @return array{
     *   protocol: string, sixel: bool, kitty: bool, iterm2: bool,
     *   halfblock: bool, colorProfile: string, term: string, tmux: bool
     * }
     */
    public function detectFromEnv(): array
    {
        $env = TermDb::snapshotEnv();
        $info = TermDb::matchChain($env);

        // Vendor precedence, flags mutually exclusive the way the retired
        // probe reported them: a terminal like mintty claims both iterm2 and
        // sixel but leads with OSC 1337, so iterm2 wins and sixel stays false.
        $kitty = $info->supports(TermInfo::PROTOCOL_KITTY);
        $iterm2 = !$kitty && $info->supports(TermInfo::PROTOCOL_ITERM2);
        $sixel = !$kitty && !$iterm2 && $info->supports(TermInfo::PROTOCOL_SIXEL);

        return [
            'protocol'     => $kitty ? 'kitty' : ($iterm2 ? 'iterm2' : ($sixel ? 'sixel' : 'halfblock')),
            'sixel'        => $sixel,
            'kitty'        => $kitty,
            'iterm2'       => $iterm2,
            // The half-block cell renderer never fails, so it is the universal
            // fallback the vendor reports as always-true on every Capability.
            'halfblock'    => true,
            'colorProfile' => Probe::colorProfile()->name,
            'term'         => $env['TERM'] ?? '',
            // Recognized through the table, so a tmux pane that advertises
            // itself via TERM_PROGRAM counts even when the socket path is
            // absent, and an empty TMUX value no longer over-reports [shell-042].
            'tmux'         => $info->passthroughMode() === TermInfo::PASSTHROUGH_TMUX,
        ];
    }

    /**
     * [shell-040] The one control-character filter every raw, externally-
     * sourced value crosses before being echoed onto the terminal by this
     * class. It is the SAME machinery App's input guards run on typed runes
     * and pasted buffers: a byte-level CR/LF/TAB pass, a fail-closed UTF-8
     * repair (malformed bytes can make every /u pattern null — repair to
     * U+FFFD placeholders first, never fall back to the hostile bytes), then
     * a \p{C} sweep that strips every control/format/surrogate codepoint, so
     * an escape-sequence-bearing TERM (or any env-sourced label a future
     * print line adopts) cannot paint arbitrary control content into the
     * doctor surface.
     *
     * Public and static on purpose: App.php and the `bin/phlix` doctor legs
     * are the intended other consumers — one filter to adopt, not private
     * per-call-site copies [S-shell-08].
     *
     * Kept local with a pointer [review console-shell-034, UPSTREAM-011]: this
     * recipe is strictly stronger than the vendored `Sanitize::controlChars()`
     * (which misses 0x7F and every Unicode Cf format rune, and has no
     * repair-first step), so the ask is a NEW `Sanitize::printable()` upstream
     * — the display-side companion to vendor-patches items 1/2 — recorded as
     * L-10 in docs/dev/upstream-lifts.md. Both this method and App::dispatch's
     * rune filter delegate the day that helper lands; rewriting them to chase
     * upstream is not the ruling.
     */
    public static function sanitizePrintable(string $value): string
    {
        $flat = str_replace(["\r\n", "\n", "\r", "\t"], '', $value);
        if (preg_match('//u', $flat) !== 1) {
            $flat = mb_convert_encoding($flat, 'UTF-8', 'UTF-8');
        }

        return preg_replace('/\p{C}/u', '', $flat) ?? '';
    }

    /**
     * The doctor report. Default = the quiet env snapshot; `--probe` opts
     * into the live survey. The source line states which one ran so the
     * numbers are never mistaken for a queried answer [CU-053].
     *
     * Two output-honesty rules ride every line: raw env echoes are filtered
     * through {@see sanitizePrintable()} [shell-040], and inside tmux every
     * graphics answer is qualified [shell-041] — the chain table describes
     * the OUTER terminal, and tmux forwards its sequences only with
     * allow-passthrough on (and new enough a tmux), which nothing here
     * verified.
     */
    public function report(bool $liveProbe = false): string
    {
        $d = $liveProbe ? $this->detect() : $this->detectFromEnv();
        $yn = static fn (bool $b): string => $b ? 'yes' : 'no';

        $muxNote = $d['tmux'] ? ' (reported; tmux passthrough unverified)' : '';
        // Only a claimed-yes graphics protocol can over-report; 'no' is
        // already the conservative answer, and halfblock is an in-cell text
        // fallback that tmux forwards like any other character stream.
        $ynGfx = static fn (bool $b): string => $b ? 'yes' . $muxNote : 'no';
        $protocol = $d['protocol'];
        $renderProtocol = $protocol . ($d['tmux'] && $protocol !== 'halfblock' ? $muxNote : '');
        $term = self::sanitizePrintable($d['term']);
        $termAnswer = $term !== '' ? $term : ($d['term'] !== '' ? '(non-printable)' : '(unset)');

        return implode("\n", [
            'Phlix console — terminal capabilities',
            str_repeat('-', 38),
            sprintf('  Render protocol : %s', $renderProtocol),
            sprintf('  Protocol source : %s', $liveProbe ? 'live DA1/XTWINOPS query' : 'environment (+terminfo database)'),
            sprintf('  Color profile   : %s', $d['colorProfile']),
            sprintf('  TERM            : %s', $termAnswer),
            sprintf('  Inside tmux     : %s', $yn($d['tmux'])),
            '  Supported image protocols:',
            sprintf('    sixel     : %s', $ynGfx($d['sixel'])),
            sprintf('    kitty     : %s', $ynGfx($d['kitty'])),
            sprintf('    iterm2    : %s', $ynGfx($d['iterm2'])),
            sprintf('    halfblock : %s', $yn($d['halfblock'])),
            '',
            self::closingLine('doctor.survey_only'),
            self::closingLine('doctor.probe_hint'),
        ]);
    }

    /**
     * One closing sentence of the report [S-shell-015]: the two prose blocks
     * under the capability table are read by default, so they left the
     * diagnostic-surface exemption [S-shell-21] and ride the catalog whole —
     * the full sentence is the translation unit, wrapped here to the column
     * the hand-set lines held, every continuation line carrying the report's
     * two-space indent.
     */
    private static function closingLine(string $key): string
    {
        return '  ' . str_replace("\n", "\n  ", Width::wrap(Lang::t($key), 64));
    }
}
