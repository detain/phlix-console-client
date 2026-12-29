<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Cast;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Cast\CastDevice;
use Phlix\Console\Api\Dto\Cast\CastStatus;
use Phlix\Console\Api\Dto\Coerce;
use React\Promise\PromiseInterface;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * The typed client for the server's four cast backends (Chromecast, Roku,
 * AirPlay, DLNA), layered over {@see ApiClient::send()}.
 *
 * All cast routes are UNAUTHED + TOP-LEVEL (no `{success, data}` envelope; the
 * Bearer header `send()` attaches is harmless), and each backend's routes only
 * exist when its manager is configured on the box. {@see discover()} is therefore
 * per-backend fault-tolerant: a backend that 404s / errors / returns a non-array
 * contributes zero devices. The aggregate rejects ONLY when every leg fails — a
 * total outage is an error, not an empty network [phlix-console-playback-033].
 *
 * Capability-gated transport verbs (DLNA resume, Roku stop, Roku/AirPlay seek)
 * resolve `''` synchronously via {@see resolve()} WITHOUT issuing a request,
 * honouring {@see CastBackend}'s capability flags.
 *
 * START-POSITION REFUSAL [finding console-playback-068 / S-playback-052]:
 * casting a continuing video starts it from zero, and {@see castTo()} carries
 * NO position argument — by wire-check, not oversight (checked against
 * phlix-server on 2026-12-29). None of the four cast-send bridges reads a
 * start position: ChromecastController::cast() accepts only media_url /
 * mime_type / title / duration, RokuController::sendMedia() only media_url /
 * mime_type / title / thumbnail, AirPlayController::stream() only audio_url /
 * content_type / duration, and RendererListController::playTo() only
 * media_item_id / uri / metadata. DLNA's media_item_id is session identity,
 * not a resume key — PlayToSession::setMediaItem() zeroes the position before
 * play(). Every controller reads a whitelist, so a position key shipped in a
 * send body would be silently ignored: the honest refusal is to send none.
 * The resume rail that DOES exist on the wire is the post-start seek —
 * /seek with position_ms (Chromecast) or position_ticks (DLNA), already
 * implemented by {@see seek()} — so a saved position is reachable only as
 * cast-then-seek once the session exists. CastClientTest pins the four send
 * bodies' exact key sets so this refusal and the wire cannot drift apart
 * unnoticed.
 */
final class CastClient
{
    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    /**
     * The exception classes the legs of the MOST RECENT {@see discover()}
     * rejected with, in leg order, de-duplicated [finding
     * console-playback-080]. The device-list leg maps a rejection to an empty
     * slice — the Throwable used to evaporate right there. The CLASS is all
     * this channel keeps (never the message): wire prose must not reach the UI
     * verbatim, but "which failure families killed the backends" is a code
     * identifier, safe for the error row to cite. Read it through
     * {@see lastDiscoveryFailureClasses()}; each new discovery resets it.
     *
     * @var list<class-string<\Throwable>>
     */
    private array $discoveryFailureClasses = [];

    /**
     * The per-backend failure classes collected by the last {@see discover()}
     * — the sanitized detail channel an error row cites beside its curated
     * sentence [finding console-playback-080].
     *
     * @return list<class-string<\Throwable>>
     */
    public function lastDiscoveryFailureClasses(): array
    {
        return $this->discoveryFailureClasses;
    }

    /**
     * One failed leg: keep its class, drop its message. Called from every
     * leg's rejection arm, so no rejection evaporates without a trace.
     */
    private function noteDiscoveryFailure(\Throwable $e): void
    {
        $class = $e::class;
        if (!in_array($class, $this->discoveryFailureClasses, true)) {
            $this->discoveryFailureClasses[] = $class;
        }
    }

    /**
     * Discover every reachable cast target across all four backends concurrently.
     * Each leg reads its top-level list (`devices` for cast/roku/airplay,
     * `renderers` for DLNA), maps the rows into {@see CastDevice}s, and reports
     * whether it failed — a PARTIAL outage just contributes empty slices, but an
     * ALL-legs failure is an error, not an empty network, so the aggregate
     * rejects [phlix-console-playback-033]. Surviving slices flatten in
     * Chromecast → Roku → AirPlay → DLNA order.
     *
     * @return PromiseInterface<list<CastDevice>>
     */
    public function discover(): PromiseInterface
    {
        // The channel describes THIS fan-out, never a stale earlier one.
        $this->discoveryFailureClasses = [];

        $legs = [
            $this->discoverBackend(
                CastBackend::Chromecast,
                'devices',
                static fn (array $row): CastDevice => CastDevice::fromChromecast($row),
            ),
            $this->discoverBackend(
                CastBackend::Roku,
                'devices',
                static fn (array $row): CastDevice => CastDevice::fromRoku($row),
            ),
            $this->discoverBackend(
                CastBackend::AirPlay,
                'devices',
                static fn (array $row): CastDevice => CastDevice::fromAirPlay($row),
            ),
            $this->discoverBackend(
                CastBackend::Dlna,
                'renderers',
                static fn (array $row): CastDevice => CastDevice::fromDlna($row),
            ),
        ];

        return all($legs)->then(static function (array $slices): array {
            /** @var list<CastDevice> $devices */
            $devices = [];
            $failed = 0;
            foreach ($slices as [$slice, $isFailure]) {
                if ($isFailure) {
                    $failed++;
                    continue;
                }
                foreach ($slice as $device) {
                    $devices[] = $device;
                }
            }

            if ($failed === count($slices)) {
                // Log-only text: ExceptionSentences turns this rejection into the
                // user-facing line, never leaks it verbatim. What died per leg
                // rides the class channel [finding console-playback-080], which
                // the caller's error row cites beside this sentence.
                throw new \RuntimeException('cast discovery failed on every backend');
            }

            return $devices;
        });
    }

