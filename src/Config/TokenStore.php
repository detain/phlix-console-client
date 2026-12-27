<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Config;

/**
 * Reads and writes auth tokens as JSON under the config directory (default
 * `~/.config/phlix/token.json`). Tokens are keyed by server id so multiple
 * servers can each have their own token set.
 *
 * Every write is a lock-serialized read-merge-write through
 * {@see AtomicJsonPublisher}: the merge base is the file's CURRENT
 * valid-bundle map, never this instance's possibly stale cache. A second
 * writer — an async token refresh landing after a logout, or another console
 * process sharing the config directory — can no longer promote a whole stale
 * cache over the disk, so a revoked entry stays revoked and concurrent
 * sign-ins keep their own tokens [review console__shell #001].
 *
 * The token file is written 0600 (owner-only) on POSIX: the temp file is
 * created under a 0o077 umask so it is born 0600 — never even momentarily
 * world-readable — and its inode travels into place atomically through the
 * rename. That mode law is POSIX-only [review console__shell #022]: on Windows
 * PHP's chmod() and umask() map only the read-only attribute, and the real
 * custody carrier there is the NTFS per-user profile ACL of the account that
 * owns the config home — this code cannot mint 0600 semantics on that platform
 * and does not claim to. The temp's exclusive 'x' open is load-bearing either
 * way: its failure aborts the write as a hard error instead of falling through
 * to a non-exclusive path that would follow a planted symlink or land with
 * default permissions, and there is no post-rename chmod (none is needed once
 * the mode is set at creation) [review console__shell #002]. The payload must
 * encode fully and write its full byte length — an unencodable document or a
 * positive short count (ENOSPC / EIO mid-stream) aborts and discards the temp
 * rather than rename a 0-byte or truncated document over the good file
 * [#009, #010]. Crash leftovers from this file's own name family are swept at
 * load [#036]. The directory holding this vault is fail-closed gated —
 * current-user-owned, writable by nobody else, and never silently healed —
 * at vault resolution: {@see Config::dir()}, which {@see self::default()}
 * routes through. Every production store resolves that way, so every
 * credential write passes the gate; an explicit caller-supplied path is
 * operator custody and is guarded by persist()'s mkdir arm instead
 * [review console__shell #011].
 *
 * Migration: on load, if the legacy flat TokenBundle format is detected (a
 * single `access_token` key without `by_server` wrapper), the existing bundle
 * is stored under the special "legacy" server id. The per-server auth paths in
 * {@see \Phlix\Console\Store\AuthStore} honour that slot only as a migration
 * feed: it is stamped to the server whose validation proved it (on success) or
 * retired (on rejection), so an unattributed bearer never keeps travelling to
 * other servers' origins [review console__secaudit #1 / CU-004].
 *
 * Revocation custody [review console-shell-011]: the pending-revocation queue
 * in `config.json` no longer embeds the bearer it means to revoke — it carries
 * a fingerprint reference ({@see fingerprint()}) and the secret itself is
 * parked HERE, through {@see parkRevocation()}, {@see revocationSecret()} and
 * {@see dropRevocations()}, under the same 0600 + rotation discipline as a
 * live session bundle. A parked secret is not a session: it is never handed to
 * the roster as a `by_server` entry, and it rides its own `revocations`
 * section, which is present only while something is parked.
 *
 * For backward compatibility, the legacy {@see save(TokenBundle)} and
 * {@see load()} methods operate on the "legacy" server id.
 *
 * Absence is silence (fresh install); a token file that exists but cannot be
 * honoured is LOUD - the {@see Config::$loadError} idiom: the store still
 * reads as empty (the user is signed out), but {@see loadError()} names the
 * failure by machine code so boot toasts it and `phlix doctor` WARNs it
 * [CON-36]; per-entry rot inside an otherwise honourable map is counted and
 * surfaced the same way [review console__shell #015, #037]. Loading never
 * rewrites the broken file; the next successful persist (a sign-in) replaces
 * it and clears the error.
 *
 * Custody class: holding bearer tokens here is device-class by design, not a
 * deferred step (estate cookie-auth design, COOKIE-DESIGN §2.1/§4.6, owner
 * ruling D6c, 2026-11-05): the console is a headless device-class client and
 * never a cookie-credentialed browser session - it has no cookie jar. Tokens
 * stored here travel on the {@see \Phlix\Console\Api\ApiClient} Authorization
 * header and on the two-entry bearer WebSocket subprotocol: that is their
 * permanent carrier shape, not a stopgap.
 */
