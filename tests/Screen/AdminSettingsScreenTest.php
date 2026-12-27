<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminServerSettingsClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminSettingActionDoneMsg;
use Phlix\Console\Msg\AdminSettingActionFailedMsg;
use Phlix\Console\Msg\AdminSettingsFailedMsg;
use Phlix\Console\Msg\AdminSettingsLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\AdminSettingsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Toast\ToastType;
use Phlix\Console\Tests\Support\PromiseHarness;

final class AdminSettingsScreenTest extends TestCase
{
    use PromiseHarness;

    /** The enveloped `GET .../settings` shape — maps under `data`. */
    private function settingsEnvelope(): array
    {
        return ['success' => true, 'data' => [
            'settings' => [
                'theme' => 'dark',
                'port' => 8096,
                'ratio' => 1.5,
                'debug' => true,
                'hosts' => ['a', 'b'],
            ],
            'types' => [
                'theme' => 'string',
                'port' => 'int',
                'ratio' => 'float',
                'debug' => 'bool',
                'hosts' => 'json',
            ],
            'overridden' => ['port'],
        ]];
    }

    private function emptySettings(): array
    {
        return ['success' => true, 'data' => ['settings' => [], 'types' => [], 'overridden' => []]];
    }

    private function loadTransport(): FakeTransport
    {
        return (new FakeTransport())->json(200, $this->settingsEnvelope());
    }

