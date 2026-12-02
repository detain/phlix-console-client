<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Hub;

use Phlix\Console\Api\SyncPlay\HubRelayConsumer;
use Phlix\Console\Api\SyncPlay\PendingPlayMediaCommand;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Client-side dedupe window on the hub-relay dispatch point
 * (phlix-console-once-049).
 *
 * The hub's fan-out can deliver the same `pending_command` frame to one
 * socket twice (a double push, or a re-delivery after a re-dial); two
 * answers to one voice command would load the title twice. Ingestion
 * therefore answers a `(server_id, media_id, issued_at)` triple at most
 * once per {@see HubRelayConsumer::DUPLICATE_COMMAND_WINDOW_SECONDS} and
 * re-admits the triple only after the window expires.
 *
 * Pure-logic pins through the private `handleFrame()` (same reflection
 * convention as Unit/Api/SyncPlay/HubRelayConsumerTest) — no socket, no
 * event loop. All fixtures stamp `issued_at = time()` so every case lives
 * well inside the 60s stale horizon and cannot be convicted by it.
 */
final class HubRelayDedupeTest extends TestCase
{
    /**
     * The relay's fan-out double-push: two identical frames inside the
     * window answer exactly once (a third for good measure).
     */
    public function testIdenticalTripleInsideTheWindowAnswersOnce(): void
    {
        $received = [];
        $consumer = $this->newConsumer($received);

        $frame = $this->frame('srv-123', 'media-1', time());
        $this->invokeHandleFrame($consumer, $frame);
        $this->invokeHandleFrame($consumer, $frame);
        $this->invokeHandleFrame($consumer, $frame);

        self::assertSame(
            [['srv-123', 'media-1', $this->issuedFrom($frame)]],
            $received,
            'identical frames inside the window must answer once',
        );
    }

    /**
     * The dedupe key is the TRIPLE, not the frame bytes: a re-delivery
     * whose only difference is the (non-key) title is still the same
     * command and still answers once.
     */
    public function testTripleKeyNotFrameIdentity(): void
    {
        $received = [];
        $consumer = $this->newConsumer($received);

        $issued = time();
        $this->invokeHandleFrame($consumer, $this->frame('srv-123', 'media-1', $issued, 'Dune'));
        $this->invokeHandleFrame($consumer, $this->frame('srv-123', 'media-1', $issued, 'Dune Part Two'));

        self::assertCount(1, $received, 'title is not part of the idempotence triple');
    }

    /**
     * Distinct triples all answer: differing in any single element of the
     * triple (media, server, issued_at) defeats the dedupe key — and the
     * separator inside an id can never forge a collision.
     */
    public function testDistinctTriplesAllAnswer(): void
    {
        $received = [];
        $consumer = $this->newConsumer($received);

        $issued = time();
        $this->invokeHandleFrame($consumer, $this->frame('srv-123', 'media-1', $issued));
        $this->invokeHandleFrame($consumer, $this->frame('srv-123', 'media-2', $issued));
        $this->invokeHandleFrame($consumer, $this->frame('srv-999', 'media-1', $issued));
        $this->invokeHandleFrame($consumer, $this->frame('srv-123', 'media-1', $issued + 1));

        // Separator-collision probe: the naive ':' join of ('a:b','c',t)
        // equals the join of ('a','b:c',t); the parser-sanitized fields are
        // NUL-free and the key joins on NUL, so these stay distinct triples.
        $this->invokeHandleFrame($consumer, $this->frame('a:b', 'c', $issued));
        $this->invokeHandleFrame($consumer, $this->frame('a', 'b:c', $issued));

        self::assertCount(6, $received, 'every distinct triple must reach the dispatch point');
    }

