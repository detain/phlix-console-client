<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Screen\CollectionPendingAction;
use Phlix\Console\Screen\CollectionsScreen;
use Phlix\Console\Screen\InviteLinksScreen;
use Phlix\Console\Screen\PlaylistCreateState;
use Phlix\Console\Screen\PlaylistsScreen;
use Phlix\Console\Screen\WatchHistoryScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;

/**
 * Executable census for the one-hint-bar law [S-screens-21]:
 *
 *  - vocabulary: the colon cancel dialect is extinct in src/Screen string
 *    literals (the hot ServersScreen lineage is the sole deferred file,
 *    owned by the S-screens-21b wave), a bare 'q  back' is gone tree-wide —
 *    every such arm also takes Escape — and the reversed slash pair never
 *    appears inside a string literal;
 *  - composition [phlix-console-screens-057]: the Collections and Playlists
 *    bars list only what the CURRENT state arms — the empty, loading and
 *    error frames never advertise 'd  delete', the delete-confirm frame
 *    spells the house cancel form, and the create overlay bars per phase.
 *
 * The all-live frame is pinned byte-identical to the source HINT literal so
 * the source-parsing docs census (CollectionsClaimsDocsTest) keeps seeing
 * the constant, never a composed string.
 */
final class HintVocabularyTest extends TestCase
{
    /**
     * Files whose colon footers are deferred to the S-screens-21b wave (the
     * ServersScreen split is under review by S-screens-05b). The roster only
     * ever shrinks; the test fails on ANY new colon offender.
     */
    private const COLON_DEFERRED = ['ServersScreen.php'];

    /** @return list<string> */
    private function screenFiles(): array
    {
        $paths = glob(\dirname(__DIR__, 2) . '/src/Screen/*.php');

        self::assertNotFalse($paths);
        sort($paths);

        return $paths;
    }

    public function testColonCancelFormIsExtinctOutsideTheDeferredRoster(): void
    {
        foreach ($this->screenFiles() as $path) {
            if (in_array(basename($path), self::COLON_DEFERRED, true)) {
                continue;
            }

            $source = (string) file_get_contents($path);
            self::assertStringNotContainsString(
                'Esc: ',
                $source,
                basename($path) . ' still carries the colon cancel dialect [S-screens-21]'
            );
        }
    }

    public function testBareQBackSpellingIsGoneTreeWide(): void
    {
        // Every 'q  back' arm also takes Escape — the honest spelling is the
        // dual form; 'q  quit' is a different affordance and survives.
        foreach ($this->screenFiles() as $path) {
            $source = (string) file_get_contents($path);
            self::assertStringNotContainsString(
                "q  back'",
                $source,
                basename($path) . ' still spells a bare q as the only back key'
            );
            self::assertStringNotContainsString(
                'q  back"',
                $source,
                basename($path) . ' still spells a bare q as the only back key'
            );
        }
    }

    public function testReversedSlashNeverAppearsInAStringLiteral(): void
    {
        foreach ($this->screenFiles() as $path) {
            foreach ($this->stringLiterals($path) as $literal) {
                self::assertStringNotContainsString(
                    'Esc/q',
                    $literal,
                    basename($path) . ' prints the back pair in reversed slash order'
                );
            }
        }
    }

    /**
     * Files whose hint bars still spell the literal Enter key token — the
     * glyph sweep lands with the S-screens-21b wave on this hot lineage. The
     * roster only ever shrinks; any NEW 'Enter  ' literal fails the census.
     */
    private const ENTER_DEFERRED = [
        'AdminBackupScreen.php',
        'AdminDuplicatesScreen.php',
        'AdminLibrariesScreen.php',
        'AdminLiveTvScreen.php',
        'AdminPluginCatalogScreen.php',
        'AdminPluginDetailScreen.php',
        'AdminPluginsScreen.php',
        'AdminSettingsScreen.php',
        'AdminTranscodingScreen.php',
        'AdminUserProfilesScreen.php',
        'AdminUsersScreen.php',
        'ParentalControlsScreen.php',
        'ServersScreen.php',
    ];

    public function testEnterGlyphIsTheHintBarConvention(): void
    {
        foreach ($this->screenFiles() as $path) {
            if (in_array(basename($path), self::ENTER_DEFERRED, true)) {
                continue;
            }

            foreach ($this->stringLiterals($path) as $literal) {
                self::assertStringNotContainsString(
                    'Enter  ',
                    $literal,
                    basename($path) . ": a literal 'Enter  ' key token — the hint-bar glyph is the Enter mark"
                );
            }
        }
    }

