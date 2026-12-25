<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Config\Config;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDeviceSessionsMsg;
use Phlix\Console\Msg\OpenServersMsg;
use Phlix\Console\Msg\PlaybackPrefsLoadedMsg;
use Phlix\Console\Msg\RequestLogoutMsg;
use Phlix\Console\Msg\SettingsSavedMsg;
use Phlix\Console\Msg\ThemeCatalogLoadedMsg;
use Phlix\Console\Screen\SettingsScreen;
use Phlix\Console\Screen\Themed;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Field\Select;
use SugarCraft\Forms\Form;

/**
 * The embedded sugar-forms Form is driven the way ServerScreenTest drives it:
 * KeyMsgs flow through update(). The form starts focused on the Select (theme);
 * a Select consumes Up/Down (option nav), so focus is moved to the Input with
 * Tab, and Enter on that last field submits. Esc on the (non-filtering) Select
 * aborts → NavigateBack with no save.
 */
final class SettingsScreenTest extends TestCase
{
    /**
     * The server-catalogue seam is process-global static state; every screen
     * test starts (and ends) in the honest built-in-only world so picker pins
     * never see a sibling test's catalogue. [S-console-once-19]
     */
    protected function setUp(): void
    {
        Theme::resetServerCatalog();
    }

    protected function tearDown(): void
    {
        Theme::resetServerCatalog();
    }

    // AuthStore is final and requires filesystem dependencies, so tests pass null.
    // The form behavior (submit, validation, resize) is what these tests verify.
    private function makeAuthStore(?AuthUser $user = null): ?AuthStore
    {
        return null; // User display is not tested - form behavior is the focus.
    }

    private function makeConfig(string $theme = 'Daylight', int $interval = 8): Config
    {
        return new Config(
            theme: $theme,
            slideshowInterval: $interval,
        );
    }
    /** Tab to the slideshow Input (the Select consumes arrows, so Tab advances focus). */
    private function toInterval(Model $model): Model
    {
        [$model] = $model->update(new KeyMsg(KeyType::Tab));

        return $model;
    }

    private function type(Model $model, string $text): Model
    {
        foreach (mb_str_split($text) as $ch) {
            [$model] = $model->update(new KeyMsg(KeyType::Char, $ch));
        }

        return $model;
    }

    private function backspace(Model $model, int $times): Model
    {
        for ($i = 0; $i < $times; $i++) {
            [$model] = $model->update(new KeyMsg(KeyType::Backspace));
        }

        return $model;
    }

    // ---- pre-fill ------------------------------------------------------

