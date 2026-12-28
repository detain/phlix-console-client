<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * [review console-screens-063 / S-screens-061] the screen-to-suite inventory guard.
 *
 * The finding: nothing pinned that a screen has a test AT ALL, so a new screen
 * could ship with zero coverage and CI stayed green. KeyHelpScreen is the proof
 * case (console-screens-028) - it landed with no suite and the gap survived
 * every audit until S-screens-026 owed it one. The estate already runs this
 * shape of census: AdminAuthErrorArmTest took a disk count of the admin screens
 * whose friendly arm was tested while the AuthError arm was not, then pinned the
 * missing arm for all of them in one file. This guard asks the question one
 * level up: does the screen have a suite in the first place?
 *
 * TWO LEGS, because the naming convention and the registry are two different
 * loopholes:
 *
 *  1. testEveryScreenClassHasItsOwnSuite - every concrete class declared under
 *     src/Screen/ whose name ends in `Screen` must have at least one test file
 *     named `<Class>...Test.php` anywhere under tests/. The suffix is this repo's
 *     naming law for a screen (docs/dev/client-console.md's "adding a screen"
 *     recipe, and the registry rows ScreenInventoryDocsTest pins), so this is the
 *     leg a contributor satisfies by following the guide.
 *  2. testEveryScreenAppRegistersHasItsOwnSuite - every screen class src/App.php
 *     actually instantiates must have such a suite, read from the same token
 *     shapes ScreenInventoryDocsTest::extractLiveScreenClasses() uses. This leg
 *     closes the loophole leg 1 leaves open: drop the suffix and you escape the
 *     name census, but you cannot escape being reachable.
 *
 * At this landing the two sets are identical (58 classes, 58 registry entries),
 * which is exactly the coincidence the second leg exists to keep from rotting.
 *
 * Non-vacuity is pinned from both ends, because a census that silently walks
 * nothing is the failure mode every other guard in this estate names: a measured
 * floor on each inventory, a positive control proving the walk really sees the
 * suite, and a planted-source control on EACH parser proving it still convicts a
 * screen that is there and still ignores the look-alikes (docblock prose, an
 * abstract base, an anonymous class, a `Foo::class` binding, a `->popScreen()`
 * helper) that would otherwise let either leg drift into noise.
 *
 * The concrete classes under src/Screen/ that do NOT end in `Screen` are out of
 * this census on purpose: the pending-action and create-flow value objects
 * (CollectionPendingAction, HistoryClearPendingAction, PlaylistPendingAction,
 * PlaylistCreateState, LiveTvEditSession, LiveTvPendingCreate, PairingWizard),
 * the grid helpers (GridSweep, RailStack, Ticket) and the enum LiveTvSection.
 * They are collaborators, not navigable surfaces, and the finding's claim is
 * about SCREENS shipping untested. Renaming one of them to end in `Screen` pulls
 * it into leg 1, which is the intended cost of the law.
 */
final class ScreenSuiteInventoryTest extends TestCase
{
    /** Where screens live. */
    private const SCREEN_SOURCE = 'src/Screen';

    /** Where their suites live. */
    private const TEST_SOURCE = 'tests';

    /** The registry: the only place a screen becomes reachable. */
    private const APP_SOURCE = 'src/App.php';

    /**
     * Measured census of concrete `*Screen` classes at this landing: 58. The
     * floor is the non-vacuity pin in the idiom of
     * ScreensNeverCarryRouteLiteralsTest::MIN_SCREEN_FILES - screens have only
     * ever been ADDED to this client, so a count that falls below this number
     * means the discovery broke, not that screens were retired.
     */
    private const MIN_SCREEN_CLASSES = 50;

    /**
     * Measured inventory of `*Test.php` basenames under tests/ at this landing:
     * 491. Same reasoning in the other direction: the suite only grows, so a
     * shrink means the walk stopped resolving, and an empty walk would make
     * every lookup below return nothing and pass.
     */
    private const MIN_TEST_FILES = 400;

    /**
     * Measured count of screen classes src/App.php instantiates: 58.
     */
    private const MIN_REGISTERED_SCREENS = 40;

