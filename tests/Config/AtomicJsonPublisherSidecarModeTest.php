<?php

/**
 * [review console__shell #022] The sidecar reach law, pinned in behaviour.
 *
 * locked() has always healed its lock file to 0o600 (the law comment at
 * src/Config/AtomicJsonPublisher.php:78-80 — "it should not advertise more
 * reach than the document it guards"), but nothing on disk pinned the mode,
 * and sweep() — which takes the SAME sidecar at load time — never chmods at
 * all. On a fresh store the first creator of the sidecar is the sweep (both
 * load paths run it before any publish), so the document's guard was born at
 * the fopen default (0o666 & ~umask) and stayed there.
 *
 * These pins convict either regression: deleting the chmod from sweep()
 * reddens the creation and heal tests; deleting the one in locked() reddens
 * the locked test. Every case runs under umask(0) so the 0o600 result can
 * only come from the heal, never from the venue's mask.
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Config;

use Phlix\Console\Config\AtomicJsonPublisher;
use PHPUnit\Framework\TestCase;

final class AtomicJsonPublisherSidecarModeTest extends TestCase
{
    private string $dir = '';
    private string $path = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-sidecar-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700, true);
        $this->path = $this->dir . '/token.json';
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir . '/*') ?: [], glob($this->dir . '/.*') ?: []) as $leftover) {
            @unlink($leftover);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function testSweepCreatesItsSidecarAtOwnerOnlyMode(): void
    {
        $previous = umask(0o000);
        try {
            AtomicJsonPublisher::sweep($this->path);
        } finally {
            umask($previous);
        }

        self::assertFileExists($this->sidecar(), 'sweep() still creates the sidecar it locks');
        self::assertSame(
            0o600,
            fileperms($this->sidecar()) & 0o777,
            'the sidecar sweep() creates must not advertise more reach than the document it guards [#022]'
        );
    }

    public function testSweepHealsASidecarLeftLooseByAnEarlierBuild(): void
    {
        $previous = umask(0o000);
        try {
            $handle = fopen($this->sidecar(), 'cb');
            self::assertIsResource($handle);
            fclose($handle);
            // The mode a pre-#022 build leaves behind on a maskless boot.
            self::assertTrue(chmod($this->sidecar(), 0o666));

            AtomicJsonPublisher::sweep($this->path);
        } finally {
            umask($previous);
        }

        self::assertSame(
            0o600,
            fileperms($this->sidecar()) & 0o777,
            'a sidecar that outlived a looser era must be healed on the next load [#022]'
        );
    }

    public function testLockedHealsItsSidecarToTheSameOwnerOnlyMode(): void
    {
        $previous = umask(0o000);
        try {
            AtomicJsonPublisher::locked($this->path, static fn (): null => null);
        } finally {
            umask($previous);
        }

        self::assertFileExists($this->sidecar());
        self::assertSame(
            0o600,
            fileperms($this->sidecar()) & 0o777,
            'locked()\'s existing 0o600 heal was unpinned — this is the law sweep() now matches'
        );
    }

    private function sidecar(): string
    {
        return $this->dir . '/.token.json.lock';
    }
}
