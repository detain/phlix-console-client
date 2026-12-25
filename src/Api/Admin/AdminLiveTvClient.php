<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\Channel;
use Phlix\Console\Api\Dto\Admin\GuideProgram;
use Phlix\Console\Api\Dto\Admin\Recording;
use Phlix\Console\Api\Dto\Admin\SeriesRule;
use Phlix\Console\Api\Dto\Admin\Tuner;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\I18n\Lang;
use React\Promise\PromiseInterface;

/**
 *
 * Typed client for the admin Live-TV rails (tuners, channels, guide,
 * recordings and series rules), split out of {@see AdminClient}
 * (S-admin-21 part 2). Byte-identical bodies.
 */
final class AdminLiveTvClient
{
    use AdminRailHelpers;

    /** The base path every Live-TV endpoint hangs off. */
    private const LIVETV = '/api/v1/admin/livetv';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    // ---- live tv -------------------------------------------------------

    /**
     * List the configured Live-TV tuners. {@see \Phlix\Server\Http\Controllers\Admin\AdminLiveTvController}
     * uses a THIRD envelope pattern — the data rides a TOP-LEVEL NAMED KEY
     * alongside `success` (`{success, tuners:[...]}`, NOT `{success, data}` and NOT
     * bare), so the list is read straight from `$body['tuners']`. A `{data:{tuners}}`
     * wrapper (the WRONG envelope) therefore yields an empty list. A rejection
     * re-surfaces the server's friendly `message` (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<list<Tuner>>
     */
    public function liveTvTuners(): PromiseInterface
    {
        return $this->api->send('GET', self::LIVETV . '/tuners')
            ->then(static fn (array $body): array => Tuner::listFromArray($body['tuners'] ?? null))
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Re-discover tuners (GET `/tuners/scan` rescans hardware/IPTV sources and
     * returns the refreshed set). Reads the top-level `tuners` named key. A
     * rejection re-surfaces the server's friendly `message` (see
     * {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<list<Tuner>>
     */
    public function scanTuners(): PromiseInterface
    {
        return $this->api->send('GET', self::LIVETV . '/tuners/scan')
            ->then(static fn (array $body): array => Tuner::listFromArray($body['tuners'] ?? null))
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Enable/disable a tuner (PUT `{enabled}`). Resolves the single updated
     * {@see Tuner} from the top-level `tuner` named key; a missing/non-array `tuner`
     * yields the tolerant empty default. Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<Tuner>
     */
    public function setTunerEnabled(string $id, bool $enabled): PromiseInterface
    {
        return $this->api->send('PUT', self::LIVETV . '/tuners/' . rawurlencode($id), [], ['enabled' => $enabled])
            ->then(static function (array $body): Tuner {
                $tuner = $body['tuner'] ?? null;

                return Tuner::fromArray(is_array($tuner) ? $tuner : []);
            })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Delete a tuner. The server returns `{success:true}` (or an empty body), so
     * this resolves null; rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<null>
     */
    public function deleteTuner(string $id): PromiseInterface
    {
        return $this->api->send('DELETE', self::LIVETV . '/tuners/' . rawurlencode($id))
            ->then(static fn (): null => null)
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * List the Live-TV channels. Reads the top-level `channels` named key; a
     * `{data:{channels}}` wrapper yields an empty list.
     *
     * @return PromiseInterface<list<Channel>>
     */
    public function liveTvChannels(): PromiseInterface
    {
        return $this->api->send('GET', self::LIVETV . '/channels')
            ->then(static fn (array $body): array => Channel::listFromArray($body['channels'] ?? null))
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Enable/disable a channel (PUT `{enabled}`; the server maps it onto
     * `visibility`). Resolves the single updated {@see Channel} from the top-level
     * `channel` named key. Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<Channel>
     */
    public function setChannelEnabled(string $id, bool $enabled): PromiseInterface
    {
        return $this->api->send('PUT', self::LIVETV . '/channels/' . rawurlencode($id), [], ['enabled' => $enabled])
            ->then(static function (array $body): Channel {
                $channel = $body['channel'] ?? null;

                return Channel::fromArray(is_array($channel) ? $channel : []);
            })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * List the guide programs, optionally scoped to a single channel (GET `/guide`
     * with an optional `channel_id`). Reads the top-level `programs` named key; a
     * `{data:{programs}}` wrapper yields an empty list.
     *
     * @return PromiseInterface<list<GuideProgram>>
     */
    public function liveTvGuide(?string $channelId = null): PromiseInterface
    {
        $query = $channelId === null ? [] : ['channel_id' => $channelId];

        return $this->api->send('GET', self::LIVETV . '/guide', $query)
            ->then(static fn (array $body): array => GuideProgram::listFromArray($body['programs'] ?? null))
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Refresh the EPG (POST `/guide/refresh`). UNLIKE the guide LIST, the refresh
     * response's `programs` key is the INT count of programs imported, so this
     * resolves that count. Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<int>
     */
    public function refreshGuide(): PromiseInterface
    {
        return $this->api->send('POST', self::LIVETV . '/guide/refresh')
            ->then(static fn (array $body): int => Coerce::int($body['programs'] ?? 0))
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * List recordings, optionally filtered by status (GET `/recordings` with an
     * optional `status`). Reads the top-level `recordings` named key; a
     * `{data:{recordings}}` wrapper yields an empty list.
     *
     * @return PromiseInterface<list<Recording>>
     */
    public function recordings(?string $status = null): PromiseInterface
    {
        $query = $status === null ? [] : ['status' => $status];

        return $this->api->send('GET', self::LIVETV . '/recordings', $query)
            ->then(static fn (array $body): array => Recording::listFromArray($body['recordings'] ?? null))
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * List the next upcoming recordings (GET `/recordings/upcoming?limit`). Reads
     * the top-level `recordings` named key.
     *
     * @return PromiseInterface<list<Recording>>
     */
    public function upcomingRecordings(int $limit = 10): PromiseInterface
    {
        return $this->api->send('GET', self::LIVETV . '/recordings/upcoming', ['limit' => $limit])
            ->then(static fn (array $body): array => Recording::listFromArray($body['recordings'] ?? null))
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Delete a recording. The server returns `{success:true}` (or an empty body),
     * so this resolves null; rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<null>
     */
    public function deleteRecording(string $id): PromiseInterface
    {
        return $this->api->send('DELETE', self::LIVETV . '/recordings/' . rawurlencode($id))
            ->then(static fn (): null => null)
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * List the series-recording rules. Reads the top-level `rules` named key; a
     * `{data:{rules}}` wrapper yields an empty list.
     *
     * @return PromiseInterface<list<SeriesRule>>
     */
    public function seriesRules(): PromiseInterface
    {
        return $this->api->send('GET', self::LIVETV . '/series-rules')
            ->then(static fn (array $body): array => SeriesRule::listFromArray($body['rules'] ?? null))
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Delete a series rule. The server returns `{success:true}` (or an empty
     * body), so this resolves null; rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<null>
     */
    public function deleteSeriesRule(string $id): PromiseInterface
    {
        return $this->api->send('DELETE', self::LIVETV . '/series-rules/' . rawurlencode($id))
            ->then(static fn (): null => null)
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Schedule a one-off recording FROM a selected guide program — the caller
     * passes the program's `channel_id`, `start_time`/`end_time` (epoch ints),
     * `title`, and `program_id` directly, so no manual time entry is ever needed.
     * The POST body is `{channel_id, start_time, end_time, title?, program_id?,
     * priority?}` (a blank title / null program_id / null priority is omitted).
     * Resolves a confirmation string on a 200 — the server's own `message` first,
     * the curated catalog sentence `admin.livetv.recording_scheduled` on a silent
     * body [review console-admin-004: the literal 'Recording scheduled' shadowed
     * that byte-identical key, which now carries the fallback]. Rejects with the server's friendly `message`
     * on a 400 (missing channel/start/end) or 500 (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<string>
     */
    public function createRecording(string $channelId, int $startTime, int $endTime, string $title, ?string $programId, ?int $priority): PromiseInterface
    {
        $body = [
            'channel_id' => $channelId,
            'start_time' => $startTime,
            'end_time' => $endTime,
        ];
        if ($title !== '') {
            $body['title'] = $title;
        }
        if ($programId !== null && $programId !== '') {
            $body['program_id'] = $programId;
        }
        if ($priority !== null) {
            $body['priority'] = $priority;
        }

        return $this->api->send('POST', self::LIVETV . '/recordings', [], $body)->then(
            static fn (array $resp): string => self::messageOr($resp, Lang::t('admin.livetv.recording_scheduled')),
            self::reThrowFriendly(...),
        );
    }

    /**
     * Create a series-recording rule FROM a selected guide program — the caller
     * passes the program's `series_id` and `channel_id`. The POST body is
     * `{series_id, channel_id, title?, priority?, pre_padding_seconds?,
     * post_padding_seconds?, max_recordings?, days_ahead?}`; every null optional is
     * OMITTED so the server applies its defaults. Resolves a confirmation string;
     * server prose rides first and the curated `admin.livetv.rule_created` sentence
     * is the silent-body fallback ([review console-admin-004] — the literal used to
     * shadow the key AND the body's `message` was never read here at all);
     * rejects with the server's friendly `message` on a 400 (missing
     * series/channel) or 500 (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<string>
     */
    public function createSeriesRule(string $seriesId, string $channelId, string $title, ?int $priority, ?int $prePad, ?int $postPad, ?int $maxRecordings, ?int $daysAhead): PromiseInterface
    {
        $body = [
            'series_id' => $seriesId,
            'channel_id' => $channelId,
        ];
        if ($title !== '') {
            $body['title'] = $title;
        }
        $body += self::ruleOptionals($priority, $prePad, $postPad, $maxRecordings, $daysAhead);

        return $this->api->send('POST', self::LIVETV . '/series-rules', [], $body)->then(
            static fn (array $resp): string => self::messageOr($resp, Lang::t('admin.livetv.rule_created')),
            self::reThrowFriendly(...),
        );
    }

    /**
     * Update a series-recording rule (PUT `/series-rules/{id}`). Every field is
     * optional: the body carries ONLY the provided (non-null, and for the title
     * non-blank) fields, so an unchanged value is left as-is server-side. Resolves a
     * confirmation string — server prose first, the curated
     * `admin.livetv.rule_updated` sentence on a silent body ([review
     * console-admin-004], same shadowing cure as {@see createSeriesRule()});
     * rejects with the server's friendly `message` on a 400 /
     * 404 (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<string>
     */
    public function updateSeriesRule(string $id, ?string $title, ?int $priority, ?int $prePad, ?int $postPad, ?int $maxRecordings, ?int $daysAhead): PromiseInterface
    {
        $body = [];
        if ($title !== null && $title !== '') {
            $body['title'] = $title;
        }
        $body += self::ruleOptionals($priority, $prePad, $postPad, $maxRecordings, $daysAhead);

        // The docblock re-declaration is load-bearing: the optional-title
        // guard above makes phpstan 2.3.1 CERTAIN $body is a non-empty-array
        // (it flags `=== []` identical.alwaysFalse — a false positive; the
        // all-null call genuinely sends a null body, pinned by
        // AdminClientTest). Re-stating the possible-empty map type at the
        // decision point expresses the real contract; behavior is
        // byte-identical.
        /** @var array<string, int|non-empty-string> $payload */
        $payload = $body;

        return $this->api->send('PUT', self::LIVETV . '/series-rules/' . rawurlencode($id), [], $payload === [] ? null : $payload)->then(
            static fn (array $resp): string => self::messageOr($resp, Lang::t('admin.livetv.rule_updated')),
            self::reThrowFriendly(...),
        );
    }

    /**
     * Build the optional numeric fields shared by the series-rule create/update
     * bodies, omitting every null so the server keeps its default / current value.
     *
     * @return array<string, int>
     */
    private static function ruleOptionals(?int $priority, ?int $prePad, ?int $postPad, ?int $maxRecordings, ?int $daysAhead): array
    {
        $body = [];
        if ($priority !== null) {
            $body['priority'] = $priority;
        }
        if ($prePad !== null) {
            $body['pre_padding_seconds'] = $prePad;
        }
        if ($postPad !== null) {
            $body['post_padding_seconds'] = $postPad;
        }
        if ($maxRecordings !== null) {
            $body['max_recordings'] = $maxRecordings;
        }
        if ($daysAhead !== null) {
            $body['days_ahead'] = $daysAhead;
        }

        return $body;
    }

    /**
     * Rename a tuner (PUT `/tuners/{id}` `{name}`). Reuses the existing
     * enabled-toggle endpoint with a `name` field. Resolves the single updated
     * {@see Tuner} from the top-level `tuner` named key; a missing/non-array `tuner`
     * yields the tolerant empty default. Rejects with the server's friendly
     * `message` on non-2xx (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<Tuner>
     */
    public function renameTuner(string $id, string $name): PromiseInterface
    {
        return $this->api->send('PUT', self::LIVETV . '/tuners/' . rawurlencode($id), [], ['name' => $name])
            ->then(static function (array $body): Tuner {
                $tuner = $body['tuner'] ?? null;

                return Tuner::fromArray(is_array($tuner) ? $tuner : []);
            })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Rename a channel (PUT `/channels/{id}` `{name}`). Reuses the existing
     * enabled-toggle endpoint with a `name` field. Resolves the single updated
     * {@see Channel} from the top-level `channel` named key. Rejects with the
     * server's friendly `message` on non-2xx (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<Channel>
     */
    public function renameChannel(string $id, string $name): PromiseInterface
    {
        return $this->api->send('PUT', self::LIVETV . '/channels/' . rawurlencode($id), [], ['name' => $name])
            ->then(static function (array $body): Channel {
                $channel = $body['channel'] ?? null;

                return Channel::fromArray(is_array($channel) ? $channel : []);
            })->otherwise(self::reThrowFriendly(...));
    }
}
