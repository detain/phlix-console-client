<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pins the README intro's command-palette navigation list to the actions the
 * App actually ships (phlix-console-once-027).
 *
 * The intro claims the palette is "wired to every top-level screen"; this pin
 * keeps that honest: every destination named between the palette paragraph's
 * markers must resolve to a real palette action label (each Lang::t('palette.*')
 * key in src/App.php to its resources/lang/en.php value) — the same token walk
 * tests/Docs/ReadmeFeatureIntroDocsTest and tests/Docs/ScreenInventoryDocsTest
 * enforce over the shipped set. Item-scoped screens (Detail / Player / Cast)
 * are deliberately not claimed: casting still rides the detail screen's `c`
 * key, for which no App-side item context a palette action could target exists.
 */
final class CommandPaletteReadmeTest extends TestCase
{
    /** Start marker of the intro's palette navigation sentence. */
    private const README_START = 'one keypress to all of it';

    /** End marker of that sentence. */
    private const README_END = 'jump per library.';

    /** Destinations the finding [phlix-console-once-027] flagged as missing. */
    private const CURED_DESTINATIONS = ['Books', 'Audiobooks', 'Music Albums', 'Recommendations'];

    public function testEveryDestinationClaimedInThePaletteParagraphShipsAsAPaletteAction(): void
    {
        $missing = array_values(array_diff(self::claimedDestinations(), self::shippedActionLabels()));
        self::assertSame(
            [],
            $missing,
            'README claims palette navigation to destinations the palette does not ship ('
            . implode(', ', $missing) . ') — the phlix-console-once-027 gap class.',
        );
    }

    public function testTheCuredDestinationsAreBothClaimedAndShipped(): void
    {
        $claimed = self::claimedDestinations();
        $shipped = self::shippedActionLabels();

        foreach (self::CURED_DESTINATIONS as $destination) {
            self::assertContains(
                $destination,
                $claimed,
                'The README palette paragraph must advertise ' . $destination . ' (the docs promise it).',
            );
            self::assertContains(
                $destination,
                $shipped,
                'The command palette must ship a ' . $destination . ' action (phlix-console-once-027).',
            );
        }
    }

    public function testItemScopedCastIsNotClaimedAsAPaletteDestination(): void
    {
        self::assertNotContains(
            'Cast',
            self::claimedDestinations(),
            'Casting is item-scoped (the detail screen `c` key); the README must not claim '
            . 'a palette Cast action — soften the reach claim instead (phlix-console-once-027).',
        );
    }

    public function testTheIntroScopesThePaletteReachClaimToTopLevelScreens(): void
    {
        self::assertStringContainsString(
            'wired to every top-level screen',
            self::readme(),
            'The blanket "wired to every screen" claim is false while item-scoped screens '
            . 'exist; the bullet must say top-level (phlix-console-once-027).',
        );
    }

    public function testTheRouteTableDispatchesTheScreenOpenMessages(): void
    {
        $app = self::appSource();
        $routes = [
            'OpenBooksMsg' => 'openBooks',
            'OpenAudiobooksMsg' => 'openAudiobooks',
            'OpenMusicAlbumsMsg' => 'openMusicAlbums',
            'OpenRecommendationsMsg' => 'openRecommendations',
        ];
        foreach ($routes as $message => $method) {
            self::assertMatchesRegularExpression(
                '/' . $message . '::class => static fn \(App \$app, Msg \$msg\): array => \$app->' . $method . '\(\),/',
                $app,
                'src/App.php route table must dispatch ' . $message . ' to ' . $method . '().',
            );
        }
    }

    public function testStaticActionsShipsEachCuredActionLabelAndMessage(): void
    {
        $app = self::appSource();
        $pairs = [
            ['palette.books', 'OpenBooksMsg'],
            ['palette.audiobooks', 'OpenAudiobooksMsg'],
            ['palette.music_albums', 'OpenMusicAlbumsMsg'],
            ['palette.recommendations', 'OpenRecommendationsMsg'],
        ];
        foreach ($pairs as [$key, $message]) {
            self::assertMatchesRegularExpression(
                '/new PaletteAction\(Lang::t\(\'' . $key . '\'\), new ' . $message . '\(\)\),/',
                $app,
                'staticActions() must ship the ' . $key . ' action targeting ' . $message . '.',
            );
        }
    }

    /**
     * Bold destination tokens named between the README intro's palette
     * paragraph markers, with the per-library jump normalised to its label
     * prefix ('Go to <library>' -> 'Go to').
     *
     * @return list<string>
     */
    private static function claimedDestinations(): array
    {
        $readme = self::readme();
        $start = strpos($readme, self::README_START);
        $end = $start === false ? false : strpos($readme, self::README_END, $start);
        if ($start === false || $end === false) {
            throw new RuntimeException('README palette paragraph markers moved — update the test window.');
        }

        $window = str_replace("\n", ' ', substr($readme, $start, $end - $start + strlen(self::README_END)));
        if (!preg_match_all('/\*\*(.+?)\*\*/', $window, $matches)) {
            throw new RuntimeException('README palette paragraph names no bold destinations — scanner is broken.');
        }

        $claimed = [];
        foreach ($matches[1] as $token) {
            $token = trim((string) preg_replace('/\s+/', ' ', $token));
            if ($token === 'Go to <library>') {
                $token = 'Go to';
            }

            $claimed[] = $token;
        }

        return array_values(array_unique($claimed));
    }

    /**
     * Every palette action label shipped: each Lang::t('palette.*') key read
     * from src/App.php resolved through the English catalog ('Go to {name}'
     * arrives as the bare 'Go to' the README names).
     *
     * @return list<string>
     */
    private static function shippedActionLabels(): array
    {
        if (!preg_match_all("/Lang::t\('(palette\.[a-z_]+)'/", self::appSource(), $matches)) {
            throw new RuntimeException('src/App.php ships no palette labels — scanner is broken.');
        }

        /** @var array<string, mixed> $messages */
        $messages = require dirname(__DIR__, 2) . '/resources/lang/en.php';

        $labels = [];
        foreach (array_unique($matches[1]) as $key) {
            $value = $messages[$key] ?? null;
            if (!is_string($value)) {
                throw new RuntimeException('Palette key ' . $key . ' missing from resources/lang/en.php.');
            }

            $labels[] = $key === 'palette.go_to' ? str_replace(' {name}', '', $value) : $value;
        }

        return array_values($labels);
    }

    private static function readme(): string
    {
        $path = dirname(__DIR__, 2) . '/README.md';
        $readme = file_get_contents($path);
        if ($readme === false) {
            throw new RuntimeException('Cannot read ' . $path);
        }

        return $readme;
    }

    private static function appSource(): string
    {
        $path = dirname(__DIR__, 2) . '/src/App.php';
        $source = file_get_contents($path);
        if ($source === false) {
            throw new RuntimeException('Cannot read ' . $path);
        }

        return $source;
    }
}
