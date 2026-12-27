<?php

/**
 * Delegation and installation proofs for the Workerman→React event bridge.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Async;

use LogicException;
use Phlix\Console\Async\WorkermanEventBridge;
use Phlix\Console\Tests\Api\RecordingEventLoop;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use Workerman\Events\EventInterface;
use Workerman\Events\Select;
use Workerman\Timer;
use Workerman\Worker;

/**
 * Pins the bridge contract that fixed the interactive TUI: every Workerman
 * EventInterface concern (timers, streams, signals) must land on the React
 * loop with exact values, installation must be once-only and non-clobbering,
 * and the pump stopguard must fail loud where a TypeError used to die
 * silently. No Workerman Select is ever touched by the delegation tests.
 */
final class WorkermanEventBridgeTest extends TestCase
{
    private RecordingEventLoop $loop;

    private WorkermanEventBridge $bridge;

    private ?EventInterface $globalEventBefore = null;

    protected function setUp(): void
    {
        $this->globalEventBefore = Worker::$globalEvent;
        $this->loop = new RecordingEventLoop();
        $this->bridge = new WorkermanEventBridge($this->loop);

        // Isolate the process-wide Timer facade: installOnce writes through
        // it, and a leaked static would reroute other tests' Timer::add.
        $this->writeTimerEvent(null);
    }

    protected function tearDown(): void
    {
        Worker::$globalEvent = $this->globalEventBefore;
        $this->writeTimerEvent(null);
    }

    // ---- timer delegation ----------------------------------------------------

    public function testDelayDelegatesToAddTimerWithExactInterval(): void
    {
        $timerId = $this->bridge->delay(2.5, static function (): void {
        });

        // console-playback-050: ids come from a process-wide static counter,
        // so the exact value is suite-order dependent; positivity is the
        // invariant, monotonicity and non-reuse are pinned below.
        self::assertGreaterThan(0, $timerId, 'Workerman timer ids are positive ints');
        self::assertSame([2.5], $this->loop->oneShotIntervals);
    }

    public function testRepeatDelegatesToAddPeriodicTimerWithExactInterval(): void
    {
        $timerId = $this->bridge->repeat(0.7, static function (): void {
        });

        self::assertGreaterThan(0, $timerId, 'process-wide counter (console-playback-050): positive, exact value not pinned');
        self::assertSame([0.7], $this->loop->periodicIntervals);
    }

    public function testDelayAndRepeatShareOneMonotonicIdSpace(): void
    {
        $first = $this->bridge->delay(1.0, static function (): void {
        });
        $second = $this->bridge->repeat(2.0, static function (): void {
        });
        $third = $this->bridge->delay(3.0, static function (): void {
        });

        self::assertSame($first + 1, $second, 'delay() and repeat() consume one shared counter');
        self::assertSame($second + 1, $third);
    }

    /**
     * console-playback-050: the counter is static, not per-instance like
     * Events\Select. A second bridge — what installOnce() re-arms after a
     * watchdog drain — continues the process-wide id space instead of
     * restarting at 1, so ids are never reused process-wide.
     */
    public function testTimerIdsAreNeverReusedAcrossBridgeInstances(): void
    {
        $firstBridgeId = $this->bridge->repeat(0.5, static function (): void {
            // Never fires: the id space is the subject, not invocation.
        });

        $secondBridge = new WorkermanEventBridge(new RecordingEventLoop());
        $secondBridgeId = $secondBridge->repeat(0.5, static function (): void {
            // Never fires.
        });

        self::assertGreaterThan(
            $firstBridgeId,
            $secondBridgeId,
            'a fresh bridge must never re-issue an id the process already handed out'
        );
    }

