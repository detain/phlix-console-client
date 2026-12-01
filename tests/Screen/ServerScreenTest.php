<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Msg\SubmitServerMsg;
use Phlix\Console\Screen\CapturesSlash;
use Phlix\Console\Screen\ServerScreen;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg\KeyMsg;
use Phlix\Console\Msg\RequestQuitMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;

final class ServerScreenTest extends TestCase
{
    private function type(Model $model, string $text): Model
    {
        foreach (mb_str_split($text) as $ch) {
            [$model] = $model->update(new KeyMsg(KeyType::Char, $ch));
        }

        return $model;
    }

    public function testSubmitEmitsServerMsgWithNormalisedUrl(): void
    {
        $screen = $this->type(ServerScreen::create(), 'host.tld:8096');

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(SubmitServerMsg::class, $msg);
        self::assertSame('https://host.tld:8096', $msg->url);
    }

    public function testCapturesSlashSoTheAppNeverHijacksColonOrSlash(): void
    {
        // The marker keeps the App from stealing `:`/`/` while the user types a
        // URL like `http://host:8096` — belt-and-suspenders to the auth gate.
        self::assertInstanceOf(CapturesSlash::class, ServerScreen::create());
    }

    public function testTypingAUrlWithColonAndSlashesReachesTheInput(): void
    {
        $screen = $this->type(ServerScreen::create(), 'http://host:8096');

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(SubmitServerMsg::class, $msg);
        self::assertSame('http://host:8096', $msg->url, 'every `:` and `/` typed into the form');
    }

    public function testEmptySubmitStaysWithAnError(): void
    {
        $screen = ServerScreen::create();

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(ServerScreen::class, $next);
        self::assertNotNull($next->error);
        if ($cmd !== null) {
            self::assertNotInstanceOf(SubmitServerMsg::class, $cmd());
        }
        // The empty submit speaks the catalog's server.invalid_url sentence —
        // the same refusal the shape gate gives, one sentence from one key
        // [review console__screens-033 / S-screens-22; the imperative-voice
        // law of console__writer #10 / CU-035 now lives in the catalog value].
        self::assertSame('Enter a valid server URL (e.g. https://phlix.example.com).', $next->error);
        self::assertStringContainsString('Enter a valid server URL (e.g. https://phlix.example.com).', $next->view());
    }

    // [review console__qa m-2, M-CONSOLE-50] A structurally impossible URL was
    // persisted and the wizard advanced past it; the shape gate refuses before
    // SubmitServerMsg ever fires.

    public function testBogusHugeUrlIsRefusedWithoutSubmitting(): void
    {
        $screen = $this->type(ServerScreen::create(), 'http://' . str_repeat('a', 5000));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(ServerScreen::class, $next);
        self::assertNotNull($next->error, 'the impossible URL must surface an inline error');
        self::assertStringContainsString('valid server URL', $next->error);
        if ($cmd !== null) {
            self::assertNotInstanceOf(SubmitServerMsg::class, $cmd(), 'a refused URL must never be submitted');
        }
    }

    public function testEmojiAndSpaceUrlsAreRefusedWithoutSubmitting(): void
    {
        foreach (['https://🙂.example.com', 'https://good host.com'] as $bogus) {
            $screen = $this->type(ServerScreen::create(), $bogus);

            [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

            self::assertInstanceOf(ServerScreen::class, $next);
            self::assertNotNull($next->error, "'$bogus' must be refused by the shape gate");
            if ($cmd !== null) {
                self::assertNotInstanceOf(SubmitServerMsg::class, $cmd(), "'$bogus' must never be submitted");
            }
        }
    }

    public function testRealisticServerUrlsStillPassTheShapeGate(): void
    {
        $cases = [
            'host.tld' => 'https://host.tld',
            'http://host:8096' => 'http://host:8096',
            'https://phlix.example.com/phlix' => 'https://phlix.example.com/phlix',
            'localhost:8096' => 'https://localhost:8096',
        ];

        foreach ($cases as $typed => $expected) {
            $screen = $this->type(ServerScreen::create(), (string) $typed);

            [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

            self::assertInstanceOf(\Closure::class, $cmd, "'$typed' must still submit");
            $msg = $cmd();
            self::assertInstanceOf(SubmitServerMsg::class, $msg);
            self::assertSame($expected, $msg->url);
        }
    }

    public function testEscQuits(): void
    {
        [, $cmd] = ServerScreen::create()->update(new KeyMsg(KeyType::Escape));

        // CU-001 [review console__qa m3]: abort/quit routes through the App's
        // RequestQuitMsg chokepoint, never the bare teardown-skipping QuitMsg.
        self::assertInstanceOf(\Closure::class, $cmd);
        self::assertInstanceOf(RequestQuitMsg::class, $cmd());
    }

    public function testResizeUpdatesDimensions(): void
    {
        [$next] = ServerScreen::create()->update(new WindowSizeMsg(120, 40));

        self::assertInstanceOf(ServerScreen::class, $next);
        self::assertSame(120, $next->cols);
        self::assertSame(40, $next->rows);
    }

    public function testViewRendersSetupTitle(): void
    {
        self::assertStringContainsString('Setup', ServerScreen::create()->view());
    }

    public function testHostlessUrlIsRefusedLikeTheServersScreenGate(): void
    {
        foreach (['https://', 'http:///x'] as $bogus) {
            $screen = $this->type(ServerScreen::create(), $bogus);

            [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

            self::assertInstanceOf(ServerScreen::class, $next);
            self::assertNotNull($next->error, "'$bogus' must be refused");
            if ($cmd !== null) {
                self::assertNotInstanceOf(SubmitServerMsg::class, $cmd(), "'$bogus' must never be submitted");
            }
        }
    }
}
