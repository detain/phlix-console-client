<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Msg\RecommendationsFailedMsg;
use Phlix\Console\Screen\RecommendationsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * Pins the RetriesFailedLoad tuple contract [S-screens-054]: the 'r' arm
 * returns the re-initialized screen AND the init() fetch command that refills
 * it. init(): \Closure is the fetch itself, not a screen factory — the clone
 * in element 0 is the reset object the host adopts, and nothing is discarded.
 */
final class RetriesFailedLoadContractTest extends TestCase
{
    public function testRetryReturnsTheResetScreenAndDispatchesTheInitRefetch(): void
    {
        $transport = new FakeTransport();
        $transport->json(200, ['recommendations' => []]);
        $api = new ApiClient('https://srv', $transport);
        $screen = new RecommendationsScreen($api, 80, 24);

        // Drive the screen into the failed-load state the hint advertises.
        [$failed] = $screen->update(new RecommendationsFailedMsg('server exploded'));
        self::assertSame('server exploded', $failed->error());
        self::assertFalse($failed->isLoading());

        // Press 'r' on the error screen.
        [$next, $cmd] = $failed->update(new KeyMsg(KeyType::Char, 'r'));

        // Element 0 is the re-initialized screen and IS the state the host
        // keeps: a fresh clone, error cleared, wait re-armed, loading body
        // rendered again in place of the error panel.
        self::assertNotSame($failed, $next);
        self::assertNull($next->error(), 'retry must clear the failed-load sentence');
        self::assertTrue($next->isLoading(), 'retry must flip the screen back to loading');
        self::assertStringContainsString('Loading', $next->view());

        // Element 1 is the live init() fetch command: invoking it re-runs the
        // very request init() makes, so the reset screen gets refilled.
        self::assertNotNull($cmd, 'retry must return the init() fetch command');
        $dispatched = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $dispatched);
        self::assertSame(1, $transport->requestCount(), 'the retry must re-run the init() fetch');
        self::assertSame('GET', $transport->lastRequest()['method']);
        self::assertStringStartsWith('https://srv/api/v1/me/recommendations', $transport->lastRequest()['url']);
    }

    public function testRetryIsInertWhileTheLoadIsHealthy(): void
    {
        $transport = new FakeTransport();
        $api = new ApiClient('https://srv', $transport);
        $screen = new RecommendationsScreen($api, 80, 24);

        // No error on screen: 'r' must mint neither a reset clone nor a refetch.
        [$same, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertSame($screen, $same, 'a healthy screen keeps its instance on r');
        self::assertNull($cmd);
        self::assertSame(0, $transport->requestCount());
    }
}