    /**
     * The stale-delivery law console-playback-050 exists for: after a
     * drained bridge's stop() vacates the seam and the next dial installs a
     * fresh pump, a stale id still held by vendor code must MISS on the new
     * bridge instead of aliasing one of its live timers.
     */
    public function testAStaleTimerIdFromADrainedBridgeCannotCancelTheNextPumpsTimer(): void
    {
        $staleId = $this->bridge->repeat(0.01, static function (): void {
            // Never fires: stop() drains the table before any tick.
        });
        $this->bridge->stop();

        $nextLoop = new RecordingEventLoop();
        $next = new WorkermanEventBridge($nextLoop);
        $liveId = $next->repeat(0.01, static function (): void {
            // Never fires: the surviving timer is the subject.
        });

        self::assertGreaterThan($staleId, $liveId, 'the process-wide counter cannot re-issue the stale id');
        self::assertFalse($next->offDelay($staleId), 'a stale delay-id delivery must miss, not alias');
        self::assertFalse($next->offRepeat($staleId), 'a stale repeat-id delivery must miss, not alias');
        self::assertSame(1, $next->getTimerCount(), 'the live timer survived the stale delivery');
        self::assertSame([], $nextLoop->cancelledIntervals, 'the miss reached nothing on the new loop');

        self::assertTrue($next->offRepeat($liveId), 'the real id still cancels its own timer');
        self::assertSame(0, $next->getTimerCount());
        self::assertSame([0.01], $nextLoop->cancelledIntervals, 'and the cancel reached the new loop');
    }

    public function testFiredOneShotReceivesTheStoredWorkermanArgs(): void
    {
        $received = null;
        $this->bridge->delay(1.0, static function (string $first, int $second) use (&$received): void {
            $received = [$first, $second];
        }, ['a', 7]);

        // Fake-loop parity: the loop hands the Timer object to its callback —
        // the wrapper must translate that back to the stored Workerman args.
        $this->loop->fireNextOneShot();

        self::assertSame(['a', 7], $received);
        self::assertSame(0, $this->bridge->getTimerCount(), 'a fired one-shot leaves the table');
    }

    public function testPeriodicRepeatsUntilOffRepeatStopsIt(): void
    {
        $fired = 0;
        $timerId = $this->bridge->repeat(0.5, static function () use (&$fired): void {
            $fired++;
        });

        $this->loop->firePeriodic(0, times: 2);
        self::assertSame(2, $fired);

        self::assertTrue($this->bridge->offRepeat($timerId));
        self::assertSame([0.5], $this->loop->cancelledIntervals);
        self::assertSame([], $this->loop->pendingPeriodics, 'cancel reached the React loop');
    }

    public function testOffDelayOffRepeatShareOneTableAndReportTruthfully(): void
    {
        $oneShot = $this->bridge->delay(1.0, static function (): void {
        });
        $periodic = $this->bridge->repeat(2.0, static function (): void {
        });

        self::assertTrue($this->bridge->offDelay($oneShot));
        self::assertFalse($this->bridge->offDelay($oneShot), 'double-cancel must report false');
        self::assertTrue($this->bridge->offRepeat($periodic), 'offRepeat looks up the shared table');
        self::assertFalse($this->bridge->offDelay(99), 'unknown ids report false, never throw');
    }

    public function testDeleteAllTimerCancelsEverythingWithoutStoppingTheLoop(): void
    {
        $this->bridge->delay(1.0, static function (): void {
        });
        $this->bridge->delay(2.0, static function (): void {
        });
        $this->bridge->repeat(3.0, static function (): void {
        });
        self::assertSame(3, $this->bridge->getTimerCount());

        // FAITHFUL to Select: Select::deleteAllTimer() (Select.php:376-381)
        // only resets its scheduler/eventTimer tables — it never stops the
        // loop (stopping is Select::stop()'s job, which calls deleteAllTimer
        // first). loop->run/loop->stop throw LogicException in the double,
        // proving the bridge halts nothing here either.
        $this->bridge->deleteAllTimer();

        self::assertSame(0, $this->bridge->getTimerCount());
        self::assertSame([1.0, 2.0, 3.0], $this->loop->cancelledIntervals);
    }

    // ---- stream delegation ---------------------------------------------------

    public function testOnReadableRegistersWithReactAndDeliversTheStream(): void
    {
        $stream = fopen('php://temp', 'rb');
        self::assertIsResource($stream);

        $received = null;
        $this->bridge->onReadable($stream, static function ($s) use (&$received): void {
            $received = $s;
        });

        self::assertArrayHasKey((int) $stream, $this->loop->readListeners);
        $this->loop->fireReadable($stream);
        self::assertSame($stream, $received, 'React passes the stream back — the bridge forwards it verbatim');

        self::assertTrue($this->bridge->offReadable($stream));
        self::assertSame([(int) $stream], $this->loop->readRemovals);
        self::assertFalse($this->bridge->offReadable($stream), 'second removal reports false');
    }

