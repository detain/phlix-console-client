<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Api\Dto\Coerce;
use React\Promise\PromiseInterface;

/**
 *
 * Typed client for the admin user-management rails (listing, approval,
 * disabling, creation, updates, admin flags and password resets), split out
 * of {@see AdminClient} (S-admin-21 part 3). Byte-identical bodies.
 *
 * The users base-path const is deliberately duplicated here and in
 * {@see AdminUserProfilesClient}: per-file route scanning (the manifest gate)
 * resolves `self::` consts within each class, and the profile rails hang off
 * the same admin-users group.
 */
final class AdminUsersClient
{
    use AdminRailHelpers;

    /** The base path every user-management endpoint hangs off. */
    private const USERS = '/api/v1/admin/users';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    // ---- users ---------------------------------------------------------

    /**
     * List the server's users, optionally filtered by account status
     * (`pending|active|disabled`; null = all). UNLIKE the dashboard endpoints, the
     * admin `AdminUserController` returns its payload at the TOP LEVEL with NO
     * `{success, data}` envelope (envelopes are per-controller, and the admin route
     * group has no response-wrapping middleware), so the list is read straight from
     * `$body['users']`. A non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<AdminUser>>
     */
    public function users(?string $status = null): PromiseInterface
    {
        $query = $status === null ? [] : ['status' => $status];

        return $this->api->send('GET', self::USERS, $query)->then(static function (array $body): array {
            return self::mapList(
                $body['users'] ?? null,
                static fn (array $row): AdminUser => AdminUser::fromArray($row),
            );
        });
    }

    /**
     * Approve a pending signup (status → active). Resolves the server `message`;
     * rejects with the server `error` on 400/404 (the {@see \Phlix\Console\Api\ApiError}
     * carries it as the exception message).
     *
     * @return PromiseInterface<string>
     */
    public function approveUser(string $id): PromiseInterface
    {
        return $this->userAction('POST', '/' . rawurlencode($id) . '/approve');
    }

    /**
     * Disable a user (status → disabled). Resolves the server `message`; rejects
     * with the server `error` on 400 (self / last admin) or 404.
     *
     * @return PromiseInterface<string>
     */
    public function disableUser(string $id): PromiseInterface
    {
        return $this->userAction('POST', '/' . rawurlencode($id) . '/disable');
    }

    /**
     * Reject (delete) a still-pending signup. Resolves the server `message`;
     * rejects with the server `error` on 400 (already active) or 404.
     *
     * @return PromiseInterface<string>
     */
    public function rejectUser(string $id): PromiseInterface
    {
        return $this->userAction('POST', '/' . rawurlencode($id) . '/reject');
    }

    /**
     * Delete a user outright. Resolves the server `message`; rejects with the
     * server `error` on 400 (last admin) or 404.
     *
     * @return PromiseInterface<string>
     */
    public function deleteUser(string $id): PromiseInterface
    {
        return $this->userAction('DELETE', '/' . rawurlencode($id));
    }

    /**
     * Promote/demote a user's admin flag. Resolves the server `message`; rejects
     * with the server `error` on 400 (self / last admin) or 404.
     *
     * @return PromiseInterface<string>
     */
    public function setUserAdmin(string $id, bool $isAdmin): PromiseInterface
    {
        return $this->userAction('POST', '/' . rawurlencode($id) . '/set-admin', ['is_admin' => $isAdmin]);
    }

    /**
     * Reset a user's password to a server-generated value, shown ONCE. Resolves
     * the `new_password` string (NOT the message — the caller reveals it); rejects
     * with the server `error` on 404.
     *
     * The "ONCE" contract is ENFORCED by the caller-side reveal
     * ({@see \Phlix\Console\Screen\AdminUsersScreen}): the new password is
     * painted on the status line with a copy-it-now instruction and the next
     * keypress retires it, never duplicated into the toast channel
     * [review phlix-console-admin-035]. A resolve that carries no password (an
     * empty string) is surfaced as a distinct failure, never a dangling reveal.
     *
     * @return PromiseInterface<string>
     */
    public function resetUserPassword(string $id): PromiseInterface
    {
        return $this->api->send('POST', self::USERS . '/' . rawurlencode($id) . '/reset-password')
            ->then(static fn (array $body): string => Coerce::str($body['new_password'] ?? ''));
    }

    /**
     * Create a new user. The body is `{username, email, password, is_admin}`; on
     * 201 the server returns `{user_id, message}` and this resolves the `message`.
     * Rejects with the server `error` on a 400 (validation / duplicate email) —
     * the {@see \Phlix\Console\Api\ApiError} carries it as the exception message.
     * (A `field_errors` map also rides the 400 body but only `error` is surfaced.)
     *
     * @return PromiseInterface<string>
     */
    public function createUser(string $username, string $email, string $password, bool $isAdmin): PromiseInterface
    {
        return $this->api->send('POST', self::USERS, [], [
            'username' => $username,
            'email' => $email,
            'password' => $password,
            'is_admin' => $isAdmin,
        ])->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Update a user. Every field is optional: the PUT body carries ONLY the
     * non-null fields (a blank/unchanged field is passed as null and omitted), so
     * an unchanged value is left as-is server-side. On 200 the server returns
     * `{message}` and this resolves it. Rejects with the server `error` on a 400
     * (per-field validation) or 404 (unknown user).
     *
     * @return PromiseInterface<string>
     */
    public function updateUser(string $id, ?string $username, ?string $email, ?string $password): PromiseInterface
    {
        $body = [];
        if ($username !== null) {
            $body['username'] = $username;
        }
        if ($email !== null) {
            $body['email'] = $email;
        }
        if ($password !== null) {
            $body['password'] = $password;
        }

        return $this->api->send('PUT', self::USERS . '/' . rawurlencode($id), [], $body === [] ? null : $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Fire one mutating user action and resolve the server `message`. The shared
     * {@see ApiClient::send()} rejects non-2xx with the server `error` carried on
     * the {@see \Phlix\Console\Api\ApiError}, so this never has to inspect status.
     *
     * @param array<string,mixed>|null $body
     * @return PromiseInterface<string>
     */
    private function userAction(string $method, string $suffix, ?array $body = null): PromiseInterface
    {
        return $this->api->send($method, self::USERS . $suffix, [], $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }
}
