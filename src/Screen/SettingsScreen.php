<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Config\Config;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDeviceSessionsMsg;
use Phlix\Console\Msg\OpenServersMsg;
use Phlix\Console\Msg\PlaybackPrefsLoadedMsg;
use Phlix\Console\Msg\RequestLogoutMsg;
use Phlix\Console\Msg\SettingsSavedMsg;
use Phlix\Console\Msg\ThemeCatalogLoadedMsg;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Theme;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Field\Select;
use SugarCraft\Forms\Form;

/**
 * The Settings screen: a two-field sugar-forms form — a theme picker
 * (Nocturne / Daylight / Midnight) and the photo-slideshow interval (seconds) —
 * both PRE-FILLED with the user's current values. On submit it emits
 * {@see SettingsSavedMsg} (the App persists + applies the theme LIVE + pops back);
 * Esc cancels with NO save.
 *
 * Like {@see ServerScreen}, the embedded Form returns Cmd::quit() on submit /
 * abort (it is built to run as a standalone Program); this screen intercepts that
 * and substitutes its own navigation intent so the app doesn't exit. A blank /
 * unknown theme falls back to the current one; a non-numeric or out-of-range
 * interval re-prompts with an inline error (the form is rebuilt, keeping editing).
 * When the App wires an {@see ApiClient}, init() additionally fetches the
 * server's playback preferences and the frame surfaces them read-only
 * [phlix-console-once-031, S-console-once-24].
 *
 * The same wired init fetches the server's theme catalog
 * ({@see Theme::setServerCatalog()}) so the picker offers installed ui-theme
 * slugs, not just the built-in trio [phlix-console-once-026, S-console-once-19].
 * Alongside it lives the never-clobber law: the raw config wire value rides on
 * {@see $wireTheme}, and an untouched submit of a seed that came from the
 * Nocturne fallback (a theme the catalog does not know either) emits that raw
 * slug verbatim — the historic bug was the untouched picker saving 'nocturne'
 * back over the user's server-side plugin theme.
 */
final class SettingsScreen implements Model, Themed, HostsTextInput
{
    use SubscriptionCapable;
    use ThemedScreen;

    /** Floor / ceiling (seconds) for the photo-slideshow interval — mirrors Config. */
    private const INTERVAL_MIN = 1;
    private const INTERVAL_MAX = 300;

    public function __construct(
        public readonly Form $form,
        public readonly string $currentTheme,
        public readonly int $currentInterval,
        public readonly ?AuthStore $authStore,
        public readonly Config $config,
        public readonly ?string $error = null,
        public readonly int $cols = 80,
        public readonly int $rows = 24,
        /** @var array<string,string|null>|null */
        public readonly ?array $playbackPrefs = null,
        public readonly ?ApiClient $api = null,
        /**
         * The raw wire value (config->theme) this screen was seeded from: a
         * canonical id, a legacy display name, or a server slug the built-in
         * presets do not know. null means 'not carried' — the resolver falls
         * back to config->theme, so hand-built screens keep old behaviour.
         * [phlix-console-once-026, S-console-once-19]
         */
        public readonly ?string $wireTheme = null,
    ) {
    }

    public static function create(?AuthStore $authStore, Config $config, int $cols = 80, int $rows = 24, ?ApiClient $api = null): self
    {
        // The Select offers DISPLAY labels, but config->theme may hold a canonical
        // wire id ('midnight' — server-synced), a legacy display name, or a fossil
        // the presets do not know. Normalising through Theme::byName() (which
        // parses both forms and falls back to Nocturne) and reading its
        // pickerLabel() (catalogue ghost rows arrive suffixed as disabled
        // [S-shell-020]) guarantees the seeded selection always matches a real
        // option.
        $currentTheme = Theme::byName((string) ($config->theme ?? ''))->pickerLabel();

        return new self(
            self::buildForm($currentTheme, $config->slideshowInterval),
            $currentTheme,
            $config->slideshowInterval,
            $authStore,
            $config,
            null,
            $cols,
            $rows,
            null,
            $api,
            $config->theme,
        );
    }