    public function testCreatePreSelectsTheThemeAndPreFillsTheInterval(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));

        // The Select pre-selects Daylight; the Input pre-fills "8" — both readable
        // off the form's (untouched) submitted values.
        self::assertSame('Daylight', $screen->form->getString('theme'));
        self::assertSame('8', $screen->form->getString('slideshow'));

        $view = $screen->view();
        self::assertStringContainsString('Settings', $view);
        self::assertStringContainsString('Theme', $view);
        self::assertStringContainsString('8', $view, 'the current interval pre-fills the input');
    }

    public function testCreateNormalisesWireIdsAndFossilsToADisplayOption(): void
    {
        // config->theme arrives as a canonical wire id after a server sync
        // ('midnight'), as a legacy display name from an old local file
        // ('Midnight'), or as a pre-S85 fossil the presets never knew
        // ('phlix-dark'). The Select offers display names, so the seeded
        // selection must be normalised through Theme::byName() — never the raw
        // stored string, which would match no option at all.
        self::assertSame(
            'Midnight',
            SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('midnight', 8))->currentTheme,
            'a lowercase wire id seeds its capitalised display option',
        );
        self::assertSame(
            'Daylight',
            SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8))->currentTheme,
            'a legacy display name seeds itself unchanged',
        );
        self::assertSame(
            'Nocturne',
            SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('phlix-dark', 8))->currentTheme,
            'an unknown fossil falls back to the Nocturne default',
        );
        // The form carries the same normalised value (what the Select shows).
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('nocturne', 8));
        self::assertSame('Nocturne', $screen->form->getString('theme'));
    }

    // ---- submit --------------------------------------------------------

    public function testSubmitEmitsSettingsSavedWithTheCurrentValues(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));

        // Tab to the interval input, then Enter submits the (pre-filled) values.
        $screen = $this->toInterval($screen);
        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(SettingsSavedMsg::class, $msg);
        // [S-console-once-19] The Msg now carries the WIRE VALUE (canonical id
        // for known themes), not the display name — the PUT needs the id.
        self::assertSame('daylight', $msg->themeId);
        self::assertSame(8, $msg->slideshowInterval);
        self::assertInstanceOf(SettingsScreen::class, $next);
        self::assertNull($next->error);
    }

    public function testAnUnknownSubmittedThemeFallsBackToTheCurrentTheme(): void
    {
        // A form whose theme Select offers a value that is NOT a real preset
        // (e.g. a stale option). On submit, resolveThemeSelection() must fall
        // back to the current theme rather than persisting the bogus name.
        $form = Form::new(
            Select::new('theme')->withTitle('Theme')->withOptions('Bogus'),
            Input::new('slideshow')->withTitle('Photo slideshow interval (seconds)')->withValue('8'),
        );
        $screen = new SettingsScreen($form, 'Midnight', 8, $this->makeAuthStore(), $this->makeConfig('Midnight', 8));

        $screen = $this->toInterval($screen);
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        $msg = $cmd();
        self::assertInstanceOf(SettingsSavedMsg::class, $msg);
        self::assertSame('midnight', $msg->themeId, 'an unknown submitted theme falls back to the current theme (wire id) [S-console-once-19]');
        self::assertSame(8, $msg->slideshowInterval);
    }

    // [S-console-once-19 / phlix-console-once-026] NEVER-CLOBBER PIN: a server-
    // stored theme slug the presets do not know must survive a settings save
    // untouched — the clobber is what this step exists to kill. It lands red on
    // the pre-fix code: the untouched picker submits the seeded 'Nocturne'
    // display name and the raw slug is overwritten.
    public function testAnUnknownServerThemeSurvivesAnUntouchedSubmit(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('emerald-abyss', 8));
        // The picker honestly seeds the Nocturne fallback (unknown to presets).
        self::assertSame('Nocturne', $screen->currentTheme);

        $screen = $this->toInterval($screen);
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        $msg = $cmd();
        self::assertInstanceOf(SettingsSavedMsg::class, $msg);
        self::assertSame('emerald-abyss', $msg->themeId, 'an unknown server theme slug rides the save verbatim — never clobbered with a built-in id');
        self::assertSame(8, $msg->slideshowInterval);
    }

    public function testSelectingADifferentThemeFromAnUnknownSeedSendsThatId(): void
    {
        // Same unknown seed, but the user CHOOSES a real option: the never-clobber
        // arm binds only to an untouched submit — a deliberate change wins.
        // [S-console-once-19]
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('emerald-abyss', 8));
        self::assertSame('Nocturne', $screen->currentTheme);

        // Focus rests on the theme Select; Down moves Nocturne -> Daylight.
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        $screen = $this->toInterval($screen);
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        $msg = $cmd();
        self::assertInstanceOf(SettingsSavedMsg::class, $msg);
        self::assertSame('daylight', $msg->themeId, 'a touched selection sends its canonical id, not the unknown seed');
    }

    public function testCatalogArrivalReseedsThePickerAndTheKnownSlugRoundTrips(): void
    {
        // The init fetch resolves the catalogue onto Theme's merged list; the
        // screen rebuilds so the raw slug becomes a FIRST-CLASS option (display
        // 'Emerald Abyss'), the wire value rides untouched, and an untouched
        // submit now round-trips the slug through the KNOWN path.
        // [phlix-console-once-026, S-console-once-19]
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('emerald-abyss', 8));
        self::assertSame('Nocturne', $screen->currentTheme, 'before the catalogue lands the seed is an honest fallback');

        // Mirrors the init IO callback's real-world ordering: the catalogue is
        // merged onto Theme BEFORE the Msg reaches the screen's reducer (the
        // reducer itself stays effect-free). [S-console-once-19]
        Theme::setServerCatalog([['id' => 'emerald-abyss', 'name' => 'Emerald Abyss']]);

        [$next] = $screen->update(new ThemeCatalogLoadedMsg([['id' => 'emerald-abyss', 'name' => 'Emerald Abyss']]));
        self::assertInstanceOf(SettingsScreen::class, $next);
        // [S-shell-020] The ghost row is FIRST-CLASS for the wire but visibly
        // disabled in the picker: its label carries the localized plugin marker.
        self::assertSame(
            Lang::t('theme.picker_disabled', ['name' => 'Emerald Abyss']),
            $next->currentTheme,
            'the arrival re-seeds the picker onto the catalogue entry, shown as a disabled row',
        );
        self::assertStringContainsString('Emerald Abyss', $next->view(), 'the picker offers the server theme');
        self::assertStringContainsString('plugin theme', $next->view(), 'the row discloses it cannot be rendered here [S-shell-020]');
        self::assertSame('emerald-abyss', $next->wireTheme, 'recognition never rewrites the wire value');
        self::assertContains(['id' => 'emerald-abyss', 'name' => 'Emerald Abyss'], Theme::serverCatalogEntries());

        $next = $this->toInterval($next);
        [, $cmd] = $next->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd();
        self::assertInstanceOf(SettingsSavedMsg::class, $msg);
        self::assertSame('emerald-abyss', $msg->themeId, 'the catalogued slug round-trips its canonical id');
    }

    public function testAnUntouchedSubmitRoundTripsACatalogueRowNamedLikeABuiltIn(): void
    {
        // [S-console-once-19 fix1, phlix-console-once-026] The name-collision
        // seal: server plugin theme names are free-form, so a catalogue row may
        // carry a BUILT-IN's display name ('Nocturne' with id 'acme-nocturne').
        // The picker would show two indistinguishable rows; an untouched submit
        // from the 'acme-nocturne' seed must round-trip the SEED'S OWN id — the
        // first-by-name built-in match silently rewrites it to 'nocturne',
        // exactly the clobber this law exists to forbid.
        Theme::setServerCatalog([['id' => 'acme-nocturne', 'name' => 'Nocturne']]);

        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('acme-nocturne', 8));
        self::assertSame(
            Lang::t('theme.picker_disabled', ['name' => 'Nocturne']),
            $screen->currentTheme,
            'the seed display collides with the built-in label; the disabled marker is what tells the rows apart [S-shell-020]',
        );
        self::assertSame('acme-nocturne', $screen->wireTheme, 'the wire rides untouched');

        $screen = $this->toInterval($screen);
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd();
        self::assertInstanceOf(SettingsSavedMsg::class, $msg);
        self::assertSame('acme-nocturne', $msg->themeId, 'an untouched submit round-trips the seed own id, never the collision-matched built-in');
    }

    // ---- ghost rows render disabled and disclose on selection [S-shell-020] --

    public function testACatalogueRowRendersVisuallyDisabledInThePicker(): void
    {
        // The finding: Theme::all() merged server-catalog entries as rows with
        // a null palette — selectable, but selecting one repainted the Nocturne
        // look with nothing saying why. Such a row now carries the localized
        // disabled marker in its picker label.
        Theme::setServerCatalog([['id' => 'acme-noir', 'name' => 'Acme Noir']]);

        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('midnight', 8));
        $view = $screen->view();

        self::assertStringContainsString('Acme Noir', $view, 'the server theme is still offered');
        self::assertStringContainsString('plugin theme', $view, 'and is marked disabled at the render site [S-shell-020]');
        // The built-in trio keeps its bare display names — the marker is a
        // catalogue-row-only change.
        self::assertStringContainsString('Midnight', $view);
    }

    public function testSelectingAGhostRowCarriesItsDisabledLabelAndItsId(): void
    {
        // The picker hands the LABEL, the wire carries the ghost row's own id:
        // visible-disabled and round-trip-correct are the two arms of the same
        // law. Seed on Midnight (index 2), Down onto the ghost row (index 3).
        Theme::setServerCatalog([['id' => 'acme-noir', 'name' => 'Acme Noir']]);

        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('midnight', 8));
        [$screen] = $screen->update(new KeyMsg(KeyType::Down));

        $screen = $this->toInterval($screen);
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd();
        self::assertInstanceOf(SettingsSavedMsg::class, $msg);
        self::assertSame('acme-noir', $msg->themeId, 'a deliberately selected ghost row round-trips its own slug');
    }

    public function testAnUntouchedGhostSeedKeepsItsSlugAndDisclosesOnResolve(): void
    {
        // Seed directly ON the catalog row: the picker shows it disabled, the
        // untouched submit keeps its slug verbatim (never-clobber law), and
        // resolving the selection for render forces the plugin-only
        // disclosure instead of the silent no-op [S-shell-020].
        Theme::setServerCatalog([['id' => 'acme-noir', 'name' => 'Acme Noir']]);

        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('acme-noir', 8));
        self::assertSame(
            Lang::t('theme.picker_disabled', ['name' => 'Acme Noir']),
            $screen->currentTheme,
            'a catalog seed seeds the picker on the disabled-labelled row, not on a Nocturne look-alike',
        );
        self::assertSame('acme-noir', $screen->wireTheme, 'the wire rides untouched');

        $screen = $this->toInterval($screen);
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $cmd();
        self::assertInstanceOf(SettingsSavedMsg::class, $msg);
        self::assertSame('acme-noir', $msg->themeId, 'the untouched ghost seed saves its own slug');

        // The apply seam (App::applySettings) resolves the saved id through
        // byName(); the disclosure arm is pinned there and at the Theme unit
        // level (ThemeTest) — here the screen-level leg: re-seeding through
        // the same resolve records the id.
        Theme::byName('acme-noir');
        self::assertSame('acme-noir', Theme::lastFallbackId(), 'selecting a recognized ghost row records the plugin-only disclosure');
        self::assertStringContainsString('acme-noir', (string) Theme::fallbackDisclosure());
    }

    public function testSubmitWithAnEditedIntervalSavesTheNewValue(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Midnight', 4));
        $screen = $this->toInterval($screen);
        // Clear the pre-filled "4" and type a new value.
        $screen = $this->backspace($screen, 1);
        $screen = $this->type($screen, '30');

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        $msg = $cmd();
        self::assertInstanceOf(SettingsSavedMsg::class, $msg);
        // [S-console-once-19] 'Midnight' is the legacy-known seeded wire → its id.
        self::assertSame('midnight', $msg->themeId, 'the theme round-trips as its wire id');
        self::assertSame(30, $msg->slideshowInterval);
    }

    // ---- bad interval re-prompts ---------------------------------------

    public function testZeroIntervalRePromptsWithAnErrorAndNoSave(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Nocturne', 4));
        $screen = $this->toInterval($screen);
        $screen = $this->backspace($screen, 1); // clear "4"
        $screen = $this->type($screen, '0');

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(SettingsScreen::class, $next);
        self::assertNotNull($next->error, 'an out-of-range interval re-prompts with an error');
        if ($cmd !== null) {
            self::assertNotInstanceOf(SettingsSavedMsg::class, $cmd());
        }
        self::assertStringContainsString('300', $next->view(), 'the error names the valid range');
    }

    public function testNonNumericIntervalRePromptsWithAnErrorAndNoSave(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Nocturne', 4));
        $screen = $this->toInterval($screen);
        // Append letters to the pre-filled "4" → "4abc" is non-numeric.
        $screen = $this->type($screen, 'abc');

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(SettingsScreen::class, $next);
        self::assertNotNull($next->error);
        if ($cmd !== null) {
            self::assertNotInstanceOf(SettingsSavedMsg::class, $cmd());
        }
    }

    public function testTooHighIntervalRePromptsWithAnErrorAndNoSave(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Nocturne', 4));
        $screen = $this->toInterval($screen);
        $screen = $this->backspace($screen, 1); // clear "4"
        $screen = $this->type($screen, '5000');

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(SettingsScreen::class, $next);
        self::assertNotNull($next->error);
        if ($cmd !== null) {
            self::assertNotInstanceOf(SettingsSavedMsg::class, $cmd());
        }
    }

    // ---- esc / abort ---------------------------------------------------

    public function testEscCancelsWithNavigateBackAndNoSave(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Escape));

        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(NavigateBackMsg::class, $msg);
        self::assertNotInstanceOf(SettingsSavedMsg::class, $msg, 'Esc never saves');
        self::assertNotInstanceOf(QuitMsg::class, $msg, 'the screen substitutes nav for the form quit');
    }

    // ---- resize --------------------------------------------------------

    public function testResizeUpdatesDimensionsAndKeepsValues(): void
    {
        [$next] = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8))->update(new WindowSizeMsg(120, 40));

        self::assertInstanceOf(SettingsScreen::class, $next);
        self::assertSame(120, $next->cols);
        self::assertSame(40, $next->rows);
        self::assertSame('Daylight', $next->currentTheme);
        self::assertSame(8, $next->currentInterval);
    }

    // ---- themed --------------------------------------------------------

    public function testIsThemedAndRendersTheAccentBrandUnderAColourTheme(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));

        self::assertInstanceOf(Themed::class, $screen);
        // Under Nocturne (the default) the ` Phlix ` brand is plain (the Select's
        // own reverse-video highlight is unrelated to the theme); under Midnight
        // the brand is accent-wrapped — proof the screen threads its theme into
        // the chrome header.
        self::assertStringContainsString(' Phlix  ·  Settings', $screen->view(), 'the default brand carries no accent SGR');
        $midnight = $screen->withTheme(Theme::midnight());
        self::assertMatchesRegularExpression('/\e\[[0-9;]*m Phlix \e\[0m/', $midnight->view(), 'the brand is accent-wrapped under Midnight');
    }

    // ---- L / S key handlers --------------------------------------------

    public function testLKeyEmitsRequestLogoutMsg(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'l'));

        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(RequestLogoutMsg::class, $msg);
    }

    public function testSKeyEmitsOpenServersMsg(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 's'));

        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(OpenServersMsg::class, $msg);
    }

    // [phlix-console-once-025, S-console-once-18] the devices arm: 'd'/'D' opens
    // the sign-in devices screen (the palette reaches it too — pinned by the
    // DeviceSessionsScreenTest + AppDispatchMapTest arms). The letter obeys the
    // same capture-text law as l/s: while a text field has focus it types.

    public function testDKeyEmitsOpenDeviceSessionsMsg(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'd'));

        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(OpenDeviceSessionsMsg::class, $msg);
    }

    public function testUppercaseDKeyEmitsOpenDeviceSessionsMsgLikeTheHintAdvertises(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'D'));

        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(OpenDeviceSessionsMsg::class, $msg, 'uppercase D must open devices, not fall through');
    }

    public function testTheStatusHintAdvertisesTheDevicesShortcut(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));

        self::assertStringContainsString('D  devices', $screen->view(), 'the footer prints the devices key the handler accepts');
    }

    public function testDShortcutDoesNotInterceptWhileTheSlideshowFieldIsFocused(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Nocturne', 4));
        $screen = $this->toInterval($screen);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        $msg = $cmd !== null ? $cmd() : null;
        self::assertNotInstanceOf(OpenDeviceSessionsMsg::class, $msg, "'d' while editing must type, not open devices");
    }

    // [review console__a11y critical 1] The status hint advertises the UPPERCASE
    // 'L'/'S' (like BrowseScreen advertises 'H'/'P' for its h/H, p/P pairs), but
    // the handler only accepted the lowercase rune — pressing the advertised key
    // fell through to the form and did nothing. The hint is the app's own
    // instruction; what it prints must be what the screen accepts.

    public function testUppercaseLKeyEmitsRequestLogoutMsgLikeTheHintAdvertises(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'L'));

        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(RequestLogoutMsg::class, $msg, 'uppercase L must log out, not fall through');
    }

    public function testUppercaseSKeyEmitsOpenServersMsgLikeTheHintAdvertises(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'S'));

        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(OpenServersMsg::class, $msg, 'uppercase S must open servers, not fall through');
    }

    public function testTheStatusHintAdvertisesTheUppercasePairTheHandlerAccepts(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));

        $view = $screen->view();

        self::assertStringContainsString('L  sign out', $view, 'the hint prints the uppercase key');
        self::assertStringContainsString('S  servers', $view, 'both cases are handled');
    }

    // [review console__a11y M-CONSOLE-05] The l/s shortcuts intercepted the
    // lowercase keys BEFORE the form, so 'l' and 's' could never be typed into
    // the slideshow interval field — a screen-level violation of the repo's own
    // capture-text law (App honors it for '/' and ':' while a screen captures
    // text). While a text field has focus, printable characters belong to it;
    // the shortcuts keep working everywhere else (the resting-focus and
    // uppercase-pair tests above pin the other side of the law).

    public function testLowercaseShortcutsDoNotInterceptWhileTheSlideshowFieldIsFocused(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Nocturne', 4));
        $screen = $this->toInterval($screen);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'l'));
        $msg = $cmd !== null ? $cmd() : null;
        self::assertNotInstanceOf(RequestLogoutMsg::class, $msg, "'l' while editing must type, not log out");

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 's'));
        $msg = $cmd !== null ? $cmd() : null;
        self::assertNotInstanceOf(OpenServersMsg::class, $msg, "'s' while editing must type, not open servers");
    }

    public function testShortcutLettersLandInTheSlideshowFieldValueWhileEditing(): void
    {
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Nocturne', 4));
        $screen = $this->toInterval($screen);
        $screen = $this->type($screen, 'ls');

        // Strip styling: the focused input renders the cursor as SGR, never as
        // inserted text, so the bare value reads '4ls'.
        $plain = (string) preg_replace('/\e\[[0-9;?]*[mH]|\e\][^\a]*\a/', '', $screen->view());

        self::assertStringContainsString('4ls', $plain, 'both shortcut letters must reach the field value');
    }

    public function testUppercaseShortcutIsTextWhileEditingAndALiveShortcutAtRest(): void
    {
        // Uppercase follows the same capture-text law: shift produces a printable
        // rune, so while the Input is focused 'L' is content, not a command. The
        // a11y critical-1 advertised-pair law (testUppercaseLKeyEmitsRequestLogoutMsg)
        // pins that the very same key still fires at rest on the Select.
        $screen = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Nocturne', 4));
        $screen = $this->toInterval($screen);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'L'));
        $msg = $cmd !== null ? $cmd() : null;
        self::assertNotInstanceOf(RequestLogoutMsg::class, $msg, "'L' while editing must type, not log out");

        $rested = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Nocturne', 4));
        [, $cmd] = $rested->update(new KeyMsg(KeyType::Char, 'L'));
        self::assertInstanceOf(\Closure::class, $cmd);
        self::assertInstanceOf(RequestLogoutMsg::class, $cmd(), 'at rest the advertised uppercase shortcut stays live');
    }

    /**
     * Resolve an init Cmd the way the App driver does: a BatchMsg explodes
     * into its children, an AsyncCmd's promise is drained. FakeTransport
     * resolves synchronously, so no Loop::run is needed to settle it.
     */
    private function settleInit(?\Closure $cmd): ?Msg
    {
        if ($cmd === null) {
            return null;
        }

        $result = $cmd();

        if ($result instanceof BatchMsg) {
            foreach ($result->cmds as $child) {
                $msg = $this->settleInit($child instanceof \Closure ? $child : null);

                if ($msg !== null) {
                    return $msg;
                }
            }

            return null;
        }

        if ($result instanceof AsyncCmd) {
            $settled = null;
            $result->promise->then(static function (mixed $value) use (&$settled): void {
                $settled = $value instanceof Msg ? $value : null;
            });

            return $settled;
        }

        return $result instanceof Msg ? $result : null;
    }

    public function testServerPlaybackPrefsRenderAsReadOnlyRowsWhenPresent(): void
    {
        // The Settings screen DISCLOSES the server's playback rows the same
        // way it discloses the server line — read-only text, never editors
        // [phlix-console-once-031, S-console-once-24].
        $plain = SettingsScreen::create($this->makeAuthStore(), $this->makeConfig('Daylight', 8));
        self::assertStringNotContainsString(
            'Server playback preferences',
            $plain->view(),
            'an unwired screen with no prefs discloses nothing it does not have'
        );

        $shown = new SettingsScreen(
            $plain->form,
            'Daylight',
            8,
            $this->makeAuthStore(),
            $this->makeConfig('Daylight', 8),
            null,
            80,
            24,
            ['subtitle_mode' => 'only_foreign', 'preferred_audio_language' => 'en', 'preferred_subtitle_language' => 'es']
        );
        $view = $shown->view();

        self::assertStringContainsString('Server playback preferences', $view, 'the heading names the block');
        self::assertStringContainsString('Subtitle mode: only_foreign', $view);
        self::assertStringContainsString('Preferred audio: en', $view);
        self::assertStringContainsString('Preferred subtitles: es', $view);
    }

    public function testWiredApiClientFetchesPlaybackPreferencesOnInit(): void
    {
        // With the App-wired api, opening Settings performs ONE prefs read
        // and the resolved values feed the disclosure rows [S-console-once-24].
        // [S-console-once-19] The theme catalogue rides the same init batch, so
        // the screen now issues TWO reads — prefs first, then the catalogue.
        $transport = (new FakeTransport())
            ->json(200, $this->playbackPrefsBody('on', 'en', 'ja'))
            ->json(200, ['themes' => [['id' => 'nocturne', 'name' => 'Nocturne'], ['id' => 'emerald-abyss', 'name' => 'Emerald Abyss']]]);
        $screen = SettingsScreen::create(
            $this->makeAuthStore(),
            $this->makeConfig('Daylight', 8),
            api: new ApiClient('https://srv', $transport)
        );

        // [S-console-once-19] Drain EVERY init child (settleInit returns the
        // first Msg) so both reads actually hit the transport.
        $batch = ($screen->init())();
        self::assertInstanceOf(BatchMsg::class, $batch);
        $msg = null;
        foreach ($batch->cmds as $child) {
            $settled = $this->settleInit($child instanceof \Closure ? $child : null);
            if ($settled !== null && $msg === null) {
                $msg = $settled;
            }
        }
        self::assertInstanceOf(PlaybackPrefsLoadedMsg::class, $msg, 'the init Cmd resolves to the prefs Msg');

        [$settled] = $screen->update($msg);
        $view = $settled->view();

        self::assertStringContainsString('Subtitle mode: on', $view);
        self::assertStringContainsString('Preferred subtitles: ja', $view);
        self::assertSame(2, $transport->requestCount(), 'opening Settings reads prefs + theme catalogue, exactly once each [S-console-once-19]');
        self::assertStringEndsWith('/api/v1/users/me/settings', $transport->requestAt(0)['url']);
        self::assertStringEndsWith('/api/v1/themes', $transport->requestAt(1)['url']);
    }

    public function testThemeCatalogueFetchFailureDegradesToTheBuiltInOnlyPicker(): void
    {
        // The honest degrade: a failing catalogue read settles to nothing, the
        // picker keeps the built-in trio, and the frame never crashes.
        // [phlix-console-once-026, S-console-once-19]
        $transport = (new FakeTransport())
            ->json(200, $this->playbackPrefsBody('on', 'en', 'ja'))
            ->fail(new \RuntimeException('themes endpoint down'));
        $screen = SettingsScreen::create(
            $this->makeAuthStore(),
            $this->makeConfig('Daylight', 8),
            api: new ApiClient('https://srv', $transport)
        );

        $settled = [];
        $batch = ($screen->init())();
        self::assertInstanceOf(BatchMsg::class, $batch);
        foreach ($batch->cmds as $child) {
            $m = $this->settleInit($child instanceof \Closure ? $child : null);
            if ($m !== null) {
                $settled[] = $m;
            }
        }
        $types = array_map(static fn (Msg $m): string => $m::class, $settled);
        self::assertContains(PlaybackPrefsLoadedMsg::class, $types, 'the prefs arm still lands beside a dead catalogue fetch');
        self::assertNotContains(ThemeCatalogLoadedMsg::class, $types, 'the failing fetch emits no catalogue Msg');

        [$next] = $screen->update(new ThemeCatalogLoadedMsg([]));
        self::assertInstanceOf(SettingsScreen::class, $next);
        $view = $next->view();
        self::assertStringContainsString('Nocturne', $view);
        self::assertStringNotContainsString('Emerald', $view, 'with an empty catalogue the picker stays built-in-only');
    }

    /**
     * @return array<string,mixed>
     */
    private function playbackPrefsBody(string $mode, string $audio, string $subtitle): array
    {
        return ['settings' => [
            'subtitle_mode' => $mode,
            'preferred_audio_language' => $audio,
            'preferred_subtitle_language' => $subtitle,
        ]];
    }
}