    /**
     * One discovery leg: GET the backend's device/renderer list, map the top-level
     * `$key` rows into {@see CastDevice}s, and resolve a [devices, failed] tuple —
     * a failure (404 / error / non-array) yields an EMPTY slice flagged true, so
     * {@see discover()} can tell a total outage from an empty network while a
     * partial one still degrades to the surviving slices.
     *
     * @param \Closure(array<array-key,mixed>): CastDevice $factory
     * @return PromiseInterface<array{list<CastDevice>, bool}>
     */
    private function discoverBackend(CastBackend $backend, string $key, \Closure $factory): PromiseInterface
    {
        return $this->api->send('GET', $backend->devicesPath())
            ->then(
                static fn (array $body): array => [self::mapList($body[$key] ?? null, $factory), false],
                function (\Throwable $e): array {
                    // The slice is empty and flagged, but the Throwable no
                    // longer evaporates here [finding console-playback-080]:
                    // its class joins the detail channel discover()'s
                    // rejection is cited against.
                    $this->noteDiscoveryFailure($e);

                    return [[], true];
                },
            );
    }

    /**
     * Container types the cast bridges understand, keyed by lower-case file
     * extension. Unknown extensions resolve to null on purpose: a guess is a
     * claim we cannot honour, and the server applies its own declared default.
     */
    private const MIME_BY_EXTENSION = [
        'mp4' => 'video/mp4',
        'm4v' => 'video/mp4',
        'mkv' => 'video/x-matroska',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        'avi' => 'video/x-msvideo',
        'ts' => 'video/mp2t',
        'm2ts' => 'video/mp2t',
        'wmv' => 'video/x-ms-wmv',
        'flv' => 'video/x-flv',
        'm3u8' => 'application/x-mpegurl',
    ];

    /**
     * Derive the container mime from a source path or URL (query/fragment are
     * stripped before the extension lookup). Returns null when nothing proves
     * the container — signed stream URLs are typically extensionless.
     */
    public static function mimeForPath(string $path): ?string
    {
        $clean = parse_url($path, PHP_URL_PATH);
        if (!is_string($clean) || $clean === '') {
            $clean = $path;
        }

        $extension = strtolower(pathinfo($clean, PATHINFO_EXTENSION));

        return self::MIME_BY_EXTENSION[$extension] ?? null;
    }