    public function testOnWritableRegistersWithReactAndDeliversTheStream(): void
    {
        $stream = fopen('php://temp', 'wb');
        self::assertIsResource($stream);

        $received = null;
        $this->bridge->onWritable($stream, static function ($s) use (&$received): void {
            $received = $s;
        });

        self::assertArrayHasKey((int) $stream, $this->loop->writeListeners);
        $this->loop->fireWritable($stream);
        self::assertSame($stream, $received);

        self::assertTrue($this->bridge->offWritable($stream));
        self::assertFalse($this->bridge->offWritable($stream));
    }

    public function testReRegisteringAStreamRemovesThePreviousReactListenerFirst(): void
    {
        $stream = fopen('php://temp', 'rb');
        self::assertIsResource($stream);

        $first = 0;
        $second = 0;
        $this->bridge->onReadable($stream, static function () use (&$first): void {
            $first++;
        });
        $this->bridge->onReadable($stream, static function () use (&$second): void {
            $second++;
        });

        self::assertSame([(int) $stream], $this->loop->readRemovals, 'replacement must unregister React-side first — no zombie listener');
        $this->loop->fireReadable($stream);
        self::assertSame(0, $first);
        self::assertSame(1, $second);
    }

    // ---- signal delegation ---------------------------------------------------

    public function testSignalRoundTripPassesTheIdenticalListenerToRemoveSignal(): void
    {
        // React's removeSignal contract is identity: it only detaches when the
        // callable is the one that was added. The bridge must store its wrapper,
        // not the raw Workerman callback.
        $raised = null;
        $this->bridge->onSignal(12, static function (int $signal) use (&$raised): void {
            $raised = $signal;
        });

        $listener = $this->loop->signalListeners[12];
        $this->loop->fireSignal(12);
        self::assertSame(12, $raised);

        self::assertTrue($this->bridge->offSignal(12));
        self::assertCount(1, $this->loop->signalRemovals);
        self::assertSame([12, $listener], $this->loop->signalRemovals[0]);
        self::assertFalse($this->bridge->offSignal(12));
    }

    public function testReregisteringASignalReplacesTheReactListener(): void
    {
        $this->bridge->onSignal(15, static function (): void {
        });
        $this->bridge->onSignal(15, static function (): void {
        });

        self::assertCount(1, $this->loop->signalRemovals, 'replacement must detach the previous listener');
        self::assertCount(1, $this->loop->signalListeners);
    }

    // ---- safeCall semantics ----------------------------------------------------

    public function testThrowingTimerCallbackGoesToTheErrorHandlerNotThePump(): void
    {
        $captured = null;
        $this->bridge->setErrorHandler(static function (Throwable $e) use (&$captured): void {
            $captured = $e;
        });

        $this->bridge->delay(1.0, static function (): void {
            throw new RuntimeException('handler exploded');
        });

        // A throw escaping here would kill the React timer dispatch — i.e. the
        // whole TUI. The safeCall mirror must absorb it instead.
        $this->loop->fireNextOneShot();

        self::assertInstanceOf(Throwable::class, $captured);
        self::assertSame('handler exploded', $captured->getMessage());
    }

    public function testThrowingStreamListenerIsRoutedToo(): void
    {
        $stream = fopen('php://temp', 'rb');
        self::assertIsResource($stream);

        $captured = null;
        $this->bridge->setErrorHandler(static function (Throwable $e) use (&$captured): void {
            $captured = $e;
        });
        $this->bridge->onReadable($stream, static function (): void {
            throw new RuntimeException('socket exploded');
        });

        $this->loop->fireReadable($stream);

        self::assertSame('socket exploded', $captured?->getMessage());
    }