final class TokenStore
{
    /** Server id used for tokens migrated from the legacy single-server format. */
    private const LEGACY_SERVER_ID = 'legacy';

    /**
     * Shape of a revocation token reference: the lowercase hex SHA-256 of the
     * bearer it stands for [review console-shell-011]. The fingerprint is what
     * `config.json` is allowed to carry — the secret itself stays in this
     * vault, under {@see self::REVOCATIONS_SECTION}.
     */
    private const REVOCATION_REF_PATTERN = '/^[0-9a-f]{64}$/';

    /** Vault document section holding parked revocation secrets. */
    public const REVOCATIONS_SECTION = 'revocations';

    /** @var array<string, TokenBundle> */
    private array $cache = [];

    /** @var array<string, string> token_ref => bearer, parked for a queued revoke */
    private array $revocations = [];

    private bool $loaded = false;
    private ?LoadFailure $loadError = null;
    private readonly AtomicJsonPublisher $publisher;

    /**
     * @param AtomicJsonPublisher|null $publisher write-protocol seam (tests
     *                                            convict the abort paths);
     *                                            defaults to the real writer
     */
    public function __construct(
        private readonly string $path,
        ?AtomicJsonPublisher $publisher = null,
    ) {
        $this->publisher = $publisher ?? new AtomicJsonPublisher();
    }

