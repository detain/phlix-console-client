<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Msg\AddServerMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenServersMsg;
use Phlix\Console\Msg\RemoveServerMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\CapturesSlash;
use Phlix\Console\Screen\ServersScreen;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * The `a` key must reach a real add-server path, not a dead end. Historical
 * defect (review M-CONSOLE-40): the handler toasted "Use the palette
 * 'Add server' action" while no such palette action existed, and the class
 * docblock promised a form that was never wired. The inline form below is the
 * now-documented truth: `a` opens it, submit emits AddServerMsg + a list
 * refresh, Esc cancels back to the list.
 */
final class ServersScreenAddServerTest extends TestCase
{
    /**
     * @param array<\Phlix\Console\Config\ServerEntry> $servers
     */
    private function screen(array $servers = []): ServersScreen
    {
        return ServersScreen::create($servers, null);
    }

    private function type(Model $model, string $text): Model
    {
        foreach (mb_str_split($text) as $ch) {
            [$model] = $model->update(new KeyMsg(KeyType::Char, $ch));
        }

        return $model;
    }

    private function key(Model $model, KeyType $type): Model
    {
        [$model] = $model->update(new KeyMsg($type));

        return $model;
    }

    public function testAddKeyOpensTheInlineForm(): void
    {
        $screen = $this->screen();

        [$next] = $screen->update(new KeyMsg(KeyType::Char, 'a'));

        self::assertInstanceOf(ServersScreen::class, $next);
        self::assertStringContainsString('Add a server', $next->view(), 'pressing a must open the add-server form');
        self::assertStringContainsString('Server URL', $next->view());
    }

    public function testAddKeyDoesNotDeadEndIntoAPaletteToast(): void
    {
        $screen = $this->screen();

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a'));

        if ($cmd !== null) {
            self::assertNotInstanceOf(
                ShowToastMsg::class,
                $cmd(),
                'a must not defer to a toast — the palette has no Add server action',
            );
        }
    }

    public function testFormSubmitEmitsAddServerThenRefreshesTheList(): void
    {
        $screen = $this->screen()->update(new KeyMsg(KeyType::Char, 'a'))[0];

        $screen = $this->type($screen, 'host.example:8096');
        $screen = $this->key($screen, KeyType::Down); // advance to the label field
        $screen = $this->type($screen, 'Home Lab');

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertNotNull($cmd, 'Enter on the last field submits the form');
        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch);
        self::assertCount(2, $batch->cmds);

        $add = $batch->cmds[0]();
        self::assertInstanceOf(AddServerMsg::class, $add);
        self::assertSame('https://host.example:8096', $add->url, 'URL is normalised');
        self::assertSame('Home Lab', $add->label);