    /**
     * No-handler baseline (review follow-up (ii), pinned as-is): a bridge
     * constructed directly — never through installOnce — keeps the plain
     * safeCall fallback: the throwable is logged, the pump keeps running,
     * and nothing drains. Production installs the watchdog instead; see
     * testInstallOnceArmsWatchdogThatLogsTheOriginalThrowableAndDrainsThePump.
     */
    public function testBareBridgeWithoutHandlerKeepsTheLogOnlyFallbackPumpAlive(): void
    {
        $fired = 0;
        $this->bridge->repeat(0.5, static function () use (&$fired): void {
            $fired++;
            throw new RuntimeException('BRIDGE_FALLBACK_BOOM');
        });

        $capture = $this->captureErrorLog(fn () => $this->loop->firePeriodic(0, times: 2));

        self::assertStringContainsString('BRIDGE_FALLBACK_BOOM', $capture, 'the fallback still surfaces it');
        self::assertStringNotContainsString(
            'watchdog',
            $capture,
            'the bare bridge must not claim the installOnce handler path'
        );
        self::assertSame(2, $fired, 'the fallback logs but never drains — Select safeCall parity');
        self::assertSame(1, $this->bridge->getTimerCount(), 'fallback leaves the timer table intact');
    }

    // ---- loop ownership ---------------------------------------------------------

    public function testRunRefusesToOwnTheLoop(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not own the event loop');

        $this->bridge->run();
    }

    /**
     * stop() must NEVER throw. This assertion was previously the inverse
     * ('stop also refuses') — that pinned the design the Worker.php:2087
     * shutdown-ordering fix retires: Workerman calls globalEvent->stop()
     * immediately before exit(), so a throw here strands the process.
     */
    public function testStopNeverThrowsAndDetachesOwnedTimers(): void
    {
        $noop = static function (): void {
            // Never fires: registration is the subject, not invocation.
        };
        $this->bridge->repeat(0.01, $noop);

        $this->bridge->stop();
        $this->bridge->stop();

        self::assertSame(0, $this->bridge->getTimerCount(), 'stop() detached the bridge-owned timer');
        self::assertSame([], $this->loop->pendingPeriodics, 'and the React loop holds nothing pending');
    }

    public function testStopCancelsEveryOwnedRegistrationWithoutTouchingTheLoop(): void
    {
        $read = fopen('php://temp', 'rb');
        $write = fopen('php://temp', 'wb');
        self::assertIsResource($read);
        self::assertIsResource($write);

        $noop = static function (): void {
            // Never fires: stop() must detach before any callback runs.
        };
        $this->bridge->delay(1.0, $noop);
        $this->bridge->repeat(0.5, $noop);
        $this->bridge->onReadable($read, $noop);
        $this->bridge->onWritable($write, $noop);
        $this->bridge->onSignal(12, $noop);

        $this->bridge->stop();

        self::assertSame(0, $this->bridge->getTimerCount());
        self::assertSame([1.0, 0.5], $this->loop->cancelledIntervals, 'every timer cancelled in table order');
        self::assertSame([], $this->loop->pendingOneShots);
        self::assertSame([], $this->loop->pendingPeriodics);
        self::assertSame([], $this->loop->readListeners);
        self::assertSame([], $this->loop->writeListeners);
        self::assertSame([], $this->loop->signalListeners);
        self::assertSame([(int) $read], $this->loop->readRemovals);
        self::assertSame([(int) $write], $this->loop->writeRemovals);
        self::assertCount(1, $this->loop->signalRemovals);
        // The loop itself is untouched: run/stop on the double would throw
        // LogicException — reaching them here would fail the test loudly.
    }

    public function testStopIsIdempotentAndDetachesOnlyOnce(): void
    {
        $read = fopen('php://temp', 'rb');
        self::assertIsResource($read);

        $noop = static function (): void {
            // Never fires: only detach bookkeeping is asserted.
        };
        $this->bridge->repeat(0.25, $noop);
        $this->bridge->onReadable($read, $noop);
        $this->bridge->onSignal(15, $noop);

        $this->bridge->stop();
        $this->bridge->stop();

        self::assertSame([0.25], $this->loop->cancelledIntervals, 'second stop() cancels nothing again');
        self::assertSame([(int) $read], $this->loop->readRemovals);
        self::assertCount(1, $this->loop->signalRemovals);
    }

