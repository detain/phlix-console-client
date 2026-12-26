<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\Motion;
use Phlix\Console\Ui\Skeleton;
use PHPUnit\Framework\TestCase;

final class MotionTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('NO_MOTION');
        putenv('PHLIX_NO_ANIMATION');
        unset($_SERVER['NO_MOTION'], $_SERVER['PHLIX_NO_ANIMATION']);
    }

    public function testEnabledByDefault(): void
    {
        $this->assertTrue(Motion::enabled());
    }

    public function testOptOutVariablesDisable(): void
    {
        putenv('NO_MOTION=1');
        $this->assertFalse(Motion::enabled());
        putenv('NO_MOTION');
        putenv('PHLIX_NO_ANIMATION=1');
        $this->assertFalse(Motion::enabled());
        putenv('PHLIX_NO_ANIMATION=0');
        $this->assertTrue(Motion::enabled());
    }

    public function testNegationSetStillAnimates(): void
    {
        foreach (['', '0', 'false', 'no', 'off', 'FALSE', 'Off', ' no '] as $value) {
            putenv('NO_MOTION=' . $value);
            $this->assertTrue(Motion::enabled(), "NO_MOTION='{$value}' should still animate");
        }
        putenv('NO_MOTION');
        putenv('PHLIX_NO_ANIMATION=off');
        $this->assertTrue(Motion::enabled());
    }

    public function testSkeletonIsStaticWhenOptedOut(): void
    {
        putenv('NO_MOTION=1');
        $this->assertSame(Skeleton::bars(20, 2, 0), Skeleton::bars(20, 2, 7));
        $this->assertSame(Skeleton::line(20, 0), Skeleton::line(20, 9));
    }

    /**
     * [finding phlix-console-shell-029] The config-file knob: the App shimmer
     * gate passes the persisted `no_motion` value in, and it is honored
     * alongside the env pair — an explicit persisted refusal outranks a
     * negated env value (the file says no, ambient env must not re-enable).
     */
    public function testConfigKnobDisablesMotion(): void
    {
        $this->assertTrue(Motion::enabled(false), 'the absent-file default still animates');
        $this->assertFalse(Motion::enabled(true), 'no_motion: true in the config file freezes the shimmer');
    }

    public function testConfigKnobOutranksANegatedEnvValue(): void
    {
        putenv('NO_MOTION=false');
        putenv('PHLIX_NO_ANIMATION=0');
        $this->assertTrue(Motion::enabled(false), 'negated env values alone still animate');
        $this->assertFalse(Motion::enabled(true), 'the persisted knob wins over the negated env pair');
    }
}
