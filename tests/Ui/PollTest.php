<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\Poll;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\Kind;
use SugarCraft\Core\Msg;

use function React\Promise\resolve;

/**
 * Pins for the cancellable poll subscription VO [review console-admin-030]:
 * the budget decrements with each attempt (the countdown is live), an
 * in-flight attempt blocks the next tick, the spent budget ticks no more,
 * and the declared arm is signature-stable across reconcile cycles — the
 * properties that make "the model stops declaring it" the only teardown the
 * chain needs.
 */
final class PollTest extends TestCase
{
    public function testUntilRejectsAnEmptyId(): void
    {
        $this->expectException(\LogicException::class);

        Poll::until('', 1.0, 3, static fn (int $remaining, \Closure $settle): Msg => self::settled());
    }

    public function testUntilRejectsANonPositiveInterval(): void
    {
        $this->expectException(\LogicException::class);

        Poll::until('p', 0.0, 3, static fn (int $remaining, \Closure $settle): Msg => self::settled());
    }

    public function testUntilRejectsANonPositiveBudget(): void
    {
        $this->expectException(\LogicException::class);

        Poll::until('p', 1.0, 0, static fn (int $remaining, \Closure $settle): Msg => self::settled());
    }

    public function testEachAttemptSpendsTheBudgetAndSeesTheRemainingCountdown(): void
    {
        $seen = [];
        $poll = Poll::until('p', 1.0, 3, static function (int $remaining, \Closure $settle) use (&$seen): Msg {
            $seen[] = $remaining;
            $settle();

            return self::settled();
        });

        self::assertSame(3, $poll->remaining());
        $poll->tick();
        $poll->tick();
        $poll->tick();

        // The tick closure sees the budget AFTER its own attempt: 2, 1, 0.
        self::assertSame([2, 1, 0], $seen);
        self::assertSame(0, $poll->remaining());
        self::assertTrue($poll->isSpent());
    }

    public function testAnUnsettledAttemptBlocksTheNextTick(): void
    {
        $started = 0;
        $poll = Poll::until(
            'p',
            1.0,
            5,
            static function (int $remaining, \Closure $settle) use (&$started): Msg {
                $started++;

                // Deliberately never settles: the slot must stay held.
                return self::settled();
            },
        );

        self::assertInstanceOf(AsyncCmd::class, $poll->tick());
        self::assertSame(1, $started);

        // The tick did not start an attempt: it is the skip arm, whose promise
        // resolves to null and which the Program therefore never dispatches.
        $skipped = $poll->tick();
        self::assertInstanceOf(AsyncCmd::class, $skipped);
        self::assertNull(self::unwrap($skipped));
        self::assertSame(1, $started, 'the in-flight attempt blocked the next tick');
    }

    public function testSettleReleasesTheSlotForTheNextAttempt(): void
    {
        $settles = [];
        $poll = Poll::until('p', 1.0, 2, static function (int $remaining, \Closure $settle) use (&$settles): Msg {
            $settles[] = $settle;

            return self::settled();
        });

        $poll->tick();
        self::assertNull(self::unwrap($poll->tick()), 'still in flight');

        ($settles[0])();
        $poll->tick();
        self::assertNull(self::unwrap($poll->tick()), 'the second attempt is in flight too');

        ($settles[1])();
        self::assertNull(self::unwrap($poll->tick()), 'the budget is spent: no third attempt, settled or not');
        self::assertTrue($poll->isSpent());
    }

    public function testASpentBudgetStartsNoFurtherAttempt(): void
    {
        $attempts = 0;
        $poll = Poll::until(
            'p',
            1.0,
            1,
            static function (int $remaining, \Closure $settle) use (&$attempts): Msg {
                $attempts++;
                $settle();

                return self::settled();
            },
        );

        $poll->tick();
        $poll->tick();
        $poll->tick();

        self::assertSame(1, $attempts, 'the chain ends when the countdown does');
    }

    public function testFirstRunsAnAttemptImmediatelyThroughTheSameBudget(): void
    {
        $poll = Poll::until('p', 1.0, 2, static fn (int $remaining, \Closure $settle): Msg => self::settled());

        $cmd = $poll->first();
        self::assertInstanceOf(AsyncCmd::class, $cmd());
        self::assertSame(1, $poll->remaining(), 'the immediate first attempt spent one of the budget');
    }

    public function testTheDeclaredArmIsSignatureStableAcrossCycles(): void
    {
        $poll = Poll::until('p', 2.5, 4, static fn (int $remaining, \Closure $settle): Msg => self::settled());

        $first = $poll->subscriptions()->all();
        $second = $poll->subscriptions()->all();

        self::assertCount(1, $first);
        self::assertSame(Kind::Custom, $first[0]->kind, 'the Custom kind is the engine-supported seat');
        self::assertSame(2.5, $first[0]->params['interval']);
        self::assertSame(4, $first[0]->params['attempts']);
        // The Program's reconcile signature is kind + params + producer object
        // identity: the SAME Subscription arm must come back every cycle, or
        // the live timer would stop and re-arm on every update.
        self::assertSame($first[0], $second[0]);
        self::assertSame(spl_object_id($first[0]->produce), spl_object_id($second[0]->produce));
        self::assertSame('p', $first[0]->id);
    }

    /** A settled attempt's outcome: an AsyncCmd resolving to no message. */
    private static function settled(): Msg
    {
        return new AsyncCmd(resolve(null));
    }

    /** The Msg an AsyncCmd would dispatch, or null when it dispatches nothing. */
    private static function unwrap(Msg $msg): ?Msg
    {
        self::assertInstanceOf(AsyncCmd::class, $msg);

        $settled = null;
        $msg->promise->then(static function (mixed $value) use (&$settled): void {
            $settled = $value;
        });

        return $settled instanceof Msg ? $settled : null;
    }
}