    /**
     * The actual failure mode: Worker::stopAll()'s child branch arms
     * Timer::repeat(0.01, cb) (Worker.php:2097) whose cb calls
     * globalEvent->stop() (Worker.php:2087) BEFORE exit (Worker.php:2088-2090).
     * This reproduces that sequence with the exit() call replaced by an
     * assignment marker — PHPUnit cannot exit the runner. A throwing stop()
     * is swallowed by safeCall, the marker is never set, and the repeat keeps
     * flooding: exactly the zombie-TUI defect, now pinned red on regression.
     */
    public function testStopAllChildBranchSequenceReachesExitWhenFiredThroughTheBridge(): void
    {
        Worker::$globalEvent = $this->bridge;

        $fireCount = 0;
        $exitCode = null;
        $this->bridge->repeat(0.01, static function () use (&$fireCount, &$exitCode): void {
            $fireCount++;
            // Worker.php:2087 — stop-before-exit ordering verbatim.
            Worker::$globalEvent?->stop();
            // Worker.php:2088-2090 — the exit($code) this lane must keep reachable.
            $exitCode = 250;
        });

        // One tick of the vendor's 0.01s watchdog.
        $this->loop->firePeriodic(0);

        self::assertSame(250, $exitCode, 'a throwing stop() would be swallowed by safeCall and strand exit()');
        self::assertSame(1, $fireCount);
        self::assertSame([], $this->loop->pendingPeriodics, 'self-cancel froze the repeat from firing again');
        self::assertSame(0, $this->bridge->getTimerCount());
    }

    public function testLateWorkAfterStopIsRefusedLoudly(): void
    {
        $this->bridge->stop();

        $stream = fopen('php://temp', 'rb');
        self::assertIsResource($stream);

        $noop = static function (): void {
            // Never runs: every late registration below must throw first.
        };

        $lateCalls = [
            'delay()' => fn () => $this->bridge->delay(1.0, $noop),
            'repeat()' => fn () => $this->bridge->repeat(1.0, $noop),
            'onReadable()' => fn () => $this->bridge->onReadable($stream, $noop),
            'onWritable()' => fn () => $this->bridge->onWritable($stream, $noop),
            'onSignal()' => fn () => $this->bridge->onSignal(12, $noop),
        ];

        foreach ($lateCalls as $label => $call) {
            try {
                $call();
                self::fail("late {$label} after stop() must throw LogicException, not leak onto a dead loop");
            } catch (LogicException $e) {
                self::assertStringContainsString($label, $e->getMessage());
                self::assertStringContainsString('after stop()', $e->getMessage());
            }
        }

        self::assertSame(0, $this->bridge->getTimerCount(), 'refusals registered nothing');
        self::assertSame([], $this->loop->readListeners);
        self::assertSame([], $this->loop->writeListeners);
        self::assertSame([], $this->loop->signalListeners);
    }

    /**
     * Finding 2 vendor-truth pin: Select::deleteAllTimer() does NOT stop its
     * loop (Select.php:376-381 resets only the scheduler/eventTimer tables);
     * stopping belongs to Select::stop() (:443-457), which calls
     * deleteAllTimer(). The bridge's deleteAllTimer() is faithful to this, so
     * the old 'documented divergence' docblock claim was corrected — this test
     * fails the moment vendor behavior changes under the pinned coordinates.
     */
    public function testSelectDeleteAllTimerNeverStopsItsLoopPinningTheDocblockTruth(): void
    {
        $select = new Select();
        $select->repeat(10.0, static function (): void {
            // Never fires: deleteAllTimer() runs before any tick.
        });

        $select->deleteAllTimer();

        self::assertSame(0, $select->getTimerCount());
        $running = new \ReflectionProperty(Select::class, 'running');
        self::assertTrue(
            $running->getValue($select),
            'Select::deleteAllTimer() must leave the loop running (Select.php:376-381)'
        );
    }

    // ---- installation -------------------------------------------------------------

    public function testInstallOnceSetsBridgeAndWiresTheTimerFacade(): void
    {
        Worker::$globalEvent = null;

        WorkermanEventBridge::installOnce($this->loop);

        self::assertInstanceOf(WorkermanEventBridge::class, Worker::$globalEvent);
        self::assertSame(Worker::$globalEvent, $this->readTimerEvent(), 'Timer::add must route through the same pump');
    }

    public function testInstallOnceIsIdempotentAndNeverStacksBridges(): void
    {
        Worker::$globalEvent = null;

        WorkermanEventBridge::installOnce($this->loop);
        $first = Worker::$globalEvent;
        WorkermanEventBridge::installOnce(new RecordingEventLoop());

        self::assertSame($first, Worker::$globalEvent, 'a second boot keeps the first bridge — no stacking');
    }

