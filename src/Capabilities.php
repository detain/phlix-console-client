<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console;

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
     * The doctor report. Default = the quiet env snapshot; `--probe` opts
     * into the live survey. The source line states which one ran so the
     * numbers are never mistaken for a queried answer [CU-053].
     */
    public function report(bool $liveProbe = false): string
    {
        $d = $liveProbe ? $this->detect() : $this->detectFromEnv();
        $yn = static fn (bool $b): string => $b ? 'yes' : 'no';

        return implode("\n", [
            'Phlix console — terminal capabilities',
            str_repeat('-', 38),
            sprintf('  Render protocol : %s', $d['protocol']),
            sprintf('  Protocol source : %s', $liveProbe ? 'live DA1/XTWINOPS query' : 'environment (+terminfo database)'),
            sprintf('  Color profile   : %s', $d['colorProfile']),
            sprintf('  TERM            : %s', $d['term'] !== '' ? $d['term'] : '(unset)'),
            sprintf('  Inside tmux     : %s', $yn($d['tmux'])),
            '  Supported image protocols:',
            sprintf('    sixel     : %s', $yn($d['sixel'])),
            sprintf('    kitty     : %s', $yn($d['kitty'])),
            sprintf('    iterm2    : %s', $yn($d['iterm2'])),
            sprintf('    halfblock : %s', $yn($d['halfblock'])),
            '',
            '  Capability survey only — `phlix run`/`phlix poster` render with',
            '  the universal half-block cell mode unless you pass --mode.',
            '  Pass --probe to run the live terminal query (it writes escape',
            '  sequences to this terminal; env-only inference misdetects inside',
            '  tmux and on generic terminals).',
        ]);
    }
}
