<?php

/**
 * [phlix-console-admin-004, High] The duplicate-merge confirmation gate:
 * the word is a FIXED app token, never derived from server data, so an
 * empty/control/neuter primary name can never arm a self-confirming gate;
 * a degenerate group refuses to arm [admin-004], the action carries no
 * fabricated Library [admin-046], backspace corrects a mistype instead of
 * freezing the buffer [admin-050], and a successful merge refetches the
 * groups so dead ids cannot be re-armed [admin-047].
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminLibrariesClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\DuplicateItem;
use Phlix\Console\Msg\AdminDuplicatesLoadedMsg;
use Phlix\Console\Msg\AdminMergeDoneMsg;
use Phlix\Console\Screen\AdminDuplicatesScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\VirtualTimeLoop;
use Phlix\Console\Ui\ConfirmGate;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Util\Ansi;

final class AdminDuplicatesScreenTest extends TestCase
{
    /**
     * @param list<DuplicateGroup> $groups
     */
    private function loadedScreen(FakeTransport $transport, array $groups): AdminDuplicatesScreen
    {
        $screen = new AdminDuplicatesScreen(
            new AdminLibrariesClient(new ApiClient('https://srv', $transport)),
            'l1',
            100,
            30,
        );

        [$ready] = $screen->update(new AdminDuplicatesLoadedMsg('l1', $groups));

        /** @var AdminDuplicatesScreen $ready */
        return $ready;
    }

    private function pending(AdminDuplicatesScreen $screen): ?ConfirmGate
    {
        return (function (): ?ConfirmGate {
            return $this->pendingMerge;
        })->call($screen);
    }

    /**
     * Build groups from the wire row shape the server answers with.
     *
     * @param list<array{primary: array<string,mixed>, duplicates: list<array<string,mixed>>}> $rows
     *
     * @return list<DuplicateGroup>
     */
    private function wireGroups(array $rows): array
    {
        $groups = [];
        foreach ($rows as $i => $row) {
            $groups[] = DuplicateGroup::fromArray([
                'canonical_key' => "k{$i}",
                'type' => 'movie',
                'library_id' => 'l1',
                'primary' => $row['primary'],
                'duplicates' => $row['duplicates'],
            ]);
        }

        return $groups;
    }

    private function key(string $rune): KeyMsg
    {
        return new KeyMsg(KeyType::Char, $rune);
    }

    // ---- [admin-004] the gate never self-confirms on server data --------

    public function testAnEmptyPrimaryNameDoesNotArmASelfConfirmingGate(): void
    {
        // Direct construction: name '' with a real id is the exact shape the
        // old bug turned into a gate that fired on the FIRST printable key.
        $group = new DuplicateGroup('k', 'movie', 'l1', new DuplicateItem('m1', ''), [new DuplicateItem('m2', 'd')]);
        $screen = $this->loadedScreen(new FakeTransport(), [$group]);

        [$opened] = $screen->update(new KeyMsg(KeyType::Enter));
        [$armed, $closure] = $opened->update($this->key('m'));

        self::assertNotNull($this->pending($armed), 'a named-id group with a blank display name still arms');
        self::assertNull($closure);

        // Every first keypress (including 'm', the word's own first letter)
        // must merely type, never fire.
        foreach (['z', 'm', 'q'] as $rune) {
            [$s2, $fired] = $armed->update($this->key($rune));
            self::assertNull($fired, "keypress '$rune' on an empty-named gate must not fire the merge");
            self::assertNotSame('merge', $this->pending($s2)?->typed);
        }

        // The full fixed word still fires — the gate is alive, not neutered.
        $word = $armed;
        $firedClosure = null;
        foreach (str_split('merge') as $rune) {
            [$word, $firedClosure] = $word->update($this->key($rune));
            if ($firedClosure !== null) {
                break;
            }
        }
        self::assertNotNull($firedClosure, 'typing the fixed word still fires the merge');
        self::assertNull($this->pending($word), 'firing clears the armed action');
    }

    // ---- [admin-046 + admin-004] arm preconditions -----------------------

    public function testADegenerateGroupRefusesToArm(): void
    {
        $noId = $this->wireGroups([['primary' => ['id' => ''], 'duplicates' => [['id' => 'm2', 'name' => 'd']]]]);
        $screen = $this->loadedScreen(new FakeTransport(), $noId);

        [$opened] = $screen->update(new KeyMsg(KeyType::Enter));
        [$after, $closure] = $opened->update($this->key('m'));

        self::assertNull($this->pending($after), 'a primary with no honest id cannot arm a merge');
        self::assertNull($closure);

        $noDups = $this->wireGroups([['primary' => ['id' => 'm1', 'name' => 'Film'], 'duplicates' => []]]);
        $screen2 = $this->loadedScreen(new FakeTransport(), $noDups);
        [$opened2] = $screen2->update(new KeyMsg(KeyType::Enter));
        [$after2] = $opened2->update($this->key('m'));

        self::assertNull($this->pending($after2), 'an empty duplicate list cannot arm a "merge" that deletes nothing');
    }

    public function testTheArmedGateCarriesNoLibraryValueObject(): void
    {
        // [admin-046] The fabricated 9-arg Library is gone; with it the VO —
        // the armed gate now carries the merge target as a plain composite
        // payload: exactly the primary id and the duplicate id list.
        $groups = $this->wireGroups([['primary' => ['id' => 'm1', 'name' => 'Film A'], 'duplicates' => [['id' => 'm2', 'name' => 'd']]]]);
        $screen = $this->loadedScreen(new FakeTransport(), $groups);

        [$opened] = $screen->update(new KeyMsg(KeyType::Enter));
        [$armed] = $opened->update($this->key('m'));

        $payload = $this->pending($armed)?->payload;
        self::assertIsArray($payload, 'the merge gate arms with a composite payload');
        self::assertSame(['primary_id', 'duplicate_ids'], array_keys($payload));
        self::assertSame('m1', $payload['primary_id']);
        self::assertSame(['m2'], $payload['duplicate_ids']);
    }

    // ---- [admin-050] backspace through the screen ------------------------

    public function testBackspaceCorrectsAMistypeThroughTheScreen(): void
    {
        $groups = $this->wireGroups([['primary' => ['id' => 'm1', 'name' => 'Film A'], 'duplicates' => [['id' => 'm2', 'name' => 'd']]]]);
        $screen = $this->loadedScreen(new FakeTransport(), $groups);

        [$opened] = $screen->update(new KeyMsg(KeyType::Enter));
        [$armed] = $opened->update($this->key('m'));
        [$typo] = $armed->update($this->key('m'));
        [$typo] = $typo->update($this->key('x'));
        self::assertSame('mx', $this->pending($typo)?->typed);

        [$corrected, $fired] = $typo->update(new KeyMsg(KeyType::Backspace));
        self::assertNull($fired);
        self::assertSame('m', $this->pending($corrected)?->typed, 'backspace deletes one typed character');

        $word = $corrected;
        $closure = null;
        foreach (['e', 'r', 'g', 'e'] as $rune) {
            [$word, $closure] = $word->update($this->key($rune));
        }
        self::assertNotNull($closure, 'the corrected buffer fires the merge');
    }

    // ---- [admin-049] plain rows, no false cursor -------------------------

    public function testTheSubViewListsDuplicatesAsPlainRowsWithNoHighlight(): void
    {
        $groups = $this->wireGroups([['primary' => ['id' => 'm1', 'name' => 'Film A'], 'duplicates' => [['id' => 'm2', 'name' => 'Dup Two']]]]);
        $screen = $this->loadedScreen(new FakeTransport(), $groups);

        [$opened] = $screen->update(new KeyMsg(KeyType::Enter));
        $view = $opened->view();

        self::assertMatchesRegularExpression('/││ {4}Dup Two/', Ansi::strip($view), 'the duplicate renders as a plain indented row');
        self::assertStringNotContainsString("\x1b[7m", $view, 'nothing is selectable in the sub-view, so no reverse-video cursor may appear');
    }

    // ---- [admin-004 + admin-047] full rail through a real Program --------

    private function driveMerge(FakeTransport $transport, string $word): Model
    {
        $screen = new AdminDuplicatesScreen(
            new AdminLibrariesClient(new ApiClient('https://srv', $transport)),
            'l1',
        );

        // [console-admin-038] Virtual-time pump: the delays below order the
        // script, they are never slept — the run() jump-clocks to each armed
        // due instant, retiring the slow-FD wall-clock flake class.
        $loop = new VirtualTimeLoop();
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP)
            ?: throw new \RuntimeException('socket pair unavailable');
        $program = new Program($screen, new ProgramOptions(
            input: $pair[0],
            output: fopen('php://memory', 'r+') ?: throw new \RuntimeException('memory stream unavailable'),
            loop: $loop,
            windowSize: ['cols' => 100, 'rows' => 30],
        ));

        // Init fetches the groups first; keys arrive after the list has landed.
        $t = 0.05;
        $loop->addTimer($t, static function () use ($program): void {
            $program->send(new KeyMsg(KeyType::Enter));
        });
        $loop->addTimer($t + 0.05, static function () use ($program): void {
            $program->send(new KeyMsg(KeyType::Char, 'm'));
        });
        foreach (str_split($word) as $i => $rune) {
            $loop->addTimer($t + 0.10 + $i * 0.02, static function () use ($program, $rune): void {
                $program->send(new KeyMsg(KeyType::Char, $rune));
            });
        }
        $loop->addTimer(0.5, static fn () => $program->quit());

        try {
            $final = $program->run();
        } finally {
            // The quit timer is consumed by the pump; the FDs are released on
            // every exit, throw included — no stranded socket pair.
            fclose($pair[0]);
            fclose($pair[1]);
        }

        return $final;
    }

    public function testATypedMergeWordPostsTheMergeThenRefetchesTheGroups(): void
    {
        $transport = new FakeTransport();
        $transport->json(200, ['groups' => [['canonical_key' => 'k', 'type' => 'movie', 'library_id' => 'l1',
            'primary' => ['id' => 'm1', 'name' => 'Film A'], 'duplicates' => [['id' => 'm2', 'name' => 'Dup Two']]]]]);
        $transport->json(200, ['moved' => 1, 'deleted' => 1]);
        $transport->json(200, ['groups' => []]); // the refetch: the group is gone

        $final = $this->driveMerge($transport, 'merge');

        self::assertSame(3, $transport->requestCount(), 'init fetch + merge POST + post-merge refetch GET');
        $first = $transport->requestAt(0);
        self::assertSame('GET', $first['method']);
        self::assertStringContainsString('/duplicates', $first['url']);
        $merge = $transport->lastRequest();
        self::assertSame('GET', $merge['method'], 'the LAST request is the refetch [admin-047]');
        self::assertStringContainsString('/duplicates', $merge['url']);
        $posted = $transport->requestAt(1);
        self::assertSame('POST', $posted['method']);
        self::assertStringContainsString('/merge', $posted['url']);
        $mergeBody = json_decode((string) $posted['body'], true);
        self::assertSame('m1', $mergeBody['primary_id']);
        self::assertSame(['m2'], $mergeBody['duplicate_ids']);

        // The stale, re-armable group is gone from the landed list.
        self::assertStringContainsString('No duplicate groups found.', Ansi::strip($final->view()));
    }

    // ---- [admin-024] the post-merge refetch keeps the operator's place ---

    /**
     * Groups with hand-picked canonical keys, so a refetch can re-shuffle the
     * list while keeping the merged group's id identifiable (wireGroups keys
     * rows by position, which is the opposite of what these tests need).
     *
     * @param list<array{string, string, string}> $specs key, primary id, primary name
     *
     * @return list<DuplicateGroup>
     */
    private function keyedGroups(array $specs): array
    {
        $groups = [];
        foreach ($specs as [$key, $id, $name]) {
            $groups[] = new DuplicateGroup($key, 'movie', 'l1', new DuplicateItem($id, $name), [new DuplicateItem("{$id}-dup", 'd')]);
        }

        return $groups;
    }

    public function testAPostMergeRefetchLandsTheCursorOnTheSurvivingGroup(): void
    {
        // The dedupe sweep used to drop the cursor to 0 after every merge.
        // The merged group's canonical item survives (the duplicates are what
        // the merge deletes), so its id is the anchor: wherever the fresh
        // list put it, that is where the cursor lands.
        $groups = $this->keyedGroups([
            ['k0', 'm1', 'Film A'],
            ['k1', 'm2', 'Film B'],
            ['k2', 'm3', 'Film C'],
        ]);
        $screen = $this->loadedScreen(new FakeTransport(), $groups);

        [$atLast] = $screen->update($this->key('j'));
        [$atLast] = $atLast->update($this->key('j'));
        self::assertSame(2, $atLast->selectedIndex(), 'cursor parked on the last group');

        [$afterMerge, $cmd] = $atLast->update(new AdminMergeDoneMsg(1, 1));
        self::assertNotNull($cmd, 'a successful merge still refetches the groups [admin-047]');

        // The server answers with a reshuffled list: k2 (the merged group)
        // now sits at slot 1.
        $refetched = $this->keyedGroups([
            ['k9', 'm9', 'Film Z'],
            ['k2', 'm3', 'Film C'],
            ['k0', 'm1', 'Film A'],
        ]);
        [$landed] = $afterMerge->update(new AdminDuplicatesLoadedMsg('l1', $refetched));

        self::assertSame(1, $landed->selectedIndex(), 'the cursor follows the merged group to its new slot, not to 0');
    }

    public function testAPostMergeRefetchClampsWhenTheMergedGroupVanishes(): void
    {
        // A whole-group merge can retire the canonical row too. The fallback
        // is the slot the group held, clamped into the surviving range — the
        // next group up — never the top of the list.
        $groups = $this->keyedGroups([
            ['k0', 'm1', 'Film A'],
            ['k1', 'm2', 'Film B'],
            ['k2', 'm3', 'Film C'],
        ]);
        $screen = $this->loadedScreen(new FakeTransport(), $groups);

        [$atLast] = $screen->update($this->key('j'));
        [$atLast] = $atLast->update($this->key('j'));

        [$afterMerge] = $atLast->update(new AdminMergeDoneMsg(2, 2));

        $refetched = $this->keyedGroups([
            ['k0', 'm1', 'Film A'],
            ['k1', 'm2', 'Film B'],
        ]);
        [$landed] = $afterMerge->update(new AdminDuplicatesLoadedMsg('l1', $refetched));

        self::assertSame(1, $landed->selectedIndex(), 'the cursor clamps onto the last surviving group');
    }

    public function testAManualRefreshStillLandsTheCursorAtTheTop(): void
    {
        // The preservation is merge-scoped: a deliberate 'r' reload starts at
        // the top, and a stale armed key must not re-jump the operator.
        $groups = $this->keyedGroups([
            ['k0', 'm1', 'Film A'],
            ['k1', 'm2', 'Film B'],
            ['k2', 'm3', 'Film C'],
        ]);
        $screen = $this->loadedScreen(new FakeTransport(), $groups);

        [$atLast] = $screen->update($this->key('j'));
        [$atLast] = $atLast->update($this->key('j'));
        [$afterMerge] = $atLast->update(new AdminMergeDoneMsg(1, 1));

        [$refreshing, $cmd] = $afterMerge->update($this->key('r'));
        self::assertNotNull($cmd, "'r' re-runs the fetch");

        [$landed] = $refreshing->update(new AdminDuplicatesLoadedMsg('l1', $groups));

        self::assertSame(0, $landed->selectedIndex(), 'a manual refresh resets the cursor to the top');
    }

    public function testTheWrongWordNeverTouchesTheMergeRail(): void
    {
        $transport = new FakeTransport();
        $transport->json(200, ['groups' => [['canonical_key' => 'k', 'type' => 'movie', 'library_id' => 'l1',
            'primary' => ['id' => 'm1', 'name' => 'Film A'], 'duplicates' => [['id' => 'm2', 'name' => 'Dup Two']]]]]);
        $transport->json(200, ['moved' => 1, 'deleted' => 1]);

        $final = $this->driveMerge($transport, 'mrx');

        self::assertSame(1, $transport->requestCount(), 'a wrong word must not POST the merge (nor refetch)');
        self::assertStringContainsString("Type 'merge' to confirm", Ansi::strip($final->view()));
    }

    public function testBackspaceThroughTheProgramReopensTheBudget(): void
    {
        // 'merg' + junk x2 would cap-freeze without backspace; two backspaces
        // then 'e' complete the word and fire.
        $transport = new FakeTransport();
        $transport->json(200, ['groups' => [['canonical_key' => 'k', 'type' => 'movie', 'library_id' => 'l1',
            'primary' => ['id' => 'm1', 'name' => 'Film A'], 'duplicates' => [['id' => 'm2', 'name' => 'Dup Two']]]]]);
        $transport->json(200, ['moved' => 1, 'deleted' => 1]);
        $transport->json(200, ['groups' => []]);

        $screen = new AdminDuplicatesScreen(
            new AdminLibrariesClient(new ApiClient('https://srv', $transport)),
            'l1',
        );
        $loop = new VirtualTimeLoop();
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP)
            ?: throw new \RuntimeException('socket pair unavailable');
        $program = new Program($screen, new ProgramOptions(
            input: $pair[0],
            output: fopen('php://memory', 'r+') ?: throw new \RuntimeException('memory stream unavailable'),
            loop: $loop,
            windowSize: ['cols' => 100, 'rows' => 30],
        ));

        $script = [
            [0.05, new KeyMsg(KeyType::Enter)],
            [0.10, new KeyMsg(KeyType::Char, 'm')], // arms the gate (not buffer text)
            [0.12, new KeyMsg(KeyType::Char, 'm')], // full word begins
            [0.14, new KeyMsg(KeyType::Char, 'e')],
            [0.16, new KeyMsg(KeyType::Char, 'r')],
            [0.18, new KeyMsg(KeyType::Char, 'g')],
            [0.20, new KeyMsg(KeyType::Char, 'x')], // mistype fills the 5-cell cap
            [0.22, new KeyMsg(KeyType::Backspace)], // -> 'merg'
            [0.24, new KeyMsg(KeyType::Char, 'e')], // completes 'merge' -> fires
        ];
        foreach ($script as [$at, $msg]) {
            $loop->addTimer($at, static function () use ($program, $msg): void {
                $program->send($msg);
            });
        }
        $loop->addTimer(0.5, static fn () => $program->quit());

        try {
            $final = $program->run();
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }

        self::assertSame(3, $transport->requestCount(), 'backspace-corrected word fires the merge and the refetch');
        self::assertSame('POST', $transport->requestAt(1)['method']);
        self::assertStringContainsString('No duplicate groups found.', Ansi::strip($final->view()));
    }

    /**
     * [phlix-console-admin-004 (a) coverage] The Esc arm of the merge state
     * machine is destructive-adjacent: cancelling must return NO Cmd, clear
     * the gate, and stay in the group sub-view — never fire the merge.
     */
    public function testEscapeCancelsTheArmedGateWithoutFiringTheMerge(): void
    {
        $transport = new FakeTransport();
        $screen = $this->loadedScreen($transport, $this->wireGroups([[
            'primary' => ['id' => 'm1', 'name' => 'Film A'],
            'duplicates' => [['id' => 'm2', 'name' => 'Dup Two']],
        ]]));

        [$opened] = $screen->update(new KeyMsg(KeyType::Enter));
        [$armed, $armClosure] = $opened->update($this->key('m'));
        self::assertNotNull($this->pending($armed), 'the gate is armed');
        self::assertNull($armClosure);

        // Mid-typing, one cell short of the word — the state Esc must disarm.
        [$typing] = $armed->update($this->key('m'));
        [$typing] = $typing->update($this->key('e'));
        [$typing] = $typing->update($this->key('r'));
        [$typing] = $typing->update($this->key('g'));
        self::assertSame('merg', $this->pending($typing)?->typed);

        [$cancelled, $closure] = $typing->update(new KeyMsg(KeyType::Escape));

        self::assertNull($closure, 'cancelling a destructive gate must fire no Cmd');
        self::assertNull($this->pending($cancelled), 'Esc clears the armed gate');
        self::assertTrue(
            (function (): bool {
                return $this->groupOpen;
            })->call($cancelled),
            'cancel returns to the group sub-view, not the main list',
        );
        self::assertSame(0, $transport->requestCount(), 'the merge rail is never touched');
    }

    // ---- [phlix-console-admin-006] the armed question stays in the frame --

    /**
     * A group whose duplicate list is far longer than any viewport: the list
     * must row-window to the frame and the tail lines must survive the fold.
     *
     * @return list<DuplicateGroup>
     */
    private function wideGroup(): array
    {
        $dups = [];
        for ($i = 0; $i < 40; $i++) {
            $dups[] = ['id' => "d{$i}", 'name' => "Dup {$i}"];
        }

        return $this->wireGroups([[
            'primary' => ['id' => 'm1', 'name' => 'Film A'],
            'duplicates' => $dups,
        ]]);
    }

    private function screenAt(int $cols, int $rows, array $groups): AdminDuplicatesScreen
    {
        $screen = new AdminDuplicatesScreen(
            new AdminLibrariesClient(new ApiClient('https://srv', new FakeTransport())),
            'l1',
            $cols,
            $rows,
        );

        [$loaded] = $screen->update(new AdminDuplicatesLoadedMsg('l1', $groups));

        return $loaded;
    }

    public function testADuplicateListRowWindowsSoTheArmHintStaysVisible(): void
    {
        // The old body stacked all 40 names, pushing the hint (and, once 'm'
        // armed the gate, the question) below the fold of a 24-row terminal.
        $screen = $this->screenAt(100, 24, $this->wideGroup());
        [$opened] = $screen->update(new KeyMsg(KeyType::Enter));

        $view = Ansi::strip($opened->view());

        self::assertStringContainsString('Press m to arm merge', $view, 'the arm hint sits inside the viewport');
        self::assertStringContainsString('+32 more', $view, 'the overflow collapses into one marker row');
        self::assertStringContainsString('Dup 7', $view, 'the window shows the first budget-fitting rows');
        self::assertStringNotContainsString('Dup 8', $view, 'rows past the window are not drawn');
    }

    public function testAtATwentyFourRowViewportTheArmedQuestionIsVisibleWhileKeysAreCaptured(): void
    {
        $screen = $this->screenAt(100, 24, $this->wideGroup());
        [$opened] = $screen->update(new KeyMsg(KeyType::Enter));
        [$armed] = $opened->update($this->key('m'));

        self::assertNotNull($this->pending($armed), 'the gate is armed and capturing keys');

        $view = Ansi::strip($armed->view());

        self::assertStringContainsString("Type 'merge' to confirm", $view, 'the armed question renders inside the viewport');
        self::assertStringContainsString('+34 more', $view, 'the window tightens by the two rows the prompt takes');
    }
}
