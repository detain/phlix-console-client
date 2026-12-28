<?php

/**
 * [review console-shell-008] Reload-merge-mutate on Config::save().
 *
 * The old law was a whole-document publish: the Config document WAS the
 * unit, so a second process that saved after this instance loaded silently
 * lost every field the first instance had not re-read. The revocation
 * queue worked around that at the call site (RevocationDrain::persistQueuedRevocation
 * re-loads before mutating, "a whole-document save of a stale in-memory
 * copy would clobber keys a live UI action just wrote") — this file moves
 * that law into save() itself and convicts the lost update cross-process:
 *
 *   writer A saves theme, writer B (loaded BEFORE A wrote) saves
 *   slideshow_interval -> the final document carries BOTH.
 *
 * Deleting the merge from save() (publishing $document straight through)
 * reddens testTwoProcessWritersKeepTheirFields: B's stale copy still holds
 * A's pre-write theme and would promote it back over the file.
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Config;

use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use PHPUnit\Framework\TestCase;

final class ConfigConcurrentSaveTest extends TestCase
{
    /** A well-formed vault fingerprint [review console-shell-011] for row fixtures. */
    private const REF = '0000000000000000000000000000000000000000000000000000000000000000';

    /** Handshake grace: a healthy spawn answers within milliseconds. */
    private const HANDSHAKE_SECONDS = 10;

    /** Grace for a released process to exit within. */
    private const RESUME_SECONDS = 10.0;

    private string $dir;
    private string $path;
    private string $autoload;

    /** @var array<int, array{process: resource, stdin: resource|null, stdout: resource|null, stderr: resource|null, closed: bool}> */
    private array $children = [];

    private int $nextChildId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-merge-' . bin2hex(random_bytes(6));
        $this->path = $this->dir . '/config.json';

        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
        if ($autoload === false) {
            $this->markTestSkipped('vendor/autoload.php is required to spawn child PHP');
        }
        $this->autoload = $autoload;
    }

    protected function tearDown(): void
    {
        foreach (array_keys($this->children) as $id) {
            $this->killChild($id);
        }

        if (is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            // the sidecar is dot-prefixed: invisible to glob('*'), swept here
            @unlink($this->dir . '/.config.json.lock');
            @rmdir($this->dir);
        }

        parent::tearDown();
    }

    /**
     * The acceptance scenario, with real processes: the parent loads its
     * copy FIRST, a child then saves a theme change, and the parent's
     * later save must carry the child's theme while landing its own
     * slideshow change. Without the reload-merge the parent's stale
     * whole-document publish resurrects the pre-child theme.
     */
    public function testTwoProcessWritersKeepTheirFields(): void
    {
        $this->seedConfig();

        // Writer B (this process) loads BEFORE writer A does anything.
        $stale = Config::load($this->path);
        self::assertSame('nocturne', $stale->theme, 'the seed theme is what B carries into its copy');

        $child = $this->spawnSavingTheme('daylight');
        $exit = $this->waitForChild($child, self::RESUME_SECONDS);
        $error = $this->drainStderr($child);
        $this->closeChildPipes($child);
        proc_close($this->children[$child]['process']);
        $this->children[$child]['closed'] = true;
        self::assertSame(0, $exit, 'the child save must succeed: ' . $error);

        $onDiskAfterChild = $this->readDisk();
        self::assertSame('daylight', $onDiskAfterChild['theme'] ?? null, 'the child landed its theme');

        // Writer B now saves its OWN change, made against a copy that
        // predates the child's write.
        $stale->withSlideshowInterval(9)->save($this->path);

        $final = $this->readDisk();
        self::assertSame(
            'daylight',
            $final['theme'] ?? null,
            'a field another process wrote after this instance loaded must survive our save',
        );
        self::assertSame(
            9,
            $final['slideshow_interval'] ?? null,
            'and our own changed section still wins',
        );
        self::assertSame(
            'https://srv.example',
            $final['servers'][0]['url'] ?? null,
            'sections neither writer touched ride on',
        );
    }

    /**
     * The same law in-process: two independent loads, sequential saves —
     * the second writer's untouched sections take the disk value the
     * first writer left.
     */
    public function testAStaleInMemoryCopyMergesInsteadOfClobbering(): void
    {
        $this->seedConfig();

        $a = Config::load($this->path);
        $b = Config::load($this->path);

        $a->withTheme('midnight')->save($this->path);
        $b->withSlideshowInterval(42)->save($this->path);

        $final = $this->readDisk();
        self::assertSame('midnight', $final['theme'] ?? null, "writer A's theme survives B's later save");
        self::assertSame(42, $final['slideshow_interval'] ?? null, "writer B's interval lands");
    }

    /**
     * Last-writer-wins is per SECTION, not global: when both writers
     * change the SAME section, the later save owns that section — the
     * merge never resurrects the earlier value of a field it also holds
     * changed against its own baseline.
     */
    public function testTheSameSectionIsOwnedByTheLaterWriter(): void
    {
        $this->seedConfig();

        $a = Config::load($this->path);
        $b = Config::load($this->path);

        $a->withTheme('midnight')->save($this->path);
        $b->withTheme('daylight')->save($this->path);

        $final = $this->readDisk();
        self::assertSame('daylight', $final['theme'] ?? null, 'both changed theme — the later save owns it');
        self::assertSame(4, $final['slideshow_interval'] ?? null, 'the untouched section is untouched');
    }

    /**
     * The merge cannot resurrect the legacy server_url fossil: a key
     * outside the pinned SECTIONS set is never copied forward from disk,
     * even when a foreign writer put it back there after our load.
     */
    public function testTheMergeNeverResurrectsTheServerUrlFossil(): void
    {
        $this->seedConfig();

        $stale = Config::load($this->path);

        // A foreign tool plants the fossil back on disk beside the rest.
        $planted = $this->readDisk();
        $planted['server_url'] = 'https://ghost.example';
        file_put_contents($this->path, (string) json_encode($planted));

        $stale->withSlideshowInterval(11)->save($this->path);

        $final = $this->readDisk();
        self::assertArrayNotHasKey(
            'server_url',
            $final,
            'the fossil stays consumed — the merge only ever copies pinned SECTIONS',
        );
        self::assertSame(11, $final['slideshow_interval'] ?? null, 'the real write still lands');
    }

    /**
     * The document() key set is pinned: what save() publishes is exactly
     * Config::SECTIONS, in that order — the merge iterates the same list,
     * so a section can never be silently dropped from the file.
     */
    public function testThePublishedKeySetIsThePinnedSections(): void
    {
        $this->seedConfig();

        Config::load($this->path)->withTheme('midnight')->save($this->path);

        self::assertSame(
            Config::SECTIONS,
            array_keys($this->readDisk()),
            'the on-disk document carries exactly the pinned sections, in order',
        );
    }

    /**
     * The revocation RMW precedent (RevocationDrain persistQueuedRevocation /
     * settleQueuedRevocations) collapses onto the new law: even a writer
     * that did NOT re-load first appends its roster without clobbering a
     * theme another actor wrote in between — the re-load at the call site
     * is now a belt, not the only defence.
     *
     * The row is written in the vault-reference shape [review
     * console-shell-011]: document() re-derives every queue row through the
     * fingerprint funnel, so a bearer cannot reach the file even from a
     * hand-built roster (pinned by testRawRowsNeverReachTheFile).
     */
    public function testTheRevocationPrecedentRidesTheNewLaw(): void
    {
        $this->seedConfig();

        $stale = Config::load($this->path);

        // Another actor (the boot drain) queues a revocation after our load.
        $fresh = Config::load($this->path);
        $fresh->withPendingRevocations([
            ['server_url' => 'https://srv.example', 'token_ref' => self::REF, 'added_at' => 1700000000],
        ])->save($this->path);

        // The stale UI actor changes the theme and saves — WITHOUT the
        // re-load the call-site precedent prescribes.
        $stale->withTheme('midnight')->save($this->path);

        $final = $this->readDisk();
        self::assertSame('midnight', $final['theme'] ?? null, 'its own changed section lands');
        self::assertSame(
            [['server_url' => 'https://srv.example', 'token_ref' => self::REF, 'added_at' => 1700000000]],
            $final['pending_revocations'] ?? null,
            "the drain's row survives a stale copy's save",
        );
    }

    /**
     * [review console-shell-011] The write funnel is the law, not the call
     * site: a roster hand-built with raw bearers is re-derived at save() into
     * fingerprint rows, and a row naming no diallable token is dropped — no
     * path through save() puts a bearer in the file.
     */
    public function testRawRowsNeverReachTheFile(): void
    {
        $this->seedConfig();
        $bearer = 'eyJhbGciOi.raw-in-memory';

        (Config::load($this->path))->withPendingRevocations([
            ['server_url' => 'https://srv.example', 'access_token' => $bearer, 'added_at' => 1700000000],
            ['server_url' => 'https://gone.example', 'access_token' => 'bad bearer', 'added_at' => 1700000001],
            ['server_url' => 'https://ref.example', 'token_ref' => self::REF, 'added_at' => 1700000002],
        ])->save($this->path);

        $raw = (string) file_get_contents($this->path);
        self::assertStringNotContainsString($bearer, $raw, 'the bearer never lands in the file');
        self::assertStringNotContainsString('access_token', $raw, 'the file names no bearer field');
        self::assertSame(
            [
                ['server_url' => 'https://srv.example', 'token_ref' => hash('sha256', $bearer), 'added_at' => 1700000000],
                ['server_url' => 'https://ref.example', 'token_ref' => self::REF, 'added_at' => 1700000002],
            ],
            $this->readDisk()['pending_revocations'] ?? null,
            'the raw row is rewritten to its fingerprint; the un-diallable one is dropped',
        );
    }

    /**
     * A corrupt document on disk merges against nothing: the outgoing
     * document lands whole — save() never partial-merges against garbage,
     * and never lets the unreadable bytes survive under a "merged" label.
     */
    public function testAnUndecodableDiskDocumentIsReplacedNotMerged(): void
    {
        $this->seedConfig();

        $stale = Config::load($this->path);
        file_put_contents($this->path, '{not json at all');

        $stale->withSlideshowInterval(7)->save($this->path);

        $final = $this->readDisk();
        self::assertSame(7, $final['slideshow_interval'] ?? null);
        self::assertSame('nocturne', $final['theme'] ?? null, 'our document, not the garbage, is what lands');
    }

    // ---- harness ----------------------------------------------------------

    private function seedConfig(): void
    {
        @mkdir($this->dir, 0o700, true);
        (new Config(
            servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv.example')],
            activeServerId: 's1',
            theme: 'nocturne',
            slideshowInterval: 4,
        ))->save($this->path);
    }

    /** @return array<string, mixed> */
    private function readDisk(): array
    {
        $decoded = json_decode((string) file_get_contents($this->path), true);
        self::assertIsArray($decoded, 'the document on disk must decode: ' . (string) file_get_contents($this->path));

        return $decoded;
    }

    /**
     * Spawn a real second process that loads the config through the
     * production Config::load()/withTheme()/save() pair and exits.
     */
    private function spawnSavingTheme(string $theme): int
    {
        $path = var_export($this->path, true);
        $autoload = var_export($this->autoload, true);
        $code = 'require ' . $autoload . ';'
            . '$c = \\Phlix\\Console\\Config\\Config::load(' . $path . ');'
            . '$c->withTheme(' . var_export($theme, true) . ')->save(' . $path . ');'
            . 'fwrite(STDOUT, "DONE\\n");';

        $id = $this->spawn($code);
        $this->expectLine($id, 'DONE', 'writer');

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
     * Read one handshake line, failing loud (with captured stderr) instead
     * of hanging the suite when the child never gets there.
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
     * @return 0|positive-int|null exit code; null when the deadline expired
     */
    private function waitForChild(int $id, float $seconds): ?int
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