    public function testInstallOnceNeverClobbersTheWatchCommandSelect(): void
    {
        $select = new Select();
        Worker::$globalEvent = $select;

        WorkermanEventBridge::installOnce($this->loop);

        self::assertSame($select, Worker::$globalEvent, 'runWatch owns its loop; the bridge must stand down');
        self::assertNull($this->readTimerEvent(), 'standing down must not touch the Timer facade either');
    }

    /**
     * phlix-console-playback-069: a watchdog stop() used to be terminal for the
     * process — stop() drained the bridge but left it installed as
     * Worker::$globalEvent, so installOnce()'s "a pump already exists" gate
     * never re-installed and every later dial died on the drained bridge's
     * refuseLateWork() LogicException for the life of the process (the finding:
     * silent-until-crash). stop() now vacates the seam, identity-guarded, so the
     * next dial re-arms a fresh live bridge through the normal install path.
     */
    public function testStopOfTheInstalledBridgeVacatesTheSeamSoAFreshDialReinstallsThePump(): void
    {
        Worker::$globalEvent = null;
        WorkermanEventBridge::installOnce($this->loop);

        $first = Worker::$globalEvent;
        if (!$first instanceof WorkermanEventBridge) {
            self::fail('installOnce must leave its own bridge as Worker::$globalEvent');
        }

        // Watchdog path verbatim: a throwing dispatch drains the bridge.
        $fired = 0;
        $first->repeat(0.01, static function () use (&$fired): void {
            $fired++;
            throw new RuntimeException('BRIDGE_WATCHDOG_SEAM_BOOM');
        });
        $capture = $this->captureErrorLog(fn () => $this->loop->firePeriodic(0));
        self::assertStringContainsString('BRIDGE_WATCHDOG_SEAM_BOOM', $capture);
        self::assertSame(1, $fired, 'the watchdog drained the pump exactly once');
        self::assertSame(0, $first->getTimerCount(), 'and left nothing behind');

        // The seam law (red before the reset exists): a drained installed bridge
        // must not keep holding the slot.
        self::assertNull(Worker::$globalEvent, 'a stopped installed bridge must vacate Worker::$globalEvent');

        // The fresh dial: the normal boot funnel re-installs, not LogicExceptions.
        WorkermanEventBridge::installOnce($this->loop);
        $second = Worker::$globalEvent;
        self::assertInstanceOf(WorkermanEventBridge::class, $second, 'a fresh dial must re-install a live pump');
        self::assertNotSame($first, $second, 'the reinstalled pump is a new bridge, not the drained corpse');
        self::assertSame($second, $this->readTimerEvent(), 'the re-install re-arms the Timer facade onto the fresh pump');

        $stream = fopen('php://temp', 'rb');
        self::assertIsResource($stream);
        // AsyncTcpConnection::connect resolves Worker::$globalEvent and
        // registers readable — the exact call that used to die on the corpse.
        $second->onReadable($stream, static function (): void {
            // Registration is the subject, not invocation.
        });
        self::assertArrayHasKey((int) $stream, $this->loop->readListeners, 'the fresh dial must register, not throw');

        // The drained corpse keeps its loud-refusal law forever after.
        try {
            $first->onReadable($stream, static function (): void {
                // Never reached: the refusal is the subject.
            });
            self::fail('the stopped bridge must keep refusing late work after the seam reset');
        } catch (LogicException $e) {
            self::assertStringContainsString('after stop()', $e->getMessage());
        }
    }

    /**
     * Identity guard for the seam reset: only the bridge that actually owns
     * Worker::$globalEvent may vacate it. A hand-built bridge stopping must
     * never pull a runWatch-installed Select out of the slot.
     */
    public function testStopOfAnUninstalledBridgeNeverVacatesAnotherPumpsSeam(): void
    {
        $select = new Select();
        Worker::$globalEvent = $select;

        $this->bridge->stop();

        self::assertSame($select, Worker::$globalEvent, 'only the installed bridge may vacate the seam');
    }

