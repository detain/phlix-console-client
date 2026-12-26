<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\I18n;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Screen\CastScreen;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Screen\ServerScreen;
use Phlix\Console\Screen\ServersScreen;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;

/**
 * Tests for the i18n translation system.
 *
 * @see Lang
 * @see T
 */
final class TranslatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Reset T's global state before each test to ensure clean state.
        T::reset();
    }

    public function testUnderscoreReturnsTranslatedString(): void
    {
        // The underscore method is an alias for t() with no params.
        $result = Lang::_('recommendations.title');

        self::assertSame('For You', $result);
    }

    public function testTWithKeyReturnsTranslatedString(): void
    {
        $result = Lang::t('recommendations.title');

        self::assertSame('For You', $result);
    }

    public function testTWithInterpolation(): void
    {
        // The 'detail.more_cast' key has a {count} placeholder.
        $result = Lang::t('detail.more_cast', ['count' => 5]);

        self::assertSame('  +5 more', $result);
    }

    public function testUnderscoreWithUnknownKeyReturnsFullKey(): void
    {
        // Unknown keys fall back to returning the full key (including namespace prefix).
        // This is by design - it makes missing translations visible rather than silent.
        $result = Lang::_('nonexistent.key');

        self::assertSame('phlix.nonexistent.key', $result);
    }

    public function testTDetectsLocaleFromEnvironment(): void
    {
        // T::detect() reads from environment variables.
        $locale = T::detect();

        // It should be normalized (lowercase, no encoding suffix).
        self::assertMatchesRegularExpression('/^[a-z-]+$/', $locale);
    }

    public function testSetLocaleChangesActiveLocale(): void
    {
        T::setLocale('en');

        self::assertSame('en', T::locale());
    }

    public function testLangNamespaceIsRegistered(): void
    {
        // Registering the same namespace twice is idempotent.
        // Calling t() with a valid key should return the translated string.
        $result = Lang::t('recommendations.title');
        self::assertSame('For You', $result);
    }

    /**
     * [CU-046: review console__srphp #8] The hot-path question in one test:
     * Lang::t() re-arms T::register() on every call. That LOOKS like waste but is
     * the recovery contract — T::reset() (what this suite's setUp runs, and what
     * any translator-recovery path uses) wipes the namespace table, cache and
     * locale together. A bool-memo or boot-registered fast path would skip the
     * re-arm after a reset and every later lookup would silently degrade to raw
     * keys. This pins the self-heal: translate, reset, translate AGAIN — still
     * translated. Mutating the per-call arm into a memo reddens exactly here.
     */
    public function testRegistrationSurvivesAResetOfTheTranslatorState(): void
    {
        self::assertSame('For You', Lang::t('recommendations.title'));

        T::reset();

        self::assertSame(
            'For You',
            Lang::t('recommendations.title'),
            'after a full translator reset the next Lang::t() must re-register and translate,'
                . ' not fall back to the raw key — the per-call arm is load-bearing'
        );
    }

    public function testRecommendationsScreenKeysExist(): void
    {
        // Verify all RecommendationsScreen translation keys are accessible.
        self::assertSame('For You', Lang::t('recommendations.title'));
        self::assertSame('q/Esc  back      ↑↓  navigate      ↵  open      x  dismiss', Lang::t('recommendations.hint'));
        self::assertSame('Your session expired. Please sign in again.', Lang::t('auth.session_expired'));
        self::assertSame('Could not load the recommendations.', Lang::t('recommendations.load_failed'));
        self::assertSame('Loading recommendations…', Lang::t('recommendations.loading'));
        self::assertNotEmpty(Lang::t('recommendations.empty'));
        self::assertSame('Could not dismiss the recommendation.', Lang::t('recommendations.dismiss_failed'));
    }

    public function testDetailScreenKeysExist(): void
    {
        // Verify all DetailScreen translation keys are accessible.
        self::assertSame('Your session expired. Please sign in again.', Lang::t('auth.session_expired'));
        self::assertSame('▶  This title has no playable source.', Lang::t('detail.play_notice'));
        // Drift triplet [review console__writer #15 / CU-039]: the one raw src
        // copy of this sentence is PlayerScreen's const (the copy that used to
        // bypass the catalog). Catalog value and const are pinned together —
        // if either moves alone, this reddens.
        self::assertSame('▶  ' . PlayerScreen::NO_PLAYABLE_SOURCE, Lang::t('detail.play_notice'));
        self::assertNotEmpty(Lang::t('detail.hint'));
        self::assertNotEmpty(Lang::t('detail.container_hint'));
        self::assertNotEmpty(Lang::t('detail.loading_hint'));
        self::assertSame('Loading…', Lang::t('detail.loading'));
        self::assertSame('No synopsis available.', Lang::t('detail.no_synopsis'));
        self::assertSame('More Like This', Lang::t('detail.more_like_this'));
        self::assertSame('Cast', Lang::t('detail.cast_label'));
        self::assertSame('Directed by ', Lang::t('detail.directed_by'));
        self::assertSame('  +{count} more', Lang::t('detail.more_cast'));
        self::assertSame('season', Lang::t('detail.season_one'));
        self::assertSame('episode', Lang::t('detail.episode_one'));
        self::assertSame('item', Lang::t('detail.item_one'));
    }

    public function testFilterBarKeysExist(): void
    {
        // Verify all FilterBar translation keys are accessible.
        self::assertSame('(type to filter)', Lang::t('filter.search_placeholder'));
        self::assertSame('Search: ', Lang::t('filter.search_label'));
        self::assertSame('Sort: ', Lang::t('filter.sort_label'));
        self::assertSame('Order: ', Lang::t('filter.order_label'));
        self::assertSame('asc', Lang::t('filter.order_asc'));
        self::assertSame('desc', Lang::t('filter.order_desc'));
    }

    public function testTheScreensPart4SentenceConstsPairWithTheirCatalogKeys(): void
    {
        // Drift triplets [S-screens-23d, finding screens-003]: these five
        // sentences keep a single raw src home (the UserSentenceSingleSource
        // law pins the occurrence count at exactly one); every display use
        // site now resolves through the catalog key paired here. If the const
        // or the catalog value moves alone, this reddens.
        self::assertSame(ServerScreen::EMPTY_URL_ERROR, Lang::t('server.url_prompt'));
        self::assertSame(ServersScreen::CANNOT_REMOVE_ACTIVE, Lang::t('servers.remove_active_refused'));
        self::assertSame(PlayerScreen::NO_PLAYABLE_SOURCE, Lang::t('player.no_playable_source'));
        self::assertSame(PlayerScreen::PREPARE_FAILED, Lang::t('player.prepare_failed'));
        self::assertSame(CastScreen::RESCAN_PROMPT, Lang::t('cast.rescan_prompt'));
    }

    public function testTheScreensPart4TokenKeysInterpolateTheirDeclaredPlaceholders(): void
    {
        // [S-screens-23d] The interpolated prose minted by this step resolves
        // every declared placeholder in the ACTIVE locale's value — a locale
        // file that drops or renames a token falls back to the raw {brace}.
        foreach (['en', 'de', 'es', 'fr', 'it', 'ja', 'pt-br'] as $locale) {
            T::reset();
            T::setLocale($locale);

            self::assertStringNotContainsString('{name}', Lang::t('cast.launch_prompt', ['name' => 'X']));
            self::assertStringNotContainsString('{device}', Lang::t('cast.casting_to', ['device' => 'Y']));
            self::assertStringNotContainsString(
                '{count}',
                Lang::t('invite_links.multi_server_hub', ['count' => 3]),
            );
            $banner = Lang::t('player.up_next_banner_many', ['title' => 'T', 'seconds' => 7]);
            self::assertStringNotContainsString('{title}', $banner);
            self::assertStringNotContainsString('{seconds}', $banner);
            self::assertStringNotContainsString('{position}', Lang::t('player.resumed_from', ['position' => '1:02']));
        }

        T::reset();
    }
}
