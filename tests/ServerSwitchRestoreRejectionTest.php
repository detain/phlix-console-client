<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\App;
use Phlix\Console\Config\AtomicJsonPublisher;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\BootResolvedMsg;
use Phlix\Console\Msg\SwitchServerMsg;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Image\Mosaic;

/**
 * onServerSwitch's restore promise carries the same rejection belt restoreCmd
 * does, so an unexpected throw out of auth->restore() resolves to
 * BootResolvedMsg(null) ("show login") instead of escaping as the unhandled
 * ExceptionMsg dispatch Cmd::promise performs on a rejecting promise
 * [finding console-shell-006].
 */
final class ServerSwitchRestoreRejectionTest extends TestCase
{
    private string $dir;
    private string|false $prevXdg;

    protected function setUp(): void
    {
        parent::setUp();
        // The switch persists the active server id and restore() reads the
        // keyed token file, so keep both out of the real home.
        $this->dir = sys_get_temp_dir() . '/phlix-switch-reject-' . bin2hex(random_bytes(6));
        $this->prevXdg = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=' . $this->dir);
        @mkdir(Config::dir(), 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->prevXdg === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME=' . $this->prevXdg);
        foreach (glob($this->dir . '/phlix/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir . '/phlix');
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function testServerSwitchRestoreRejectionResolvesToShowLoginNotAnUnhandledError(): void
    {
        // Seed a keyed bundle for s2 (access token, NO refresh token) so
        // restore() finds one, calls me(), and the 401 AuthError reaches the
        // rejection handler with fromLegacy = false — which then calls
        // removeForServer('s2').
        file_put_contents(
            TokenStore::default()->path(),
            (string) json_encode(['by_server' => ['s2' => [
                'access_token' => 'tok-s2',
                'refresh_token' => '',
                'token_type' => 'Bearer',
                'expires_at' => null,
            ]]]),
        );

        // The removal write is sabotaged through the publisher's payload seam,
        // so removeForServer() throws inside restore()'s rejection handler —
        // violating the "contractually non-rejecting" law and forcing restore()
        // to actually reject, which is what the belt exists to guard.
        $throwingPublisher = new AtomicJsonPublisher(
            static fn ($handle, string $payload): int => 0,
        );
        $tokens = new TokenStore(TokenStore::default()->path(), $throwingPublisher);

        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);
        $api = new ApiClient('https://one.example', $transport);
        $config = new Config(
            servers: [
                new ServerEntry(id: 's1', label: 'One', url: 'https://one.example'),
                new ServerEntry(id: 's2', label: 'Two', url: 'https://two.example'),
            ],
            activeServerId: 's1',
        );
        $app = App::boot(
            $config,
            new AuthStore($api, $tokens),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
        );

        [, $cmd] = $app->update(new SwitchServerMsg('s2'));
        self::assertNotNull($cmd, 'the switch rides a restore Cmd');

        $async = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $async, 'the restore Cmd is an async promise');

        [$settled, $value, $error] = $this->awaitOutcome($async->promise);
        self::assertTrue($settled, 'the switch promise settles within the timeout');

        // The belt converts restore()'s rejection into a login resolution: the
        // promise must RESOLVE (no rejection escapes) to a null-user
        // BootResolvedMsg, never an ExceptionMsg dispatch.
        self::assertNull($error, 'the rejection is absorbed by the belt, never an unhandled ExceptionMsg dispatch');
        self::assertInstanceOf(BootResolvedMsg::class, $value);
        self::assertNull($value->user, 'an unexpected restore() throw shows login, not a crash');
    }

    /**
     * Drive a promise to settlement without a live event loop, capturing both
     * arms. Returns [settled, value, error].
     *
     * @return array{0: bool, 1: mixed, 2: ?\Throwable}
     */
    private function awaitOutcome(PromiseInterface $promise, float $timeout = 2.0): array
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            static function ($v) use (&$state): void {
                $state['value'] = $v;
                $state['done'] = true;
                Loop::stop();
            },
            static function ($e) use (&$state): void {
                $state['error'] = $e;
                $state['done'] = true;
                Loop::stop();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        return [$state['done'], $state['value'], $state['error']];
    }
}