        $refresh = $batch->cmds[1]();
        self::assertInstanceOf(OpenServersMsg::class, $refresh, 'list re-renders from the saved config');
    }

    public function testBlankLabelFallsBackToTheHost(): void
    {
        $screen = $this->screen()->update(new KeyMsg(KeyType::Char, 'a'))[0];
        $screen = $this->type($screen, 'https://lab.phlix.local');
        $screen = $this->key($screen, KeyType::Enter); // advance focus to the label field

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter)); // Enter on last field submits

        self::assertNotNull($cmd);
        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch);
        $add = $batch->cmds[0]();
        self::assertInstanceOf(AddServerMsg::class, $add);
        self::assertSame('lab.phlix.local', $add->label);
    }

    public function testEmptyUrlSubmitShowsAnErrorAndStaysInFormMode(): void
    {
        $screen = $this->screen()->update(new KeyMsg(KeyType::Char, 'a'))[0];

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(ServersScreen::class, $next);
        self::assertStringContainsString('Add a server', $next->view(), 'the form stays open for a retry');
        // The add-form speaks the catalog's one validation sentence
        // (server.invalid_url), the wizard's own refusal voice
        // [review console__screens-033 / S-screens-22 + writer #10 + #15 /
        // CU-035 + CU-039].
        self::assertSame('Enter a valid server URL (e.g. https://phlix.example.com).', $next->error);
        self::assertStringNotContainsString('Please', $next->view());
        if ($cmd !== null) {
            self::assertNotInstanceOf(BatchMsg::class, $cmd(), 'no AddServerMsg may fire without a URL');
        }
    }

    public function testEscCancelsTheFormWithoutPoppingTheScreen(): void
    {
        $screen = $this->screen()->update(new KeyMsg(KeyType::Char, 'a'))[0];

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Escape));

        self::assertStringNotContainsString('Add a server', $next->view(), 'Esc returns to the list');
        self::assertStringContainsString('Servers', $next->view());
        if ($cmd !== null) {
            self::assertNotInstanceOf(
                NavigateBackMsg::class,
                $cmd(),
                'Esc cancels the form, it does not pop the screen',
            );
        }
    }

    public function testListFooterAdvertisesTheAddKey(): void
    {
        // Chrome::frame collapses the source's column spacing, so assert the
        // rendered words: the footer must advertise `a  add`.
        self::assertMatchesRegularExpression('/\ba\s+add\b/', $this->screen()->view());
    }

    public function testEmptyStatePointsAtTheAddKeyNotThePalette(): void
    {
        $view = $this->screen()->view();

        self::assertStringContainsString('a to add one manually', $view);
        self::assertStringNotContainsString('use the palette to add', $view);
    }

    public function testCapturesSlashSoTheAppNeverHijacksUrlTyping(): void
    {
        // The add-server form is fed URLs full of `:` and `/`; the marker keeps
        // the App from stealing those keys into the palette / global search —
        // the same law ServerScreen pins for the first-run URL form.
        self::assertInstanceOf(CapturesSlash::class, $this->screen());
    }

    public function testHostlessUrlIsRefusedAndNeverPersisted(): void
    {
        $screen = $this->screen()->update(new KeyMsg(KeyType::Char, 'a'))[0];
        $screen = $this->type($screen, 'https://');
        $screen = $this->key($screen, KeyType::Down);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(ServersScreen::class, $next);
        if ($cmd !== null) {
            $out = $cmd();
            self::assertNotInstanceOf(BatchMsg::class, $out, 'a hostless URL must not emit AddServerMsg');
            self::assertNotInstanceOf(AddServerMsg::class, $out);
        }
    }

    // ---- [phlix-console-screens-006] typed-confirm removal gate -----------

    /**
     * @param array<ServerEntry> $servers
     * @param ?string            $activeServerId
     */
    private function screenWithServer(array $servers, ?string $activeServerId = null): ServersScreen
    {
        return ServersScreen::create($servers, $activeServerId);
    }

    /**
     * Feed runes one at a time like the real pump; return the final model
     * plus the command emitted by the LAST rune.
     *
     * @return array{0: ServersScreen, 1: ?\Closure}
     */
    private function typeInto(ServersScreen $screen, string $word): array
    {
        $cmd = null;
        foreach (mb_str_split($word) as $rune) {
            [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }

        return [$screen, $cmd];
    }

    private function oneServer(): ServerEntry
    {
        return new ServerEntry(id: 's-1', label: 'Home Lab', url: 'https://lab.example');
    }

    public function testRemoveKeyArmsTheTypedConfirmGateWithoutDispatching(): void
    {
        $screen = $this->screenWithServer([$this->oneServer()]);

        [$armed, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($cmd, 'the arm keystroke must not dispatch a RemoveServerMsg');
        $view = Ansi::strip($armed->view());
        self::assertStringContainsString("REMOVE server 'Home Lab'", $view, 'the gate names the server it will drop');
        self::assertStringContainsString("Type 'remove' to confirm:", $view);
        self::assertStringContainsString('This action cannot be undone', $view);
    }

    public function testEscapeThroughTheRemoveGateDisarmsWithoutLeavingTheScreen(): void
    {
        $screen = $this->screenWithServer([$this->oneServer()]);
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        [$disarmed, $cmd] = $armed->update(new KeyMsg(KeyType::Escape));

        self::assertNotNull($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $cmd(), 'the first Escape cancels the gate with a toast');
        self::assertStringNotContainsString('Type ', Ansi::strip($disarmed->view()), 'the gate is closed again');

        [, $backCmd] = $disarmed->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(NavigateBackMsg::class, $backCmd(), 'and the second Escape still leaves');
    }

    public function testSpellingRemoveEmitsTheMsgOnABusyFrame(): void
    {
        $screen = $this->screenWithServer([$this->oneServer()]);
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        [$inFlight, $cmd] = $this->typeInto($armed, 'remove');

        self::assertNotNull($cmd);
        $msg = $cmd();
        self::assertInstanceOf(RemoveServerMsg::class, $msg);
        self::assertSame('s-1', $msg->serverId, 'the gate removes the row it armed against');
        self::assertTrue($inFlight->loading, 'the confirmed frame rides the busy state');
        self::assertStringNotContainsString('REMOVE server', Ansi::strip($inFlight->view()), 'and closes the gate');

        // A re-arm while in flight is inert (busy guard, donor in-flight pin).
        [$stillBusy, $secondCmd] = $inFlight->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNull($secondCmd, 'no double RemoveServerMsg while a removal is in flight');
        self::assertStringNotContainsString(
            "Type 'remove' to confirm:",
            Ansi::strip($stillBusy->view()),
            'the re-press never opened the gate behind the busy frame',
        );

        // The hazard the guard blocks: an armed gate under the busy frame whose
        // typed confirm word would dispatch a SECOND RemoveServerMsg.
        [, $typedCmd] = $this->typeInto($stillBusy, 'remove');
        self::assertNull($typedCmd, 'typing the full confirm word on the busy frame emits no command');
    }

    public function testRemoveGateFreezesAtSixCharsAgainstKeyRepeat(): void
    {
        $screen = $this->screenWithServer([$this->oneServer()]);
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        // 'remoove' overshoots the cap WITHOUT ever completing 'remove':
        // the frozen prefix must never turn into the confirm word.
        [$after, $cmd] = $this->typeInto($armed, 'remoovexxxxx');

        self::assertNull($cmd, 'a stuck-key stream never dispatches');
        $view = Ansi::strip($after->view());
        self::assertStringContainsString("confirm: remoov", $view, 'the echo freezes at six characters');
        // The cap-less clamp grows the echo with the 7th rune ('e' here) — the
        // absence must name what the mutation ACTUALLY builds, not an 'x'-form
        // this stream never produces (the original pin was vacuously true).
        self::assertStringNotContainsString("confirm: remoove", $view, 'overshoot is dropped, never appended');
        self::assertStringNotContainsString("confirm: remoovx", $view, 'no later rune is appended either');
    }

    public function testActiveServerRefusalStaysImmediateAndUngated(): void
    {
        $entry = $this->oneServer();
        $screen = $this->screenWithServer([$entry], $entry->id);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertInstanceOf(ServersScreen::class, $next);
        self::assertNull($cmd, 'the refusal never emits a RemoveServerMsg');
        self::assertSame(ServersScreen::CANNOT_REMOVE_ACTIVE, $next->error);
        self::assertStringNotContainsString(
            "Type 'remove' to confirm",
            Ansi::strip($next->view()),
            'a refusal is not a mutation — no gate',
        );
    }

    public function testRemoveWhileLoadingIsInertBusyGuard(): void
    {
        $screen = new ServersScreen([$this->oneServer()], null, 0, true);

        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($cmd, 'the gate cannot arm while a refresh is in flight');
        // Unlike the spinner-only list screens, this view renders rows under the
        // "Refreshing…" line: a stripped loading clause in armRemove would show
        // the prompt right here.
        self::assertStringNotContainsString(
            "Type 'remove' to confirm:",
            Ansi::strip($busy->view()),
            'no confirm prompt renders on the busy frame',
        );

        // The hazard the guard blocks: an armed gate behind the refresh whose
        // typed confirm word would dispatch a RemoveServerMsg mid-flight.
        [, $typedCmd] = $this->typeInto($busy, 'remove');
        self::assertNull($typedCmd, 'typing the full confirm word on a busy frame emits no command');
    }
}
