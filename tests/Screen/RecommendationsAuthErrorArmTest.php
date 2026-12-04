<?php

/**
 * [phlix-console-screens-040] S-screens-29b — per-screen AuthError arms.
 *
 * The S-screens-29 split centralized the AuthError → SessionExpired
 * translation into TranslatesAuthErrors; this suite pins the two
 * RecommendationsScreen reject arms (load, dismiss) that no test behaved
 * before — the honest census at ba75995 found zero session-expiry
 * convictions across this screen. Every arm is pinned in both directions:
 * a 401 with no usable refresh token surfaces the shared expiry copy, and a
 * plain server fault keeps its friendly failure message so expiry never
 * masquerades as a server error.
 *
 * Copyright (c) 2026 Joe Huss <detain@interserver.net>
 *
 * @author    Joe Huss <detain@interserver.net>
 * @copyright 2026 Joe Huss
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\RecommendationDismissFailedMsg;
use Phlix\Console\Msg\RecommendationsFailedMsg;
use Phlix\Console\Msg\RecommendationsLoadedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\RecommendationsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;

final class RecommendationsAuthErrorArmTest extends TestCase
{
    // ---- harness ---------------------------------------------------------

    private function client(FakeTransport $transport): ApiClient
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return $api;
    }

    private function key(string $rune): KeyMsg
    {
        return new KeyMsg(KeyType::Char, $rune);
    }

    private function recommendationsBody(): array
    {
        return ['recommendations' => [['id' => 'm1', 'title' => 'Dune']]];
    }

    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null];
        $promise->then(
            static function (mixed $value) use (&$state): void {
                $state['done'] = true;
                $state['value'] = $value;
                Loop::stop();
            },
            static function (\Throwable $error) use (&$state): void {
                $state['done'] = true;
                $state['value'] = $error;
                Loop::stop();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        return $state['value'];
    }

    private function runCmd(?\Closure $cmd): ?Msg
    {
        if ($cmd === null) {
            return null;
        }

        $result = $cmd();

        if ($result instanceof BatchMsg) {
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    return $msg;
                }
            }

            return null;
        }

        if ($result instanceof AsyncCmd) {
            $value = $this->await($result->promise);

            return $value instanceof Msg ? $value : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    // ---- load arm ----------------------------------------------------------

    public function testLoadAuthErrorBecomesSessionExpired(): void
    {
        $transport = (new FakeTransport())->json(401, []);
        $screen = new RecommendationsScreen($this->client($transport), 80, 24);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg, 'the recommendations 401 must surface session expiry');
        self::assertSame(Lang::t('auth.session_expired'), $msg->reason);
        self::assertSame(1, $transport->requestCount(), 'one snapshot request — no silent retry loop');
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/me/recommendations', $transport->requestAt(0)['url']);
    }

    public function testLoadServerFailureStaysFriendly(): void
    {
        $transport = (new FakeTransport())->json(500, []);
        $screen = new RecommendationsScreen($this->client($transport), 80, 24);

        $msg = $this->runCmd($screen->init());

        self::assertNotInstanceOf(SessionExpiredMsg::class, $msg, 'a server fault must not masquerade as expiry');
        self::assertInstanceOf(RecommendationsFailedMsg::class, $msg);
        self::assertSame(Lang::t('recommendations.load_failed'), $msg->reason);
    }

    // ---- dismiss arm -------------------------------------------------------

    public function testDismissAuthErrorBecomesSessionExpired(): void
    {
        $transport = (new FakeTransport())->json(200, $this->recommendationsBody())->json(401, []);
        $screen = new RecommendationsScreen($this->client($transport), 80, 24);

        $loaded = $this->runCmd($screen->init());
        self::assertInstanceOf(RecommendationsLoadedMsg::class, $loaded);
        [$screen] = $screen->update($loaded);
        [, $cmd] = $screen->update($this->key('x'));

        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(RecommendationDismissFailedMsg::class, $msg, 'the dismiss 401 carries the expiry copy');
        self::assertSame(Lang::t('auth.session_expired'), $msg->reason);
        self::assertSame(2, $transport->requestCount());
        self::assertSame('DELETE', $transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/me/recommendations/m1', $transport->requestAt(1)['url']);
    }

    public function testDismissServerFailureStaysFriendly(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->recommendationsBody())
            ->json(500, ['error' => 'boom']);
        $screen = new RecommendationsScreen($this->client($transport), 80, 24);

        $loaded = $this->runCmd($screen->init());
        self::assertInstanceOf(RecommendationsLoadedMsg::class, $loaded);
        [$screen] = $screen->update($loaded);
        [, $cmd] = $screen->update($this->key('x'));

        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(RecommendationDismissFailedMsg::class, $msg);
        self::assertNotInstanceOf(SessionExpiredMsg::class, $msg, 'a server fault must not masquerade as expiry');
        self::assertSame(Lang::t('recommendations.dismiss_failed'), $msg->reason);
    }
}
