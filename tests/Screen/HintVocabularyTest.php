<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use FilesystemIterator;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Hub\HubClient;
use Phlix\Console\Msg\InviteLinksFailedMsg;
use Phlix\Console\Screen\CollectionPendingAction;
use Phlix\Console\Screen\CollectionsScreen;
use Phlix\Console\Screen\InviteLinksScreen;
use Phlix\Console\Screen\PlaylistCreateState;
use Phlix\Console\Screen\PlaylistsScreen;
use Phlix\Console\Screen\WatchHistoryScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SugarCraft\Core\Util\Ansi;

/**
 * Executable census for the one-hint-bar law [S-screens-21, S-screens-21b]:
 *
 *  - vocabulary: the colon cancel dialect is extinct in src/Screen, a bare
 *    'q  back' spelling is gone tree-wide — every such arm also takes
 *    Escape — and the reversed slash pair never appears inside a string
 *    literal; the three debt rosters below all reached EMPTY at
 *    S-screens-21b and their arms enforce that they stay empty — any new
 *    colon footer, 'Enter  ' key token, static revoke advertiser or
 *    dual-armed back row fails the census on sight;
 *  - composition [phlix-console-screens-057]: the Collections and Playlists
 *    bars (single-sourced in the ComposesHintBars concern [S-screens-21 fix1])
 *    list only what the CURRENT state arms — the empty, loading and
 *    error frames never advertise 'd  delete', the delete-confirm frame
 *    spells the house cancel form, and the create overlay bars per phase.
 *    FederationShares, InviteLinks and the Servers list joined the
 *    composing screens at S-screens-21b.
 *
 * The all-live frame is pinned byte-identical to the source HINT literal so
 * the source-parsing docs census (CollectionsClaimsDocsTest) keeps seeing
 * the constant, never a composed string.
 */
final class HintVocabularyTest extends TestCase
{
    /**
     * The colon cancel dialect is extinct in src/Screen — the ServersScreen
     * lineage carried the last footer until S-screens-21b removed it. The
     * roster must stay EMPTY: the census fails on any new colon offender, and
     * a re-added entry buys nothing (the files it listed are already clean).
     *
     * @var list<string>
     */
    private const COLON_DEFERRED = [];

    /**
     * Every PHP file under src/Screen, recursively.
     *
     * [owner ruling 74, step S-screens-022 fix r1] This census used to be the
     * depth-1 glob `src/Screen/*.php`, which left every seam the detail screen
     * extracts into src/Screen/Detail/ invisible to all five laws below — a
     * hardcoded-string lawbreak re-added inside a subdirectory could not redden
     * this guard. The walk is recursive now, so a new nested seam dir is born
     * inside the net (the same law the sibling GenerationTicketGuardTest
     * already walks by).
     *
     * @return list<string>
     */
    private function screenFiles(): array
    {
        $dir = \dirname(__DIR__, 2) . '/src/Screen';
        $paths = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }

        self::assertNotEmpty($paths, 'the hint census is vacuous — src/Screen has no PHP files?');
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
     * The glyph sweep landed at S-screens-21b: every hint-bar string literal
     * in src/Screen spells the Enter key as the ↵ mark. The roster must stay
     * EMPTY — any NEW 'Enter  ' literal fails the census on sight.
     *
     * @var list<string>
     */
    private const ENTER_DEFERRED = [];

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
     * ROSTER: EMPTY at S-screens-21b. FederationShares and InviteLinks were
     * the last static revoke advertisers — both now compose the key only over
     * a loaded, non-empty list (the literal is spelled via Help::REVOKE so
     * the inert empty/loading/gated frames can never re-advertise it by
     * reusing a static row). The census holds: any static revoke-advert
     * literal in a screen file fails on sight.
     *
     * @var list<string>
     */
    private const REVOKE_ADVERT_DEFERRED = [];

    public function testRevokeAdvertIsPinnedToTheDeferredRoster(): void
    {
        foreach ($this->screenFiles() as $path) {
            $name = basename($path);
            $source = (string) file_get_contents($path);
            if (in_array($name, self::REVOKE_ADVERT_DEFERRED, true)) {
                // Shrinking-roster law: a pinned file that no longer carries
                // the debt must be removed from the roster.
                self::assertStringContainsString(
                    'r  revoke',
                    $source,
                    $name . ' is on the deferred roster but no longer advertises '
                    . "'r  revoke' — S-screens-21b has cured it; shrink the roster"
                );
                continue;
            }

            self::assertStringNotContainsString(
                'r  revoke',
                $source,
                $name . ' advertises a static \'r  revoke\' — the 057 law requires '
                . 'per-state composition; if this bar cannot compose yet, register '
                . 'the file in REVOKE_ADVERT_DEFERRED and name its work item — the '
                . 'roster has been empty since S-screens-21b'
            );
        }
    }

