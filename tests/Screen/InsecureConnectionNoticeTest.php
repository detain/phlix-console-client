<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Config\ServerEntry;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Screen\LoginScreen;
use Phlix\Console\Screen\RegisterScreen;
use Phlix\Console\Screen\ServersScreen;
use Phlix\Console\Screen\ServerScreen;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;

/**
 * [review console__secaudit, M-CONSOLE-52] An http:// server is allowed
 * (LAN/dev reality) but the client must never be silent about what it means:
 * credentials cross the wire unencrypted. The cure is one predicate
 * (Config::isInsecureUrl) fed into four surfaces — the setup wizard, the
 * server manager (typed URL + saved-list marker), and both credential forms.
 * These tests pin each surface red-then-green, including the negative arms
 * (https/empty stay quiet) so the warning can never become a permanent shout.
 */
final class InsecureConnectionNoticeTest extends TestCase
{
    private const WARNING = 'http:// sends your password and session tokens unencrypted.';

    private function type(Model $model, string $text): Model
    {
        foreach (mb_str_split($text) as $ch) {
            [$model] = $model->update(new KeyMsg(KeyType::Char, $ch));
        }

        return $model;
    }

    public function testSetupWizardWarnsWhileAnHttpUrlIsTyped(): void
    {
        $screen = $this->type(ServerScreen::create(), 'http://lan.tld:8096');

        self::assertStringContainsString(self::WARNING, $screen->view(), 'the wizard names the exposure while typing');
    }

    public function testSetupWizardStaysQuietForHttpsAndEmptyInput(): void
    {
        $https = $this->type(ServerScreen::create(), 'https://lan.tld:8096');
        self::assertStringNotContainsString(self::WARNING, $https->view(), 'TLS gets no warning');

        $blank = ServerScreen::create();
        self::assertStringNotContainsString(self::WARNING, $blank->view(), 'nothing typed is not an http choice');
    }

    public function testServerManagerWarnsWhileAnHttpUrlIsTyped(): void
    {
        $screen = $this->keyA(ServersScreen::create([new ServerEntry(id: 's1', label: 'Main', url: 'https://good.tld')], 's1'));
        $screen = $this->type($screen, 'http://lab.local:8096');

        // The add-form now speaks the catalog sentence the credential forms
        // use (auth.insecure_warning), not a raw copy of the wizard's
        // [review console__screens-033 / S-screens-22].
        self::assertStringContainsString('⚠ This server uses an insecure connection (http)', $screen->view(), 'the add-server form names the exposure while typing');
    }

    public function testServerManagerMarksSavedHttpServersAndLeavesTlsUnmarked(): void
    {
        $screen = ServersScreen::create(
            [
                new ServerEntry(id: 's1', label: 'LanBox', url: 'http://192.168.1.50:8096'),
                new ServerEntry(id: 's2', label: 'Cloud', url: 'https://cloud.tld'),
            ],
            's2',
        );

        $view = $screen->view();
        self::assertStringContainsString('LanBox ⚠', $view, 'the plain-http row stays visibly flagged');
        self::assertStringNotContainsString('Cloud ⚠', $view, 'the TLS row is not flagged');
    }

    /**
     * [review console-shell-013] The App's top-border banner is the single
     * owner of the persistent auth.insecure_warning, so the login screen
     * must not paint the sentence into its own body — the old M-CONSOLE-52
     * line made the composed http login frame carry it twice. The
     * exactly-once pin on the composed screen lives in AppTest; this pins
     * the screen layer silent.
     */
    public function testLoginFormNeverPaintsTheInsecureSentenceItself(): void
    {
        $view = LoginScreen::create(null, 80, 24)->view();

        self::assertStringNotContainsString(
            'insecure connection',
            $view,
            'the banner layer owns the warning, not the screen',
        );
        // The screen's own job is unchanged: it still labels the secret it
        // guards. (The old 'password' substring passed only because the
        // duplicated warning sentence carried the word — the field label is
        // the catalog's 'Password'.)
        self::assertStringContainsString(
            Lang::t('auth.field_password'),
            $view,
            'the credential form still names the secret it guards',
        );
    }

    public function testRegisterFormPrintsTheInsecureNoticeOnlyWhenTheServerIsHttp(): void
    {
        $secure = RegisterScreen::create(null, 80, 24);
        self::assertStringNotContainsString('insecure connection', $secure->view(), 'TLS signup says nothing extra');

        $insecure = RegisterScreen::create(null, 80, 24, true);
        self::assertStringContainsString('⚠ This server uses an insecure connection (http)', $insecure->view());
    }

    /**
     * [review console-shell-013] With the screen-level flag gone, the login
     * model must rebuild cleanly through the form/resize paths it used to
     * thread that flag through — a dropped property must not break the
     * state machine.
     */
    public function testTheLoginModelStillRebuildsThroughFormAndResizePaths(): void
    {
        $screen = LoginScreen::create(null, 80, 24);

        [$typed] = $screen->update(new KeyMsg(KeyType::Char, 'x')); // a form rebuild path
        [$resized] = $typed->update(new WindowSizeMsg(100, 30));

        self::assertInstanceOf(LoginScreen::class, $resized);
        self::assertStringContainsString(
            'x',
            $resized->view(),
            'the typed value rides the rebuild',
        );
    }

    private function keyA(Model $model): Model
    {
        [$model] = $model->update(new KeyMsg(KeyType::Char, 'a'));

        return $model;
    }
}
