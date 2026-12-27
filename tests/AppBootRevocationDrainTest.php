<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Transport;
use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Tests\Support\PromiseHarness;
use Phlix\Console\I18n\Lang;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use React\EventLoop\Loop;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;

/**
 * The boot revocation drain [S-shell-033]: the queue dials must fan out
 * through a bounded parallel gather, not a one-row-after-another ->then
 * chain. A slow or unreachable server used to hold every later revoke behind
 * it for the whole connect timeout; with the gather, total drain time tracks
 * the SLOWEST row inside a window, not the sum of all rows. These tests dial
 * each row through a transport that resolves on a loop timer, so the timing
 * shape is observable without a network.
 *
 * The per-row accounting law [phlix-console-shell-038] is re-pinned here under
 * the new gather: a 2xx or a bearer the server already rejects (401/403)
 * settles the row; every other failure stays queued and is surfaced by count.
 *
 * The custody law [review console-shell-011] is pinned here too: a queue row
 * names its bearer by vault fingerprint and the drain resolves the live secret
 * from the vault before it dials — so config.json never holds a bearer, a row
 * whose vault entry is gone is dropped with its own disclosure, and a raw
 * pre-fingerprint fossil is honoured exactly once and rewritten.
 */
final class AppBootRevocationDrainTest extends TestCase
{
    use PromiseHarness;