    private function screenWith(FakeTransport $transport): AdminSettingsScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminSettingsScreen(new AdminServerSettingsClient($api), cols: 120, rows: 40);
    }

    /** Drive init → the loaded Msg, then apply it. */
    private function loaded(FakeTransport $transport): AdminSettingsScreen
    {
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminSettingsLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    private function type(Model $model, string $text): Model
    {
        foreach (mb_str_split($text) as $ch) {
            [$model] = $model->update(new KeyMsg(KeyType::Char, $ch));
        }

        return $model;
    }

    /** Clear a pre-filled input field then type fresh text. */
    private function retypeField(Model $model, string $text): Model
    {
        for ($i = 0; $i < 32; ++$i) {
            [$model] = $model->update(new KeyMsg(KeyType::Backspace));
        }

        return $this->type($model, $text);
    }

    private function screenWithUnrefreshableToken(FakeTransport $transport): AdminSettingsScreen
    {
        $api = new ApiClient('https://srv', $transport);
        // An empty refresh token means a 401 surfaces AuthError (no retry).
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminSettingsScreen(new AdminServerSettingsClient($api), cols: 120, rows: 40);
    }

    /** Select the setting whose key matches (the rows are sorted by key). */
    private function selectKey(AdminSettingsScreen $screen, string $key): AdminSettingsScreen
    {
        $keys = array_map(static fn ($s): string => $s->key, $screen->settingList());
        $index = array_search($key, $keys, true);
        self::assertIsInt($index, "key {$key} is present");
        for ($i = 0; $i < $index; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        }
        self::assertSame($key, $screen->settingList()[$screen->selectedIndex()]->key);

        return $screen;
    }

    // ---- init + render -------------------------------------------------

    public function testInitFetchesTheSettings(): void
    {
        $transport = $this->loadTransport();
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(AdminSettingsLoadedMsg::class, $msg);
        self::assertCount(5, $msg->settings->settings);
        self::assertSame(1, $transport->requestCount());
    }

    public function testLoadingStateBeforeData(): void
    {
        $screen = $this->screenWith($this->loadTransport());

        self::assertFalse($screen->isLoaded());
        self::assertStringContainsString('Loading settings', $screen->view());
    }

    public function testRendersTheSettingsTableWithEveryTypeAndOverrideMarker(): void
    {
        $screen = $this->loaded($this->loadTransport());

        self::assertTrue($screen->isLoaded());
        $view = $screen->view();
        // keys (sorted: debug, hosts, port, ratio, theme)
        self::assertStringContainsString('theme', $view);
        self::assertStringContainsString('debug', $view);
        self::assertStringContainsString('hosts', $view);
        // values per type
        self::assertStringContainsString('dark', $view);
        self::assertStringContainsString('8096', $view);
        self::assertStringContainsString('1.5', $view);
        self::assertStringContainsString('true', $view);
        self::assertStringContainsString('["a","b"]', $view);
        // an override marker is shown (port is overridden)
        self::assertStringContainsString('✓', $view);
    }

    public function testEmptyStatePlaceholder(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->emptySettings()));

        self::assertTrue($screen->isLoaded());
        self::assertSame([], $screen->settingList());
        self::assertStringContainsString('No settings', $screen->view());
    }

    // ---- secret display belt (phlix-console-admin-053) ------------------

    /**
     * A wire where secret-ish keys arrive UNFLAGGED (secret=false is all this
     * client ever has — it does not read the server's `meta`/`secretStatus`
     * maps): 'smtp_password' carries the server's own sentinel to pin that a
     * pre-masked value still renders as the client mask, not '***'.
     */
    private function secretSettingsEnvelope(): array
    {
        return ['success' => true, 'data' => [
            'settings' => [
                'theme' => 'dark',
                'api_secret' => 'super-secret-value',
                'session_token' => 'tok-abc123',
                'db_password' => 'p@ssw0rd!',
                'smtp_password' => '***',
            ],
            'types' => [
                'theme' => 'string',
                'api_secret' => 'string',
                'session_token' => 'string',
                'db_password' => 'string',
                'smtp_password' => 'string',
            ],
            'overridden' => [],
        ]];
    }

    /** Run $edit with error_log redirected to a scratch file; return [result, log]. */
    private function withLogCapture(callable $edit): array
    {
        $logFile = (string) tempnam(sys_get_temp_dir(), 'phlix-console-secret-log-');
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            $result = $edit();
            $log = (string) file_get_contents($logFile);
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
            unlink($logFile);
        }

        return [$result, $log];
    }

    public function testSecretNamedKeysRenderMaskedWithoutTheirRawValues(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->secretSettingsEnvelope()));

        $view = $screen->view();
        // all four secret-named rows share the one client mask glyph (one per row)
        self::assertSame(4, substr_count($view, '••••••'));
        // none of the raw wire values reached the screen
        self::assertStringNotContainsString('super-secret-value', $view);
        self::assertStringNotContainsString('tok-abc123', $view);
        self::assertStringNotContainsString('p@ssw0rd!', $view);
        // the server sentinel is not rendered verbatim either — the mask covers it
        self::assertStringNotContainsString('***', $view);
        // a plain key is untouched by the belt
        self::assertStringContainsString('dark', $view);
    }

    public function testSecretNamedEditOpensBlankAndLogsTheKeep(): void
    {
        $screen = $this->selectKey($this->loaded((new FakeTransport())->json(200, $this->secretSettingsEnvelope())), 'api_secret');

        [$editing, $log] = $this->withLogCapture(
            static fn (): array => $screen->update(new KeyMsg(KeyType::Char, 'e')),
        );
        [$editScreen] = $editing;

        self::assertTrue($editScreen->isEditing());
        self::assertSame('api_secret', $editScreen->editingKey());
        // blank-to-keep (review console-admin-017): the fetched true value is
        // never painted into the editor — the input opens blank with the note.
        self::assertStringNotContainsString('super-secret-value', $editScreen->view());
        self::assertStringContainsString('leave blank to keep', $editScreen->view());
        // opening the edit still leaves a trace naming the key on the log
        // surface, and the trace says what happened: no reveal.
        self::assertStringContainsString('api_secret', $log);
        self::assertStringContainsString('blank-to-keep', $log);
        self::assertStringNotContainsString('super-secret-value', $log, 'the log carries the key name, never the value');
    }

    public function testBlankSecretSubmitKeepsTheStoredValueWithNoRequest(): void
    {
        $transport = (new FakeTransport())->json(200, $this->secretSettingsEnvelope());
        $screen = $this->selectKey($this->loaded($transport), 'api_secret');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        // submit without typing anything (the field is blank).
        [$after, $cmd] = $editing->update(new KeyMsg(KeyType::Enter));

        self::assertFalse($after->isEditing(), 'the input closes');
        self::assertFalse($after->isBusy());
        self::assertNull($cmd);
        // The shared blankKeepsStoredSecret() policy: the server STORES a blank
        // PUT (only its own wire sentinel no-ops), so blank must never leave here.
        self::assertSame(1, $transport->requestCount(), 'a blank secret submit issues no PUT');
    }

    public function testRetypedSecretSubmitPutsTheNewValue(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->secretSettingsEnvelope())
            ->json(200, ['success' => true, 'message' => 'Settings updated.'])
            ->json(200, $this->secretSettingsEnvelope());

        $screen = $this->selectKey($this->loaded($transport), 'api_secret');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        $typed = $this->type($editing, 'brand-new');
        [$submitted, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($submitted->isBusy());
        self::assertInstanceOf(AdminSettingActionDoneMsg::class, $this->runCmd($cmd));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requests[1]['body'], true);
        self::assertSame(['settings' => ['api_secret' => 'brand-new']], $body, 'a re-typed secret is a real write');
    }

    public function testValidationErrorReopenNeverRepaintsTheFetchedSecret(): void
    {
        // The console-admin-017 core: a secret-named key whose fetched
        // displayValue is the true credential. A failed coercion must re-open
        // carrying the OPERATOR's buffer — re-reading displayValue would
        // repaint the credential on every rejected submit.
        $envelope = ['success' => true, 'data' => [
            'settings' => ['api_secret' => 'true-credential'],
            'types' => ['api_secret' => 'int'],
            'overridden' => [],
        ]];
        $transport = (new FakeTransport())->json(200, $envelope);
        $screen = $this->selectKey($this->loaded($transport), 'api_secret');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        $typed = $this->type($editing, 'abc');

        [$reopened, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($reopened->isEditing(), 'the input re-opens on an invalid value');
        self::assertSame(1, $transport->requestCount(), 'no PUT for an invalid int');
        $view = $reopened->view();
        self::assertStringNotContainsString('true-credential', $view, 'the fetched true secret is never repainted on re-open');
        $msgs = $this->collectCmd($cmd);
        $toast = array_values(array_filter($msgs, static fn (Msg $m): bool => $m instanceof ShowToastMsg))[0] ?? null;
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
    }

    public function testPlainKeyEditOpensWithTheValueAndLogsNothing(): void
    {
        $screen = $this->selectKey($this->loaded((new FakeTransport())->json(200, $this->secretSettingsEnvelope())), 'theme');

        [$editing, $log] = $this->withLogCapture(
            static fn (): array => $screen->update(new KeyMsg(KeyType::Char, 'e')),
        );
        [$editScreen] = $editing;

        self::assertTrue($editScreen->isEditing());
        self::assertStringContainsString('dark', $editScreen->view());
        self::assertSame('', $log, 'a non-secret key is not a reveal — nothing to log');
    }

    public function testHostileWireKeyCannotForgeLinesInTheRevealLog(): void
    {
        // The belt's own log line interpolates the key NAME; a wire key carrying
        // newlines must not mint extra log lines (log injection).
        $hostileKey = "secret\nINJECTED-LINE";
        $envelope = ['success' => true, 'data' => [
            'settings' => [$hostileKey => 'v1'],
            'types' => [$hostileKey => 'string'],
            'overridden' => [],
        ]];
        $screen = $this->loaded((new FakeTransport())->json(200, $envelope));

        [, $log] = $this->withLogCapture(
            static fn (): array => $screen->update(new KeyMsg(KeyType::Char, 'e')),
        );

        self::assertSame(1, substr_count($log, "\n"), 'exactly one log line survives the sanitiser');
        self::assertStringNotContainsString("\nINJECTED-LINE", $log, 'no forged log line at column 0');
    }

    public function testFetchFailureShowsTheErrorStateAndRRetries(): void
    {
        $transport = (new FakeTransport())
            ->json(500, ['success' => false, 'error' => 'boom'])
            ->json(200, $this->settingsEnvelope());

        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminSettingsFailedMsg::class, $msg);
        [$failed] = $screen->update($msg);

        self::assertNotNull($failed->error());
        self::assertStringContainsString('Could not load the settings', $failed->view());
        self::assertStringContainsString('Press r to retry', $failed->view());

        // r retries → loads.
        [$retry, $cmd] = $failed->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertFalse($retry->isLoaded());
        $loadedMsg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminSettingsLoadedMsg::class, $loadedMsg);
    }

    public function testFetchAuthErrorSurfacesSessionExpired(): void
    {
        $transport = (new FakeTransport())->json(401, ['success' => false, 'error' => 'Unauthorized']);
        $screen = $this->screenWithUnrefreshableToken($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    // ---- selection -----------------------------------------------------

    public function testDownAndUpMoveTheSelectionAndClamp(): void
    {
        $screen = $this->loaded($this->loadTransport());
        self::assertSame(0, $screen->selectedIndex());

        [$down] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->selectedIndex());

        [$up] = $down->update(new KeyMsg(KeyType::Up));
        self::assertSame(0, $up->selectedIndex());

        // Up at the top is a clamped no-op (same instance).
        [$still] = $up->update(new KeyMsg(KeyType::Up));
        self::assertSame($up, $still);
    }

    public function testSelectionMoveIsANoOpWhenEmpty(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->emptySettings()));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Down));

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- bool toggle ---------------------------------------------------

    public function testBoolKeyTogglesImmediatelyAndPutsTheFlippedBool(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())   // init
            ->json(200, $this->settingsEnvelope())   // pre-read [review console-admin-013]
            ->json(200, ['success' => true, 'message' => 'Settings updated.'])  // PUT
            ->json(200, $this->settingsEnvelope());  // post-write refetch

        $screen = $this->selectKey($this->loaded($transport), 'debug');

        // e re-reads the server, then PUTs the flip of the fresh reading (no form).
        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertTrue($busy->isBusy());
        self::assertFalse($busy->isEditing(), 'a bool needs no edit form');

        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminSettingActionDoneMsg::class, $done);

        // the fresh reading was true → the PUT sent a real false.
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requests[2]['body'], true);
        self::assertSame(['settings' => ['debug' => false]], $body);
        self::assertFalse($body['settings']['debug']);
        // two reads before the write: the snapshot never decides the value.
        self::assertSame(
            ['GET', 'GET', 'PUT'],
            array_map(static fn (array $r): string => $r['method'], array_slice($transport->requests, 0, 3)),
            'the toggle pre-reads the server before it PUTs',
        );
    }

    public function testBoolToggleShipsTheFlipOfTheFreshServerReadingNotTheStaleSnapshot(): void
    {
        // [review console-admin-013] lost-update scenario: the loaded list says
        // debug=true, but a concurrent admin already turned it OFF on the
        // server. Flipping the SNAPSHOT would PUT false — re-writing the value
        // the other admin just set. Flipping the FRESH reading PUTs true.
        $stale = $this->settingsEnvelope();
        $fresh = $this->settingsEnvelope();
        $fresh['data']['settings']['debug'] = false;

        $transport = (new FakeTransport())
            ->json(200, $stale)    // init: debug=true
            ->json(200, $fresh)    // pre-read: the server moved to false
            ->json(200, ['success' => true, 'message' => 'Settings updated.'])
            ->json(200, $stale);

        $screen = $this->selectKey($this->loaded($transport), 'debug');

        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertInstanceOf(AdminSettingActionDoneMsg::class, $this->runCmd($cmd));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requests[2]['body'], true);
        self::assertSame(['settings' => ['debug' => true]], $body, 'the PUT ships the flip of the FRESH reading, not of the snapshot');

        // The post-write re-read: the done arm refetches via GET so the list
        // pins the server's value rather than a client guess.
        [, $batch] = $busy->update(new AdminSettingActionDoneMsg('Settings updated.'));
        $refetched = null;
        foreach ($this->collectCmd($batch) as $m) {
            if ($m instanceof AdminSettingsLoadedMsg) {
                $refetched = $m;
            }
        }
        self::assertInstanceOf(AdminSettingsLoadedMsg::class, $refetched, 'the write is followed by a GET re-read');
        self::assertSame(4, $transport->requestCount(), 'init, pre-read, PUT, then the batch refetch GET');
    }

    public function testRendersTheWorkingStatusLineWhileBusy(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())
            ->json(200, ['success' => true, 'message' => 'Settings updated.']);
        $screen = $this->selectKey($this->loaded($transport), 'debug');

        [$busy] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        self::assertTrue($busy->isBusy());
        self::assertStringContainsString('Working', $busy->view());
    }

    public function testEnterAlsoBeginsEditing(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())
            ->json(200, $this->settingsEnvelope())
            ->json(200, ['success' => true, 'message' => 'Settings updated.'])
            ->json(200, $this->settingsEnvelope());
        $screen = $this->selectKey($this->loaded($transport), 'debug');

        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($busy->isBusy());
        self::assertInstanceOf(AdminSettingActionDoneMsg::class, $this->runCmd($cmd));
    }

    public function testActionDoneToastsAndRefetches(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())
            ->json(200, ['success' => true, 'message' => 'Settings updated.'])
            ->json(200, $this->settingsEnvelope());
        $screen = $this->selectKey($this->loaded($transport), 'debug');
        [$busy] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        [$after, $cmd] = $busy->update(new AdminSettingActionDoneMsg('Settings updated.'));

        self::assertTrue($after->isBusy(), 'stays busy until the refetch lands');
        $msgs = $this->collectCmd($cmd);
        $toast = array_values(array_filter($msgs, static fn (Msg $m): bool => $m instanceof ShowToastMsg))[0] ?? null;
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Success, $toast->type);
        self::assertStringContainsString('Settings updated.', $toast->message);
        $loaded = array_values(array_filter($msgs, static fn (Msg $m): bool => $m instanceof AdminSettingsLoadedMsg))[0] ?? null;
        self::assertInstanceOf(AdminSettingsLoadedMsg::class, $loaded);
    }

    // ---- non-bool edit (embedded input) --------------------------------

    public function testNonBoolEditOpensThePreFilledInput(): void
    {
        $screen = $this->selectKey($this->loaded($this->loadTransport()), 'theme');

        [$editing, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        self::assertTrue($editing->isEditing());
        self::assertSame('theme', $editing->editingKey());
        self::assertNull($cmd);
        // the input is pre-filled with the current value.
        self::assertStringContainsString('dark', $editing->view());
        self::assertStringContainsString("Editing 'theme'", $editing->view());
    }

    public function testStringEditPassesTheInputThroughVerbatim(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())
            ->json(200, ['success' => true, 'message' => 'Settings updated.'])
            ->json(200, $this->settingsEnvelope());

        $screen = $this->selectKey($this->loaded($transport), 'theme');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        // clear the pre-fill then type a new value.
        $typed = $this->retypeField($editing, 'light');
        [$submitted, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertFalse($submitted->isEditing(), 'the input closes on submit');
        self::assertTrue($submitted->isBusy());
        self::assertInstanceOf(AdminSettingActionDoneMsg::class, $this->runCmd($cmd));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requests[1]['body'], true);
        self::assertSame(['settings' => ['theme' => 'light']], $body);
        self::assertIsString($body['settings']['theme']);
    }

    public function testIntEditCoercesToARealInt(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())
            ->json(200, ['success' => true, 'message' => 'Settings updated.'])
            ->json(200, $this->settingsEnvelope());

        $screen = $this->selectKey($this->loaded($transport), 'port');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        $typed = $this->retypeField($editing, '9000');
        [$submitted, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($submitted->isBusy());
        $this->runCmd($cmd);

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requests[1]['body'], true);
        self::assertSame(['settings' => ['port' => 9000]], $body);
        self::assertIsInt($body['settings']['port'], 'an int setting is sent as a real int (not a string)');
    }

    public function testIntEditRejectsANonNumericValueWithNoRequest(): void
    {
        $transport = $this->loadTransport();
        $screen = $this->selectKey($this->loaded($transport), 'port');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        $typed = $this->type($editing, 'abc');

        [$reopened, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($reopened->isEditing(), 'the input re-opens on an invalid value');
        self::assertSame('port', $reopened->editingKey());
        self::assertFalse($reopened->isBusy());
        self::assertSame(1, $transport->requestCount(), 'no PUT is sent for an invalid int');
        $msgs = $this->collectCmd($cmd);
        $toast = array_values(array_filter($msgs, static fn (Msg $m): bool => $m instanceof ShowToastMsg))[0] ?? null;
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
    }

    public function testFloatEditCoercesToARealFloat(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())
            ->json(200, ['success' => true, 'message' => 'Settings updated.'])
            ->json(200, $this->settingsEnvelope());

        $screen = $this->selectKey($this->loaded($transport), 'ratio');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        $typed = $this->retypeField($editing, '2.25');
        [$submitted, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($submitted->isBusy());
        $this->runCmd($cmd);

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requests[1]['body'], true);
        self::assertSame(2.25, $body['settings']['ratio']);
        self::assertIsFloat($body['settings']['ratio']);
    }

    public function testFloatEditRejectsANonNumericValueWithNoRequest(): void
    {
        $transport = $this->loadTransport();
        $screen = $this->selectKey($this->loaded($transport), 'ratio');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        $typed = $this->type($editing, 'x');

        [$reopened, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($reopened->isEditing());
        self::assertSame(1, $transport->requestCount());
        $msgs = $this->collectCmd($cmd);
        $toast = array_values(array_filter($msgs, static fn (Msg $m): bool => $m instanceof ShowToastMsg))[0] ?? null;
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
    }

    public function testJsonEditSendsADecodedArray(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())
            ->json(200, ['success' => true, 'message' => 'Settings updated.'])
            ->json(200, $this->settingsEnvelope());

        $screen = $this->selectKey($this->loaded($transport), 'hosts');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        $typed = $this->retypeField($editing, '["x","y"]');
        [$submitted, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($submitted->isBusy());
        $this->runCmd($cmd);

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requests[1]['body'], true);
        self::assertSame(['x', 'y'], $body['settings']['hosts']);
    }

    public function testJsonEditRejectsANonArrayDecodeWithNoRequest(): void
    {
        $transport = $this->loadTransport();
        $screen = $this->selectKey($this->loaded($transport), 'hosts');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        // a bare number decodes to a scalar, not an array.
        $typed = $this->retypeField($editing, '42');

        [$reopened, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($reopened->isEditing());
        self::assertSame(1, $transport->requestCount(), 'no PUT for a non-array JSON value');
        $msgs = $this->collectCmd($cmd);
        $toast = array_values(array_filter($msgs, static fn (Msg $m): bool => $m instanceof ShowToastMsg))[0] ?? null;
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
    }

    public function testJsonEditRejectsInvalidJsonWithNoRequest(): void
    {
        $transport = $this->loadTransport();
        $screen = $this->selectKey($this->loaded($transport), 'hosts');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        $typed = $this->retypeField($editing, 'not json');

        [$reopened, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($reopened->isEditing());
        self::assertSame(1, $transport->requestCount());
        $msgs = $this->collectCmd($cmd);
        self::assertNotEmpty(array_filter($msgs, static fn (Msg $m): bool => $m instanceof ShowToastMsg));
    }

    public function testEditAbortsOnEscapeWithNoRequest(): void
    {
        $transport = $this->loadTransport();
        $screen = $this->selectKey($this->loaded($transport), 'theme');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        [$cancelled, $cmd] = $editing->update(new KeyMsg(KeyType::Escape));

        self::assertFalse($cancelled->isEditing());
        self::assertNull($cancelled->editingKey());
        self::assertNull($cmd);
        self::assertSame(1, $transport->requestCount());
    }

    public function testEditTypingKeepsTheInputOpen(): void
    {
        $screen = $this->selectKey($this->loaded($this->loadTransport()), 'theme');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        $typed = $this->type($editing, 'z');

        self::assertTrue($typed->isEditing());
        self::assertSame('theme', $typed->editingKey());
    }

    // ---- PUT failure ---------------------------------------------------

    public function testPutFailureToastsTheServerErrorAndLeavesTheListUnchanged(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())   // init
            ->json(200, $this->settingsEnvelope())   // pre-read [review console-admin-013]
            ->json(400, ['success' => false, 'error' => 'Validation failed']); // PUT

        $screen = $this->selectKey($this->loaded($transport), 'debug');
        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        $failed = $this->runCmd($cmd);
        self::assertInstanceOf(AdminSettingActionFailedMsg::class, $failed);
        self::assertSame(3, $transport->requestCount(), 'the PUT is the third rail, after the pre-read GET');

        [$after, $toastCmd] = $busy->update($failed);
        self::assertFalse($after->isBusy());
        self::assertCount(5, $after->settingList(), 'the list is unchanged after a failed PUT');
        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsString('Validation failed', $toast->message);
    }

    public function testPutAuthErrorSurfacesSessionExpired(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())   // init
            ->json(200, $this->settingsEnvelope())   // pre-read [review console-admin-013]
            ->json(401, ['success' => false, 'error' => 'Unauthorized']); // PUT → 401, no refresh

        $screen = $this->screenWithUnrefreshableToken($transport);
        $loadedMsg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminSettingsLoadedMsg::class, $loadedMsg);
        [$loaded] = $screen->update($loadedMsg);

        $selected = $this->selectKey($loaded, 'debug');
        [, $cmd] = $selected->update(new KeyMsg(KeyType::Char, 'e'));

        self::assertInstanceOf(SessionExpiredMsg::class, $this->runCmd($cmd));
    }

    // ---- guards / nav / misc -------------------------------------------

    public function testEditIsIgnoredWhileBusy(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())
            ->json(200, ['success' => true, 'message' => 'Settings updated.']);
        // A bool toggle enters the busy state directly.
        $boolScreen = $this->selectKey($this->loaded($transport), 'debug');
        [$busyBool] = $boolScreen->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertTrue($busyBool->isBusy());

        // e while busy is a no-op (no new edit/form).
        [$next, $cmd] = $busyBool->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertFalse($next->isEditing());
        self::assertNull($cmd);
    }

    public function testEditIsANoOpWhenTheListIsEmpty(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->emptySettings()));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testRRefreshesTheList(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())
            ->json(200, $this->settingsEnvelope());
        $screen = $this->loaded($transport);

        [$refreshing, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertFalse($refreshing->isLoaded());
        self::assertInstanceOf(AdminSettingsLoadedMsg::class, $this->runCmd($cmd));
    }

    public function testEscapeAndQGoBack(): void
    {
        $screen = $this->loaded($this->loadTransport());

        [, $escCmd] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($escCmd));

        [, $qCmd] = $screen->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($qCmd));
    }

    public function testAnUnhandledKeyIsANoOp(): void
    {
        $screen = $this->loaded($this->loadTransport());

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'Z'));

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testAnUnhandledMessageIsANoOp(): void
    {
        $screen = $this->loaded($this->loadTransport());

        [$next, $cmd] = $screen->update(new class implements Msg {
        });

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testResizeReflowsTheScreen(): void
    {
        $screen = $this->loaded($this->loadTransport());

        [$resized, $cmd] = $screen->update(new WindowSizeMsg(60, 20));

        self::assertNull($cmd);
        self::assertStringContainsString('theme', $resized->view());
    }

    public function testCrumbLabelAndWithCrumbsAreImmutable(): void
    {
        $screen = $this->loaded($this->loadTransport());
        self::assertSame('Settings', $screen->crumbLabel());

        $crumbed = $screen->withCrumbs(['Admin', 'Settings']);
        self::assertNotSame($screen, $crumbed);
        self::assertStringContainsString('theme', $crumbed->view());
    }

    public function testWithThemeIsImmutableAndRenders(): void
    {
        $screen = $this->loaded($this->loadTransport());
        $themed = $screen->withTheme(Theme::midnight());

        self::assertNotSame($screen, $themed);
        self::assertNotSame('', $themed->view());
    }

    // ---- harness -------------------------------------------------------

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
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof Msg ? $msg : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    /** @return list<Msg> */
    private function collectCmd(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            $out = [];
            foreach ($result->cmds as $child) {
                foreach ($this->collectCmd($child) as $msg) {
                    $out[] = $msg;
                }
            }

            return $out;
        }
        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof Msg ? [$msg] : [];
        }

        return $result instanceof Msg ? [$result] : [];
    }

    // ---- [review phlix-console-admin-013] action-busy vs fetch-busy ----

    public function testRefreshDuringInFlightActionKeepsActionBusy(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->settingsEnvelope())   // init
            ->json(200, $this->settingsEnvelope())   // pre-read [review console-admin-013]
            ->json(200, ['success' => true, 'message' => 'Settings updated.']) // PUT
            ->json(200, $this->settingsEnvelope())   // 'r' refresh
            ->json(200, $this->settingsEnvelope());  // done refetch
        $screen = $this->selectKey($this->loaded($transport), 'debug');

        [$busy, $saveCmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertTrue($busy->isBusy());
        $done = $this->runCmd($saveCmd);
        self::assertInstanceOf(AdminSettingActionDoneMsg::class, $done);

        [$refreshing, $refreshCmd] = $busy->update(new KeyMsg(KeyType::Char, 'r'));
        $refreshed = $this->runCmd($refreshCmd);
        self::assertInstanceOf(AdminSettingsLoadedMsg::class, $refreshed);
        [$gated] = $refreshing->update($refreshed);

        self::assertStringContainsString('Working…', $gated->view());
        self::assertSame(4, $transport->requestCount());
        [$same, $cmd] = $gated->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertSame($gated, $same, 'a second toggle is ignored while an action is in flight');
        self::assertNull($cmd);
        self::assertSame(4, $transport->requestCount(), 'the blocked toggle issued no request');

        [$landed, $batch] = $gated->update($done);
        self::assertTrue($landed->isBusy(), 'the refetch keeps the screen busy');
        $refetched = null;
        foreach ($this->collectCmd($batch) as $m) {
            if ($m instanceof AdminSettingsLoadedMsg) {
                $refetched = $m;
            }
        }
        self::assertInstanceOf(AdminSettingsLoadedMsg::class, $refetched);
        [$settled] = $landed->update($refetched);
        self::assertFalse($settled->isBusy());
        self::assertStringNotContainsString('Working…', $settled->view());

        [, $again] = $settled->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertNotNull($again, 'the screen accepts new actions once settled');
    }

    public function testTheValueEditorClampsAnOversizedBufferAtTheDeclaredBound(): void
    {
        // [review console-admin-051] the value input's bound is set at input
        // construction from the server's storage cap (setting_value is a TEXT
        // row, 65,535 bytes), so an oversized value clamps instead of
        // round-tripping through the editor and the PUT body unbounded.
        $envelope = ['success' => true, 'data' => [
            'settings' => ['banner' => str_repeat('x', 20000)],
            'types' => ['banner' => 'string'],
            'overridden' => [],
        ]];
        $transport = (new FakeTransport())
            ->json(200, $envelope)
            ->json(200, ['success' => true, 'message' => 'Settings updated.'])
            ->json(200, $envelope);
        $screen = $this->selectKey($this->loaded($transport), 'banner');
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));

        // A paste burst on top of the (clamped) pre-fill stays inside the bound.
        $typed = $this->type($editing, str_repeat('y', 100));
        [$submitted, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($submitted->isBusy());
        self::assertInstanceOf(AdminSettingActionDoneMsg::class, $this->runCmd($cmd));

        $body = json_decode($transport->requests[1]['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(16383, mb_strlen((string) $body['settings']['banner']), 'the editor buffer clamps at the declared bound');
    }
}