    private static function buildForm(string $currentTheme, int $currentInterval): Form
    {
        return Form::new(
            Select::new('theme')
                ->withTitle(Lang::t('settings.theme_label'))
                ->withOptions(...array_map(static fn (Theme $t): string => $t->pickerLabel(), Theme::all()))
                ->withSelected($currentTheme),
            Input::new('slideshow')
                ->withTitle(Lang::t('settings.slideshow_label'))
                ->withValue((string) $currentInterval),
        );
    }

    public function init(): ?\Closure
    {
        $cmds = [];
        $formCmd = $this->form->init();
        if ($formCmd !== null) {
            $cmds[] = $formCmd;
        }
        // The App-wired client lets the frame disclose the server's playback
        // preferences read-only; a failing fetch settles to nothing [S-console-once-24].
        // The theme catalog fetch rides the same arm: built-ins ∪ server ui-theme
        // slugs in the picker, a failing fetch leaving the built-in-only world
        // (the honest degrade — no half-known theme list). [phlix-console-once-026, S-console-once-19]
        if ($this->api !== null) {
            $cmds[] = Cmd::promise(fn (): PromiseInterface => $this->api->getPlaybackPreferences()->then(
                static fn (array $prefs): Msg => new PlaybackPrefsLoadedMsg($prefs),
                static fn (\Throwable $failure): ?Msg => null,
            ));
            $cmds[] = Cmd::promise(fn (): PromiseInterface => $this->api->getThemes()->then(
                static function (array $entries): Msg {
                    Theme::setServerCatalog($entries);

                    return new ThemeCatalogLoadedMsg($entries);
                },
                static fn (\Throwable $failure): ?Msg => null,
            ));
        }
        if ($cmds === []) {
            return null;
        }

        return count($cmds) === 1 ? $cmds[0] : Cmd::batch(...$cmds);
    }