    /**
     * Window expiry re-admits: once the window stamp is older than the
     * window, the same triple answers again. The stamp is aged through
     * reflection with a five-second margin instead of a wall-clock sleep,
     * so the case is deterministic and the frames themselves stay fresh
     * (a late echo of the ORIGINAL triple — same `issued_at` — is exactly
     * the "re-delivered after the window" shape the re-admit governs).
     */
    public function testWindowExpiryReadmitsTheSameTriple(): void
    {
        $received = [];
        $consumer = $this->newConsumer($received);

        $frame = $this->frame('srv-123', 'media-1', time());
        $this->invokeHandleFrame($consumer, $frame);
        $this->invokeHandleFrame($consumer, $frame);
        self::assertCount(1, $received, 'precondition: the duplicate answered suppressed');

        $property = (new ReflectionClass($consumer))->getProperty('answeredCommands');
        $property->setAccessible(true);
        /** @var array<string,int> $map */
        $map = $property->getValue($consumer);
        self::assertCount(1, $map, 'precondition: exactly one window stamp is held');

        $key = (string) array_key_first($map);
        $map[$key] = time() - HubRelayConsumer::DUPLICATE_COMMAND_WINDOW_SECONDS - 5;
        $property->setValue($consumer, $map);

        $this->invokeHandleFrame($consumer, $frame);

        self::assertCount(2, $received, 'the same triple must re-admit after the window expires');
    }

    /**
     * The stamp marks ADMISSION, not handler success: a first answer that
     * throws is error_log'd loudly (phlix-console-playback-021) and the
     * suppressed echo inside the window hides nothing unreported. This
     * pins the deliberate semantics against a future "retry duplicates
     * after failure" drift.
     */
    public function testThrowingFirstAnswerStillSuppressesTheWindowDuplicate(): void
    {
        $calls = 0;
        $consumer = new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (PendingPlayMediaCommand $command) use (&$calls): void {
                $calls++;
                throw new \RuntimeException('loader exploded');
            },
        );

        $frame = $this->frame('srv-123', 'media-1', time());

        $logFile = tempnam(sys_get_temp_dir(), 'phlix-hr-');
        self::assertIsString($logFile);
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            $this->invokeHandleFrame($consumer, $frame);
            $this->invokeHandleFrame($consumer, $frame);
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }
        unlink($logFile);

        self::assertSame(1, $calls, 'the window suppresses the echo even after a failed answer');
    }

    /**
     * Stale replays never enter the window: a frame dropped by the
     * freshness guard must not stamp an idempotence key (the guards are
     * ordered so the stale drop runs first). Verified behaviorally: a
     * stale-looking triple followed by the same triple issued freshly
     * still answers, and an echo of the fresh one is suppressed.
     */
    public function testStaleDropNeverStampsTheWindow(): void
    {
        $received = [];
        $consumer = $this->newConsumer($received);

        $stale = time() - HubRelayConsumer::STALE_COMMAND_HORIZON_SECONDS - 5;
        $this->invokeHandleFrame($consumer, $this->frame('srv-123', 'media-1', $stale));
        self::assertSame([], $received, 'precondition: the stale frame dropped');

        $fresh = $this->frame('srv-123', 'media-2', time());
        $this->invokeHandleFrame($consumer, $fresh);
        $this->invokeHandleFrame($consumer, $fresh);

        self::assertCount(1, $received, 'the fresh frame answered once, echo suppressed');
    }

    /**
     * @param list<array{string,string,int}> $received
     */
    private function newConsumer(array &$received): HubRelayConsumer
    {
        return new HubRelayConsumer(
            hubBaseUrl: 'http://hub.example.com',
            serverId: 'srv-123',
            tokenProvider: static fn (): string => 'relay-token',
            onPendingCommand: static function (PendingPlayMediaCommand $command) use (&$received): void {
                $received[] = [$command->serverId, $command->mediaId, $command->issuedAt];
            },
        );
    }

    private function frame(string $serverId, string $mediaId, int $issuedAt, string $title = 'T'): string
    {
        return (string) json_encode([
            'type' => 'pending_command',
            'command' => 'play_media',
            'server_id' => $serverId,
            'media_id' => $mediaId,
            'title' => $title,
            'issued_at' => $issuedAt,
            'source' => 'alexa',
        ], JSON_THROW_ON_ERROR);
    }

    private function issuedFrom(string $frame): int
    {
        /** @var array{issued_at:int} $decoded */
        $decoded = json_decode($frame, true, 512, JSON_THROW_ON_ERROR);
        return $decoded['issued_at'];
    }

    /**
     * Invoke the private handleFrame() (same convention as
     * Unit/Api/SyncPlay/HubRelayConsumerTest).
     */
    private function invokeHandleFrame(HubRelayConsumer $consumer, string $raw): void
    {
        $method = (new ReflectionClass($consumer))->getMethod('handleFrame');
        $method->setAccessible(true);
        $method->invoke($consumer, $raw);
    }
}