    public function testEveryScreenClassHasItsOwnSuite(): void
    {
        $screens = self::screenClasses();

        self::assertGreaterThanOrEqual(
            self::MIN_SCREEN_CLASSES,
            count($screens),
            'the screen census collapsed - the guard below would pass on an empty list',
        );

        $orphans = [];
        foreach ($screens as $class) {
            if (self::suitesFor($class) === []) {
                $orphans[] = $class;
            }
        }

        self::assertSame(
            [],
            $orphans,
            'these screens ship with no suite at all. console-screens-063 was filed for '
            . 'exactly this gap (KeyHelpScreen landed untested); add <Class>Test.php: '
            . implode(', ', $orphans),
        );
    }

    public function testEveryScreenAppRegistersHasItsOwnSuite(): void
    {
        $registered = self::registeredScreenClasses();

        self::assertGreaterThanOrEqual(
            self::MIN_REGISTERED_SCREENS,
            count($registered),
            'the App registry census collapsed - the guard below would pass on an empty list',
        );

        $orphans = [];
        foreach ($registered as $class) {
            if (self::suitesFor($class) === []) {
                $orphans[] = $class;
            }
        }

        self::assertSame(
            [],
            $orphans,
            'App instantiates these screens and no suite names them. A reachable surface '
            . 'with zero test surface is the class of hole console-screens-063 records: '
            . implode(', ', $orphans),
        );
    }

    /**
     * The named symptom, pinned by name: KeyHelpScreen is the screen the finding
     * was filed over and S-screens-026 is the row that owes its suite. If that
     * suite is ever renamed away or deleted, this reddens with the finding id in
     * the message instead of a generic census miss.
     */
    public function testKeyHelpScreenCarriesTheSuiteSScreens026OwedIt(): void
    {
        self::assertContains(
            'KeyHelpScreenTest.php',
            self::suitesFor('KeyHelpScreen'),
            '[console-screens-028 / S-screens-026] KeyHelpScreen is the screen this finding '
            . 'exists because of; its suite must stay named KeyHelpScreenTest.php',
        );
    }

    /**
     * Positive control: the walk really sees the suite tree, so a broken
     * RecursiveDirectoryIterator cannot pass both census legs by finding nothing.
     */
    public function testTheTestInventoryWalkSeesTheSuite(): void
    {
        $basenames = self::testFileBasenames();

        self::assertGreaterThanOrEqual(
            self::MIN_TEST_FILES,
            count($basenames),
            'the tests/ walk collapsed - every screen lookup below would return empty',
        );

        self::assertContains('KeyHelpScreenTest.php', $basenames);
        self::assertContains('BrowseScreenTest.php', $basenames);
    }

    /**
     * Negative control: the matcher reports an unscreened name as absent. Without
     * this, a matcher loosened to "everything matches" would keep both census
     * legs green forever.
     */
    public function testTheMatcherReportsAnAbsentScreenAsAbsent(): void
    {
        self::assertSame([], self::suitesFor('TotallyAbsentPlantedScreen'));
    }

    /**
     * Census-shape control: the two inventories are parsed from source, not
     * guessed from file names, so the guard must keep seeing the screens it is
     * protecting. A screen that vanishes from BOTH is a screen that moved out
     * from under the guard.
     */
    public function testTheGuardStillSeesTheScreensItProtects(): void
    {
        foreach (['BrowseScreen', 'DetailScreen', 'PlayerScreen', 'ServersScreen'] as $known) {
            self::assertContains($known, self::screenClasses(), $known . ' must stay in the census');
            self::assertContains($known, self::registeredScreenClasses(), $known . ' must stay registered');
        }
    }

