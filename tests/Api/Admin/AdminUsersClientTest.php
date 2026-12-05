<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminUsersClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminUsersClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */
    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminUsersClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminUsersClient($api);
    }

    // ---- users ---------------------------------------------------------

    public function testUsersMapsTheUserList(): void
    {
        // The real AdminUserController returns the list at the TOP LEVEL, with NO
        // {success, data} envelope (envelopes are per-controller).
        $transport = (new FakeTransport())->json(200, [
            'users' => [
                ['id' => 'u-1', 'username' => 'bob', 'email' => 'bob@x', 'is_admin' => 1, 'status' => 'active', 'last_login' => '2026-06-26'],
                ['id' => 'u-2', 'username' => 'amy', 'email' => 'amy@x', 'is_admin' => 0, 'status' => 'pending'],
            ],
        ]);

        $users = $this->await($this->clientWith($transport)->users());

        self::assertContainsOnlyInstancesOf(AdminUser::class, $users);
        self::assertCount(2, $users);
        self::assertSame('bob', $users[0]->username);
        self::assertTrue($users[0]->isAdmin);
        self::assertSame('pending', $users[1]->status);
        self::assertStringContainsString('/api/v1/admin/users', $transport->requestAt(0)['url']);
        // No status query when none is requested.
        self::assertStringNotContainsString('status=', $transport->requestAt(0)['url']);
    }

    public function testUsersAppliesTheStatusFilterQuery(): void
    {
        $transport = (new FakeTransport())->json(200, ['users' => []]);

        $this->await($this->clientWith($transport)->users('pending'));

        self::assertStringContainsString('status=pending', $transport->requestAt(0)['url']);
    }

    public function testUsersToleratesAMissingUsersKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $users = $this->await($this->clientWith($transport)->users());

        self::assertSame([], $users);
    }

    public function testUsersIgnoresAnEnvelopeDataKey(): void
    {
        // Guard against regressing to the dashboard-style `{success, data:{users}}`
        // read: the real users endpoint is top-level, so a `data` wrapper must NOT
        // be where the list is found.
        $transport = (new FakeTransport())->json(200, [
            'data' => ['users' => [['id' => 'u-9', 'username' => 'ghost']]],
        ]);

        $users = $this->await($this->clientWith($transport)->users());

        self::assertSame([], $users, 'the list is read top-level, not from data');
    }

    public function testUsersSkipsNonArrayRows(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'users' => [['id' => 'u-1', 'username' => 'bob'], 'nope', 7],
        ]);

        $users = $this->await($this->clientWith($transport)->users());

        self::assertCount(1, $users);
        self::assertSame('bob', $users[0]->username);
    }

    public function testApproveUserPostsAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User approved successfully']);

        $message = $this->await($this->clientWith($transport)->approveUser('u-1'));

        self::assertSame('User approved successfully', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/users/u-1/approve', $transport->requestAt(0)['url']);
    }

    public function testDisableUserResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User disabled successfully']);

        $message = $this->await($this->clientWith($transport)->disableUser('u-1'));

        self::assertSame('User disabled successfully', $message);
        self::assertStringContainsString('/api/v1/admin/users/u-1/disable', $transport->requestAt(0)['url']);
    }

    public function testRejectUserResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User rejected successfully']);

        $message = $this->await($this->clientWith($transport)->rejectUser('u-1'));

        self::assertSame('User rejected successfully', $message);
        self::assertStringContainsString('/api/v1/admin/users/u-1/reject', $transport->requestAt(0)['url']);
    }

    public function testDeleteUserSendsADeleteAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User deleted successfully']);

        $message = $this->await($this->clientWith($transport)->deleteUser('u-1'));

        self::assertSame('User deleted successfully', $message);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/users/u-1', $transport->requestAt(0)['url']);
    }

    public function testSetUserAdminSendsTheBoolFlagInTheBody(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User admin status updated successfully']);

        $message = $this->await($this->clientWith($transport)->setUserAdmin('u-1', true));

        self::assertSame('User admin status updated successfully', $message);
        self::assertStringContainsString('/api/v1/admin/users/u-1/set-admin', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertTrue($body['is_admin']);
    }

    public function testResetUserPasswordResolvesTheNewPassword(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'message' => 'Password reset successfully',
            'new_password' => 'Hunter2!xyz',
        ]);

        $password = $this->await($this->clientWith($transport)->resetUserPassword('u-1'));

        self::assertSame('Hunter2!xyz', $password);
        self::assertStringContainsString('/api/v1/admin/users/u-1/reset-password', $transport->requestAt(0)['url']);
    }

    public function testAUserActionRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'Cannot disable the last admin']);

        $error = $this->awaitError($this->clientWith($transport)->disableUser('u-1'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Cannot disable the last admin', $error->getMessage());
    }

    public function testAUserActionRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'User not found']);

        $error = $this->awaitError($this->clientWith($transport)->approveUser('missing'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('User not found', $error->getMessage());
    }

    public function testCreateUserPostsTheFullBodyAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(201, ['user_id' => 'u-9', 'message' => 'User created successfully']);

        $message = $this->await($this->clientWith($transport)->createUser('alice_99', 'alice@x.com', 'sup3rsecret', true));

        self::assertSame('User created successfully', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/users', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('alice_99', $body['username']);
        self::assertSame('alice@x.com', $body['email']);
        self::assertSame('sup3rsecret', $body['password']);
        self::assertTrue($body['is_admin']);
    }

    public function testCreateUserRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, [
            'error' => 'Email already in use',
            'field_errors' => ['email' => 'Email already in use'],
        ]);

        $error = $this->awaitError($this->clientWith($transport)->createUser('alice_99', 'taken@x.com', 'sup3rsecret', false));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Email already in use', $error->getMessage());
    }

    public function testUpdateUserPutsOnlyTheProvidedFields(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User updated successfully']);

        // Only the email changes; username/password are null and omitted.
        $message = $this->await($this->clientWith($transport)->updateUser('u-1', null, 'new@x.com', null));

        self::assertSame('User updated successfully', $message);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/users/u-1', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['email' => 'new@x.com'], $body, 'only the changed field is sent');
        self::assertArrayNotHasKey('username', $body);
        self::assertArrayNotHasKey('password', $body);
    }

    public function testUpdateUserSendsEveryProvidedField(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User updated successfully']);

        $this->await($this->clientWith($transport)->updateUser('u-1', 'renamed', 'r@x.com', 'newpassword1'));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('renamed', $body['username']);
        self::assertSame('r@x.com', $body['email']);
        self::assertSame('newpassword1', $body['password']);
    }

    public function testUpdateUserWithNoChangedFieldsSendsNoBody(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User updated successfully']);

        $this->await($this->clientWith($transport)->updateUser('u-1', null, null, null));

        self::assertSame('', $transport->requestAt(0)['body'], 'no provided fields sends no JSON body');
    }

    public function testUpdateUserRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'User not found']);

        $error = $this->awaitError($this->clientWith($transport)->updateUser('missing', null, 'x@y.com', null));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('User not found', $error->getMessage());
    }

    // ---- helpers -------------------------------------------------------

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

    private function awaitError(PromiseInterface $promise): \Throwable
    {
        try {
            $this->await($promise);
        } catch (\Throwable $e) {
            return $e;
        }

        self::fail('expected the promise to reject');
    }
}
