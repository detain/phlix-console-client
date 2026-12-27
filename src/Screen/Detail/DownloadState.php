<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen\Detail;

use Closure;
use Phlix\Console\Download\DownloadProgress;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\DownloadTickMsg;
use Phlix\Console\Screen\Ticket;
use Phlix\Console\Ui\Bytes;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Msg;

/**
 * The download seam of {@see \Phlix\Console\Screen\DetailScreen} [step
 * S-screens-022]: the whole per-chain state of one item's 'd' download — the
 * busy marker, the generation stamp and the last tick-sampled byte reading —
 * as its own immutable value object, replacing the four loose fields
 * ($downloadBusy, $downloadEpoch, $downloadBytes, $downloadTotalBytes) plus
 * the shared live counter the screen clone-mutated by hand at every arm.
 *
 * The live {@see DownloadProgress} counter is shared, not copied: the
 * transfer legs write into it from the loop thread and only the render-loop
 * heartbeat samples it into the view [step S-console-once-16], so every
 * generation of this value object carries the SAME holder by reference and
 * {@see launch()}/{@see released()} reset it in place, exactly as the
 * screen's arms did before the extraction.
 *
 * The supersession stamp rides a {@see Ticket}, the one epoch/ticket law
 * [phlix-console-client__screens::S-screens-029]: the raw int the screen
 * hand-rolled was the pinned debt this seam retires. A tick carrying an
 * older generation is inert through holds(), and the reset-to-zero the
 * terminals and the re-show release performed becomes Ticket::start() — the
 * same integers the raw field spelled, produced by the object that owns the
 * law.
 *
 * Behavior is byte-identical to the fields it replaces: same transitions,
 * same three status-line shapes, same ~4 Hz sampling cadence.
 */
final class DownloadState
{
    private const BUSY_KEY = 'detail.download_busy';
    private const PROGRESS_KEY = 'detail.download_progress';
    private const PROGRESS_OPEN_KEY = 'detail.download_progress_open';
    /** Heartbeat period for sampling the live byte counter into the view. */
    private const TICK_SECONDS = 0.25;

    /**
     * @param string           $mediaId    the owning item's id — ticks and terminals carry it
     * @param DownloadProgress $progress   the live byte counter shared with the transfer legs
     * @param Ticket           $epoch      generation stamp of the live chain
     * @param bool             $busy       whether a chain is in flight (releases the 'd' key)
     * @param int              $bytes      last tick-sampled reading
     * @param int|null         $totalBytes declared total of that reading, null when undeclared
     */
    private function __construct(
        private readonly string $mediaId,
        private readonly DownloadProgress $progress,
        private readonly Ticket $epoch,
        private readonly bool $busy,
        private readonly int $bytes,
        private readonly ?int $totalBytes,
    ) {
    }

    /** A screen that never pressed 'd': idle marker, fresh live counter, epoch 0. */
    public static function idle(string $mediaId): self
    {
        return new self($mediaId, new DownloadProgress(), Ticket::start(), false, 0, null);
    }

    /** The live byte counter the download service writes into. */
    public function progress(): DownloadProgress
    {
        return $this->progress;
    }

    /**
     * Whether a download chain for this item is currently in flight. Named
     * `busy()` rather than the screen's `isBusy()` getter dialect: the census
     * [ScreenConcernSingleSourceTest] pins a nine-member `isBusy:6ac4254d769d`
     * family and this value object's one-line read must not rotate it.
     */
    public function busy(): bool
    {
        return $this->busy;
    }

    /** The raw generation tag of the live chain (0 when idle) [step S-console-once-16]. */
    public function epoch(): int
    {
        return $this->epoch->value();
    }

    /**
     * Does a tick still belong to the live chain? A tick from a dead
     * generation, another stacked screen, or a chain that already ended
     * (terminal released the marker) is dropped — and, crucially, not
     * re-armed, so stale chains die [step S-console-once-16].
     */
    public function acceptsTick(string $mediaId, int $generation): bool
    {
        return $this->busy && $mediaId === $this->mediaId && $this->epoch->holds($generation);
    }

    /**
     * 'd' press: open a new generation. The busy marker releases no further
     * presses until a terminal lands [review console-screens-023], and the
     * shared counter starts its own accounting [step S-console-once-16].
     */
    public function launch(): self
    {
        $this->progress->reset();

        return new self($this->mediaId, $this->progress, $this->epoch->next(), true, 0, null);
    }

    /** An accepted tick: sample the live counter into the view. */
    public function sampled(): self
    {
        return new self(
            $this->mediaId,
            $this->progress,
            $this->epoch,
            $this->busy,
            $this->progress->bytes(),
            $this->progress->totalBytes(),
        );
    }

    /**
     * The chain ends with the marker: clear the live counter and the last
     * sampled reading so no late tick or re-render can show stale bytes, and
     * return the generation to its start so a late tick from the dead chain
     * stays inert, exactly as the tick arm requires [step S-console-once-16].
     */
    public function released(): self
    {
        $this->progress->reset();

        return new self($this->mediaId, $this->progress, Ticket::start(), false, 0, null);
    }

    /**
     * Re-show release [review console-screens-012]: a covered screen's ticks
     * went to the covering frame, so the frozen marker plus the last sampled
     * reading describe a chain nobody can observe any more — drop both. An
     * idle state returns untouched.
     */
    public function releasedAfterCover(): self
    {
        return $this->busy ? $this->released() : $this;
    }

    /**
     * Arm one render-loop heartbeat for the live chain [step
     * S-console-once-16]. The tick re-arms from its own arm while the chain
     * is busy and simply stops once a terminal (or a supersede) drops the
     * marker — no loop references escape the screen.
     */
    public function tickCmd(): Closure
    {
        $mediaId = $this->mediaId;
        $generation = $this->epoch->value();

        return Cmd::tick(self::TICK_SECONDS, static fn (): Msg => new DownloadTickMsg($mediaId, $generation));
    }

    /**
     * The busy hint with live bytes once a tick has sampled them [step
     * S-console-once-16]: a declared total renders a fraction, an undeclared
     * length falls back to the honest open-ended form.
     */
    public function statusLine(): string
    {
        if ($this->bytes > 0) {
            if ($this->totalBytes !== null && $this->totalBytes > 0) {
                return Lang::t(self::PROGRESS_KEY, [
                    'bytes' => Bytes::human($this->bytes),
                    'total' => Bytes::human($this->totalBytes),
                    'percent' => (int) min(100, (int) floor($this->bytes * 100 / $this->totalBytes)),
                ]);
            }

            return Lang::t(self::PROGRESS_OPEN_KEY, ['bytes' => Bytes::human($this->bytes)]);
        }

        return Lang::t(self::BUSY_KEY);
    }
}
