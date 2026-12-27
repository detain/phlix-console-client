<?php

/**
 * [phlix-console-shell-032] The theme's style factories minted a fresh
 * immutable Style graph on every call, and the App's per-frame chrome path
 * reaches them each repaint. Graphs are now memoized per (ambient profile,
 * suppression verdict, palette inputs) scope. These pins lock the memo
 * law: N frames rebuild each node exactly once, a hit hands back the
 * IDENTICAL object (safe because Style is immutable), the fail-loud
 * role/slot guards still convict on EVERY call (a refused build never
 * enters the cache), and a suppression flip lands on a different scope so
 * a stale look can never be served across an environment move.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Ui;

use InvalidArgumentException;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;

final class ThemeStyleGraphMemoTest extends TestCase
{
    /**
     * Every variable the colour ladder consults — the hermetic set,
     * mirroring ThemeColorSuppressionTest's doctrine: ambient COLORTERM or
     * a developer tmux session must never decide a scope assertion.
     */
    private const LADDER_VARS = [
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
        'PHX_TERMINAL',
    ];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach (self::LADDER_VARS as $variable) {
            $this->setEnv($variable, null);
        }

        Theme::resetDetection();
        Theme::resetStyleGraph();
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $variable => $value) {
            $value === false ? putenv($variable) : putenv("{$variable}={$value}");
        }

        $this->savedEnv = [];

        Theme::resetServerCatalog();
        Theme::resetDetection();
        Theme::resetStyleGraph();
    }

    private function setEnv(string $variable, ?string $value): void
    {
        $this->savedEnv[$variable] ??= getenv($variable);

        if ($value === null) {
            putenv($variable);

            return;
        }

        putenv("{$variable}={$value}");
    }

    public function testNFramesRebuildEachStyleNodeExactlyOnce(): void
    {
        $theme = Theme::midnight();
        $before = Theme::styleGraphBuilds();

        for ($frame = 0; $frame < 20; $frame++) {
            $theme->brandStyle();
            $theme->statusStyle();
        }

        self::assertSame(
            $before + 2,
            Theme::styleGraphBuilds(),
            '40 factory calls across 20 frames build exactly two graphs (brand + status)',
        );
    }

    public function testAMemoizedHitReturnsTheIdenticalStyleObject(): void
    {
        $theme = Theme::midnight();

        self::assertSame($theme->brandStyle(), $theme->brandStyle(), 'a cache hit shares the immutable object');
        self::assertSame(
            $theme->widgetStyle(Theme::ROLE_STAR),
            $theme->widgetStyle(Theme::ROLE_STAR),
            'widget graphs share per role too',
        );
        self::assertNotSame(
            $theme->widgetStyle(Theme::ROLE_STAR),
            $theme->widgetStyle(Theme::ROLE_STAR, reversed: true),
            'the reversed cursor variant is its own node, never a mutated alias',
        );
    }

    public function testTheAvatarGraphKeysOnTheRampSlotNotTheRawIndex(): void
    {
        $theme = Theme::midnight();
        $before = Theme::styleGraphBuilds();

        // A cast row slots members by crc32(name) — thousands of raw slots,
        // six ramp hues. The graph must grow with the hues, not the slots.
        for ($member = 0; $member < 200; $member++) {
            $theme->avatarStyle($member);
        }

        self::assertSame($before + 6, Theme::styleGraphBuilds(), 'six hues, six graphs');
        self::assertSame($theme->avatarStyle(0), $theme->avatarStyle(6), 'slot % ramp wraps to the same node');
    }

    public function testTheFailLoudGuardsStillConvictOnEveryCall(): void
    {
        $theme = Theme::midnight();
        $before = Theme::styleGraphBuilds();

        foreach ([1, 2] as $ignored) {
            try {
                $theme->widgetStyle('not-a-role');
                self::fail('unknown widget role must throw on every call, cached or not');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('not-a-role', $e->getMessage());
            }

            try {
                $theme->avatarStyle(-1);
                self::fail('a negative avatar slot must throw on every call');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('non-negative', $e->getMessage());
            }
        }

        self::assertSame($before, Theme::styleGraphBuilds(), 'a refused call builds nothing');
    }

    public function testASuppressionFlipNeverServesAStaleLook(): void
    {
        $theme = Theme::midnight();
        // A color-capable TERM so the non-suppressed arm really emits SGR;
        // an unset TERM would ride the CP-10 colorless floor in BOTH arms and
        // the scope key would never move.
        $this->setEnv('TERM', 'xterm-256color');

        $this->setEnv('NO_COLOR', '1');
        Theme::resetDetection();
        $mono = $theme->brandStyle()->render(' Phlix ');
        self::assertSame(' Phlix ', $mono, 'suppressed scope: zero SGR');

        $this->setEnv('NO_COLOR', null);
        Theme::resetDetection();
        // The style graph is deliberately NOT reset — the scope key is the
        // invalidation law under test.
        $colored = $theme->brandStyle()->render(' Phlix ');
        self::assertStringContainsString("\e[", $colored, 'the colour scope must not be served the cached mono graph');
        self::assertNotSame($mono, $colored);
    }

    public function testACatalogueGhostSharesTheNocturneGraphByteForByte(): void
    {
        Theme::setServerCatalog([['id' => 'acme-noir', 'name' => 'Acme Noir']]);
        $ghost = Theme::byName('acme-noir');

        self::assertSame(
            Theme::nocturne()->widgetStyle(Theme::ROLE_STAR),
            $ghost->widgetStyle(Theme::ROLE_STAR),
            'the palette-degrade borrow is a cache hit, not a second graph — the key carries the resolved hex',
        );
        self::assertSame(
            Theme::nocturne()->avatarStyle(3),
            $ghost->avatarStyle(3),
        );
    }
}