    /**
     * Drop the mime placeholder keys; a null mime means "no announcement".
     *
     * @param array<array-key, mixed> $body
     * @return array<array-key, mixed>
     */
    private static function castBody(array $body): array
    {
        return array_filter($body, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Cast a media item to a device. Each backend takes a different send endpoint
     * and body (the field landmines are honoured: AirPlay uses `audio_url` +
     * `content_type`; DLNA needs both `media_item_id` and `uri`). Resolves the
     * `session_id` (or `state` when absent) string; rejects with the server `error`
     * on a non-2xx (the {@see \Phlix\Console\Api\ApiError} carries it).
     *
     * The container mime is honest [S-playback-29]: an explicit `$mimeType` from
     * caller metadata wins, else it is derived from the media URL, else the mime
     * key is omitted entirely — the old hardcoded `video/mp4` lie made mkv and
     * HLS sources die device-side. DLNA never announces: the server resolves the
     * item by id.
     *
     * No `$startPosition` parameter exists on purpose: the server cast bridge
     * accepts no start position on any backend — see the class header's
     * wire-check refusal [finding console-playback-068].
     *
     * @return PromiseInterface<string>
     */
    public function castTo(
        CastDevice $device,
        string $mediaItemId,
        string $mediaUrl,
        string $title,
        ?string $thumbnail,
        ?int $durationSecs,
        ?string $mimeType = null,
    ): PromiseInterface {
        $mime = $mimeType ?? self::mimeForPath($mediaUrl);

        [$suffix, $body] = match ($device->backend) {
            CastBackend::Chromecast => ['/cast', self::castBody([
                'media_url' => $mediaUrl,
                'mime_type' => $mime,
                'title' => $title,
                'duration' => $durationSecs ?? 0,
            ])],
            CastBackend::Roku => ['/send', self::castBody([
                'media_url' => $mediaUrl,
                'mime_type' => $mime,
                'title' => $title,
                'thumbnail' => $thumbnail ?? '',
            ])],
            CastBackend::AirPlay => ['/stream', self::castBody([
                'audio_url' => $mediaUrl,
                'content_type' => $mime,
                'duration' => $durationSecs ?? 0,
            ])],
            CastBackend::Dlna => ['/play', [
                'media_item_id' => $mediaItemId,
                'uri' => $mediaUrl,
            ]],
        };

        return $this->api->send('POST', $device->backend->devicePath($device->id) . $suffix, [], $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['session_id'] ?? ($resp['state'] ?? '')));
    }

    /**
     * Pause playback on a device. Roku has no pause endpoint — its ECP `Play` key
     * toggles play/pause — so Roku posts `…/key/Play`. Resolves the new `state`
     * (or `''`).
     *
     * @return PromiseInterface<string>
     */
    public function pause(CastDevice $device): PromiseInterface
    {
        $suffix = $device->backend === CastBackend::Roku ? '/key/Play' : '/pause';

        return $this->command($device, $suffix);
    }

    /**
     * Resume playback. Chromecast → `…/play`, Roku → `…/key/Play` (toggle), AirPlay
     * → `…/resume`. DLNA has NO resume endpoint, so this resolves `''` WITHOUT a
     * request (honouring `canResume() === false`). Resolves the new `state`.
     *
     * @return PromiseInterface<string>
     */
    public function resume(CastDevice $device): PromiseInterface
    {
        if (!$device->backend->canResume()) {
            return resolve('');
        }

        $suffix = match ($device->backend) {
            CastBackend::Chromecast => '/play',
            CastBackend::Roku => '/key/Play',
            default => '/resume',
        };

        return $this->command($device, $suffix);
    }

    /**
     * Stop playback. Chromecast/AirPlay/DLNA → `…/stop`. Roku has no reliable Stop,
     * so this resolves `''` WITHOUT a request (honouring `canStop() === false`).
     * Resolves the new `state` (or `''`).
     *
     * @return PromiseInterface<string>
     */
    public function stop(CastDevice $device): PromiseInterface
    {
        if (!$device->backend->canStop()) {
            return resolve('');
        }

        return $this->command($device, '/stop');
    }

    /**
     * Seek to $positionMs. Chromecast → `…/seek {position_ms}`; DLNA → `…/seek
     * {position_ticks}` (100-ns ticks = ms × 10000). Roku/AirPlay cannot seek, so
     * this resolves `''` WITHOUT a request (honouring `canSeek() === false`).
     * Resolves the new `state` (or `''`).
     *
     * @return PromiseInterface<string>
     */
    public function seek(CastDevice $device, int $positionMs): PromiseInterface
    {
        if (!$device->backend->canSeek()) {
            return resolve('');
        }

        $body = $device->backend === CastBackend::Dlna
            // Saturating: a max-range seek must never ship scientific-notation
            // ticks to a device that parses them as a number.
            ? ['position_ticks' => Coerce::clampedMul($positionMs, 10000)]
            : ['position_ms' => $positionMs];

        return $this->api->send('POST', $device->backend->devicePath($device->id) . '/seek', [], $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['state'] ?? ''));
    }

    /**
     * Fetch a device's current playback status. GET `…/{id}/status` mapped into a
     * {@see CastStatus} (tolerant of either the active or inactive shape).
     *
     * @return PromiseInterface<CastStatus>
     */
    public function status(CastDevice $device): PromiseInterface
    {
        return $this->api->send('GET', $device->backend->devicePath($device->id) . '/status')
            ->then(static fn (array $body): CastStatus => CastStatus::fromArray($body));
    }

    /**
     * POST a bodiless transport command and resolve the new `state` (or `''`).
     *
     * @return PromiseInterface<string>
     */
    private function command(CastDevice $device, string $suffix): PromiseInterface
    {
        return $this->api->send('POST', $device->backend->devicePath($device->id) . $suffix)
            ->then(static fn (array $resp): string => Coerce::str($resp['state'] ?? ''));
    }

    /**
     * Map every array row of a loosely-typed list payload through $factory,
     * skipping any non-array entry. Returns a re-indexed `list<T>`.
     *
     * @template T
     * @param mixed                               $rows
     * @param \Closure(array<array-key,mixed>): T $factory
     * @return list<T>
     */
    private static function mapList(mixed $rows, \Closure $factory): array
    {
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = $factory($row);
            }
        }

        return $out;
    }
}