    /**
     * Review follow-up (i), the happy funnel: installOnce must arm the watch-path
     * error handler (bin/phlix:479-484 parity — "logs and stops cleanly instead
     * of escaping run() with a raw trace"). A throwing pump dispatch is
     * error_log'd IN FULL (class, message, file:line — the diagnostics the
     * zombie eats) and the bridge drains via the existing stop() machinery —
     * no exit(), interactive code never ends the process from a callback.
     */
    public function testInstallOnceArmsWatchdogThatLogsTheOriginalThrowableAndDrainsThePump(): void
    {
        Worker::$globalEvent = null;
        WorkermanEventBridge::installOnce($this->loop);

        $installed = Worker::$globalEvent;
        if (!$installed instanceof WorkermanEventBridge) {
            self::fail('installOnce must leave its own bridge as Worker::$globalEvent');
        }

        $fired = 0;
        $installed->repeat(0.01, static function () use (&$fired): void {
            $fired++;
            throw new RuntimeException('BRIDGE_WATCHDOG_ORIGINAL_BOOM');
        });
        $installed->delay(5.0, static function (): void {
            // Never fires: it exists to prove the drain covers every bridge timer.
        });

        $capture = $this->captureErrorLog(fn () => $this->loop->firePeriodic(0));

        self::assertStringContainsString('watchdog', $capture, 'safeCall must route to the handler installOnce armed');
        self::assertStringContainsString(
            'BRIDGE_WATCHDOG_ORIGINAL_BOOM',
            $capture,
            'the ORIGINAL message must appear — not just a vendor TypeError'
        );
        self::assertStringContainsString('RuntimeException', $capture, 'class is part of the full diagnostics');
        self::assertStringContainsString(__FILE__, $capture, 'file:line diagnostics ride (string) Throwable');
        self::assertSame(1, $fired, 'the broken repeat fired exactly once');
        self::assertSame([], $this->loop->pendingPeriodics, 'the React loop holds nothing left to re-arm');
        self::assertSame(0, $installed->getTimerCount(), 'stop() drained every bridge timer');
        self::assertSame([0.01, 5.0], $this->loop->cancelledIntervals, 'the drain reached the loop for both timers');

        try {
            $this->loop->firePeriodic(0);
            self::fail('the drained loop must hold no periodic left to fire');
        } catch (LogicException $e) {
            self::assertStringContainsString('no pending periodic', $e->getMessage());
        }

        try {
            $installed->delay(1.0, static function (): void {
                // Never fires: the refusal itself is the subject.
            });
            self::fail('late work after the watchdog stop() must be refused loudly');
        } catch (LogicException $e) {
            self::assertStringContainsString('after stop()', $e->getMessage());
        }
    }

    /**
     * The reviewer's exact failure mode reproduced end to end: the vendor
     * funnel ConnectionInterface::error() (no per-connection errorHandler)
     * routes to Worker::stopAll(250, $e); its child branch first log()s the
     * original through safeEcho, which dies because runAll() never
     * initialized the output stream in an interactive process. The exact
     * crash site is vendor-version detail (5.2.2: TypeError from
     * feof(null) at Worker.php:2427; 5.2.3: ValueError "Path cannot be
     * empty" from Worker::log at :2393) — so the pin below is structural:
     * whatever escapes stopAll, its stack names Workerman\Worker::stopAll.
     * The resulting vendor error lands back in the
     * bridge — WITHOUT the watchdog installOnce armed, safeCall's bare
     * fallback would log it and the pump would keep ticking a
     * STATUS_SHUTDOWN zombie. With the watchdog, the pump drains. The
     * original's disappearance from THIS capture is asserted honestly: no
     * loop-layer handler can resurrect what stopAll ate — the per-connection
     * errorHandler (22faf00) is what prevents the funnel; the watchdog
     * guarantees the drain.
     */
    public function testVendorStopAllCrashReachesTheWatchdogAndDrainsThePump(): void
    {
        $status = new \ReflectionProperty(Worker::class, 'status');
        $statusBefore = $status->getValue();
        $outputStreamBefore = Worker::$outputStream;
        // Interactive truth: Worker::runAll() never ran, so the output stream is null.
        Worker::$outputStream = null;
        $handlerBefore = $this->currentErrorHandler();

        try {
            Worker::$globalEvent = null;
            WorkermanEventBridge::installOnce($this->loop);

            $installed = Worker::$globalEvent;
            if (!$installed instanceof WorkermanEventBridge) {
                self::fail('installOnce must leave its own bridge as Worker::$globalEvent');
            }

            $original = new RuntimeException('ORIGINAL_SWALLOWED_BY_ZOMBIE');
            $installed->repeat(0.01, static function () use ($original): void {
                // ConnectionInterface::error() :174-178 verbatim branch.
                Worker::stopAll(250, $original);
            });

            $capture = $this->captureErrorLog(fn () => $this->loop->firePeriodic(0));

            self::assertStringContainsString('watchdog', $capture, 'the vendor crash must reach the handler');
            self::assertStringContainsString(
                'Workerman\Worker::stopAll',
                $capture,
                'the crash that actually escapes stopAll must be named by the watchdog dump (version-tolerant: the crash site moved between 5.2.2 and 5.2.3)'
            );
            self::assertStringNotContainsString(
                'ORIGINAL_SWALLOWED_BY_ZOMBIE',
                $capture,
                'honest pin: the loop layer cannot recover the original once safeEcho died on it'
            );
            self::assertSame(
                0,
                $installed->getTimerCount(),
                'pump drained — nothing left re-firing inside STATUS_SHUTDOWN'
            );
            self::assertSame([], $this->loop->pendingPeriodics);
        } finally {
            // Worker::safeEcho() arms its error handler BEFORE the feof() check
            // (Worker.php:2425-2427), so the funnel's TypeError skips the paired
            // restore_error_handler() — undo the vendor leak before PHPUnit does.
            $this->popToErrorHandler($handlerBefore);
            $status->setValue(null, $statusBefore);
            Worker::$outputStream = $outputStreamBefore;
        }
    }