    public function update(Msg $msg): array
    {
        if ($msg instanceof PlaybackPrefsLoadedMsg) {
            return [new self(
                $this->form,
                $this->currentTheme,
                $this->currentInterval,
                $this->authStore,
                $this->config,
                $this->error,
                $this->cols,
                $this->rows,
                $msg->prefs,
                $this->api,
                $this->wireTheme,
            ), null];
        }

        // The server catalog arrived (already merged into Theme by the init IO
        // callback): rebuild the form so the picker actually offers the new
        // options, and re-seed the selection — a raw slug that was an unknown
        // fallback at create() is now a first-class option. The wire value
        // itself rides UNTOUCHED: recognition never rewrites it. [S-console-once-19]
        if ($msg instanceof ThemeCatalogLoadedMsg) {
            $wire = $this->wireValue();
            $display = $wire === '' ? $this->currentTheme : Theme::byName($wire)->pickerLabel();

            return [new self(
                self::buildForm($display, $this->currentInterval),
                $display,
                $this->currentInterval,
                $this->authStore,
                $this->config,
                $this->error,
                $this->cols,
                $this->rows,
                $this->playbackPrefs,
                $this->api,
                $this->wireTheme,
            ), null];
        }

        if ($msg instanceof WindowSizeMsg) {
            return [new self(
                $this->form,
                $this->currentTheme,
                $this->currentInterval,
                $this->authStore,
                $this->config,
                $this->error,
                $msg->cols,
                $msg->rows,
                $this->playbackPrefs,
                $this->api,
                $this->wireTheme,
            ), null];
        }

        // 'L'/'l' → log out (intercept before form sees it). The hint advertises
        // the uppercase pair, so both cases must land — the same h/H, p/P, s/S
        // law BrowseScreen follows [review console__a11y critical 1]. While the
        // user is editing a text field, though, printable characters belong to
        // that field — the capture-text law honored for '/' and ':' in App —
        // so lowercase l/s must reach the slideshow Input untouched
        // [review console__a11y M-CONSOLE-05].
        if (
            $msg instanceof KeyMsg && $msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt
            && ($msg->rune === 'l' || $msg->rune === 'L')
            && !$this->isEditingText()
        ) {
            return [$this, Cmd::send(new RequestLogoutMsg())];
        }

        // 'S'/'s' → open servers screen (same intercept-before-form law, same
        // text-editing exemption).
        if (
            $msg instanceof KeyMsg && $msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt
            && ($msg->rune === 's' || $msg->rune === 'S')
            && !$this->isEditingText()
        ) {
            return [$this, Cmd::send(new OpenServersMsg())];
        }

        // 'D'/'d' → open the sign-in devices screen [phlix-console-once-025]
        // (same intercept-before-form law, same text-editing exemption).
        if (
            $msg instanceof KeyMsg && $msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt
            && ($msg->rune === 'd' || $msg->rune === 'D')
            && !$this->isEditingText()
        ) {
            return [$this, Cmd::send(new OpenDeviceSessionsMsg())];
        }

        /** @var array{0: Form, 1: ?\Closure} $result sugar-forms' Form::update inherits Model's loose `:array` return, so narrow it. */
        $result = $this->form->update($msg);
        [$form, $cmd] = $result;

        // Esc / Ctrl-C cancels — no save, pop back to the previous screen.
        if ($form->isAborted()) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        if ($form->isSubmitted()) {
            [$displayTheme, $themeId] = $this->resolveThemeSelection($form->getString('theme'));
            $interval = $this->parseInterval($form->getString('slideshow'));
            if ($interval === null) {
                // Re-prompt (like ServerScreen's empty-URL re-prompt): rebuild the
                // form keeping the chosen theme + the user's interval-so-far display.
                $fresh = self::buildForm($displayTheme, $this->currentInterval);

                return [
                    new self($fresh, $displayTheme, $this->currentInterval, $this->authStore, $this->config, Lang::t('settings.slideshow_invalid'), $this->cols, $this->rows, $this->playbackPrefs, $this->api, $themeId),
                    $fresh->init(),
                ];
            }

            return [
                new self($form, $displayTheme, $interval, $this->authStore, $this->config, null, $this->cols, $this->rows, $this->playbackPrefs, $this->api, $themeId),
                Cmd::send(new SettingsSavedMsg($themeId, $interval)),
            ];
        }

        return [new self($form, $this->currentTheme, $this->currentInterval, $this->authStore, $this->config, $this->error, $this->cols, $this->rows, $this->playbackPrefs, $this->api, $this->wireTheme), $cmd];
    }

    /**
     * Is the focused form field a text-entry field? While it is, printable
     * characters belong to the field — the App's global `/` and `:` gate
     * asks exactly this through {@see HostsTextInput} [review console__a11y,
     * CU-007] (this screen does NOT blanket-capture via CapturesSlash; when
     * focus sits on the theme Select, the shortcuts stay live).
     */
    public function isEditingText(): bool
    {
        return $this->form->focusedField() instanceof Input;
    }

    public function view(): string
    {
        $lines = [Lang::t('settings.heading'), ''];

        // Show logged-in user info
        $currentUser = $this->authStore?->currentUser();
        if ($currentUser !== null) {
            $lines[] = '  ' . Lang::t('settings.logged_in_as', ['name' => $currentUser->username]);
        }

        // Show current server URL
        $activeServer = $this->config->activeServer();
        if ($activeServer !== null) {
            $lines[] = '  ' . Lang::t('settings.server_line', ['url' => $activeServer->url]);
        }
        $lines[] = '';

        // Server playback preferences (S-console-once-24) — read-only rows;
        // the editable form below stays the local one. Absent/empty prefs
        // render nothing, exactly the historic frame.
        if ($this->playbackPrefs !== null) {
            $prefRows = [];
            foreach (
                [
                ['settings.playback_mode', 'subtitle_mode', 'mode'],
                ['settings.playback_audio', 'preferred_audio_language', 'audio'],
                ['settings.playback_subtitle', 'preferred_subtitle_language', 'subtitle'],
                ] as [$key, $pref, $param]
            ) {
                $value = $this->playbackPrefs[$pref] ?? null;
                if ($value !== null && $value !== '') {
                    $prefRows[] = '  ' . Lang::t($key, [$param => $value]);
                }
            }
            if ($prefRows !== []) {
                $lines[] = Lang::t('settings.playback_heading');
                foreach ($prefRows as $row) {
                    $lines[] = $row;
                }
                $lines[] = '';
            }
        }

        if ($this->error !== null) {
            $lines[] = '  ' . Chrome::errorLine($this->error, $this->cols, $this->theme());
            $lines[] = '';
        }
        $body = implode("\n", $lines) . $this->form->view();

        return Chrome::frame(Lang::t('settings.heading'), $body, Lang::t('settings.footer'), $this->cols, $this->rows, theme: $this->theme());
    }