    /**
     * Non-vacuity control for the DECLARATION parser (leg 1's eye). Every shape
     * the parser must tell apart sits in one snippet, because a parser narrowed
     * until it finds nothing would keep both census legs green - and a parser
     * that also counts docblock prose or `Foo::class` would convict code that is
     * not a screen at all.
     */
    public function testTheDeclarationParserSeparatesADeclaredScreenFromLookAlikes(): void
    {
        $planted = <<<'PHP'
            <?php
            /**
             * Prose only: class PlantedDocblockScreen is a mention, not a declaration.
             */
            final class PlantedScreen
            {
            }

            abstract class PlantedAbstractScreen
            {
            }

            final class PlantedHolder
            {
                public function make(): object
                {
                    return new class extends PlantedScreen {
                    };
                }
            }

            $alias = PlantedScreen::class;
            PHP;

        self::assertSame(
            ['PlantedScreen', 'PlantedHolder'],
            self::concreteClassNames(token_get_all($planted)),
            'the census must take the two declared classes (in declaration order) and ignore the '
            . 'abstract base, the anonymous class, the ::class expression and the docblock mention',
        );
    }

    /**
     * Non-vacuity control for the REGISTRY parser (leg 2's eye): `new X(` and
     * `X::create(` must convict, while a member call on a screen instance, an
     * `instanceof` arm, a lowercase helper that merely ENDS in `Screen`
     * (`->popScreen()`, `topScreen()`) and a `X::class` container binding must
     * not - the last one because a reference is not a construction.
     */
    public function testTheInstantiationParserConvictsOnlyTheRealBootShapes(): void
    {
        $planted = <<<'PHP'
            <?php
            $screen = new PlantedLiveScreen($cols, $rows);
            $boot   = PlantedBootScreen::create();
            $popped = $app->popScreen();
            $top    = $this->topScreen();
            if ($current instanceof PlantedMentionScreen) {
                return $current;
            }
            $lazy = $container->get(PlantedLazyScreen::class);
            PHP;

        self::assertSame(
            ['PlantedBootScreen', 'PlantedLiveScreen'],
            self::instantiatedScreens(token_get_all($planted)),
            'the registry leg must see the two construction shapes and nothing else',
        );
    }

    /**
     * Concrete classes declared under src/Screen whose name ends in `Screen`.
     *
     * Parsed at the token level, never by grepping file names: a file is not
     * obliged to declare the class it is named after, and a docblock that spells
     * `class FooScreen` must not fake a census entry. Interfaces, traits and
     * enums produce no T_CLASS at all, which is the point - they are contracts,
     * not surfaces, and each is exercised through the screens that use it.
     *
     * @return list<string>
     */
    private static function screenClasses(): array
    {
        $classes = [];

        foreach (self::phpFiles(self::SCREEN_SOURCE) as $file) {
            foreach (self::concreteClassNames(self::tokens($file)) as $class) {
                if (str_ends_with($class, 'Screen')) {
                    $classes[$class] = true;
                }
            }
        }

        $names = array_keys($classes);
        sort($names);

        return $names;
    }

    /**
     * Screen classes src/App.php instantiates: an uppercase `*Screen` T_STRING
     * directly invoked - `new XScreen(` or the boot-time `XScreen::create(` arms.
     * Same shape law as ScreenInventoryDocsTest::extractLiveScreenClasses():
     * `use` statements, instanceof arms and `->popScreen()` helpers are excluded
     * by construction, and comment tokens are invisible to the walk.
     *
     * @return list<string>
     */
    private static function registeredScreenClasses(): array
    {
        return self::instantiatedScreens(self::tokens(self::repoRoot() . '/' . self::APP_SOURCE));
    }

    /**
     * The registry rule as a pure function over a token stream, so the planted
     * control below can exercise it without writing into src/App.php.
     *
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     *
     * @return list<string>
     */
    private static function instantiatedScreens(array $tokens): array
    {
        $screens = [];

        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_STRING) {
                continue;
            }

            $name = $token[1];
            if (!str_ends_with($name, 'Screen') || !ctype_upper($name[0])) {
                continue;
            }

            $previous = self::significant($tokens, (int) $index, -1);
            if (
                is_array($previous)
                && ($previous[0] === T_OBJECT_OPERATOR || $previous[0] === T_DOUBLE_COLON)
            ) {
                continue;
            }

            $next = self::significant($tokens, (int) $index, 1);
            if ($next === '(') {
                $screens[$name] = true;
                continue;
            }