    // ---- stopguard ------------------------------------------------------------------

    public function testPumpOrThrowRejectsNullPumpWithActionableMessage(): void
    {
        Worker::$globalEvent = null;

        try {
            WorkermanEventBridge::pumpOrThrow();
            self::fail('expected the loud RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('React-loop event bridge', $e->getMessage());
            self::assertStringContainsString('bypassed App boot', $e->getMessage());
        }
    }

    public function testPumpOrThrowAcceptsTheBridgeAndASelectPump(): void
    {
        Worker::$globalEvent = $this->bridge;
        WorkermanEventBridge::pumpOrThrow();

        Worker::$globalEvent = new Select();
        WorkermanEventBridge::pumpOrThrow();

        $this->expectNotToPerformAssertions();
    }

    private function readTimerEvent(): ?EventInterface
    {
        $property = new \ReflectionProperty(Timer::class, 'event');

        return $property->getValue();
    }

    private function writeTimerEvent(?EventInterface $event): void
    {
        $property = new \ReflectionProperty(Timer::class, 'event');
        $property->setValue(null, $event);
    }

    /**
     * Route error_log() to a temp file for the duration of $run and return
     * everything written to it. The watchdog and the safeCall fallback both
     * log through error_log — the only honest capture channel, since
     * stdout/stderr are the runner's and (in production) the TUI's.
     */
    private function captureErrorLog(callable $run): string
    {
        $file = tempnam(sys_get_temp_dir(), 'phlix-bridge-errlog-');
        self::assertIsString($file);
        $previous = (string) ini_get('error_log');
        ini_set('error_log', $file);

        try {
            $run();
            clearstatcache(true, $file);

            return (string) file_get_contents($file);
        } finally {
            ini_set('error_log', $previous);
            unlink($file);
        }
    }

    /**
     * Snapshot the active error handler without leaving a probe installed.
     * set_error_handler() returns the previous handler; immediately restoring
     * pops the probe again, so the stack is untouched after this call.
     */
    private function currentErrorHandler(): callable|array|string|null
    {
        $probe = static fn (): bool => false;
        $current = set_error_handler($probe);
        restore_error_handler();

        return $current;
    }

    /**
     * Pop error handlers until the stack holds $snapshot again — the repair
     * for callbacks that arm set_error_handler() and die before reaching the
     * restore (Worker::safeEcho's feof site). Each probe round costs at most
     * two pops; a bounded sweep keeps a vendor change from eating PHPUnit's
     * own handler.
     */
    private function popToErrorHandler(callable|array|string|null $snapshot): void
    {
        $probe = static fn (): bool => false;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $current = set_error_handler($probe);
            restore_error_handler();
            if ($current === $snapshot) {
                return;
            }
            restore_error_handler();
        }

        self::fail('error-handler stack never returned to its snapshot');
    }
}