    /**
     * ROSTER: EMPTY at S-screens-21b. The back-token sweep flipped every
     * dual-armed screen's HINT row to the honest 'q/Esc  back' spelling, so
     * the under-advertisement inverse of 057 is extinct. The census holds
     * both ways: a new dual-arm screen printing the bare form fails the
     * offender arm, and re-listing a cured file buys nothing.
     *
     * @var list<string>
     */
    private const BACK_ARMS_DEFERRED = [];

    public function testDualArmedBackRowsArePinnedToTheDeferredRoster(): void
    {
        $offenders = [];
        foreach ($this->screenFiles() as $path) {
            if ($this->dualArmBackOffender((string) file_get_contents($path))) {
                $offenders[] = basename($path);
            }
        }

        $unexpected = array_diff($offenders, self::BACK_ARMS_DEFERRED);
        self::assertSame(
            [],
            array_values($unexpected),
            'a screen arms Escape AND q for back yet prints the bare \'Esc  back\' row — '
            . 'spell the dual form (Help::BACK_DUAL) or register the file in '
            . 'BACK_ARMS_DEFERRED with its work item — the roster has been empty '
            . 'since the S-screens-21b sweep: ' . implode(', ', $unexpected)
        );

        $vanished = array_diff(self::BACK_ARMS_DEFERRED, $offenders);
        self::assertSame(
            [],
            array_values($vanished),
            'deferred back-token roster entries no longer offend — S-screens-21b cured '
            . 'them; shrink BACK_ARMS_DEFERRED (target: empty): ' . implode(', ', $vanished)
        );
    }

    /**
     * The census rule the S-screens-21 fix1 review re-derived from disk: the
     * class spells its HINT constant with a bare 'Esc  back' (not the dual
     * 'q/Esc  back' form) while its back handler arms both Escape and a q/Q
     * rune test in one NavigateBack condition.
     */
    private function dualArmBackOffender(string $source): bool
    {
        if (preg_match('/private const HINT = (.*?);/s', $source, $hint) !== 1) {
            return false;
        }
        if (preg_match('/(?<!q\/)Esc  back/', $hint[1]) !== 1) {
            return false;
        }

        return preg_match_all(
            '/\bif\s*\(([^;{}]*?)\)\s*\{[^{}]*?(?:NavigateBack|GoBack)[^{}]*?\}/is',
            $source,
            $arms
        ) >= 1
        && (bool) array_filter(
            $arms[1],
            static fn(string $cond): bool => str_contains($cond, 'KeyType::Escape')
                && preg_match('/rune === .[qQ]./', $cond) === 1
        );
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
            $p->setValue($screen, $value);
        }

        return $screen;
    }

    private static function armDelete(object $screen): object
    {
        $ref = new \ReflectionClass($screen);
        $pending = $ref->getProperty('pendingDelete');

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
        $pending->setValue($screen, $state);

        return $screen;
    }

    public function testEmptySettledFrameAdvertisesNoDeleteOrOpen(): void
    {
        [$collections, $playlists] = $this->pair([], false, null);

        foreach ([$collections, $playlists] as $screen) {
            $hint = self::hintOf($screen->view());
            self::assertStringNotContainsString('d  delete', $hint, 'empty frame must not promise delete [057]');
            self::assertStringNotContainsString('↵  open', $hint, 'empty frame must not promise open [057]');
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
            self::assertSame('q/Esc  back      ↑↓  navigate      ↵  open      d  delete      n  new', $hint);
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
        self::assertSame('↵  name      Esc  cancel', self::hintOf($one->view()));

        $two = self::setCreate($collections, new PlaylistCreateState(
            PlaylistCreateState::PHASE_LIBRARY,
            [['id' => 'l1', 'name' => 'Library One'], ['id' => 'l2', 'name' => 'Library Two']],
        ));
        self::assertSame('↑↓  choose      ↵  name      Esc  cancel', self::hintOf($two->view()));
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
        self::assertSame('↵  create      Esc  back', self::hintOf($ready->view()));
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
        // [S-shell-014] the ERROR_HINT constant retired with the vocabulary
        // it baked (const context cannot call the catalog), so the pin drives
        // a real failed-load frame and reads the composed bar.
        $api = new ApiClient('https://srv', new FakeTransport());
        [$invites] = (new InviteLinksScreen(new HubClient($api)))
            ->update(new InviteLinksFailedMsg('boom'));
        self::assertStringContainsString('q/Esc  back', self::hintOf($invites->view()));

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