    /**
     * The raw wire value this screen was seeded from (explicit carrier first,
     * config as fallback for hand-built screens).
     */
    private function wireValue(): string
    {
        return $this->wireTheme ?? (string) ($this->config->theme ?? '');
    }

    /**
     * Does the merged built-in ∪ catalog list recognize $wire? Side-effect-free
     * byName() twin (byName mutates the fallback recorder — not for probing).
     */
    private function isKnownWire(string $wire): bool
    {
        $needle = strtolower(trim($wire));
        if ($needle === '') {
            return false;
        }

        foreach (Theme::all() as $theme) {
            if ($theme->id === $needle || strtolower($theme->name) === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * The submitted selection's [display, wire] pair. The Select hands a DISPLAY
     * LABEL — the built-in presets' names unchanged, a server-catalogue ghost row
     * suffixed with the disabled marker [S-shell-020]; it maps to the canonical
     * id via the merged built-in ∪ catalog list —
     * EXCEPT the never-clobber arm: when the user submits the SEEDED selection
     * untouched, the seed's OWN wire value rides on. A raw slug no theme knows
     * (offline/failing/older server) is kept verbatim rather than overwritten
     * with a built-in id, and a catalog row that collides with a built-in
     * DISPLAY NAME (plugin names are free-form) still round-trips its own id
     * instead of losing to the first-by-name built-in match.
     * [phlix-console-once-026, S-console-once-19, S-console-once-19 fix1]
     *
     * @return array{string, string}
     */
    private function resolveThemeSelection(string $submitted): array
    {
        $wire = trim($this->wireValue());

        foreach (Theme::all() as $theme) {
            if ($theme->pickerLabel() === $submitted) {
                if ($submitted === $this->currentTheme) {
                    return [$theme->pickerLabel(), $wire === '' ? $theme->id : ($this->isKnownWire($wire) ? Theme::byName($wire)->id : $wire)];
                }

                return [$theme->pickerLabel(), $theme->id];
            }
        }

        $fallback = $this->isKnownWire($wire) ? Theme::byName($wire)->id : ($wire !== '' ? $wire : $this->labelToId($this->currentTheme));

        return [$this->currentTheme, $fallback];
    }

    /**
     * The id of the picker row currently labelled $label — the label-space
     * twin of {@see isKnownWire()} [S-shell-020]: a ghost row's suffixed
     * label is not parseable by byName() (the suffix is localized), so the
     * untouched-submit fallback resolves it through the merged list instead
     * of silently landing on the Nocturne id. No row matches only when the
     * label is stale; then Nocturne is the historic verdict.
     */
    private function labelToId(string $label): string
    {
        foreach (Theme::all() as $theme) {
            if ($theme->pickerLabel() === $label) {
                return $theme->id;
            }
        }

        return Theme::nocturne()->id;
    }

    /**
     * Parse the slideshow-interval entry: a numeric value inside [1, 300] is
     * accepted; a non-numeric or out-of-range entry returns null (the caller
     * re-prompts). Config clamps defensively too, but rejecting here lets the
     * user fix an obvious typo (e.g. "0" / "abc") rather than silently snapping.
     */
    private function parseInterval(string $value): ?int
    {
        $value = trim($value);
        if (!is_numeric($value)) {
            return null;
        }

        $seconds = (int) $value;
        if ($seconds < self::INTERVAL_MIN || $seconds > self::INTERVAL_MAX) {
            return null;
        }

        return $seconds;
    }
}