    /**
     * Quoted string literals only — docblock prose may describe the key pair
     * freely; the hint bars printed to users obey the vocabulary.
     *
     * @return list<string>
     */
    private function stringLiterals(string $path): array
    {
        $literals = [];
        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $literals[] = $token[1];
            }
        }

        return $literals;
    }

    /**
     * The status hint line: Chrome::frame prints the hint as the frame's
     * status leaf BELOW the body, so scan bottom-up — the create overlay
     * carries its own hint prose inside the body region.
     */
    private static function hintOf(string $view): string
    {
        $lines = array_reverse(explode("\n", Ansi::strip($view)));
        foreach ($lines as $line) {
            if (preg_match('/back|cancel|retry|new|open/u', $line) === 1) {
                // Chrome frames print the status leaf inside │ … │ borders;
                // strip them with /u patterns (byte-wise trim would gnaw the
                // multi-byte Enter glyph, which shares a lead byte with │).
                $line = (string) preg_replace(['/^\s*│\s*/u', '/\s*│\s*$/u'], '', $line);

                return trim($line);
            }
        }

        return '';
    }

    /**
     * @param list<MediaItem> $items
     *
     * @return array{0: CollectionsScreen, 1: PlaylistsScreen}
     */
    private function pair(array $items, bool $loading, ?string $error): array
    {
        $api = new ApiClient('https://srv', new FakeTransport());

        return [
            self::inject(CollectionsScreen::class, $api, $items, $loading, $error),
            self::inject(PlaylistsScreen::class, $api, $items, $loading, $error),
        ];
    }

    /**
     * @param class-string $class
     * @param list<MediaItem> $items
     */
    private static function inject(string $class, ApiClient $api, array $items, bool $loading, ?string $error): object
    {
        $screen = new $class($api, 120, 24);
        $ref = new \ReflectionClass($screen);

        foreach (['items' => $items, 'loading' => $loading, 'error' => $error] as $prop => $value) {
            $p = $ref->getProperty($prop);
            $p->setAccessible(true);
            $p->setValue($screen, $value);
        }

        return $screen;
    }

    private static function armDelete(object $screen): object
    {
        $ref = new \ReflectionClass($screen);
        $pending = $ref->getProperty('pendingDelete');
        $pending->setAccessible(true);

        $collection = MediaItem::fromArray(['id' => 'c1', 'name' => 'First', 'type' => 'collection']);

        if ($screen instanceof PlaylistsScreen) {
            $pendingClass = 'Phlix\\Console\\Screen\\PlaylistPendingAction';
            $pending->setValue($screen, new $pendingClass('delete', $collection));
        } else {
            $pending->setValue($screen, new CollectionPendingAction('delete', $collection));
        }

        return $screen;
    }

    private static function setCreate(object $screen, ?PlaylistCreateState $state): object
    {
        $ref = new \ReflectionClass($screen);
        $pending = $ref->getProperty('pendingCreate');
        $pending->setAccessible(true);
        $pending->setValue($screen, $state);

        return $screen;
    }

    public function testEmptySettledFrameAdvertisesNoDeleteOrOpen(): void
    {
        [$collections, $playlists] = $this->pair([], false, null);

        foreach ([$collections, $playlists] as $screen) {
            $hint = self::hintOf($screen->view());
            self::assertStringNotContainsString('d  delete', $hint, 'empty frame must not promise delete [057]');
            self::assertStringNotContainsString('⏎  open', $hint, 'empty frame must not promise open [057]');
            self::assertStringNotContainsString('↑↓  navigate', $hint, 'nothing to navigate [057]');
            self::assertSame('q/Esc  back      n  new', $hint);
        }
    }

    public function testLoadingFrameCollapsesToTheBackKey(): void
    {
        [$collections, $playlists] = $this->pair([], true, null);

        foreach ([$collections, $playlists] as $screen) {
            $hint = self::hintOf($screen->view());
            self::assertSame('q/Esc  back', $hint, 'loading arms nothing but back [057]');
        }
    }

    public function testErrorFrameNamesRetryAndBothBackKeys(): void
    {
        $items = [MediaItem::fromArray(['id' => 'c1', 'name' => 'First', 'type' => 'collection'])];
        [$collections, $playlists] = $this->pair($items, false, 'boom');

        foreach ([$collections, $playlists] as $screen) {
            $hint = self::hintOf($screen->view());
            self::assertSame('r  retry      q/Esc  back', $hint, 'error frame bar [CON-44 + 057]');
            self::assertStringNotContainsString('d  delete', $hint);
        }
    }

    public function testFullListFrameIsByteIdenticalToTheSourceLiteral(): void
    {
        $items = [
            MediaItem::fromArray(['id' => 'c1', 'name' => 'First', 'type' => 'collection']),
            MediaItem::fromArray(['id' => 'c2', 'name' => 'Second', 'type' => 'collection']),
        ];
        [$collections, $playlists] = $this->pair($items, false, null);

        foreach ([$collections, $playlists] as $screen) {
            $hint = self::hintOf($screen->view());
            self::assertSame('q/Esc  back      ↑↓  navigate      ⏎  open      d  delete      n  new', $hint);
        }

        // The literals the docs census parses must still carry the affordances.
        $consts = (new \ReflectionClass(CollectionsScreen::class))->getConstants();
        self::assertStringContainsString('d  delete', $consts['HINT']);
        self::assertStringContainsString('n  new', $consts['HINT']);
    }

    public function testSingleItemFrameDropsTheNavigatePair(): void
    {
        $items = [MediaItem::fromArray(['id' => 'c1', 'name' => 'First', 'type' => 'collection'])];
        [$collections] = $this->pair($items, false, null);

        $hint = self::hintOf($collections->view());
        self::assertStringNotContainsString('↑↓  navigate', $hint);
        self::assertStringContainsString('d  delete', $hint);
    }

    public function testDeleteConfirmFrameSpellsHouseCancelWithoutColon(): void
    {
        [$collections, $playlists] = $this->pair(
            [MediaItem::fromArray(['id' => 'c1', 'name' => 'First', 'type' => 'collection'])],
            false,
            null
        );

        foreach ([$collections, $playlists] as $screen) {
            $armed = self::armDelete($screen);
            $view = Ansi::strip($armed->view());

            self::assertSame('Esc  cancel', self::hintOf($armed->view()));
            self::assertStringNotContainsString('Esc:', $view, 'the in-body colon footer is gone');
            self::assertStringContainsString('⚠', $view, 'the prompt line stays in the body');
        }
    }

    public function testCreateLibraryPhaseBarsPerAffordance(): void
    {
        [$collections] = $this->pair(
            [MediaItem::fromArray(['id' => 'c1', 'name' => 'First', 'type' => 'collection'])],
            false,
            null
        );

        $empty = self::setCreate($collections, new PlaylistCreateState(PlaylistCreateState::PHASE_LIBRARY));
        self::assertSame('Esc  cancel', self::hintOf($empty->view()));

        $one = self::setCreate($collections, new PlaylistCreateState(
            PlaylistCreateState::PHASE_LIBRARY,
            [['id' => 'l1', 'name' => 'Library One']],
        ));
        self::assertSame('⏎  name      Esc  cancel', self::hintOf($one->view()));

        $two = self::setCreate($collections, new PlaylistCreateState(
            PlaylistCreateState::PHASE_LIBRARY,
            [['id' => 'l1', 'name' => 'Library One'], ['id' => 'l2', 'name' => 'Library Two']],
        ));
        self::assertSame('↑↓  choose      ⏎  name      Esc  cancel', self::hintOf($two->view()));
    }

    public function testCreateNamePhaseSubmitKeyFollowsTheGate(): void
    {
        [$collections] = $this->pair(
            [MediaItem::fromArray(['id' => 'c1', 'name' => 'First', 'type' => 'collection'])],
            false,
            null
        );

        $blank = self::setCreate($collections, new PlaylistCreateState(
            PlaylistCreateState::PHASE_NAME,
            [['id' => 'l1', 'name' => 'Library One']],
        ));
        self::assertSame('Esc  back', self::hintOf($blank->view()));

        $ready = self::setCreate($collections, (new PlaylistCreateState(
            PlaylistCreateState::PHASE_NAME,
            [['id' => 'l1', 'name' => 'Library One']],
        ))->withNameTyped('M')->withNameTyped('y'));
        self::assertSame('⏎  create      Esc  back', self::hintOf($ready->view()));
    }

    public function testInFlightCreatePhasesCarryNoKeysAtAll(): void
    {
        [$collections] = $this->pair(
            [MediaItem::fromArray(['id' => 'c1', 'name' => 'First', 'type' => 'collection'])],
            false,
            null
        );

        $busy = self::setCreate($collections, PlaylistCreateState::loading());
        self::assertSame(
            '',
            self::hintOf($busy->view()),
            'nothing is armed while the library fetch is in flight [057]'
        );
    }

    public function testMigratedErrorBarsAdvertiseTheArmedBackKey(): void
    {
        // InviteLinks arms q even in the error state — the error bar must say
        // so, and the typed-confirm footers keep the house space form.
        $consts = (new \ReflectionClass(InviteLinksScreen::class))->getConstants();
        self::assertStringContainsString('q/Esc  back', $consts['ERROR_HINT']);

        $source = (string) file_get_contents((new \ReflectionClass(WatchHistoryScreen::class))->getFileName());
        self::assertStringContainsString('Esc  cancel', $source);
    }

    public function testTheComposerIsAdoptedNotReimplemented(): void
    {
        // HelpBar adoption [013]: the vendor donor renders the same bytes the
        // migrated literals spell.
        $consts = (new \ReflectionClass(CollectionsScreen::class))->getConstants();
        self::assertStringStartsWith('q/Esc  back', $consts['HINT']);
        $playlistConsts = (new \ReflectionClass(PlaylistsScreen::class))->getConstants();
        self::assertStringStartsWith('q/Esc  back', $playlistConsts['HINT']);
    }
}
