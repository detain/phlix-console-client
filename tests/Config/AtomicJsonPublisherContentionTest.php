<?php

/**
 * [review console__shell #001 / r1 MINOR-1] Cross-process teeth for the flock
 * serialization kernel of AtomicJsonPublisher::locked().
 *
 * The in-process merge pins in TokenStoreTest are sequential and pass with or
 * without the lock; the chmod-staged refusal pin convicts only the earlier
 * fopen('cb') arm, which fires before flock. This file spawns a REAL second
 * process that takes LOCK_EX on the exact sidecar path the publisher uses and
 * holds it until released. While that holder is alive, a writer entering the
 * same locked() publish section must be unable to publish; after release it
 * must proceed, and its update must MERGE with the one the test process
 * landed first. Deleting flock($handle, LOCK_EX) from locked() lets the child
 * finish instantly and promote its map over the file — every held-window
 * assertion here reddens on exactly that mutation.
 *
 * The child enters locked() directly rather than calling TokenStore, because
 * TokenStore's load path runs the #036 sweep FIRST — the sweep takes the same
 * sidecar and would mask which flock serialises writers. locked() is exactly
 * the kernel persist() wraps its read-merge-write in, so the child's closure
 * mirrors persist(): read the disk map under the lock, add s1, publish.
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Config;

use Phlix\Console\Config\AtomicJsonPublisher;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Config\TokenStore;
use PHPUnit\Framework\TestCase;

final class AtomicJsonPublisherContentionTest extends TestCase
{
    /** Handshake grace: a healthy spawn answers within milliseconds. */
    private const HANDSHAKE_SECONDS = 10;

    /** Window the blocked writer is observed in while the holder is alive. */
    private const CONTENTION_MICROSECONDS = 300_000;

    /** Grace for a released process to exit within. */
    private const RESUME_SECONDS = 5.0;

    private string $dir;
    private string $path;
    private string $autoload;
    private int $nextChildId = 0;

    /** @var array<int, array{process: resource, stdin: resource|null, stdout: resource|null, stderr: resource|null, closed: bool}> */
    private array $children = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-lock-' . bin2hex(random_bytes(6));
        $this->path = $this->dir . '/token.json';

        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
        if ($autoload === false) {
            $this->markTestSkipped('vendor/autoload.php is required to spawn child PHP');
        }
        $this->autoload = $autoload;
    }

    protected function tearDown(): void
    {
        // No fail path may leak a child parked on a blocking flock.
        foreach (array_keys($this->children) as $id) {
            $this->killChild($id);
        }

        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        // the sidecar is dot-prefixed: invisible to glob('*'), swept here
        @unlink($this->dir . '/.token.json.lock');
        @rmdir($this->dir);

        parent::tearDown();
    }

    public function testAPublishingSectionYieldsToALiveCrossProcessHolderAndMergesAfterRelease(): void
    {
        self::assertTrue(@mkdir($this->dir, 0o700, true) || is_dir($this->dir));

        // Update #1: the test process lands its write while nobody contends.
        (new TokenStore($this->path))->setForServer('s2', new TokenBundle('a2', 'r2'));
        $before = (string) file_get_contents($this->path);

        // Update #2 arrives from another process, held at its flock.
        $holder = $this->startSidecarHolder($this->dir . '/.token.json.lock');
        $writer = $this->startMergingWriter();

        // The writer reached the locked() section: while the sidecar is owned,
        // it must neither finish nor touch the document. Deleting locked()'s
        // flock(LOCK_EX) walks the child straight into the publish, and each
        // of these three assertions convicts that mutation.
        usleep(self::CONTENTION_MICROSECONDS);

        $status = proc_get_status($this->children[$writer]['process']);
        if (!is_array($status)) {
            $error = $this->drainStderr($writer);
            $this->closeChildPipes($writer);
            proc_close($this->children[$writer]['process']);
            $this->children[$writer]['closed'] = true;
            self::fail('writer vanished before its first observation: ' . $error);
        }
        $writerError = $this->drainStderr($writer);

        self::assertTrue(
            $status['running'],
            'a publish inside locked() must block while another process holds the sidecar: ' . $writerError,
        );
        self::assertSame(
            $before,
            (string) file_get_contents($this->path),
            'nothing may publish while the lock is held: ' . $writerError,
        );
        self::assertSame(
            [],
            glob($this->path . '.*.tmp') ?: [],
            'a blocked writer may not even stage its temp while held: ' . $writerError,
        );

        // Release: the holder sees EOF on its stdin and exits; the writer then
        // acquires the lock and publishes — read-merge-write onto the disk
        // map, so BOTH updates survive (the multi-process half of #001).
        $this->releaseHolder($holder);

        $writerExit = $this->waitForExit($writer, self::RESUME_SECONDS);
        $writerError .= $this->drainStderr($writer);
        $this->closeChildPipes($writer);
        proc_close($this->children[$writer]['process']);
        $this->children[$writer]['closed'] = true;

        self::assertSame(
            0,
            $writerExit,
            'the writer must publish once the holder releases: ' . $writerError,
        );

        $onDisk = json_decode((string) file_get_contents($this->path), true);
        if (!is_array($onDisk)) {
            self::fail('the published document must decode: ' . (string) file_get_contents($this->path));
        }
        $keys = array_keys(is_array($onDisk['by_server'] ?? null) ? $onDisk['by_server'] : []);
        sort($keys);
        self::assertSame(
            ['s1', 's2'],
            $keys,
            'the serialized writer merges onto the DISK map — a cross-process lost update is a bug',
        );

        $reloaded = new TokenStore($this->path);
        self::assertNotNull($reloaded->getForServer('s1'), 'the cross-process sign-in is honoured');
        self::assertNotNull($reloaded->getForServer('s2'), 'the first writer survives the second one');
    }

    /**
     * [review console-shell-007] The deadline half of the vendor idiom: while
     * a live process holds the sidecar, locked() must turn the old forever-
     * wait into a loud 'config locked' RuntimeException within roughly
     * LOCK_TIMEOUT_SECONDS — a wedged co-operator may not freeze the loop.
     * Deleting the LOCK_NB poll (bare flock(LOCK_EX)) makes this test hang
     * until the timed holder self-releases, then run the critical section
     * and redden; shortening the deadline below the lower bound reddens the
     * elapsed pin; removing the throw reddens the fail arm.
     */
    public function testALiveCrossProcessHolderYieldsALoudConfigLockedFailureAtTheDeadline(): void
    {
        self::assertTrue(@mkdir($this->dir, 0o700, true) || is_dir($this->dir));

        // A TIMED holder (unlike startSidecarHolder's EOF release): even if a
        // regression makes locked() block forever again, the holder dies on
        // its own and the worst outcome is a red test, never a hung suite.
        $sidecar = var_export($this->dir . '/.token.json.lock', true);
        $holdMicros = var_export((int) ((AtomicJsonPublisher::LOCK_TIMEOUT_SECONDS + 10.0) * 1_000_000), true);
        $code = '$h = fopen(' . $sidecar . ', "cb");'
            . 'if ($h === false) { fwrite(STDERR, "holder: cannot open sidecar\n"); exit(2); }'
            . 'if (!flock($h, LOCK_EX)) { fwrite(STDERR, "holder: cannot lock sidecar\n"); exit(3); }'
            . 'fwrite(STDOUT, "HELD\n");'
            . 'usleep(' . $holdMicros . ');';
        $holder = $this->spawn($code);
        $this->expectLine($holder, 'HELD', 'holder');

        try {
            $start = microtime(true);
            try {
                AtomicJsonPublisher::locked($this->path, static function (): void {
                    self::fail('the critical section must never run while another process holds the sidecar');
                });
                self::fail('a held sidecar must produce a loud failure, not a freeze');
            } catch (\RuntimeException $e) {
                $elapsed = microtime(true) - $start;
                self::assertStringContainsString('config locked', $e->getMessage());
                self::assertGreaterThanOrEqual(
                    1.0,
                    $elapsed,
                    'acquisition must poll to the deadline, not fail instantly on the first would-block',
                );
                self::assertLessThan(
                    AtomicJsonPublisher::LOCK_TIMEOUT_SECONDS + 5.0,
                    $elapsed,
                    'a held sidecar must time out in ~' . AtomicJsonPublisher::LOCK_TIMEOUT_SECONDS . 's',
                );
            }
        } finally {
            $this->killChild($holder);
        }
    }

    /**
     * Spawn a process that LOCK_EXs the exact sidecar the publisher uses and
     * answers HELD only after the lock is genuinely its own.
     */
    private function startSidecarHolder(string $sidecar): int
    {
        $code = '$h = fopen(' . var_export($sidecar, true) . ', "cb");'
            . 'if ($h === false) { fwrite(STDERR, "holder: cannot open sidecar\n"); exit(2); }'
            . 'if (!flock($h, LOCK_EX)) { fwrite(STDERR, "holder: cannot lock sidecar\n"); exit(3); }'
            . 'fwrite(STDOUT, "HELD\n");'
            . 'fgets(STDIN);';

        $id = $this->spawn($code);
        $this->expectLine($id, 'HELD', 'holder');

        return $id;
    }

    /**
     * Spawn a process that announces READY immediately before entering the
     * production AtomicJsonPublisher::locked() and, inside the section, runs
     * the same read-merge-publish persist() does, adding server s1.
     */
    private function startMergingWriter(): int
    {
        $publisher = '\\Phlix\\Console\\Config\\AtomicJsonPublisher';
        $code = 'require ' . var_export($this->autoload, true) . ';'
            . '$path = ' . var_export($this->path, true) . ';'
            . 'fwrite(STDOUT, "READY\n");'
            . $publisher . '::locked($path, function () use ($path): void {'
            . ' $stored = json_decode((string) @file_get_contents($path), true);'
            . ' $map = is_array($stored) && is_array($stored["by_server"] ?? null) ? $stored["by_server"] : [];'
            . ' $map["s1"] = ["access_token" => "a1", "refresh_token" => "r1",'
            . ' "token_type" => "Bearer", "expires_at" => null];'
            . ' (new ' . $publisher . '())->publishJson($path, ["by_server" => $map], "token");'
            . ' });';

        $id = $this->spawn($code);
        $this->expectLine($id, 'READY', 'writer');

        return $id;
    }

    /**
     * @param string $code PHP source for php -r
     */
    private function spawn(string $code): int
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $process = proc_open([PHP_BINARY, '-r', $code], $descriptors, $pipes);

        if (!is_resource($process)) {
            self::fail('could not spawn ' . PHP_BINARY . ' -r');
        }

        // stderr stays non-blocking: it is only ever sampled for diagnostics,
        // and a blocking wait on a live child could park (or warn) the suite.
        stream_set_blocking($pipes[2], false);

        $id = $this->nextChildId++;
        $this->children[$id] = [
            'process' => $process,
            'stdin' => $pipes[0],
            'stdout' => $pipes[1],
            'stderr' => $pipes[2],
            'closed' => false,
        ];

        return $id;
    }

    /**
     * Read one handshake line, failing loud (with captured stderr) instead of
     * hanging the suite when the child never gets there.
     */
    private function expectLine(int $id, string $expected, string $label): void
    {
        $stream = $this->children[$id]['stdout'];
        if (!is_resource($stream)) {
            $this->killChild($id);
            self::fail($label . ' stdout unavailable');
        }

        stream_set_timeout($stream, self::HANDSHAKE_SECONDS);
        $line = fgets($stream);
        $timedOut = stream_get_meta_data($stream)['timed_out'] === true;

        if ($line === false || $timedOut) {
            $error = $this->drainStderr($id);
            $this->killChild($id);
            self::fail($label . ' did not answer "' . $expected . '": ' . $error);
        }

        self::assertSame($expected, rtrim((string) $line, "\r\n"), $label . ' handshake');
    }

    /**
     * Close the holder's stdin: its fgets() sees EOF and the process — and
     * with its exit, the kernel-held flock — goes away.
     */
    private function releaseHolder(int $id): void
    {
        $this->closePipe($id, 'stdin');

        $exit = $this->waitForExit($id, self::RESUME_SECONDS);
        $error = $this->drainStderr($id);
        $this->closeChildPipes($id);
        proc_close($this->children[$id]['process']);
        $this->children[$id]['closed'] = true;

        self::assertSame(0, $exit, 'the holder must exit cleanly on release: ' . $error);
    }

    /**
     * @return 0|positive-int|null exit code; null when the deadline expired
     */
    private function waitForExit(int $id, float $seconds): ?int
    {
        $deadline = microtime(true) + $seconds;
        do {
            $status = proc_get_status($this->children[$id]['process']);
            if ($status === false) {
                return null;
            }
            if (!$status['running']) {
                return $status['exitcode'];
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        return null;
    }

    /** Collect whatever a live-or-dead child has already written; never blocks. */
    private function drainStderr(int $id): string
    {
        $stream = $this->children[$id]['stderr'];
        if ($stream === null) {
            return '';
        }
        $text = stream_get_contents($stream);

        return $text === false ? '' : $text;
    }

    private function closePipe(int $id, string $name): void
    {
        $stream = $this->children[$id][$name];
        if ($stream !== null) {
            fclose($stream);
            $this->children[$id][$name] = null;
        }
    }

    private function closeChildPipes(int $id): void
    {
        $this->closePipe($id, 'stdin');
        $this->closePipe($id, 'stdout');
        $this->closePipe($id, 'stderr');
    }

    /** Safety net: no assertion-failure path may leave a child alive. */
    private function killChild(int $id): void
    {
        if ($this->children[$id]['closed']) {
            return;
        }

        $status = proc_get_status($this->children[$id]['process']);
        if (is_array($status) && $status['running']) {
            proc_terminate($this->children[$id]['process']);
        }
        $this->closeChildPipes($id);
        proc_close($this->children[$id]['process']);
        $this->children[$id]['closed'] = true;
    }
}
