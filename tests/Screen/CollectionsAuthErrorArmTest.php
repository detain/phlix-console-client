<?php

/**
 * [phlix-console-screens-040] S-screens-29b — per-screen AuthError arms.
 *
 * The S-screens-29 split centralized the AuthError → SessionExpired
 * translation into TranslatesAuthErrors, and S-screens-29's own suite plus
 * AdminAuthErrorArmTest and the screens' pre-existing suites pin the
 * behaviour for every composing screen EXCEPT these non-admin wire arms.
 * The honest census at ba75995: CollectionsScreen's four reject arms (load,
 * typed-delete, create-libraries, create-submit) were not behaviourally
 * convicted by any test; RecommendationsScreen's load and dismiss arms,
 * ParentalControlsScreen's load and delete-confirmation arms, and
 * PlayerScreen's preferences arm (its markers and audio arms were already
 * pinned by PlayerScreenTest) join them. AudiobookDetailScreen's three arms
 * are convicted by its own suite, so nothing is duplicated here. Each arm
 * below is pinned in both directions: a 401 with no usable refresh token
 * surfaces the session-expiry message, and a plain server error keeps its
 * friendly failure copy — expiry must never masquerade as a server fault
 * and vice versa.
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
use Phlix\Console\Msg\CollectionsFailedMsg;
use Phlix\Console\Msg\CreateLibrariesLoadedMsg;
use Phlix\Console\Msg\PlaylistCreateFailedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\CollectionsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;

final class CollectionsAuthErrorArmTest extends TestCase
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

    private function enter(): KeyMsg
    {
        return new KeyMsg(KeyType::Enter, '');
    }

    private function collectionsBody(): array
    {
        return ['collections' => [['id' => 'c1', 'name' => 'Road Trip', 'type' => 'collection']]];
    }

    private function librariesBody(): array
    {
        return ['libraries' => [['id' => 'l1', 'name' => 'Movies', 'type' => 'movie']]];
    }

    /**
     * The settled member list (load already fed), so each arm test drives
     * only its own action.
     */
    private function settledCollections(FakeTransport $transport): CollectionsScreen
    {
        $screen = new CollectionsScreen($this->client($transport), 80, 24);
        $loaded = $this->runCmd($screen->init());
        self::assertInstanceOf(\Phlix\Console\Msg\CollectionsLoadedMsg::class, $loaded);

        [$screen] = $screen->update($loaded);

        return $screen;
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

    // ---- load arm (listCommand reject) -------------------------------------

    public function testLoadAuthErrorBecomesSessionExpired(): void
    {
        $transport = (new FakeTransport())->json(401, []);
        $screen = new CollectionsScreen($this->client($transport), 80, 24);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg, 'the collections list 401 must surface session expiry');
        self::assertSame(Lang::t('auth.session_expired'), $msg->reason);
        self::assertSame(1, $transport->requestCount(), 'one snapshot request — no silent retry loop');
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/collections', $transport->requestAt(0)['url']);
    }

    public function testLoadServerFailureStaysFriendly(): void
    {
        $transport = (new FakeTransport())->json(500, []);
        $screen = new CollectionsScreen($this->client($transport), 80, 24);

        $msg = $this->runCmd($screen->init());

        self::assertNotInstanceOf(SessionExpiredMsg::class, $msg, 'a server fault must not masquerade as expiry');
        self::assertInstanceOf(CollectionsFailedMsg::class, $msg);
    }

    // ---- typed-delete arm (executeDelete reject) ---------------------------

    public function testDeleteAuthErrorBecomesSessionExpired(): void
    {
        $transport = (new FakeTransport())->json(200, $this->collectionsBody())->json(401, []);
        $screen = $this->settledCollections($transport);

        [$screen] = $screen->update($this->key('d'));
        foreach (['d', 'e', 'l', 'e', 't'] as $rune) {
            [$screen, $cmd] = $screen->update($this->key($rune));
            self::assertNull($cmd, 'the delete only dispatches once the word is complete');
        }
        [$screen, $cmd] = $screen->update($this->key('e'));

        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg, 'the typed-delete 401 must surface session expiry');
        self::assertSame(2, $transport->requestCount());
        self::assertSame('DELETE', $transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/collections/c1', $transport->requestAt(1)['url']);
    }

    public function testDeleteServerFailureStaysFriendly(): void
    {
        $transport = (new FakeTransport())->json(200, $this->collectionsBody())->json(500, []);
        $screen = $this->settledCollections($transport);

        [$screen] = $screen->update($this->key('d'));
        foreach (['d', 'e', 'l', 'e', 't', 'e'] as $rune) {
            [$screen, $cmd] = $screen->update($this->key($rune));
        }

        $msg = $this->runCmd($cmd);

        self::assertNotInstanceOf(SessionExpiredMsg::class, $msg, 'a server fault must not masquerade as expiry');
        self::assertInstanceOf(CollectionsFailedMsg::class, $msg);
    }

    // ---- create-libraries arm (armCreate reject) ---------------------------

    public function testCreateLibrariesAuthErrorBecomesSessionExpired(): void
    {
        $transport = (new FakeTransport())->json(200, $this->collectionsBody())->json(401, []);
        $screen = $this->settledCollections($transport);

        [, $cmd] = $screen->update($this->key('n'));

        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg, 'the library-picker 401 must surface session expiry');
        self::assertSame(2, $transport->requestCount());
        self::assertSame('GET', $transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/libraries', $transport->requestAt(1)['url']);
    }

    public function testCreateLibrariesServerFailureStaysFriendly(): void
    {
        $transport = (new FakeTransport())->json(200, $this->collectionsBody())->json(500, []);
        $screen = $this->settledCollections($transport);

        [, $cmd] = $screen->update($this->key('n'));

        $msg = $this->runCmd($cmd);

        self::assertNotInstanceOf(SessionExpiredMsg::class, $msg, 'a server fault must not masquerade as expiry');
        self::assertInstanceOf(PlaylistCreateFailedMsg::class, $msg);
        self::assertSame(PlaylistCreateFailedMsg::STAGE_LIBRARIES, $msg->stage);
    }

    // ---- create-submit arm (executeCreate reject) --------------------------

    public function testCreateSubmitAuthErrorBecomesSessionExpired(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->collectionsBody())
            ->json(200, $this->librariesBody())
            ->json(401, []);
        $screen = $this->settledCollections($transport);

        [$screen, $cmd] = $screen->update($this->key('n'));
        $libraries = $this->runCmd($cmd);
        self::assertInstanceOf(CreateLibrariesLoadedMsg::class, $libraries);

        [$screen] = $screen->update($libraries);
        [$screen] = $screen->update($this->enter());
        foreach (['M', 'i', 'x'] as $rune) {
            [$screen] = $screen->update($this->key($rune));
        }
        [, $cmd] = $screen->update($this->enter());

        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg, 'the create-submit 401 must surface session expiry');
        self::assertSame(3, $transport->requestCount());
        self::assertSame('POST', $transport->requestAt(2)['method']);
    }

    public function testCreateSubmitServerFailureStaysFriendly(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->collectionsBody())
            ->json(200, $this->librariesBody())
            ->json(500, []);
        $screen = $this->settledCollections($transport);

        [$screen, $cmd] = $screen->update($this->key('n'));
        $libraries = $this->runCmd($cmd);
        self::assertInstanceOf(CreateLibrariesLoadedMsg::class, $libraries);

        [$screen] = $screen->update($libraries);
        [$screen] = $screen->update($this->enter());
        foreach (['M', 'i', 'x'] as $rune) {
            [$screen] = $screen->update($this->key($rune));
        }
        [, $cmd] = $screen->update($this->enter());

        $msg = $this->runCmd($cmd);

        self::assertNotInstanceOf(SessionExpiredMsg::class, $msg, 'a server fault must not masquerade as expiry');
        self::assertInstanceOf(PlaylistCreateFailedMsg::class, $msg);
        self::assertSame(PlaylistCreateFailedMsg::STAGE_CREATE, $msg->stage);
    }
}