    /** Store at the default location (`Config::dir()` + `token.json`). */
    public static function default(): self
    {
        return new self(Config::dir() . DIRECTORY_SEPARATOR . 'token.json');
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Machine-coded load failure when a token file on disk exists but could
     * not be honoured (unreadable, empty, not JSON, wrong shape, or malformed
     * per-server entries [review console__shell #015, #037]); null when the
     * file is absent or loaded cleanly [CON-36].
     */
    public function loadError(): ?LoadFailure
    {
        $this->ensureLoaded();

        return $this->loadError;
    }

    public function exists(): bool
    {
        $this->ensureLoaded();
        return count($this->cache) > 0;
    }

    /**
     * Load the stored bundle for the legacy server id (backward compatibility).
     * Migrates existing single-token set if present.
     *
     * @return TokenBundle|null
     */
    public function load(): ?TokenBundle
    {
        $this->ensureLoaded();

        $bundle = $this->cache[self::LEGACY_SERVER_ID] ?? null;
        if ($bundle !== null && $bundle->isValid()) {
            return $bundle;
        }

        return null;
    }

    /**
     * Persist a token bundle under the legacy server id (backward compatibility).
     *
     * @throws \RuntimeException if the directory or file cannot be written
     */
    public function save(TokenBundle $bundle): void
    {
        $this->ensureLoaded();
        $this->persist(static function (array $map) use ($bundle): array {
            $map[self::LEGACY_SERVER_ID] = $bundle->toArray();

            return $map;
        });
    }

    /**
     * Remove all stored tokens (no-op if absent).
     *
     * "Absent" is honoured literally: nothing in memory and no file on disk
     * means nothing is created — the old shape persisted an empty store into
     * fresh installs, manufacturing the very file absence means lacks
     * [review console__shell #001].
     */
    public function clear(): void
    {
        $this->ensureLoaded();

        if ($this->cache === [] && !is_file($this->path)) {
            return;
        }

        $this->persist(static fn (array $map): array => []);
    }

    /**
     * Load the full token bundle for a specific server, or null if absent or
     * invalid (no access token). Carrying the complete bundle (not just the
     * two secrets) keeps the per-server path lossless: token type and
     * absolute expiry survive a restart exactly as they do in the legacy slot
     * [review console__secaudit #1 / CU-004].
     *
     * An EXPIRED bundle is returned on purpose: expiry is healed reactively by
     * the {@see \Phlix\Console\Api\ApiClient} 401 refresh-and-retry, which
     * needs the stored refresh token - filtering on expiry here would throw
     * that token away and force a needless re-login [CON-41].
     */
    public function getForServer(string $serverId): ?TokenBundle
    {
        $this->ensureLoaded();

        $bundle = $this->cache[$serverId] ?? null;
        if ($bundle !== null && $bundle->isValid()) {
            return $bundle;
        }

        return null;
    }

    /** Store a token bundle for a specific server. */
    public function setForServer(string $serverId, TokenBundle $bundle): void
    {
        $this->ensureLoaded();

        $this->persist(static function (array $map) use ($serverId, $bundle): array {
            $map[$serverId] = $bundle->toArray();

            return $map;
        });
    }

    /**
     * Remove the token for a specific server (no-op if absent — and a genuine
     * no-op: an absent entry does not rewrite the file). Never touches any
     * other server's entry.
     */
    public function removeForServer(string $serverId): void
    {
        $this->ensureLoaded();

        if (!isset($this->cache[$serverId])) {
            return;
        }

        $this->persist(static function (array $map) use ($serverId): array {
            unset($map[$serverId]);

            return $map;
        });
    }

    /**
     * Retire the legacy (unattributed) migration slot only (no-op if absent).
     *
     * This is the scoped drop the per-server auth paths use: a logout or a
     * rejection against one server consumes the unattributed feed without
     * vaporising the keyed bundles of every other server — which whole-store
     * {@see clear()} (kept for the unbound/env-stub paths and tests) would do.
     */
    public function clearLegacy(): void
    {
        $this->ensureLoaded();

        if (!isset($this->cache[self::LEGACY_SERVER_ID])) {
            return;
        }

        $this->persist(static function (array $map): array {
            unset($map[self::LEGACY_SERVER_ID]);

            return $map;
        });
    }

    /**
     * The queue reference [review console-shell-011] a bearer is known by in
     * `config.json`: its lowercase hex SHA-256. One-way by design — the config
     * file, and anything that reads or backs it up, learns which token was to
     * be revoked without ever holding the token.
     */
    public static function fingerprint(string $accessToken): string
    {
        return hash('sha256', $accessToken);
    }

    /** Whether $ref is a well-formed token reference (never a bearer). */
    public static function refIsWellFormed(string $ref): bool
    {
        return preg_match(self::REVOCATION_REF_PATTERN, $ref) === 1;
    }

    /**
     * Park $accessToken in the vault so a queued revoke can still be dialled
     * after the bearer leaves `config.json` [review console-shell-011], and
     * hand back the reference the queue row carries. Re-parking a secret that
     * is already parked is a no-op on the map (the row keeps its first home).
     *
     * @throws \InvalidArgumentException if the bearer could never be dialled
     * @throws \RuntimeException         if the vault cannot be written
     */
    public function parkRevocation(string $accessToken): string
    {
        if (!TokenBundle::accessTokenIsWellFormed($accessToken)) {
            throw new \InvalidArgumentException('cannot park a revocation for a bearer that could never be dialled');
        }

        $ref = self::fingerprint($accessToken);
        $this->writeRevocations(static function (array $parked) use ($ref, $accessToken): array {
            $parked[$ref] = $accessToken;

            return $parked;
        });

        return $ref;
    }

    /**
     * Resolve a queue row's reference back to the live bearer, or null when the
     * vault no longer holds it — the row was queued by a build that parked
     * nothing, or the entry has since been retired. The boot drain turns a null
     * into a disclosed drop rather than a silent skip.
     */
    public function revocationSecret(string $ref): ?string
    {
        $this->ensureLoaded();

        return $this->revocations[$ref] ?? null;
    }

    /**
     * Retire parked secrets for rows the drain has settled [review
     * console-shell-011]. A genuine no-op — nothing named is parked — never
     * rewrites the file, the same absence law as {@see removeForServer()}.
     *
     * @param list<string> $refs
     */
    public function dropRevocations(array $refs): void
    {
        $this->ensureLoaded();

        if (array_intersect($refs, array_keys($this->revocations)) === []) {
            return;
        }

        $this->writeRevocations(static function (array $parked) use ($refs): array {
            foreach ($refs as $ref) {
                unset($parked[$ref]);
            }

            return $parked;
        });
    }

    private function ensureLoaded(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;
        $this->loadFromDisk();
    }

    private function loadFromDisk(): void
    {
        // Crash leftovers between write and rename must not accumulate: our
        // own name family is swept (best-effort, lock-guarded) at load
        // [review console__shell #036].
        AtomicJsonPublisher::sweep($this->path);

        $interpretation = $this->interpret(@file_get_contents($this->path));
        $this->cache = $interpretation['entries'];
        $this->revocations = $interpretation['revocations'];
        $this->loadError = $interpretation['error'];
    }

    /**
     * Interpret the bytes on disk: the CON-36 loudness law plus the two
     * accepted shapes (legacy flat, per-server map). A broken read yields
     * silence-or-machine-coded-error with an EMPTY base — loading never
     * rewrites the broken file, and the next successful persist replaces it.
     *
     * @return array{
     *     entries: array<string, TokenBundle>,
     *     map: array<string, array<string, mixed>>,
     *     revocations: array<string, string>,
     *     error: LoadFailure|null,
     * }
     */
    private function interpret(string|false $raw): array
    {
        if ($raw === false) {
            if (file_exists($this->path)) {
                // The file is there but we cannot read it - never silent.
                return self::broken(new LoadFailure(LoadErrorCode::TokenUnreadable, ['path' => $this->path]));
            }

            return self::blank();
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            if (trim($raw) === '') {
                return self::broken(new LoadFailure(LoadErrorCode::TokenEmpty, ['path' => $this->path]));
            }

            $reason = json_last_error() === JSON_ERROR_NONE ? 'not a JSON object' : json_last_error_msg();

            return self::broken(new LoadFailure(
                LoadErrorCode::TokenInvalidJson,
                ['path' => $this->path, 'reason' => $reason],
            ));
        }

        // Legacy migration: flat TokenBundle format (no `by_server` wrapper)
        if (isset($data['access_token']) && !isset($data['by_server'])) {
            $bundle = TokenBundle::fromArray($data);
            if (!$bundle->isValid()) {
                return self::blank();
            }

            return [
                'entries' => [self::LEGACY_SERVER_ID => $bundle],
                'map' => [self::LEGACY_SERVER_ID => $bundle->toArray()],
                'revocations' => [],
                'error' => null,
            ];
        }

        // New per-server format
        if (array_key_exists('by_server', $data) && !is_array($data['by_server'])) {
            return self::broken(new LoadFailure(LoadErrorCode::TokenMalformedMap, ['path' => $this->path]));
        }

        $reduced = self::bundleMap($data);
        $parked = self::revocationMap($data);

        // [review console__shell #037] per-entry drops are loud too: a partial
        // rot inside an otherwise honourable map used to vanish in silence
        // while the whole-map case above screamed. The count rides the same
        // machine-code channel; the file stays untouched and the next persist
        // replaces it (clearing the note like every other broken-read law).
        // A parked revocation secret that fails its own shape law joins the
        // count — it is a saved token entry of this vault like any other.
        $dropped = $reduced['dropped'] + $parked['dropped'];
        $error = $dropped > 0
            ? new LoadFailure(LoadErrorCode::TokenDroppedEntries, ['count' => $dropped])
            : null;

        return [
            'entries' => array_map(static fn (array $b): TokenBundle => TokenBundle::fromArray($b), $reduced['map']),
            'map' => $reduced['map'],
            'revocations' => $parked['map'],
            'error' => $error,
        ];
    }

    /**
     * @return array{
     *     entries: array<string, TokenBundle>,
     *     map: array<string, array<string, mixed>>,
     *     revocations: array<string, string>,
     *     error: LoadFailure|null,
     * }
     */
    private static function blank(): array
    {
        return ['entries' => [], 'map' => [], 'revocations' => [], 'error' => null];
    }

    /**
     * @return array{
     *     entries: array<string, TokenBundle>,
     *     map: array<string, array<string, mixed>>,
     *     revocations: array<string, string>,
     *     error: LoadFailure|null,
     * }
     */
    private static function broken(LoadFailure $error): array
    {
        return ['entries' => [], 'map' => [], 'revocations' => [], 'error' => $error];
    }

    /**
     * Reduce a stored `by_server` map to the bundles this client can honour,
     * counting the entries it had to drop (not-an-array, or an array without
     * an access token) [review console__shell #037]. An expired-but-complete
     * bundle is honoured, never counted: expiry is refreshed, not garbage
     * (CON-41).
     *
     * @param array<array-key, mixed> $data
     * @return array{map: array<string, array<string, mixed>>, dropped: int}
     */
    private static function bundleMap(array $data): array
    {
        $map = [];
        $dropped = 0;
        foreach (self::array($data['by_server'] ?? null) as $serverId => $entry) {
            if (!is_array($entry)) {
                $dropped++;
                continue;
            }
            $bundle = TokenBundle::fromArray(self::array($entry));
            if (!$bundle->isValid()) {
                $dropped++;
                continue;
            }
            $map[(string) $serverId] = $bundle->toArray();
        }

        return ['map' => $map, 'dropped' => $dropped];
    }

    /**
     * Reduce the stored `revocations` section [review console-shell-011] to the
     * parked secrets this vault can honour — a well-formed reference key with a
     * well-formed bearer value — counting what it had to drop. A whole section
     * of the wrong shape reads as empty rather than screaming: its loss is not
     * a sign-in loss, and the boot drain discloses every row whose secret it
     * can no longer resolve, so the gap surfaces at the point of use.
     *
     * @param array<array-key, mixed> $data
     * @return array{map: array<string, string>, dropped: int}
     */
    private static function revocationMap(array $data): array
    {
        $raw = $data[self::REVOCATIONS_SECTION] ?? null;
        if (!is_array($raw)) {
            return ['map' => [], 'dropped' => 0];
        }

        $map = [];
        $dropped = 0;
        foreach ($raw as $ref => $secret) {
            $ref = (string) $ref;
            if (
                !is_string($secret)
                || !self::refIsWellFormed($ref)
                || !TokenBundle::accessTokenIsWellFormed($secret)
                || $ref !== self::fingerprint($secret)
            ) {
                $dropped++;
                continue;
            }

            $map[$ref] = $secret;
        }

        return ['map' => $map, 'dropped' => $dropped];
    }

    /**
     * Lock-serialized read-merge-write through {@see AtomicJsonPublisher}.
     * The merge base is the DISK's current valid-bundle map — never this
     * instance's possibly stale cache — so a second writer's concurrent
     * sign-in is never clobbered and an entry another writer revoked is never
     * resurrected [review console__shell #001]. On success the cache is
     * refreshed from the MERGED state and the CON-36 load error (a broken
     * file just replaced by a good one) clears.
     *
     * @param \Closure(array<string, array<string, mixed>>): array<string, array<string, mixed>> $merge
     *
     * @throws \RuntimeException  if the directory or file cannot be written
     */
    private function persist(\Closure $merge): void
    {
        $this->write($merge, static fn (array $parked): array => $parked);
    }

    /**
     * The same lock-serialized read-merge-write, applied to the parked
     * revocation secrets while the session map passes through untouched
     * [review console-shell-011].
     *
     * @param \Closure(array<string, string>): array<string, string> $merge
     *
     * @throws \RuntimeException  if the directory or file cannot be written
     */
    private function writeRevocations(\Closure $merge): void
    {
        $this->write(static fn (array $map): array => $map, $merge);
    }

    /**
     * @param \Closure(array<string, array<string, mixed>>): array<string, array<string, mixed>> $mergeBundles
     * @param \Closure(array<string, string>): array<string, string> $mergeRevocations
     *
     * @throws \RuntimeException  if the directory or file cannot be written
     */
    private function write(\Closure $mergeBundles, \Closure $mergeRevocations): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create token directory: {$dir}");
        }

        $written = AtomicJsonPublisher::locked($this->path, function () use ($mergeBundles, $mergeRevocations): array {
            $base = $this->interpret(@file_get_contents($this->path));
            $map = $mergeBundles($base['map']);
            $parked = $mergeRevocations($base['revocations']);
            $document = ['by_server' => $map];
            // An empty parking lot is absent, not an empty section: a vault
            // with nothing queued keeps the exact document shape it had before
            // this section existed [review console-shell-011].
            if ($parked !== []) {
                $document[self::REVOCATIONS_SECTION] = $parked;
            }
            $this->publisher->publishJson($this->path, $document, 'token');

            return ['map' => $map, 'parked' => $parked];
        });

        $this->cache = array_map(static fn (array $b): TokenBundle => TokenBundle::fromArray($b), $written['map']);
        $this->revocations = $written['parked'];
        // The broken file (if any) has just been replaced by a good one.
        $this->loadError = null;
        $this->loaded = true;
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
