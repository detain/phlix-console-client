<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Support;

use React\EventLoop\LoopInterface;
use React\EventLoop\Timer\Timer;
use React\EventLoop\TimerInterface;

/**
 * A virtual-time pump for keystroke-driven Program rails (console-admin-038).
 *
 * The admin confirm-gate suites used to schedule every scripted key with
 * `$loop->addTimer(0.05/0.10/0.12…)` on a real StreamSelectLoop: the rail then
 * sat in a wall-clock `select()` for the whole script, and a starved CI runner
 * could reorder callbacks around slow FDs — the flake class this replaces.
 * Here the clock is a number the loop itself moves: `run()` drains ticks,
 * non-blockingly polls the registered streams, and when nothing is ready it
 * JUMPS the clock to the earliest armed timer instead of sleeping. The delays
 * in a script keep their original meaning — ORDER — and cost zero wall time.
 *
 * Scope: the Program rail's surface only — timers, ticks, and stream
 * readiness. Signals are deliberately unsupported: Program routes SIGINT/
 * SIGTERM through pcntl, never through the loop, so a rail reaching addSignal
 * has left the tested shape and must fail loud rather than silently diverge.
 *
 * A loop that goes idle with open handles but nothing armed throws instead of
 * blocking forever on input that no virtual clock can make arrive: a rail
 * without a quit arm is a bug, and it must present as one.
 */
final class VirtualTimeLoop implements LoopInterface
{
    /**
     * Ceiling on timer firings per run() — a model that re-arms forever is a
     * runaway script, not a timeline; fail loud instead of spinning the CI job.
     */
    private const MAX_TIMER_FIRES = 100_000;

    private float $now = 0.0;

    private bool $stopRequested = false;

    /** @var int Monotonic arming sequence; ties between equal due instants break by it. */
    private int $armSeq = 0;

    /** @var list<callable> */
    private array $ticks = [];

    /** @var array<int, array{due: float, seq: int, timer: TimerInterface}> */
    private array $timers = [];

    /** @var array<int, array{0: resource, 1: callable}> */
    private array $reads = [];

    /** @var array<int, array{0: resource, 1: callable}> */
    private array $writes = [];

    /** The virtual instant the pump currently stands at, in seconds. */
    public function now(): float
    {
        return $this->now;
    }

    public function addTimer($interval, $callback): TimerInterface
    {
        return $this->arm($interval, $callback, false);
    }

    public function addPeriodicTimer($interval, $callback): TimerInterface
    {
        return $this->arm($interval, $callback, true);
    }

    private function arm($interval, $callback, bool $periodic): TimerInterface
    {
        $timer = new Timer($interval, $callback, $periodic);
        $id = ++$this->armSeq;
        // Timer clamps sub-microsecond intervals internally; arm off the
        // clamped value so a 0-delay timer still lands strictly in the future.
        $this->timers[$id] = ['due' => $this->now + $timer->getInterval(), 'seq' => $id, 'timer' => $timer];

        return $timer;
    }

    public function cancelTimer(TimerInterface $timer): void
    {
        foreach ($this->timers as $id => $entry) {
            if ($entry['timer'] === $timer) {
                unset($this->timers[$id]);

                return;
            }
        }
    }

    public function futureTick($listener)
    {
        $this->ticks[] = $listener;
    }

    public function addReadStream($stream, $listener)
    {
        $this->reads[(int) $stream] = [$stream, $listener];
    }

    public function addWriteStream($stream, $listener)
    {
        $this->writes[(int) $stream] = [$stream, $listener];
    }

    public function removeReadStream($stream)
    {
        unset($this->reads[(int) $stream]);
    }

    public function removeWriteStream($stream)
    {
        unset($this->writes[(int) $stream]);
    }

    public function addSignal($signal, $listener)
    {
        throw new \LogicException('VirtualTimeLoop: signals are pcntl-routed in Program; loop-routed signals are outside this pump.');
    }