            // The boot arms are `XScreen::create()` specifically. Accepting any
            // `::` member would also convict `XScreen::class`, which is a
            // reference, not a construction - so a screen could be "registered"
            // by a container binding that never instantiates it.
            if (is_array($next) && $next[0] === T_DOUBLE_COLON) {
                $member = self::significant($tokens, (int) $index, 1, 1);
                $after  = self::significant($tokens, (int) $index, 1, 2);
                if (
                    is_array($member) && $member[0] === T_STRING && $member[1] === 'create'
                    && $after === '('
                ) {
                    $screens[$name] = true;
                }
            }
        }

        $names = array_keys($screens);
        sort($names);

        return $names;
    }

    /**
     * Test basenames naming a screen: `<Class>...Test.php` anywhere under tests/.
     *
     * A PREFIX rule, not an exact `<Class>Test.php` rule, because this repo splits
     * a busy screen across suites on purpose: ServersScreen is carried by
     * ServersScreenRenderTest and ServersScreenAddServerTest, DetailScreen by
     * five files. Requiring one canonical file per screen would invent a
     * convention the tree does not follow.
     *
     * @return list<string>
     */
    private static function suitesFor(string $class): array
    {
        $suites = [];
        foreach (self::testFileBasenames() as $basename) {
            if (str_starts_with($basename, $class)) {
                $suites[] = $basename;
            }
        }

        sort($suites);

        return $suites;
    }

    /**
     * @return list<string> every `*Test.php` basename under tests/, memoised
     */
    private static function testFileBasenames(): array
    {
        static $cache = null;

        if (is_array($cache)) {
            return $cache;
        }

        $found = [];
        foreach (self::phpFiles(self::TEST_SOURCE) as $file) {
            $basename = basename($file);
            if (str_ends_with($basename, 'Test.php')) {
                $found[$basename] = true;
            }
        }

        $names = array_keys($found);
        sort($names);
        $cache = $names;

        return $cache;
    }

    /**
     * Concrete (non-abstract, non-anonymous, non-`Foo::class`) class names.
     *
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     *
     * @return list<string>
     */
    private static function concreteClassNames(array $tokens): array
    {
        $names = [];
        $count = count($tokens);

        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            if (!is_array($token) || $token[0] !== T_CLASS) {
                continue;
            }

            $previous = self::significant($tokens, $index, -1);

            // `Foo::class` is an expression, not a declaration; an abstract base
            // is exercised through the suites of its subclasses.
            if (is_array($previous) && ($previous[0] === T_DOUBLE_COLON || $previous[0] === T_ABSTRACT)) {
                continue;
            }

            $name = self::significant($tokens, $index, 1);
            if (is_array($name) && $name[0] === T_STRING) {
                $names[] = $name[1];
            }
        }

        return $names;
    }

    /**
     * The $skip-th significant token from $index walking in $direction
     * (one raw token per step, so a skip of 1 lands on the token AFTER the
     * nearest one), or null past either end of the stream. Whitespace and
     * comments are invisible by construction.
     *
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     *
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private static function significant(array $tokens, int $index, int $direction, int $skip = 0): array|string|null
    {
        $seen = 0;

        for ($pointer = $index + $direction; isset($tokens[$pointer]); $pointer += $direction) {
            $token = $tokens[$pointer];
            if (
                is_array($token)
                && ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)
            ) {
                continue;
            }

            if ($seen++ === $skip) {
                return $token;
            }
        }

        return null;
    }

    /**
     * @return list<string> absolute paths of every .php file under a repo-relative directory
     */
    private static function phpFiles(string $relativeDir): array
    {
        $root = self::repoRoot() . '/' . $relativeDir;
        if (!is_dir($root)) {
            throw new RuntimeException($relativeDir . '/ is gone - the census has nothing to walk');
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        $files = [];
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @return array<int, array{0: int, 1: string, 2: int}|string>
     */
    private static function tokens(string $absolutePath): array
    {
        $source = file_get_contents($absolutePath);
        if ($source === false) {
            throw new RuntimeException($absolutePath . ' could not be read');
        }

        return token_get_all($source);
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
