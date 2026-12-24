<?php

/**
 * Wire-truth pins for the hub ingest boundary on the two single-row/list
 * rails that rode raw Coerce::map into screen state [review console-api-008,
 * phlix-console-client__api::S-api-007].
 *
 * HubClient::mapList() already sanitizes every hub LIST row at the boundary
 * (the double-escaping decision recorded there), but the two rails that
 * answer a single row — HubClient::createInvite() and ApiClient::myServers()
 * — passed the decoded body through the is_array gate `Coerce::map` alone,
 * which types the shape and neutralises nothing. A hostile hub therefore
 * painted ESC-CSI/OSC bytes into the invite row the screen renders and into
 * the serverName of every roster row.
 *
 * Both now apply the pinned family call shape
 * `Coerce::sanitizedMap(Coerce::map($row))` at the send site, and these tests
 * prove it two ways: behaviourally (control bytes in a scripted reply are
 * gone at the resolved value while the honest words and JSON types survive)
 * and structurally (the call shape itself is pinned per file, so the cure
 * cannot silently decay back to a bare map()).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Hub\HubClient;
use Phlix\Console\Config\TokenBundle;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class HubWireSanitizeBoundaryTest extends TestCase
{
    /**
     * The family's hostile payload: SGR colour, an OSC window-title steal, a
     * full-screen erase, DEL and NUL — plus the visible words that MUST
     * survive so a passing pin can never be silent compression.
     */
    private const HOSTILE = "\x1b[31mRed\x1b[0m \x1b]0;stolen-title\x07Title\x1b[2J\x7f\x00";

    /** A key carrying a BEL: the KEY must be sanitized, not only the leaf. */
    private const HOSTILE_KEY = "librar\x07y_id";

    /**
     * Assert a string carries no byte a terminal could execute: no ESC, BEL,
     * DEL, NUL, raw C1 lead byte or UTF-8-encoded C1 codepoint.
     */
    private static function assertTerminalInert(string $text, string $needle): void
    {
        self::assertSame(
            [],
            array_filter(
                ["\x1b", "\x07", "\x7f", "\x00", "\x9b", "\x9d", "\xC2\x9b", "\xC2\x9d"],
                static fn (string $byte): bool => str_contains($text, $byte),
            ),
            "sanitized {$needle} still carries terminal-control bytes",
        );
    }

    /** Every string leaf AND every string key of a row must be inert. */
    private static function assertRowTerminalInert(array $row, string $needle): void
    {
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                self::assertTerminalInert($key, "{$needle} key");
            }

            if (is_string($value)) {
                self::assertTerminalInert($value, "{$needle} leaf {$key}");
            } elseif (is_array($value)) {
                self::assertRowTerminalInert($value, "{$needle}[{$key}]");
            }
        }
    }

    /**
     * Non-vacuity proof: the scripted reply must really transport the control
     * bytes as JSON text, so the inertness asserted below is the sanitizer's
     * doing and never a payload that failed to encode (the r1 review's
     * vacuity trap in the C1 family).
     *
     * @param array<array-key,mixed> $body
     */
    private static function assertHostileBytesRideTheWire(array $body, string $needle): void
    {
        $json = strtolower((string) json_encode($body, JSON_THROW_ON_ERROR));

        self::assertStringContainsString('\\u001b', $json, "{$needle} payload must carry ESC across the wire");
        self::assertStringContainsString('\\u0007', $json, "{$needle} payload must carry BEL across the wire");
    }

    private function apiWith(FakeTransport $transport): ApiClient
    {
        $api = new ApiClient('https://hub', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return $api;
    }

    private function hubWith(FakeTransport $transport): HubClient
    {
        return new HubClient($this->apiWith($transport));
    }

    // ---- createInvite ---------------------------------------------------

    public function testCreateInviteSanitisesControlByteLeavesAtTheWireBoundary(): void
    {
        $reply = [
            'url' => 'https://hub/invite/t0ken' . "\x1b[2J",
            'token' => 't0ken',
            'expires_at' => 1780000000,
            'id' => "\x1b[31minv-1\x1b[0m",
            'permission' => self::HOSTILE,
            'max_uses' => 1,
            self::HOSTILE_KEY => null,
        ];
        $this->assertHostileBytesRideTheWire($reply, 'createInvite');

        $transport = (new FakeTransport())->json(201, $reply);

        $row = $this->await($this->hubWith($transport)->createInvite('srv-1'));

        self::assertRowTerminalInert($row, 'createInvite row');

        // Non-vacuity: the words survive the neutralisation.
        self::assertSame('inv-1', $row['id'], 'an SGR-wrapped id unwraps to the honest value');
        self::assertStringStartsWith('https://hub/invite/t0ken', $row['url']);
        self::assertStringContainsString('Red', $row['permission']);
        self::assertStringContainsString('Title', $row['permission']);
        self::assertSame('t0ken', $row['token'], 'honest text is byte-identical through the boundary');

        // The sanitized KEY lands under its real name, never as a phantom.
        self::assertArrayHasKey('library_id', $row, self::HOSTILE_KEY . ' must sanitize to library_id');
        self::assertCount(7, $row, 'no key is dropped or duplicated by the walk');

        // Type faithfulness: sanitizedTree leaves non-string leaves alone.
        self::assertSame(1780000000, $row['expires_at']);
        self::assertSame(1, $row['max_uses']);
        self::assertNull($row['library_id']);
    }

    public function testCreateInviteUsesThePinnedSanitizedMapCallShape(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Api/Hub/HubClient.php');

        self::assertStringContainsString(
            'Coerce::sanitizedMap(Coerce::map($resp))',
            $src,
            'the createInvite reply arm must stay the family call shape — a bare Coerce::map types the'
                . ' shape and neutralises nothing (console-api-008)',
        );
    }

    // ---- myServers ------------------------------------------------------

    public function testMyServersSanitisesControlByteLeavesAtTheWireBoundary(): void
    {
        $reply = ['servers' => [[
            'serverId' => 'h1',
            'serverName' => "\x1b[31mMain\x1b[0m Server",
            'status' => "\x1b[2Jactive",
            'hostnameCandidates' => ['alpha.example' . "\x1b]0;pwn\x07", self::HOSTILE],
            'relayActive' => true,
            'libraryCount' => 4,
            'lastSeenAt' => null,
            self::HOSTILE_KEY => 'sub',
        ]]];
        $this->assertHostileBytesRideTheWire($reply, 'myServers');

        $transport = (new FakeTransport())->json(200, $reply);

        $servers = $this->await($this->apiWith($transport)->myServers());

        self::assertCount(1, $servers);
        $row = $servers[0];

        self::assertRowTerminalInert($row, 'myServers row');

        // Non-vacuity: the visible words reached and passed the sanitizer.
        self::assertSame('Main Server', $row['serverName']);
        self::assertSame('active', $row['status'], 'the state machine can never be steered by an ANSI-decorated enum');
        self::assertSame('alpha.example', $row['hostnameCandidates'][0]);
        self::assertStringContainsString('Red', $row['hostnameCandidates'][1]);
        self::assertSame('h1', $row['serverId'], 'honest text is byte-identical through the boundary');

        // The invite-create path reads exactly this key off the roster row.
        self::assertSame('h1', $row['serverId']);

        // A nested list is walked too, and the sanitized KEY lands under its
        // real name.
        self::assertArrayHasKey('library_id', $row, self::HOSTILE_KEY . ' must sanitize to library_id');
        self::assertCount(8, $row, 'no key is dropped or duplicated by the walk');

        // Type faithfulness: non-string leaves keep their JSON type.
        self::assertSame(4, $row['libraryCount']);
        self::assertTrue($row['relayActive']);
        self::assertNull($row['lastSeenAt']);
    }

    public function testMyServersUsesThePinnedSanitizedMapCallShape(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Api/ApiClient.php');

        self::assertStringContainsString(
            'Coerce::sanitizedMap(Coerce::map($row))',
            $src,
            'the myServers row arm must stay the family call shape HubClient::mapList() pins — a bare'
                . ' Coerce::map is an is_array gate, not a sanitizer (console-api-008)',
        );
    }

    public function testTheSanitizeShapeHubClientMapListPinsIsTheSameCallShape(): void
    {
        // The family law in one place: all three hub ingest arms spell the
        // sanitizer identically, so a future rail has a shape to copy.
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Api/Hub/HubClient.php');

        self::assertSame(
            2,
            substr_count($src, 'Coerce::sanitizedMap(Coerce::map('),
            'mapList() and createInvite() are the two sanitizedMap call sites in this file',
        );
    }

    // ---- helpers --------------------------------------------------------

    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            function ($value) use (&$state): void {
                $state['value'] = $value;
                $state['done'] = true;
                Loop::stop();
            },
            function ($error) use (&$state): void {
                $state['error'] = $error;
                $state['done'] = true;
                Loop::stop();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }
}