    public function removeSignal($signal, $listener)
    {
        throw new \LogicException('VirtualTimeLoop: signals are pcntl-routed in Program; loop-routed signals are outside this pump.');
    }

    public function run()
    {
        // A stop() recorded before run() is lost, exactly as on StreamSelectLoop
        // (Program guards the real race with its own $running flag).
        $this->stopRequested = false;
        $fires = 0;

        while (true) {
            $this->drainTicks();
            if ($this->stopRequested) {
                return;
            }
            $this->pollStreams();
            $this->drainTicks();
            if ($this->stopRequested) {
                return;
            }

            if ($this->timers === []) {
                if ($this->ticks === [] && $this->reads === [] && $this->writes === []) {
                    return; // every handle gone — the loop ended on its own
                }
                throw new \LogicException('VirtualTimeLoop: idle with open handles but nothing armed — the rail has no timer left to advance.');
            }

            $earliest = min(array_column($this->timers, 'due'));
            $this->now = $earliest;

            $due = array_filter(
                $this->timers,
                static fn (array $entry): bool => $entry['due'] <= $earliest,
            );
            uasort($due, static fn (array $a, array $b): int => [$a['due'], $a['seq']] <=> [$b['due'], $b['seq']]);
            foreach ($due as $id => $entry) {
                unset($this->timers[$id]);
                $timer = $entry['timer'];
                if ($timer->isPeriodic()) {
                    // Re-arm off the DUE instant, not the current one, so a
                    // periodic ladder keeps its exact cadence.
                    $next = ++$this->armSeq;
                    $this->timers[$next] = ['due' => $entry['due'] + $timer->getInterval(), 'seq' => $next, 'timer' => $timer];
                }
                if (++$fires > self::MAX_TIMER_FIRES) {
                    throw new \LogicException('VirtualTimeLoop: exceeded ' . self::MAX_TIMER_FIRES . ' timer firings in one run() — a runaway re-arm, not a script.');
                }
                ($timer->getCallback())($timer);
            }
        }
    }

    public function stop()
    {
        $this->stopRequested = true;
    }

    /**
     * Drain the tick queue the way the real loop does: callbacks queued by a
     * callback run in the same drain, and a stop() recorded mid-drain ends it.
     */
    private function drainTicks(): void
    {
        while ($this->ticks !== []) {
            $queue = $this->ticks;
            $this->ticks = [];
            foreach ($queue as $listener) {
                $listener();
                if ($this->stopRequested) {
                    return;
                }
            }
        }
    }

    /**
     * Non-blocking readiness pass: a zero-timeout select over the real FDs.
     * Memory streams cannot enter select(); a registered memory WRITE sink is
     * always ready (it accepts bytes without backing up), and a memory READ
     * source is treated as never ready — the rail's input is the socket pair.
     */
    private function pollStreams(): void
    {
        $reads = [];
        $writes = [];
        foreach ($this->reads as $id => [$stream, $listener]) {
            if ($this->isSelectable($stream)) {
                $reads[$id] = $stream;
            }
        }
        foreach ($this->writes as $id => [$stream, $listener]) {
            if ($this->isSelectable($stream)) {
                $writes[$id] = $stream;
            } else {
                $listener($stream);
            }
        }

        if ($reads === [] && $writes === []) {
            return;
        }

        $except = null;
        if (@stream_select($reads, $writes, $except, 0) === false) {
            throw new \RuntimeException('VirtualTimeLoop: stream_select() failed on the registered streams.');
        }
        foreach ($reads as $stream) {
            $listener = $this->reads[(int) $stream][1] ?? null;
            if ($listener !== null) {
                $listener($stream);
            }
        }
        foreach ($writes as $stream) {
            $listener = $this->writes[(int) $stream][1] ?? null;
            if ($listener !== null) {
                $listener($stream);
            }
        }
    }

    /** @param resource $stream */
    private function isSelectable($stream): bool
    {
        return strtoupper((string) (stream_get_meta_data($stream)['stream_type'] ?? '')) !== 'MEMORY';
    }
}
