<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\AuthResult;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Config\LoadFailure;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Config\TokenStore;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Owns authentication state over the {@see ApiClient} and {@see TokenStore}:
 * boot restore, login, and logout. Persists tokens whenever the client issues
 * or refreshes them — deferred off the auth settle path: rotations landing
 * before the loop next idles coalesce into ONE flush (pending bundle + dirty
 * flag + a single queued futureTick) [review console-api-023].
 *
 * Per-server isolation [review console__secaudit #1 / CU-004]: when bound to a
 * roster server (constructor id, re-pointed via {@see setCurrentServer()}),
 * every persist/read/delete path is keyed to THAT server's entry — a switch,
 * a rejected token, or a logout can never ship or wipe another server's
 * bundle. An unbound store (env-stub runs; the pre-per-server construction
 * shape) keeps the single legacy slot, exactly as before.
 */
final class AuthStore
{
    /**
     * A token change that has not reached the disk yet, keyed by its persist
     * target so rotations for one server never ride into another's entry
     * [review console__secaudit #1 / CU-004]. Non-empty IS the dirty flag: a
     * burst of rotations overwrites the same key, so the flush at loop idle
     * writes each target exactly once [review console-api-023].
     *
     * @var array<string, array{serverId: ?string, bundle: TokenBundle}>
     */
    private array $dirtyBundles = [];

    private bool $flushQueued = false;

    private bool $shutdownFlushArmed = false;

    private ?AuthUser $user = null;
    private ?string $serverId;

    /**
     * @param ?string $serverId roster id of the server this client is bound
     *                          to, or null for the unbound (legacy-slot) path
     * @param LoopInterface|null $loop scheduler for the deferred persist
     *                                 (tests); null = global loop
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly TokenStore $tokens,
        ?string $serverId = null,
        private readonly ?LoopInterface $loop = null,
    ) {
        $this->serverId = $serverId;

        // Persist on every token change (login + transparent refresh), keyed
        // to the bound server so a multi-server roster never overwrites one
        // server's bundle with another's [review console__secaudit #1 / CU-004].
        // Best-effort: a disk hiccup must not break an otherwise-good session.
        $this->api->onTokenChanged(function (TokenBundle $bundle): void {
            $this->deferPersist($bundle);
        });
    }

    /**
     * Record a token change and schedule the write for the next loop idle
     * instead of running it on the auth settle path [review console-api-023].
     *
     * The settle path is the promise continuation of a login or a transparent
     * refresh: everything downstream of it — the boot ladder, the screens
     * re-rendering off the resolved session — waits on this call. A synchronous
     * lock-serialized read-merge-write (flock + temp + rename, the whole
     * {@see TokenStore} write protocol) sat inside that window, so a slow or
     * contended config directory stalled a session that was already
     * authenticated in memory. Coalescing turns a refresh burst into one write
     * and moves the cost off the path the UI is waiting on.
     */
    private function deferPersist(TokenBundle $bundle): void
    {
        // Durability belt: a pending write must survive a process that exits
        // before the loop idles again. Deferring may never turn "persisted"
        // into "lost", or the login that just succeeded silently vanishes at
        // next boot — the exact failure console-api-043 guards the log for.
        $this->armShutdownFlush();

        $serverId = $this->serverId;
        $this->dirtyBundles[self::persistKey($serverId)] = ['serverId' => $serverId, 'bundle' => $bundle];

        if ($this->flushQueued) {
            // Already scheduled: the queued flush reads the CURRENT value of
            // this key when it runs, so this rotation is coalesced into it.
            return;
        }

        $this->flushQueued = true;
        ($this->loop ?? Loop::get())->futureTick(function (): void {
            $this->flushPending();
        });
    }

    /**
     * Write every pending token change now and clear the dirty map. Runs from
     * the scheduled futureTick, from the shutdown belt, or from a caller that
     * cannot wait for the loop (a test, a headless script).
     *
     * No-op when nothing is pending, so calling it twice costs nothing.
     */
    public function flushPending(): void
    {
        $this->flushQueued = false;

        if ($this->dirtyBundles === []) {
            return;
        }

        // Take the snapshot first: a persist that throws must not leave the
        // bundle queued to be written again under a stale key, and a rotation
        // landing mid-flush belongs to the NEXT flush, not this one.
        $targets = $this->dirtyBundles;
        $this->dirtyBundles = [];

        foreach ($targets as $target) {
            try {
                if ($target['serverId'] === null) {
                    $this->tokens->save($target['bundle']);
                } else {
                    $this->tokens->setForServer($target['serverId'], $target['bundle']);
                }
            } catch (\Throwable $error) {
                // Best-effort: the in-memory token still works for this session —
                // but never silent. A read-only mount or full disk means a just-
                // logged-in user loses their token at next boot with nothing to
                // explain why; leave a trace on the sanctioned log surface
                // (estate pattern: the same one ExceptionSentences/ApiClient use)
                // [review console-api-043].
                error_log('AuthStore::onTokenChanged persist failed: ' . $error->getMessage(), 0);
            }
        }
    }

    /**
     * The persist target a token change belongs to. Both arms are prefixed so
     * the unbound legacy slot can never collide with a roster id that happens
     * to spell its key.
     */
    private static function persistKey(?string $serverId): string
    {
        return $serverId === null ? 'l:' : 's:' . $serverId;
    }

    /**
     * Retire a pending write for one target. Every synchronous removal path
     * (logout, a rejected bundle, a detached server, the migration stamp that
     * retires the legacy slot) must cancel a rotation still queued for the
     * same slot — otherwise the deferred flush resurrects a credential the
     * removal just proved dead [review console__secaudit #1 / CU-004].
     */
    private function discardPending(?string $serverId): void
    {
        unset($this->dirtyBundles[self::persistKey($serverId)]);
    }

    private function armShutdownFlush(): void
    {
        if ($this->shutdownFlushArmed) {
            return;
        }

        $this->shutdownFlushArmed = true;
        register_shutdown_function(function (): void {
            $this->flushPending();
        });
    }

    /**
     * Re-point the store at a different roster server (server-switch and
     * server-submit paths in App). Called immediately after
     * ApiClient::setBaseUrl() so the id and the URL always move together —
     * the pair is what "stamped to the server that minted it" means here.
     */
    public function setCurrentServer(?string $serverId): void
    {
        $this->serverId = $serverId;
    }

    /**
     * Why the token file could not be honoured - a machine-coded failure
     * rendered at the display seam - or null when it is absent or loaded
     * cleanly; surfaced once at boot as a toast [CON-36, review console__shell #015].
     */
    public function tokenLoadError(): ?LoadFailure
    {
        return $this->tokens->loadError();
    }

    public function currentUser(): ?AuthUser
    {
        return $this->user;
    }

    public function isLoggedIn(): bool
    {
        return $this->user !== null;
    }

    /**
     * Validate a stored token on boot. Resolves with the user when a valid
     * token is present, or null otherwise. Never rejects.
     *
     * A genuine auth failure clears the stored token; a transient network
     * failure leaves it intact (so a server blip doesn't force re-login next
     * boot) — either way the caller is sent to login.
     *
     * The lookup is per-server when bound. When the bound server has no keyed
     * bundle, the legacy slot is honoured ONCE as a migration feed and
     * validation decides provenance: success stamps the bundle to the server
     * that just proved it good against (and retires the slot); rejection
     * retires the unattributed slot rather than letting a foreign bearer
     * wander on to the next server's origin. A rejection against a KEYED
     * bundle removes only that server's entry — never the whole store
     * [review console__secaudit #1 / CU-004].
     *
     * @return PromiseInterface<AuthUser|null>
     */
    public function restore(): PromiseInterface
    {
        $serverId = $this->serverId;
        $fromLegacy = false;
        /** @var string|null server to stamp a migrated legacy bundle to on success. */
        $stampServer = null;
        $bundle = $serverId === null
            ? $this->tokens->load()
            : $this->tokens->getForServer($serverId);

        if ($bundle === null && $serverId !== null) {
            $legacy = $this->tokens->load();
            if ($legacy !== null) {
                $bundle = $legacy;
                $fromLegacy = true;
                // The legacy fallback is only ever reached for a BOUND store,
                // so provenance carries the stamp target with it: the success
                // arm needs nothing else to prove the receiver non-null.
                $stampServer = $serverId;
            }
        }

        if ($bundle === null) {
            // Nothing to validate for THIS server — so the client must hold no
            // bearer. Leaving the previous server's token attached is exactly
            // the foreign shipping this cure exists to end: a switch with no
            // stored bundle issues zero authenticated requests.
            $this->api->clearToken();

            return resolve(null);
        }

        $this->api->setToken($bundle);

        return $this->api->me()->then(
            function (AuthUser $user) use ($bundle, $stampServer): AuthUser {
                $this->user = $user;

                if ($stampServer !== null) {
                    // The validation that just succeeded IS the provenance
                    // proof: stamp the bundle to the server that minted it.
                    // Stamp the client's CURRENT token, not the pre-captured
                    // bundle: me() may have transparently rotated mid-call, in
                    // which case the persist hook already saved the NEWER bundle
                    // keyed to this server — re-persisting the captured one would
                    // clobber it and hand next boot a refresh token the server
                    // already invalidated (login loop) [review console-api-016].
                    $current = $this->api->token() ?? $bundle;
                    try {
                        $this->tokens->setForServer($stampServer, $current);
                        $this->tokens->clearLegacy();
                        // The slot just retired: a rotation still queued for it
                        // (this very bundle, saved by the persist hook mid-call)
                        // must not rewrite the legacy key the stamp just cleared
                        // [review console-api-023].
                        $this->discardPending(null);
                        // And the stamp already wrote the server's current
                        // bundle, so the deferred write queued for the same key
                        // is the same bytes — drop it rather than pay for a
                        // second lock-serialized publish.
                        $this->discardPending($stampServer);
                    } catch (\Throwable $error) {
                        // best-effort stamp — the live session is valid either
                        // way, but the failure is logged, never silent
                        // [review console-api-043].
                        error_log('AuthStore::restore migration stamp failed: ' . $error->getMessage(), 0);
                    }
                }

                return $user;
            },
            function (\Throwable $error) use ($serverId, $fromLegacy): ?AuthUser {
                if ($error instanceof AuthError) {
                    $this->api->clearToken();
                    if ($serverId !== null && !$fromLegacy) {
                        $this->tokens->removeForServer($serverId);
                        $this->discardPending($serverId);
                    } else {
                        $this->tokens->clearLegacy();
                        $this->discardPending(null);
                    }
                }

                return null;
            },
        );
    }

    /**
     * Log in with a username (or email) and password.
     *
     * @return PromiseInterface<AuthUser>
     */
    public function login(string $usernameOrEmail, string $password): PromiseInterface
    {
        return $this->api->login($usernameOrEmail, $password)->then(function (AuthResult $result): AuthUser {
            $this->user = $result->user;

            return $result->user;
        });
    }

    /**
     * Drop this session: clear the in-memory bearer and forget the stored
     * bundle for the bound server ONLY — other servers' keyed entries stay
     * for their own sessions [review console__secaudit #1 / CU-004].
     */
    public function logout(): void
    {
        $serverId = $this->serverId;
        $this->user = null;
        $this->api->clearToken();

        if ($serverId === null) {
            // Unbound: this store never reads keyed entries, and the session
            // it ends lives in the legacy slot — retire that slot, not the
            // keyed entries a bound session would have owned.
            $this->tokens->clearLegacy();
            $this->discardPending(null);

            return;
        }

        $this->tokens->removeForServer($serverId);
        $this->discardPending($serverId);
    }

    /**
     * Forget the stored bundle for one server (its roster entry was removed)
     * and hand it back to the caller — the removal path uses it for the
     * best-effort server-side revoke while the credential is still in hand
     * [review console__secaudit #2 / CU-004]. If the removed id is somehow
     * also the bound one, the in-memory bearer drops with it; the active-
     * removal guard in App keeps that combination theoretical.
     */
    public function detachServerToken(string $serverId): ?TokenBundle
    {
        $bundle = $this->tokens->getForServer($serverId);
        $this->tokens->removeForServer($serverId);
        $this->discardPending($serverId);

        if ($this->serverId === $serverId) {
            $this->api->clearToken();
        }

        return $bundle;
    }

    /**
     * Clear the in-memory user (used during server switch: the identity of
     * the previous server must not render while the new server's bundle is
     * being resolved — {@see restore()} then attaches that server's own
     * token, or drops the bearer entirely [review console__secaudit #1]).
     */
    public function clearUser(): void
    {
        $this->user = null;
    }
}
