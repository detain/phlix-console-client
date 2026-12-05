<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\Parental\AccessSchedule;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileStreamLimit;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileTag;
use Phlix\Console\Api\Dto\Coerce;
use React\Promise\PromiseInterface;

/**
 *
 * Typed client for the user-scoped profile parental rails (access
 * schedules, tags and stream limits), split out of {@see AdminClient}
 * (S-admin-21 part 4). Byte-identical bodies.
 *
 * DUAL AUTHORITY. These rails deliberately call the user-scoped
 * `/api/v1/profiles/...` twins — NOT the `/api/v1/admin/...` group most
 * of the admin surface hangs off — plain-auth routes that enforce
 * owner-or-admin per-profile in the handler (server `ProfileAccessPolicy`).
 * An admin's token is also a member token, so the narrower route is exactly
 * as authorised for these edits while keeping each request to the principle
 * of least privilege; only the profile-by-id endpoints that truly
 * require admin scope (update/delete/PIN — split out in S-admin-21 part 3
 * to {@see AdminUserProfilesClient}) use the admin group. See the route
 * comments at {@see self::profileSchedules()} et al.
 */
final class AdminParentalClient
{
    use AdminRailHelpers;

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    // ---- parental controls (schedules) ---------------------------------
    //
    // These routes, and the tags/stream-limits siblings below, are the
    // user-scoped '/api/v1/profiles/...' twins — NOT the profile-by-id admin
    // rails ({@see AdminUserProfilesClient}) — by least privilege: the server
    // accepts the admin's member token on them and enforces owner-or-admin
    // per profile (ProfileAccessPolicy). Every $profileId path segment here is
    // rawurlencoded ([phlix-console-admin-040]) — ids are opaque strings and a
    // byte like '/' or ' ' must not splice or split the route.

    /**
     * List a profile's access schedules. UNLIKE the user/plugins endpoints (and
     * LIKE the dashboard / backup), the access-schedule controller returns data
     * at the TOP LEVEL with NO `{success, data}` envelope, so the list is read
     * straight from `$body['schedules']`. A non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<AccessSchedule>>
     */
    public function profileSchedules(string $profileId): PromiseInterface
    {
        return $this->api->send('GET', '/api/v1/profiles/' . rawurlencode($profileId) . '/schedules')
            ->then(static function (array $body): array {
                return self::mapList(
                    $body['schedules'] ?? null,
                    static fn (array $row): AccessSchedule => AccessSchedule::fromArray($row),
                );
            });
    }

    /**
     * Create an access schedule for a profile. The body is `{name, start_time,
     * end_time, days_of_week, is_active?}`; on 201 the server returns
     * `{schedule_id, message}` and this resolves the `message`. Rejects with the
     * server `error` on a 400 (validation) — the {@see \Phlix\Console\Api\ApiError}
     * carries it as the exception message.
     *
     * @param list<string> $daysOfWeek
     * @return PromiseInterface<string>
     */
    public function createProfileSchedule(string $profileId, string $name, string $startTime, string $endTime, array $daysOfWeek, bool $isActive = true): PromiseInterface
    {
        return $this->api->send('POST', '/api/v1/profiles/' . rawurlencode($profileId) . '/schedules', [], [
            'name' => $name,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'days_of_week' => $daysOfWeek,
            'is_active' => $isActive,
        ])->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Delete a profile's access schedule. Resolves the server `message`; rejects
     * with the server `error` on a 404.
     *
     * @return PromiseInterface<string>
     */
    public function deleteProfileSchedule(string $profileId, int $scheduleId): PromiseInterface
    {
        return $this->api->send('DELETE', '/api/v1/profiles/' . rawurlencode($profileId) . '/schedules/' . $scheduleId)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    // ---- parental controls (tags) ---------------------------------------

    /**
     * List a profile's tags. Like the schedules endpoint, the tag controller
     * returns data at the TOP LEVEL with NO envelope, so the list is read straight
     * from `$body['tags']`. A non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<ProfileTag>>
     */
    public function profileTags(string $profileId): PromiseInterface
    {
        return $this->api->send('GET', '/api/v1/profiles/' . rawurlencode($profileId) . '/tags')
            ->then(static function (array $body): array {
                return self::mapList(
                    $body['tags'] ?? null,
                    static fn (array $row): ProfileTag => ProfileTag::fromArray($row),
                );
            });
    }

    /**
     * Add a tag to a profile. The body is `{tag, type}` (`type` is `blocked` or
     * `allowed`); on 201 the server returns `{tag_id, message}` and this resolves
     * the `message`. Rejects with the server `error` on a 400 (validation) —
     * the {@see \Phlix\Console\Api\ApiError} carries it as the exception message.
     *
     * @return PromiseInterface<string>
     */
    public function addProfileTag(string $profileId, string $tag, string $tagType): PromiseInterface
    {
        return $this->api->send('POST', '/api/v1/profiles/' . rawurlencode($profileId) . '/tags', [], [
            'tag' => $tag,
            // S325b: canonical wire key (@phlix/contracts v0.4.4 / server
            // emission). `type` remained accepted additively since S233, but
            // `tag_type` is the declared spelling every consumer converges on.
            'tag_type' => $tagType,
        ])->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Remove a tag from a profile. Resolves the server `message`; rejects with
     * the server `error` on a 404.
     *
     * @return PromiseInterface<string>
     */
    public function deleteProfileTag(string $profileId, int $tagId): PromiseInterface
    {
        return $this->api->send('DELETE', '/api/v1/profiles/' . rawurlencode($profileId) . '/tags/' . $tagId)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    // ---- parental controls (stream limits) ------------------------------

    /**
     * Get a profile's stream limits. The response shape is
     * `{stream_limits: {max_concurrent_streams, max_total_bandwidth_kbps}}`.
     *
     * @return PromiseInterface<ProfileStreamLimit>
     */
    public function profileStreamLimits(string $profileId): PromiseInterface
    {
        return $this->api->send('GET', '/api/v1/profiles/' . rawurlencode($profileId) . '/stream-limits')
            ->then(static fn (array $body): ProfileStreamLimit => ProfileStreamLimit::fromArray(
                Coerce::map($body['stream_limits'] ?? null),
            ));
    }

    /**
     * Update a profile's stream limits. The body is `{max_concurrent_streams}` and
     * optionally `{max_total_bandwidth_kbps}`; on 200 the server returns
     * `{stream_limits, message}` and this resolves the `message`. Rejects with the
     * server `error` on a 400 (validation) — the {@see \Phlix\Console\Api\ApiError}
     * carries it as the exception message.
     *
     * @return PromiseInterface<string>
     */
    public function updateProfileStreamLimits(string $profileId, int $maxConcurrentStreams, ?int $maxTotalBandwidthKbps = null): PromiseInterface
    {
        $body = ['max_concurrent_streams' => $maxConcurrentStreams];
        if ($maxTotalBandwidthKbps !== null) {
            $body['max_total_bandwidth_kbps'] = $maxTotalBandwidthKbps;
        }

        return $this->api->send('PUT', '/api/v1/profiles/' . rawurlencode($profileId) . '/stream-limits', [], $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }
}
