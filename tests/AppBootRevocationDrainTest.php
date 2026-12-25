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
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Tests\Support\AwaitPromise;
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
 */
final class AppBootRevocationDrainTest extends TestCase
{
    use AwaitPromise;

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
        @rmdir($this->dir . '/phlix');
        @rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * A transport that answers each revoke after a fake latency, tracking how
     * many rows were simultaneously in flight — the gather's whole point.
     */
    private static function latencyTransport(): Transport
    {
        return new class implements Transport {
            /** @var array<string, array{delay: float, status: int, body: string}> */
            public array $specs = [];

            /** @var list<string> */
            public array $urls = [];

            public int $inFlight = 0;

            public int $peakInFlight = 0;

            public function set(string $url, float $delay, int $status, string $body): void
            {
                $this->specs[$url] = ['delay' => $delay, 'status' => $status, 'body' => $body];
            }

            public function send(string $method, string $url, array $headers, string $body): PromiseInterface
            {
                $this->urls[] = $url;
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
     * @param list<array{server_url:string,access_token:string}> $rows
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

        return $this->await($result->promise);
    }

    public function testBootDrainGathersRowsInParallelBehindTheDisclosedCap(): void
    {
        $cap = (new \ReflectionClass(App::class))->getConstant('REVOCATION_CONCURRENCY');
        self::assertSame(4, $cap, 'the gather cap is disclosed in App; raise it deliberately.');

        $transport = self::latencyTransport();
        $rows = [];
        for ($i = 1; $i <= 6; $i++) {
            $url = "https://h{$i}.example";
            $rows[] = ['server_url' => $url, 'access_token' => "tok-{$i}"];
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
        $rows = [
            ['server_url' => 'https://ok.example', 'access_token' => 'tok-ok'],
            ['server_url' => 'https://dead.example', 'access_token' => 'tok-dead'],
            ['server_url' => 'https://slow-fail.example', 'access_token' => 'tok-slow-fail'],
            ['server_url' => 'https://refused.example', 'access_token' => 'tok-refused'],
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
            [['server_url' => 'https://slow-fail.example', 'access_token' => 'tok-slow-fail']],
            Config::load()->pendingRevocations,
            'only the row that failed for a retryable reason stays queued for the next boot',
        );
    }
}