    private string $dir;
    private string|false $prevXdg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-drain-' . bin2hex(random_bytes(6));
        // Redirect config + token persistence into a temp dir (AppTest law).
        $this->prevXdg = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=' . $this->dir);
    }

    protected function tearDown(): void
    {
        $this->prevXdg === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME=' . $this->prevXdg);
        foreach (glob($this->dir . '/phlix/*') ?: [] as $f) {
            @unlink($f);
        }
        @unlink($this->dir . '/phlix/.config.json.lock');
        @unlink($this->dir . '/phlix/.token.json.lock');
        @rmdir($this->dir . '/phlix');
        @rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * A transport that answers each revoke after a fake latency, tracking how
     * many rows were simultaneously in flight — the gather's whole point — and
     * the Authorization header each dial carried [review console-shell-011]:
     * the queue row holds only a fingerprint, so the header is where a test
     * proves the vault's secret is what reached the wire.
     */
    private static function latencyTransport(): Transport
    {
        return new class implements Transport {
            /** @var array<string, array{delay: float, status: int, body: string}> */
            public array $specs = [];

            /** @var list<string> */
            public array $urls = [];

            /** @var array<string, list<string>> url => Authorization headers */
            public array $authHeaders = [];

            public int $inFlight = 0;

            public int $peakInFlight = 0;

            public function set(string $url, float $delay, int $status, string $body): void
            {
                $this->specs[$url] = ['delay' => $delay, 'status' => $status, 'body' => $body];
            }

            public function send(string $method, string $url, array $headers, string $body): PromiseInterface
            {
                $this->urls[] = $url;
                foreach ($headers as $name => $value) {
                    if (strcasecmp((string) $name, 'Authorization') === 0) {
                        $this->authHeaders[$url][] = (string) $value;
                    }
                }

                $spec = $this->specs[$url] ?? ['delay' => 0.0, 'status' => 200, 'body' => '{}'];
                $this->inFlight++;
                $this->peakInFlight = max($this->peakInFlight, $this->inFlight);

                $deferred = new Deferred();
                Loop::addTimer($spec['delay'], function () use ($deferred, $spec): void {
                    $this->inFlight--;
                    $deferred->resolve(
                        new Response($spec['status'], ['Content-Type' => 'application/json'], $spec['body']),
                    );
                });

                return $deferred->promise();
            }
        };
    }

    /**
     * One queue row, with its bearer parked in the vault [review
     * console-shell-011]: the row a config file may carry is a fingerprint,
     * and the drain dials only what the vault can resolve — so a test that
     * wants a row DIALLED parks its secret here.
     *
     * The added_at stamp is [review console-shell-010]'s: the drain ages rows
     * from it, so a test that wants a row DIALLED stamps it now and a test
     * that wants one EXPIRED stamps it past the window.
     *
     * @return array{server_url:string,token_ref:string,added_at:int}
     */
    private function row(string $url, string $token, ?int $addedAt = null): array
    {
        self::vault()->parkRevocation($token);

        return self::refRow($url, $token, $addedAt);
    }

    /**
     * The same row WITHOUT parking the secret — the shape a queue holds when
     * the vault entry behind it is gone [review console-shell-011].
     *
     * @return array{server_url:string,token_ref:string,added_at:int}
     */
    private static function refRow(string $url, string $token, ?int $addedAt = null): array
    {
        return [
            'server_url' => $url,
            'token_ref' => TokenStore::fingerprint($token),
            'added_at' => $addedAt ?? time(),
        ];
    }

    /** The vault the drain resolves through (XDG is redirected in setUp). */
    private static function vault(): TokenStore
    {
        return TokenStore::default();
    }

    /** Raw bytes of the config file the drain settles against. */
    private function configBytes(): string
    {
        return (string) file_get_contents(Config::path());
    }

    /**
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $rows
     */
    private function configWithQueue(array $rows): Config
    {
        $config = new Config(
            servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://home.example')],
            activeServerId: 's1',
            pendingRevocations: $rows,
        );
        // The drain settles against the on-disk queue, so the disk must carry
        // the same roster the in-memory config dials.
        $config->save();

        return $config;
    }

    private function runDrain(ApiClient $api, Config $config): mixed
    {
        $cmd = (new \ReflectionMethod(App::class, 'pendingRevocationsCmd'))->invoke(null, $api, $config);
        self::assertInstanceOf(\Closure::class, $cmd);

        $result = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $result);

        return $this->hAwait($result->promise);
    }

    public function testBootDrainGathersRowsInParallelBehindTheDisclosedCap(): void
    {
        $cap = (new \ReflectionClass(App::class))->getConstant('REVOCATION_CONCURRENCY');
        self::assertSame(4, $cap, 'the gather cap is disclosed in App; raise it deliberately.');

        $transport = self::latencyTransport();
        $rows = [];
        for ($i = 1; $i <= 6; $i++) {
            $url = "https://h{$i}.example";
            $rows[] = $this->row($url, "tok-{$i}");
            // Every row takes the same fake 0.10 s: six sequential dials floor
            // at 0.60 s; the bounded gather finishes in two waves ≈ 0.20 s.
            $transport->set($url . '/auth/logout', 0.10, 200, '{}');
        }
        $config = $this->configWithQueue($rows);
        $api = new ApiClient('https://home.example', $transport);

        $started = microtime(true);
        $msg = $this->runDrain($api, $config);
        $elapsed = microtime(true) - $started;

        self::assertNull($msg, 'every row confirmed, so the drain stays silent');
        self::assertCount(6, $transport->urls, 'every queued row got its dial');
        self::assertGreaterThan(1, $transport->peakInFlight, 'the gather dials more than one row at a time');
        self::assertLessThanOrEqual($cap, $transport->peakInFlight, 'the fan-out stays behind the disclosed cap');
        self::assertLessThan(
            0.45,
            $elapsed,
            'total tracks the slowest window, not the sum of row latencies (sequential floor is 0.60 s)',
        );
        self::assertSame([], Config::load()->pendingRevocations, 'settled rows leave the on-disk queue');
    }

    public function testBootDrainKeepsPerRowAccountingUnderTheGather(): void
    {
        $transport = self::latencyTransport();
        // Staggered latencies in reverse dial order: the SLOWEST row answers
        // first, so completion-order bookkeeping must not mis-settle rows.
        $survivor = $this->row('https://slow-fail.example', 'tok-slow-fail');
        $rows = [
            $this->row('https://ok.example', 'tok-ok'),
            $this->row('https://dead.example', 'tok-dead'),
            $survivor,
            $this->row('https://refused.example', 'tok-refused'),
        ];
        $transport->set('https://ok.example/auth/logout', 0.05, 200, '{}');
        $transport->set('https://dead.example/auth/logout', 0.15, 401, '{"error":"Unauthorized"}');
        $transport->set('https://slow-fail.example/auth/logout', 0.20, 500, '{"error":"boom"}');
        $transport->set('https://refused.example/auth/logout', 0.10, 403, '{"error":"Forbidden"}');
        $config = $this->configWithQueue($rows);
        $api = new ApiClient('https://home.example', $transport);

        $msg = $this->runDrain($api, $config);

        // 200 ack, 401 and 403 (bearer already dead) settle; the 500 stays.
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(Lang::t('boot.revocation_pending_one'), $msg->message);
        self::assertSame(
            [$survivor],
            Config::load()->pendingRevocations,
            'only the row that failed for a retryable reason stays queued for the next boot, stamp intact',
        );
    }

    /**
     * [review console-shell-010] A row past the disclosed window is never
     * dialled and never stays: it leaves the on-disk queue with its own
     * localized warning. The fresh row that fails for a retryable reason
     * stays queued, and the two disclosures stack in one toast (same-frame
     * law, console__shell #047) — pending first, then the age-out line.
     */
    public function testBootDrainDropsRowsPastTheDisclosedWindowWithAWarning(): void
    {
        $windowSeconds = Config::REVOCATION_MAX_AGE_DAYS * 86400;
        $stale = $this->row(
            'https://gone.example',
            'tok-gone',
            time() - $windowSeconds - 600,
        );
        $survivor = $this->row('https://flaky.example', 'tok-flaky');

        $transport = self::latencyTransport();
        $transport->set('https://flaky.example/auth/logout', 0.0, 500, '{"error":"boom"}');
        // gone.example deliberately has NO transport spec: a dial would be
        // counted in $transport->urls and caught by the assertion below.
        $config = $this->configWithQueue([$stale, $survivor]);
        $api = new ApiClient('https://home.example', $transport);

        $msg = $this->runDrain($api, $config);

        self::assertNotContains(
            'https://gone.example/auth/logout',
            $transport->urls,
            'an aged-out row is dropped, not dialled',
        );
        self::assertSame([$survivor], Config::load()->pendingRevocations, 'the stale row left the queue for good');
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(
            Lang::t('boot.revocation_pending_one') . "\n"
            . Lang::t('boot.revocation_expired_one', ['days' => Config::REVOCATION_MAX_AGE_DAYS]),
            $msg->message,
            'the age-out warning stacks onto the pending-count warning',
        );
    }

    /**
     * [review console-shell-010] An all-stale queue drains to empty with
     * ONLY the age-out disclosure — no pending-count toast for rows that
     * were dropped by law rather than left to retry.
     */
    public function testBootDrainAgeOutAloneWarnsWithoutAPendingCount(): void
    {
        $windowSeconds = Config::REVOCATION_MAX_AGE_DAYS * 86400;
        $rows = [
            $this->row('https://gone1.example', 'tok-g1', time() - $windowSeconds - 1),
            $this->row('https://gone2.example', 'tok-g2', time() - 2 * $windowSeconds),
        ];

        $transport = self::latencyTransport();
        $config = $this->configWithQueue($rows);
        $api = new ApiClient('https://home.example', $transport);

        $msg = $this->runDrain($api, $config);

        self::assertSame([], $transport->urls, 'no stale row earns a dial');
        self::assertSame([], Config::load()->pendingRevocations, 'the aged-out queue is empty on disk');
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(
            Lang::t('boot.revocation_expired_many', [
                'count' => 2,
                'days' => Config::REVOCATION_MAX_AGE_DAYS,
            ]),
            $msg->message,
        );
    }

    // ---- bearer custody in the queue [review console-shell-011] ----

    /**
     * The queue row is a fingerprint, so the only place the bearer may appear
     * is the wire: the drain resolves it out of the vault and dials with it.
     */
    public function testBootDrainDialsTheVaultSecretBehindTheRow(): void
    {
        $transport = self::latencyTransport();
        $rows = [$this->row('https://vaulted.example', 'the-vaulted-bearer')];
        $transport->set('https://vaulted.example/auth/logout', 0.0, 200, '{}');
        $config = $this->configWithQueue($rows);
        $api = new ApiClient('https://home.example', $transport);

        $this->runDrain($api, $config);

        self::assertSame(
            ['Bearer the-vaulted-bearer'],
            $transport->authHeaders['https://vaulted.example/auth/logout'] ?? [],
            'the secret the vault named is what reached the Authorization header',
        );
        self::assertStringNotContainsString(
            'the-vaulted-bearer',
            $this->configBytes(),
            'the bearer never travelled through config.json',
        );
    }

    /**
     * The acceptance grep: a queue write leaves NO bearer substring in
     * config.json — only the fingerprint reference — while the vault holds the
     * secret the next boot dials with.
     */
    public function testAQueueWritePutsNoBearerInConfigJson(): void
    {
        $bearer = 'eyJhbGciOi.signed-session-token';
        $row = $this->invokeRevocationRow('https://queued.example', $bearer);

        $this->invokePersistQueuedRevocation($row, $bearer);

        $raw = $this->configBytes();
        self::assertStringNotContainsString($bearer, $raw, 'the live bearer is not in the config file');
        self::assertStringNotContainsString('access_token', $raw, 'the row shape names no bearer field');
        self::assertStringContainsString($row['token_ref'], $raw, 'the row carries its vault fingerprint');
        self::assertSame(
            [['server_url' => 'https://queued.example', 'token_ref' => $row['token_ref'], 'added_at' => $row['added_at']]],
            Config::load()->pendingRevocations,
            'the queued row is the reference row',
        );
        self::assertSame(
            $bearer,
            self::vault()->revocationSecret($row['token_ref']),
            'the secret rides the vault, which the drain resolves',
        );
    }

    /**
     * [review console-shell-011] The vault entry is gone (a row queued by an
     * older build, or an entry retired out from under it): the revoke cannot be
     * dialled at all, so the row leaves the queue with its own disclosure
     * instead of stranding a bearer nothing can name.
     */
    public function testBootDrainDropsARowWhoseVaultSecretIsGoneWithAWarning(): void
    {
        $transport = self::latencyTransport();
        $orphan = self::refRow('https://orphan.example', 'never-parked-bearer');
        $survivor = $this->row('https://flaky.example', 'tok-flaky');
        $transport->set('https://flaky.example/auth/logout', 0.0, 500, '{"error":"boom"}');
        $config = $this->configWithQueue([$orphan, $survivor]);
        $api = new ApiClient('https://home.example', $transport);

        $msg = $this->runDrain($api, $config);

        self::assertNotContains(
            'https://orphan.example/auth/logout',
            $transport->urls,
            'a row with no secret behind it is dropped, not dialled',
        );
        self::assertSame([$survivor], Config::load()->pendingRevocations, 'the un-diallable row left the queue');
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(
            Lang::t('boot.revocation_pending_one') . "\n" . Lang::t('boot.revocation_lost_one'),
            $msg->message,
            'the lost-secret warning stacks onto the pending-count warning',
        );
    }

    /**
     * [review console-shell-011] A pre-existing RAW row is honoured once: this
     * boot dials with the bearer the file still names, the file is rewritten
     * into the reference shape, and — because this row's revoke failed
     * retryably — the secret is parked in the vault so the NEXT boot can still
     * dial it. Nothing about the fossil survives the boot except the row.
     */
    public function testBootDrainHonoursARawFossilRowOnceAndRewritesIt(): void
    {
        @mkdir(Config::dir(), 0o700, true);
        $bearer = 'eyJhbGciOi.fossil-bearer';
        $stampedAt = time() - 60;
        file_put_contents(Config::path(), (string) json_encode([
            'servers' => [],
            'pending_revocations' => [[
                'server_url' => 'https://fossil.example',
                'access_token' => $bearer,
                'added_at' => $stampedAt,
            ]],
        ]));

        $transport = self::latencyTransport();
        $transport->set('https://fossil.example/auth/logout', 0.0, 500, '{"error":"boom"}');

        // The boot reads the fossil: load() honours the bearer once (in-memory
        // only) and rewrites the row on disk into the fingerprint shape.
        $config = Config::load();
        $ref = TokenStore::fingerprint($bearer);
        self::assertSame(
            [['server_url' => 'https://fossil.example', 'token_ref' => $ref, 'added_at' => $stampedAt]],
            $config->pendingRevocations,
            'the fossil row loads rewritten into the reference shape',
        );
        self::assertStringNotContainsString($bearer, $this->configBytes(), 'the rewrite took the bearer off the file');

        $api = new ApiClient('https://home.example', $transport);
        $msg = $this->runDrain($api, $config);

        self::assertSame(
            ['Bearer ' . $bearer],
            $transport->authHeaders['https://fossil.example/auth/logout'] ?? [],
            'the honoured fossil bearer is what this boot dialled with',
        );
        self::assertInstanceOf(ShowToastMsg::class, $msg, 'the retryable revoke stays on the record');
        self::assertSame(
            $bearer,
            self::vault()->revocationSecret($ref),
            'the honoured bearer was parked, so the next boot can still dial the retry',
        );
        self::assertSame(
            [['server_url' => 'https://fossil.example', 'token_ref' => $ref, 'added_at' => $stampedAt]],
            Config::load()->pendingRevocations,
            'the row is still queued, in the reference shape, with its age intact',
        );
    }

    /**
     * A settled row also retires its parked secret, so the vault never hoards
     * a bearer nothing will dial again [review console-shell-011].
     */
    public function testASettledRowRetiresItsParkedVaultSecret(): void
    {
        $transport = self::latencyTransport();
        $rows = [$this->row('https://done.example', 'bearer-to-retire')];
        $transport->set('https://done.example/auth/logout', 0.0, 200, '{}');
        $config = $this->configWithQueue($rows);
        $api = new ApiClient('https://home.example', $transport);

        $this->runDrain($api, $config);

        self::assertSame([], Config::load()->pendingRevocations, 'the confirmed row left the queue');
        self::assertNull(
            self::vault()->revocationSecret($rows[0]['token_ref']),
            'the vault dropped the secret along with the row',
        );
    }

    /**
     * @param array{server_url:string,token_ref:string,added_at:int} $row
     */
    private function invokePersistQueuedRevocation(array $row, string $bearer): void
    {
        (new \ReflectionMethod(App::class, 'persistQueuedRevocation'))
            ->invoke(null, $row, $bearer);
    }

    /**
     * @return array{server_url:string,token_ref:string,added_at:int}
     */
    private function invokeRevocationRow(string $url, string $bearer): array
    {
        /** @var array{server_url:string,token_ref:string,added_at:int} $row */
        $row = (new \ReflectionMethod(App::class, 'revocationRow'))->invoke(null, $url, $bearer);

        return $row;
    }
}
