<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Config;

use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Ui\Theme;

/**
 * Client configuration — the (configurable, never hard-coded) Phlix server URL(s),
 * the chosen UI theme name, and the photo-slideshow interval, persisted as JSON
 * under the user's config directory.
 *
 * Honours `XDG_CONFIG_HOME`, falling back to `~/.config/phlix`.
 *
 * SETTING PERSISTENCE SPLIT
 * -------------------------
 * Exactly two buckets exist, and every key below is a key this class (and
 * only this class) parses and persists — review M-CONSOLE-38 purged a whole
 * invented vocabulary (hardware "device-local" keys, extra "synced" keys)
 * that was declared here but read by no code path.
 *
 * Device-local (never sent to server):
 *   - servers + active_server_id : the per-install server roster.
 *   - syncplay_ws_scheme : explicit 'ws'/'wss' override for the SyncPlay
 *                          worker dial (S-playback-11 escape hatch); null
 *                          infers from the active server URL (https → wss).
 *   - no_motion          : persisted reduced-motion opt-out [review
 *                          console-shell-029] — the config-file twin of the
 *                          NO_MOTION / PHLIX_NO_ANIMATION environment pair;
 *                          true freezes the loading-skeleton shimmer.
 *   - pending_revocations : retry queue for server-side token revocations
 *                          whose local-first delete succeeded but whose
 *                          revoke was never confirmed [review
 *                          phlix-console-shell-038]; drained at boot. Rows
 *                          carry an added_at epoch stamped when they are
 *                          queued [review console-shell-010]; a legacy row
 *                          without one is stamped at load (it ages from
 *                          first sight), and the boot drain drops rows past
 *                          its disclosed retry window with a warning. A row
 *                          names its bearer by the SHA-256 fingerprint the
 *                          token vault resolves back into a secret — never
 *                          by the bearer itself, which would put a live
 *                          credential in a file backups and shares are made
 *                          of [review console-shell-011]; a pre-fingerprint
 *                          row still carrying a raw token is honoured once
 *                          and rewritten into the reference shape.
 *
 * Server-synced (GET/PUT /api/v1/users/me/settings):
 *   - theme              : canonical lowercase wire id — nocturne|daylight|
 *                          midnight (or an enabled plugin theme slug); this is
 *                          what the server validates and stores. Legacy local
 *                          files may still carry display names ('Midnight')
 *                          and the server may still return pre-S85 fossils —
 *                          readers resolve both tolerantly via Theme::byName().
 *   - slideshow_interval : int (seconds, 1–300) — NOTE: the server's
 *                          updateSettings allowedFields does NOT include this
 *                          key, so it round-trips local-only for now.
 *
 * The render mode is deliberately NOT a persisted setting: it is chosen per
 * invocation on the command line (bin/phlix `--mode`), never stored here.
 *
 * The local JSON file always holds the union of both buckets; server values
 * are merged over local defaults at boot so the device-local roster is
 * preserved even when the server has never been contacted.
 *
 * Every saved document is stamped with {@see self::SCHEMA_VERSION} [review
 * console-shell-036]: the marker rides the pinned key set, so the file says
 * which shape it is. load() reads an absent marker as the pre-marker v1
 * shape and refuses a version higher than its own LOUD — defaults plus a
 * machine-coded disclosure, the newer file left untouched. The refusal
 * returns before any migration write-back, and it survives to the write
 * seam: save() on a refused instance — or any with* copy derived from it,
 * which is how the setup wizard reaches it — throws rather than publishing
 * its defaults over the newer document. An older client never reads a
 * newer document as its own and never down-migrates it, on load or on save.
 *
 * Writes go through {@see AtomicJsonPublisher}: a lock-serialized
 * reload-merge-mutate publish [review console-shell-008]. save() re-reads
 * the on-disk document INSIDE locked() and merges per section against the
 * document this instance loaded: a section this instance changed wins, an
 * untouched section takes the disk value — so a field another process wrote
 * after this instance loaded survives instead of being clobbered by a stale
 * whole-document publish. The merge only ever copies keys in
 * {@see self::SECTIONS}, the pinned document() key set, so the legacy
 * server_url fossil that load()'s migration consumes can never be
 * resurrected from disk — its "runs once" law stays carried by the
 * write-back inside load() itself [review console__shell #008].
 * The same discipline the token store follows protects this file: the temp is
 * born 0600 and its exclusive 'x' open failing is a hard error, never a
 * fall-through to a non-exclusive write [review console__shell #002]; the
 * payload must encode fully and write its full byte length, with fsync of
 * payload and directory before the rename [#009, #010]; crash leftovers from
 * this file's own name family are swept at load [#036]. The mode law in that
 * discipline is POSIX-only — on Windows, chmod/umask map only the read-only
 * attribute and the NTFS profile ACL carries custody [#022] — and the vault
 * root itself is fail-closed gated by {@see self::assertPrivateDir()} [#011].
 */
final class Config
{
    /** Floor / ceiling (seconds) for the photo-slideshow interval. */
    private const SLIDESHOW_MIN = 1;
    private const SLIDESHOW_MAX = 300;
    private const SLIDESHOW_DEFAULT = 4;

    /**
     * The document schema this client writes [review console-shell-036]:
     * stamped as the leading `schema` key of every saved document. Files
     * written before the marker existed are the v1 shape and load as v1; a
     * marker HIGHER than this is a newer client's document and load()
     * refuses it loud rather than down-migrating the user's file. Bump this
     * only together with a load() arm that honours the new shape.
     */
    public const SCHEMA_VERSION = 1;

    /**
     * The pinned document() key set [review console-shell-008]: the merge
     * law iterates exactly these sections, in exactly this order, and save()
     * refuses to publish a document whose keys have drifted from the list.
     * A new section that joins document() without joining SECTIONS fails
     * loud at the write — it can never be silently dropped from the file,
     * and keys the disk carries OUTSIDE the list (the legacy server_url
     * fossil above all) are never copied forward by the merge.
     */
    public const SECTIONS = [
        'schema',
        'servers',
        'active_server_id',
        'theme',
        'slideshow_interval',
        'syncplay_ws_scheme',
        'no_motion',
        'pending_revocations',
    ];

    /**
     * Days a pending-revocation row may sit in the boot retry queue before
     * the drain gives up on it [review console-shell-010]: a server that is
     * permanently gone must not strand its bearer's row forever. The window
     * is disclosed here, in the drain's localized warning, and in the manual.
     */
    public const REVOCATION_MAX_AGE_DAYS = 30;

    private readonly AtomicJsonPublisher $publisher;

    /**
     * The raw decoded on-disk document this instance loaded [review
     * console-shell-008], or null for an instance that never read a file
     * (fresh defaults, a directly constructed copy). save() compares each
     * section of its outgoing document against this baseline: a section
     * that still matches what we loaded takes the CURRENT disk value —
     * possibly written by another process after our load — while a section
     * we actually changed wins. with* copies forward the baseline so the
     * signal survives the mutation path; a copy of a fresh instance keeps
     * null and publishes whole-document, exactly the pre-merge law.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $loadedBaseline = null;

    /**
     * Bearers named RAW by a pre-fingerprint pending_revocations row, held for
     * exactly one boot [review console-shell-011]: load() rewrites every such
     * row into the {server_url, token_ref, added_at} shape, so the secret is
     * gone from the document this instance feeds save() — but the drain still
     * needs the live bearer to dial the revoke this run. Never persisted,
     * never part of document(); a row whose secret this map does not name is
     * resolved from the vault, and one the vault cannot resolve either is
     * dropped with its own disclosure.
     *
     * @var array<string, string> token_ref => bearer
     */
    private array $legacyRevocationSecrets = [];

    /**
     * The bearer a raw pre-fingerprint row named [review console-shell-011],
     * or null when this instance never honoured one under $ref.
     */
    public function legacyRevocationSecret(string $tokenRef): ?string
    {
        return $this->legacyRevocationSecrets[$tokenRef] ?? null;
    }

    /**
     * @param array<int, ServerEntry>|list<ServerEntry> $servers
     * @param LoadFailure|null $loadError machine-coded failure when a config file
     *                               on disk exists but could not be honoured
     *                               (unreadable, empty, bad JSON, type-garbage
     *                               keys); null means defaults come from absence
     *                               or a clean read. The prose lives in the
     *                               catalog and renders at the display seam
     *                               [review console__shell #015]. The file is
     *                               NEVER clobbered on this path — a rewrite needs
     *                               save() (load()'s own legacy-migration
     *                               write-back IS that save, and only on the
     *                               honoured-file path [#008]).
     * @param AtomicJsonPublisher|null $publisher write-protocol seam (tests convict
     *                                            the abort paths); defaults to the
     *                                            real writer. The with* copy helpers
     *                                            never forward it: derived copies
     *                                            always write through the real writer.
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $pendingRevocations
     *                               queued unconfirmed server revocations (the shell-038 roster),
     *                               each stamped with the epoch it was queued [review
     *                               console-shell-010] and naming its bearer by the vault
     *                               fingerprint only [review console-shell-011]; the inline
     *                               param docblock above is prose for readers — phpstan reads
     *                               types only from this docblock.
     */
    public function __construct(
        public readonly array $servers = [],
        public readonly ?string $activeServerId = null,
        public readonly ?string $theme = null,
        public readonly int $slideshowInterval = self::SLIDESHOW_DEFAULT,
        /** 'ws'|'wss' forcing the SyncPlay dial scheme; null → infer from https/http (S-playback-11). */
        public readonly ?string $syncPlayWsScheme = null,
        /**
         * Persisted reduced-motion opt-out [review console-shell-029]: the
         * config-file twin of the NO_MOTION / PHLIX_NO_ANIMATION environment
         * pair. True freezes the loading-skeleton shimmer (see
         * {@see \Phlix\Console\Ui\Motion::enabled()}).
         */
        public readonly bool $noMotion = false,
        /**
         * Queued server-side revocations [review phlix-console-shell-038]:
         * the local-first delete already happened, the revoke was never
         * confirmed. Boot drains the roster; rows carry the URL to dial, the
         * vault fingerprint naming the bearer to revoke [review
         * console-shell-011], and the added_at epoch the boot drain ages them
         * from [review console-shell-010].
         *
         * @param list<array{server_url:string,token_ref:string,added_at:int}> $pendingRevocations
         */
        public readonly array $pendingRevocations = [],
        public readonly ?LoadFailure $loadError = null,
        ?AtomicJsonPublisher $publisher = null,
    ) {
        $this->publisher = $publisher ?? new AtomicJsonPublisher();
    }

    /**
     * The config directory (`$XDG_CONFIG_HOME/phlix`, `$HOME/.config/phlix`,
     * or `$USERPROFILE/.config/phlix` — the first anchor that resolves).
     *
     * There is deliberately no shared-temp fallback [review console__shell
     * #011]: the old sys_get_temp_dir() leg minted the whole credential vault
     * — config, tokens, device id — inside world-reachable /tmp under
     * env-stripped invocations (cron, some systemd units, container shells).
     * Its absence is a loud refusal naming the three settable anchors.
     *
     * An EXISTING directory is additionally gated through
     * {@see self::assertPrivateDir()} before it is ever handed back, so an
     * untrusted vault root fails closed at resolution time, not at first write.
     *
     * Segments join on DIRECTORY_SEPARATOR with either separator family
     * trimmed from segment edges, so a Windows USERPROFILE carrying a trailing
     * backslash cannot mint the mixed/doubled paths that broke string-prefix
     * comparisons [review console__shell #023].
     */
    public static function dir(): string
    {
        $base = getenv('XDG_CONFIG_HOME');
        if (is_string($base) && $base !== '') {
            $dir = self::join($base, 'phlix');
        } else {
            $home = getenv('HOME');
            if (!is_string($home) || $home === '') {
                $home = getenv('USERPROFILE');
            }
            if (!is_string($home) || $home === '') {
                throw new \RuntimeException(
                    'No config home: none of XDG_CONFIG_HOME, HOME or USERPROFILE resolves, and the console'
                    . ' refuses to fall back to the shared temp dir — bearer credentials do not belong there',
                );
            }
            $dir = self::join(self::join($home, '.config'), 'phlix');
        }

        self::assertPrivateDir($dir);

        return $dir;
    }

    /** Path to the config file. */
    public static function path(): string
    {
        return self::dir() . DIRECTORY_SEPARATOR . 'config.json';
    }

    /**
     * Join path segments on DIRECTORY_SEPARATOR [review console__shell #023]:
     * '/' and '\' are both trimmed from segment edges, so a root carrying a
     * trailing separator (a Windows USERPROFILE commonly ends with '\') joins
     * into exactly one separator per boundary. A UNC anchor's leading double
     * separator (\\server\share) collapses to one — equally true of the rtrim
     * join this replaced, so UNC-redirected profiles remain out of scope.
     */
    private static function join(string ...$parts): string
    {
        $rooted = $parts !== [] && preg_match('#^[/\\\\]#', $parts[0]) === 1;
        $segments = [];
        foreach ($parts as $part) {
            $trimmed = trim($part, '/\\');
            if ($trimmed !== '') {
                $segments[] = $trimmed;
            }
        }

        return ($rooted ? DIRECTORY_SEPARATOR : '') . implode(DIRECTORY_SEPARATOR, $segments);
    }

    /**
     * Fail closed on a directory that would carry credentials but is not ours
     * to trust [review console__shell #011]: it must be owned by the current
     * user and writable by nobody else. The vault root is never healed into
     * place the way the poster cache is ([m45] above) — a directory this code
     * did not create privately is an anomaly the operator must SEE, and the
     * refusal carries the remedy. Absence is fine: creation belongs to save()
     * and TokenStore::persist(), which mint 0700 through the mode mask and so
     * can never land looser than 0700 under any umask.
     *
     * On Windows the POSIX mode/ownership law is fiction [review console__shell
     * #022]: PHP chmod() only maps the read-only attribute and fileowner() has
     * no getmyuid() analogue to compare against, so custody there rests on the
     * NTFS per-user profile ACL — this gate covers POSIX platforms and says so
     * on the others.
     *
     * The conviction door is vault resolution: {@see self::dir()},
     * {@see self::path()} and {@see TokenStore::default()} route through this
     * gate, and every production write door resolves its path that way
     * (save()/persist() take no path in src/). An explicit caller-supplied
     * path is operator custody and is guarded by the doors' mkdir arm, not
     * this gate.
     *
     * @throws \RuntimeException if an existing directory is owned by another
     *                           user, is group/world-writable, or cannot be
     *                           inspected
     */
    public static function assertPrivateDir(string $dir): void
    {
        if (!is_dir($dir)) {
            // Absence is the resolver's business, and a path occupied by a
            // file passes through here too: the write itself is convicted by
            // the write doors' long-standing mkdir arm (Cannot create ...
            // directory), so those doors keep their failure-injection
            // semantics intact [review console__shell #011].
            return;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }

        $owner = @fileowner($dir);
        if (is_int($owner) && $owner !== getmyuid()) {
            throw new \RuntimeException(
                "Credential directory {$dir} is owned by another user — refusing to read or write tokens there",
            );
        }

        $perms = @fileperms($dir);
        if ($perms === false) {
            throw new \RuntimeException("Cannot inspect credential directory: {$dir}");
        }
        if (((int) $perms & 0o022) !== 0) {
            throw new \RuntimeException(
                "Credential directory {$dir} is group/world-writable — run 'chmod 700 {$dir}' or point"
                . ' XDG_CONFIG_HOME at a private directory',
            );
        }
    }

    /**
     * Ensure the poster disk-cache directory exists under the app's own
     * custody mode (0700). The original m45 rationale — pre-empting a
     * vendored DiskCache::ensureDir that created 0775 — is DEAD at runtime:
     * the pinned sugarcraft/sugar-image dev-master 0d0106999dfb creates the
     * directory 0700 itself (verified by
     * ConfigTest::testPosterCacheDirIs0700FromTheVendorPathAlone, which
     * mints the dir through DiskCache::put() with no client gate in sight)
     * [review console__shell S-shell-034]. The gate stays for the one arm
     * the vendor cannot serve: ensureDir early-returns on an EXISTING
     * directory, so caches built 0775 by older builds are tightened only
     * here — rendered posters never stay within co-group reach.
     *
     * The @-arms stay silent-success — a cache dir that cannot be honoured is
     * DiskCache's failure to report — but since [review console__shell #022]
     * each one leaves a trace in the sanctioned sink rather than a mystery.
     *
     * @return string the cache directory path (not created-verified: DiskCache
     *                 still owns the failure path and reports mkdir errors)
     */
    public static function preparePosterCacheDir(): string
    {
        $dir = self::dir() . DIRECTORY_SEPARATOR . 'posters';
        $existed = is_dir($dir);
        if (!$existed) {
            // 0700 survives any umask (umask can only strip group/other bits,
            // which 0700 already lacks). A false return is only a failure when
            // the directory still is not there — a concurrent boot can win.
            if (!@mkdir($dir, 0o700, true) && !is_dir($dir)) {
                error_log('phlix-console: could not create the poster cache directory: ' . $dir);
            }
        }
        if (is_dir($dir)) {
            // Heal pre-existing 0775-era caches; a foreign-owned dir simply
            // keeps its mode — DiskCache surfaces a genuine failure later.
            if (!@chmod($dir, 0o700)) {
                error_log('phlix-console: could not tighten the poster cache directory to 0700: ' . $dir);
            }
        }

        return $dir;
    }

    /**
     * Load config from disk, returning defaults when absent or unreadable.
     * Migrates legacy single-server format to multi-server format.
     *
     * Absence is silence (fresh install); a file that exists but cannot be
     * honoured is LOUD: {@see self::$loadError} carries the reason so doctor
     * and boot surface it [review console__qa m-3, M-CONSOLE-51]. The broken
     * file is deliberately left untouched.
     */
    public static function load(?string $path = null): self
    {
        $path ??= self::path();

        // Crash leftovers between write and rename must not accumulate: our
        // own name family is swept (best-effort, lock-guarded) at load
        // [review console__shell #036].
        AtomicJsonPublisher::sweep($path);

        $raw = @file_get_contents($path);
        if ($raw === false) {
            if (file_exists($path)) {
                // The file is there but we cannot read it — never silent.
                return new self(loadError: new LoadFailure(LoadErrorCode::ConfigUnreadable, ['path' => $path]));
            }

            return new self();
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            if (trim($raw) === '') {
                return new self(loadError: new LoadFailure(LoadErrorCode::ConfigEmpty, ['path' => $path]));
            }

            $reason = json_last_error() === JSON_ERROR_NONE ? 'not a JSON object' : json_last_error_msg();

            return new self(loadError: new LoadFailure(LoadErrorCode::ConfigInvalidJson, ['path' => $path, 'reason' => $reason]));
        }

        // Migrate legacy single-server format [review console__shell #008].
        // The synthetic id is DERIVED from the normalized URL, not random:
        // generateOpaqueId() produced a new key on every load, so a legacy
        // user who never re-authenticated orphaned their tokens and every
        // id-keyed state on each boot. Overwriting the servers key entirely
        // (no merge) plus the write-back at the end of this method is what
        // makes the migration truly run once.
        $migratedFromLegacy = false;
        if (isset($data['server_url']) && is_string($data['server_url']) && $data['server_url'] !== '') {
            $legacyUrl = self::normalizeUrl($data['server_url']);
            $id = self::serverIdForUrl($legacyUrl);
            $data['servers'] = [[
                'id' => $id,
                'label' => self::extractLabelFromUrl($data['server_url']),
                'url' => $legacyUrl,
                'hub_id' => null,
            ]];
            unset($data['server_url']);
            $data['active_server_id'] = $id;
            $migratedFromLegacy = true;
        }

        // [review console-shell-012] The loud $ignored list starts BEFORE the
        // roster loop: an unusable row is registered in the very same
        // ConfigIgnoredKeys disclosure as an unknown key, so no ''-coerced url
        // can haunt the picker as a phantom 'Server' in silence. Every path
        // into '' is one gate: absent key, JSON null, junk type (the string()
        // coercion), blank text, a hostless string normalizeUrl refuses — and
        // a row that is not even an object.
        $ignored = [];

        // [review console-shell-036] The schema/version marker: an absent (or
        // JSON null) marker is the pre-marker v1 shape every file written
        // before this key existed carries, so it loads silently. A marker
        // HIGHER than SCHEMA_VERSION is a newer client's document: refuse it
        // LOUD — defaults plus the machine-coded disclosure, the file left
        // untouched: this return sits ABOVE the migration write-back below,
        // so a load of a newer document can never rewrite it down. A marker
        // that is not a positive int is type-garbage named on the $ignored
        // loud list — a junk value is not a version claim, so the rest of
        // the document still loads under the existing loud-key law.
        $rawSchema = $data['schema'] ?? null;
        if ($rawSchema !== null) {
            if (!is_int($rawSchema) || $rawSchema < 1) {
                $ignored[] = 'schema';
            } elseif ($rawSchema > self::SCHEMA_VERSION) {
                return new self(loadError: new LoadFailure(
                    LoadErrorCode::ConfigSchemaTooNew,
                    ['path' => $path, 'found' => $rawSchema, 'known' => self::SCHEMA_VERSION],
                ));
            }
        }

        $servers = [];
        foreach (self::array($data['servers'] ?? null) as $rowIndex => $row) {
            $rowUrl = is_array($row) ? self::normalizeUrl(self::string($row['url'] ?? null)) : '';
            if (!is_array($row) || $rowUrl === '') {
                $ignored[] = 'servers[' . $rowIndex . ']';
                continue;
            }

            $servers[] = new ServerEntry(
                // Same determinism law as the migration above [#008]: an
                // id-less roster row keys off its normalized URL, never a
                // fresh random that would orphan id-keyed state on reload.
                // The gate above guarantees that URL is non-empty, so the
                // derived id can no longer key off ''.
                id: self::string($row['id'] ?? null) ?: self::serverIdForUrl($rowUrl),
                // [S-shell-014] the fallback label is display prose (the
                // picker prints it) — it rides the catalog like every other
                // roster string; en renders the same 'Server'.
                label: self::string($row['label'] ?? null) ?: Lang::t('server.default_label'),
                url: $rowUrl,
                hubId: self::string($row['hub_id'] ?? null) ?: null,
                // Parse at the boundary: only a positive int is a port;
                // anything else (junk, out-of-range, absent) is null = default.
                wsPort: (isset($row['ws_port']) && is_int($row['ws_port']) && $row['ws_port'] > 0
                    && $row['ws_port'] <= 65535)
                    ? $row['ws_port']
                    : null,
            );
        }

        $activeServerId = is_string($data['active_server_id'] ?? null) ? $data['active_server_id'] : null;
        $theme = $data['theme'] ?? null;
        $interval = $data['slideshow_interval'] ?? null;

        // [review console m51] the file's contract says a value that "cannot
        // be honoured is LOUD" — but type-garbage in a known key (servers:
        // "oops", theme: [], slideshow_interval: "abc") reset to defaults in
        // total silence. Name every ignored key through $loadError, the one
        // surface boot (toast) and doctor (WARN line) already print. A JSON
        // null is an explicit default, never garbage. ($ignored was minted
        // above the roster loop [console-shell-012]; this block appends to
        // the same list, it never restarts it.)
        if (array_key_exists('servers', $data) && !is_array($data['servers'])) {
            $ignored[] = 'servers';
        }
        if (array_key_exists('active_server_id', $data) && $data['active_server_id'] !== null && !is_string($data['active_server_id'])) {
            $ignored[] = 'active_server_id';
        }
        if (array_key_exists('theme', $data) && $theme !== null && !is_string($theme)) {
            $ignored[] = 'theme';
        }
        if (array_key_exists('slideshow_interval', $data) && $interval !== null && !is_numeric($interval)) {
            $ignored[] = 'slideshow_interval';
        }
        // S-playback-11 escape hatch: a JSON null/absent value is the explicit
        // default (infer from https/http); a string 'ws'/'wss' (case-insensitive,
        // '://' suffix tolerated) is honoured; anything else is type-garbage
        // named on the $ignored loud list, never silently swallowed.
        $rawWsScheme = $data['syncplay_ws_scheme'] ?? null;
        $wsScheme = null;
        if ($rawWsScheme !== null) {
            $schemeCandidate = is_string($rawWsScheme) ? strtolower(rtrim(trim($rawWsScheme), ':/')) : '';
            if ($schemeCandidate === 'ws' || $schemeCandidate === 'wss') {
                $wsScheme = $schemeCandidate;
            } else {
                $ignored[] = 'syncplay_ws_scheme';
            }
        }
        // [review console-shell-029] The persisted twin of the reduced-motion
        // env pair: a JSON null/absent value is the explicit default (animate);
        // a real bool is honoured; anything else (a string, a number, an array)
        // is type-garbage named on the $ignored loud list, never silently
        // swallowed — the same shape law the ws-scheme arm follows.
        $rawNoMotion = $data['no_motion'] ?? null;
        $noMotion = false;
        if ($rawNoMotion !== null) {
            if (is_bool($rawNoMotion)) {
                $noMotion = $rawNoMotion;
            } else {
                $ignored[] = 'no_motion';
            }
        }
        // [review phlix-console-shell-038] Queued server-side revocations: the
        // local-first delete happened but the revoke was never confirmed. Only
        // well-formed rows survive — a row missing its URL or naming a token
        // that could never be dialled is dropped (it could never succeed), and
        // a whole key of the wrong shape is named on the $ignored loud list.
        // [review console-shell-010] Every surviving row carries an added_at
        // epoch: a stored number or numeric string is parse-coerced to int;
        // a timestamp-less legacy row is migrated as NOW and the stamp rides
        // the on-the-spot write-back below, so it ages from first sight and
        // the drain's disclosed window can expire a permanently-gone server.
        // [review console-shell-011] A row names its bearer by TOKEN_REF — the
        // SHA-256 fingerprint the vault resolves back into a secret — and never
        // by the bearer itself: config.json is a backup-and-share surface, and
        // the 0600 vault plus its rotation discipline is the only home a live
        // credential keeps. A row written by an older build still carries the
        // raw `access_token`: it is HONOURED ONCE (the secret rides the
        // instance-only map below so this boot's drain can still dial it),
        // rewritten into the reference shape, and the rewrite rides the same
        // on-the-spot write-back law as the added_at stamp.
        $pendingRevocations = [];
        $revocationStamped = false;
        $revocationRefactored = false;
        $legacySecrets = [];
        $rawRevocations = $data['pending_revocations'] ?? null;
        if (array_key_exists('pending_revocations', $data) && $rawRevocations !== null && !is_array($rawRevocations)) {
            $ignored[] = 'pending_revocations';
        } elseif (is_array($rawRevocations)) {
            foreach ($rawRevocations as $rawRow) {
                if (!is_array($rawRow)) {
                    continue;
                }

                $rowUrl = self::string($rawRow['server_url'] ?? null);
                if ($rowUrl === '') {
                    continue;
                }

                $rowRef = self::string($rawRow['token_ref'] ?? null);
                $rawBearer = self::string($rawRow['access_token'] ?? null);
                if (TokenStore::refIsWellFormed($rowRef)) {
                    $tokenRef = $rowRef;
                } else {
                    if (!TokenBundle::accessTokenIsWellFormed($rawBearer)) {
                        continue;
                    }

                    $tokenRef = TokenStore::fingerprint($rawBearer);
                }

                // A row still breathing raw: the bearer is honoured ONCE from
                // the instance-only map below (never re-persisted — the
                // document() this rewrite feeds carries only the reference)
                // and the rewrite rides the write-back law with the stamp.
                if ($rawBearer !== '') {
                    $revocationRefactored = true;
                    if (TokenBundle::accessTokenIsWellFormed($rawBearer)) {
                        $legacySecrets[$tokenRef] = $rawBearer;
                    }
                }

                $rawAddedAt = $rawRow['added_at'] ?? null;
                if (is_numeric($rawAddedAt)) {
                    $addedAt = max(0, (int) $rawAddedAt);
                } else {
                    $addedAt = time();
                    $revocationStamped = true;
                }

                $pendingRevocations[] = [
                    'server_url' => self::normalizeUrl($rowUrl),
                    'token_ref' => $tokenRef,
                    'added_at' => $addedAt,
                ];
            }
        }
        // [review console__shell #015] The ignored-key note is a code plus its
        // parameters now; the sentence renders from the catalog at the seam.
        $ignoredFailure = $ignored === [] ? null : new LoadFailure(
            LoadErrorCode::ConfigIgnoredKeys,
            ['path' => $path, 'keys' => implode(', ', $ignored)],
        );

        $config = new self(
            servers: $servers,
            activeServerId: $activeServerId,
            theme: (is_string($theme) && $theme !== '') ? $theme : null,
            slideshowInterval: is_numeric($interval) ? self::clampInterval((int) $interval) : self::SLIDESHOW_DEFAULT,
            syncPlayWsScheme: $wsScheme,
            noMotion: $noMotion,
            pendingRevocations: $pendingRevocations,
            loadError: $ignoredFailure,
        );
        // [review console-shell-008] The merge baseline is the RAW document
        // this load honoured — every later save() merges against it, so a
        // section another process rewrote after this load survives.
        $config->loadedBaseline = $data;
        // [review console-shell-011] The bearers a raw pre-fingerprint row
        // named are honoured ONCE from this instance-only map: the write
        // funnel document() re-derives every surviving row into the
        // {server_url, token_ref, added_at} shape, so the secret never rides
        // the file again, but this boot's drain can still dial the revoke.
        $config->legacyRevocationSecrets = $legacySecrets;

        // Persist the migration on the spot [review console__shell #008]: the
        // fossil's survival on disk used to hinge on a later login reaching
        // save(), so a legacy user who never re-authenticated never got a
        // migrated roster at all. Type-garbage in the same file suppresses the
        // write-back — the loud law leaves those files untouched — but the
        // derived stable id keeps the in-memory fossil harmless across loads.
        // The same on-the-spot law carries the shell-010 added_at stamp: a
        // legacy row whose stamp lived only in memory would re-migrate to
        // "now" on every load and never age out of the retry window — and the
        // shell-011 fingerprint rewrite, which would otherwise leave the
        // bearer on disk until some later save happened to pass through.
        if ((!$migratedFromLegacy && !$revocationStamped && !$revocationRefactored) || $ignoredFailure !== null) {
            return $config;
        }

        try {
            $config->save($path);
        } catch (\Throwable $e) {
            $failed = new self(
                servers: $config->servers,
                activeServerId: $config->activeServerId,
                theme: $config->theme,
                slideshowInterval: $config->slideshowInterval,
                syncPlayWsScheme: $config->syncPlayWsScheme,
                noMotion: $config->noMotion,
                pendingRevocations: $config->pendingRevocations,
                loadError: new LoadFailure(
                    LoadErrorCode::ConfigMigrationWriteFailed,
                    ['path' => $path, 'reason' => $e->getMessage()],
                ),
            );
            $failed->loadedBaseline = $data;
            $failed->legacyRevocationSecrets = $legacySecrets;

            return $failed;
        }

        return $config;
    }

    /**
     * Persist this config to disk (0600 on POSIX — on Windows PHP's chmod and
     * umask only map the read-only attribute, and there custody is the NTFS
     * per-user profile ACL, not a mode number [review console__shell #022]),
     * creating the directory if needed.
     *
     * The write is a lock-serialized reload-merge-mutate publish through
     * {@see AtomicJsonPublisher} [review console-shell-008]: concurrent
     * instances serialize on the sidecar lock, and INSIDE that section the
     * current on-disk document is re-read and merged per section — a
     * section this instance changed since load() wins, a section it did not
     * touch takes the disk value, so a field another process wrote after
     * this instance loaded survives instead of being lost under a stale
     * whole-document publish. The merge copies only the keys pinned in
     * {@see self::SECTIONS} — document() drift from that set is a loud
     * refusal at the write, never a silently dropped section — and a key
     * the disk carries OUTSIDE the set (the legacy server_url fossil above
     * all) is never copied forward, so the fossil's "runs once" law is
     * untouched [review console__shell #008]. An instance that never read a
     * file (no baseline) publishes its whole document, the pre-merge law.
     * Temp is born 0600 under
     * a hard 'x' open, the
     * payload must encode fully and write its full length (fsync of payload
     * and directory before the rename) [review console__shell #002, #009, #010].
     *
     * @throws \RuntimeException  if the directory or file cannot be written
     */
    public function save(?string $path = null): void
    {
        // [review console-shell-036 / S-shell-037 r1] The re-save half of the
        // no-down-migration law. A schema-too-new refusal returns above the
        // baseline assignment below, so the refused instance carries defaults
        // and NO baseline — and mergeOntoDisk() treats a null baseline as
        // "every section changed", publishing the defaults over the newer
        // document. The wizard reaches this on the first server add
        // (withServerUrl() forwards the loadError, so the copy is convicted
        // too). Refuse LOUD at the write: every caller already wraps save()
        // in a try/catch that surfaces the failure, and the newer file stays
        // byte-intact.
        if ($this->loadError?->code === LoadErrorCode::ConfigSchemaTooNew) {
            throw new \RuntimeException(
                'Config::save() refused: this instance loaded a config document marked schema '
                . (string) ($this->loadError->params['found'] ?? '?') . ' — newer than the schema '
                . (string) ($this->loadError->params['known'] ?? self::SCHEMA_VERSION)
                . ' this client understands — saving would silently down-migrate the user\'s settings',
            );
        }

        $path ??= self::path();

        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create config directory: {$dir}");
        }

        $document = $this->document();
        if (array_keys($document) !== self::SECTIONS) {
            // [review console-shell-008] The pin: the merge iterates
            // SECTIONS, so a document() that grew (or reordered) without
            // the list must refuse LOUD at the write rather than publish a
            // merge that silently drops the new section.
            throw new \RuntimeException(
                'Config::document() drifted from the pinned SECTIONS key set — refusing a merge that could drop a section',
            );
        }

        $baseline = $this->loadedBaseline;
        AtomicJsonPublisher::locked($path, function () use ($path, $document, $baseline): void {
            $this->publisher->publishJson($path, self::mergeOntoDisk($path, $document, $baseline), 'config');
        });
    }

    /**
     * Reload-merge-mutate [review console-shell-008]: fold $document onto
     * the CURRENT on-disk document, one section at a time. The caller
     * holds the lock — the re-read must be inside the same locked()
     * section as the publish, or a write landing between the read and the
     * rename is lost exactly as before.
     *
     * A section counts as "changed by this instance" when it differs from
     * the baseline this instance loaded (or when the baseline never held
     * it — the fossil migration and every fresh-defaults instance take
     * this arm); a section that still matches the baseline takes the disk
     * value, which is how another writer's field survives. An absent or
     * undecodable disk document merges against nothing — the whole
     * outgoing document lands, the old overwrite behaviour for a file that
     * cannot be honoured.
     *
     * @param array<string, mixed> $document
     * @param array<array-key, mixed>|null $baseline
     * @return array<string, mixed>
     */
    private static function mergeOntoDisk(string $path, array $document, ?array $baseline): array
    {
        $disk = self::readDocument($path);

        $merged = [];
        foreach (self::SECTIONS as $section) {
            $changed = $baseline === null
                || !array_key_exists($section, $baseline)
                || $baseline[$section] !== $document[$section];
            $merged[$section] = $changed || !array_key_exists($section, $disk)
                ? $document[$section]
                : $disk[$section];
        }

        return $merged;
    }

    /**
     * Decode the current on-disk document for the merge; anything that is
     * not a JSON object (absent, unreadable, corrupt) reads as no fields
     * on disk — the outgoing document wins per section, never a silent
     * partial merge against garbage.
     *
     * @return array<array-key, mixed>
     */
    private static function readDocument(string $path): array
    {
        $raw = @file_get_contents($path);
        if (!is_string($raw)) {
            return [];
        }

        $data = json_decode($raw, true);

        return is_array($data) ? $data : [];
    }

    /**
     * Forward the merge baseline onto a with* copy [review
     * console-shell-008]: the copy is the mutation path, and a baseline
     * dropped at the copy would make every section look unchanged and hand
     * the user's own edit back to the disk.
     */
    private function carried(self $copy): self
    {
        $copy->loadedBaseline = $this->loadedBaseline;
        // [review console-shell-011] The honoured-once bearers belong to the
        // document this instance loaded, so they travel with every derived
        // copy — a withPendingRevocations() off the boot config must still be
        // able to resolve the raw row it is carrying forward.
        $copy->legacyRevocationSecrets = $this->legacyRevocationSecrets;

        return $copy;
    }

    /** @return array<string, mixed> */
    private function document(): array
    {
        return [
            // [review console-shell-036] The version marker leads the pinned
            // key set: the file always says which shape it is.
            'schema' => self::SCHEMA_VERSION,
            'servers' => array_map(
                static fn (ServerEntry $s): array => [
                    'id' => $s->id,
                    'label' => $s->label,
                    'url' => $s->url,
                    'hub_id' => $s->hubId,
                    'ws_port' => $s->wsPort,
                ],
                $this->servers,
            ),
            'active_server_id' => $this->activeServerId,
            'theme' => $this->theme,
            'slideshow_interval' => $this->slideshowInterval,
            'syncplay_ws_scheme' => $this->syncPlayWsScheme,
            'no_motion' => $this->noMotion,
            // [review console-shell-011] The write funnel re-derives every row
            // through revocationRowForDisk(), so no save() can put a bearer in
            // the file — the one document this class writes that a backup or a
            // share is ever made of.
            'pending_revocations' => array_values(array_filter(
                array_map(
                    static fn (array $row): ?array => self::revocationRowForDisk($row),
                    $this->pendingRevocations,
                ),
                static fn (?array $row): bool => $row !== null,
            )),
        ];
    }

    /**
     * The on-disk shape of one queue row [review console-shell-011]: the URL,
     * the vault FINGERPRINT naming the bearer, and the age stamp — never the
     * bearer itself. A row still naming a raw token (an older caller, a
     * hand-built roster) is rewritten to its fingerprint here, so the secret
     * cannot reach the file by any path; a row naming no usable token could
     * never be dialled and is dropped, exactly as load() drops it.
     *
     * @param array<array-key, mixed> $row
     * @return array{server_url:string,token_ref:string,added_at:int}|null
     */
    private static function revocationRowForDisk(array $row): ?array
    {
        $tokenRef = self::string($row['token_ref'] ?? null);
        if (!TokenStore::refIsWellFormed($tokenRef)) {
            $bearer = self::string($row['access_token'] ?? null);
            if (!TokenBundle::accessTokenIsWellFormed($bearer)) {
                return null;
            }

            $tokenRef = TokenStore::fingerprint($bearer);
        }

        $rawAddedAt = $row['added_at'] ?? null;

        return [
            'server_url' => self::string($row['server_url'] ?? null),
            'token_ref' => $tokenRef,
            'added_at' => is_numeric($rawAddedAt) ? max(0, (int) $rawAddedAt) : 0,
        ];
    }

    /** Return the active server entry, or null if none is selected. */
    public function activeServer(): ?ServerEntry
    {
        if ($this->activeServerId === null) {
            return null;
        }
        foreach ($this->servers as $server) {
            if ($server->id === $this->activeServerId) {
                return $server;
            }
        }

        return null;
    }

    /**
     * Return a new Config with the server-synced settings (theme,
     * slideshow_interval) merged over the local values. Keys the server
     * response carries beyond these two are ignored; the device-local server
     * roster stays as-is from $this and is never overwritten by the server.
     * A server theme that names no theme this client resolves is dropped
     * rather than merged [review console-api-009].
     *
     * @param array<string, mixed> $serverSettings server response from GET /api/v1/users/me/settings
     */
    public function withServerSettings(array $serverSettings): self
    {
        // theme — server wins IF IT NAMES A THEME THIS CLIENT KNOWS.
        // [review console-shell-003] The value is server text and passes the
        // repo's sanitize/coerce law like its sibling arms: Coerce::nstr() runs
        // Sanitize::untrustedForDisplay(), so a crafted control-byte id can
        // never paint escape sequences into the frame (Theme::byName() records
        // the raw-trimmed miss for fallbackDisclosure(), which Lang::t
        // interpolates without escaping).
        // [review console-api-009] Neutralising was not refusing: the sanitizer
        // turned a hostile {"theme":"\x01junk"} reply into the clean-looking
        // string 'junk', and restoreCmd's save pinned it into the 0600 config
        // file — a garbage theme id that reloads forever. The server value must
        // now name a theme in {@see Theme::all()} (the built-in trio plus the
        // server-catalogue registry, the same grammar byName() resolves with);
        // anything else is dropped before the copy exists, so it never reaches
        // the document. Text that neutralises to nothing stays absent text, and
        // a dropped or absent server theme keeps the local value. A
        // user-CHOSEN unknown plugin slug is untouched by this gate — it rides
        // withTheme() verbatim, the never-clobber law.
        $serverTheme = Coerce::nstr($serverSettings['theme'] ?? null);
        $theme = ($serverTheme !== null && self::themeIsKnown($serverTheme)) ? $serverTheme : $this->theme;

        // slideshow_interval — server wins if numeric and in range
        $interval = $this->slideshowInterval;
        if (isset($serverSettings['slideshow_interval']) && is_numeric($serverSettings['slideshow_interval'])) {
            $interval = self::clampInterval((int) $serverSettings['slideshow_interval']);
        }

        return $this->carried(new self(
            servers: $this->servers,
            activeServerId: $this->activeServerId,
            theme: $theme,
            slideshowInterval: $interval,
            // [CU-043] the boot-time loud diagnostic is config state: a copy
            // that drops it silently reclassifies a broken file as "absent".
            syncPlayWsScheme: $this->syncPlayWsScheme,
            noMotion: $this->noMotion,
            pendingRevocations: $this->pendingRevocations,
            loadError: $this->loadError,
        ));
    }

    /** Return a copy with a different active server id, preserving everything else. */
    public function withActiveServerId(string $id): self
    {
        return $this->carried(new self(
            servers: $this->servers,
            activeServerId: $id,
            theme: $this->theme,
            slideshowInterval: $this->slideshowInterval,
            syncPlayWsScheme: $this->syncPlayWsScheme,
            noMotion: $this->noMotion,
            pendingRevocations: $this->pendingRevocations,
            loadError: $this->loadError,
        ));
    }

    /**
     * Return a copy with a new server list, preserving activeServerId and other settings.
     *
     * @param list<ServerEntry> $servers
     */
    public function withServers(array $servers): self
    {
        return $this->carried(new self(
            servers: $servers,
            activeServerId: $this->activeServerId,
            theme: $this->theme,
            slideshowInterval: $this->slideshowInterval,
            syncPlayWsScheme: $this->syncPlayWsScheme,
            noMotion: $this->noMotion,
            pendingRevocations: $this->pendingRevocations,
            loadError: $this->loadError,
        ));
    }

    /**
     * Return a copy with the given (normalised) server URL added as a new
     * entry. The fallback label resolves through the catalog when the caller
     * carries none [S-shell-014 — const context cannot call Lang::t, so the
     * retired 'Server' default parameter became null]; en renders the same
     * 'Server'.
     */
    public function withServerUrl(string $url, ?string $label = null): self
    {
        $id = self::generateOpaqueId();
        $newServers = $this->servers;
        $newServers[] = new ServerEntry(
            id: $id,
            label: $label ?? Lang::t('server.default_label'),
            url: self::normalizeUrl($url),
        );

        return $this->carried(new self(
            servers: $newServers,
            activeServerId: $id,
            theme: $this->theme,
            slideshowInterval: $this->slideshowInterval,
            syncPlayWsScheme: $this->syncPlayWsScheme,
            noMotion: $this->noMotion,
            pendingRevocations: $this->pendingRevocations,
            loadError: $this->loadError,
        ));
    }

    /**
     * Return a copy with the given theme wire id (canonical lowercase, e.g.
     * 'midnight'), preserving the server + slideshow settings. Readers resolve
     * the stored string tolerantly via Theme::byName(), so legacy display
     * names already on disk keep working.
     */
    public function withTheme(string $themeId): self
    {
        return $this->carried(new self(
            servers: $this->servers,
            activeServerId: $this->activeServerId,
            theme: $themeId,
            slideshowInterval: $this->slideshowInterval,
            syncPlayWsScheme: $this->syncPlayWsScheme,
            noMotion: $this->noMotion,
            pendingRevocations: $this->pendingRevocations,
            loadError: $this->loadError,
        ));
    }

    /**
     * Return a copy with the photo-slideshow interval (seconds), clamped to
     * [1, 300], preserving the server + theme settings.
     */
    public function withSlideshowInterval(int $seconds): self
    {
        return $this->carried(new self(
            servers: $this->servers,
            activeServerId: $this->activeServerId,
            theme: $this->theme,
            slideshowInterval: self::clampInterval($seconds),
            syncPlayWsScheme: $this->syncPlayWsScheme,
            noMotion: $this->noMotion,
            pendingRevocations: $this->pendingRevocations,
            loadError: $this->loadError,
        ));
    }

    /**
     * Return a copy with a new pending-revocation roster
     * [review phlix-console-shell-038] — rows the boot drain has not yet
     * confirmed — preserving every other setting. Rows carry the added_at
     * epoch they age from [review console-shell-010] and name their bearer by
     * vault fingerprint [review console-shell-011].
     *
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $revocations
     */
    public function withPendingRevocations(array $revocations): self
    {
        return $this->carried(new self(
            servers: $this->servers,
            activeServerId: $this->activeServerId,
            theme: $this->theme,
            slideshowInterval: $this->slideshowInterval,
            syncPlayWsScheme: $this->syncPlayWsScheme,
            noMotion: $this->noMotion,
            pendingRevocations: $revocations,
            loadError: $this->loadError,
        ));
    }

    /**
     * Does $candidate name a theme this client can resolve? The persist gate
     * for the server-synced theme arm [review console-api-009]: matched
     * case-insensitively by id OR display name against {@see Theme::all()} —
     * the built-in trio plus the server-catalogue registry — which is exactly
     * the grammar {@see Theme::byName()} resolves with, so the gate can never
     * refuse an id the renderer would have honoured.
     */
    private static function themeIsKnown(string $candidate): bool
    {
        $needle = strtolower(trim($candidate));
        if ($needle === '') {
            return false;
        }

        foreach (Theme::all() as $theme) {
            if ($theme->id === $needle || strtolower($theme->name) === $needle) {
                return true;
            }
        }

        return false;
    }

    /** Clamp a slideshow interval into the supported [1, 300] second range. */
    private static function clampInterval(int $seconds): int
    {
        return max(self::SLIDESHOW_MIN, min(self::SLIDESHOW_MAX, $seconds));
    }

    public function hasServer(): bool
    {
        return $this->activeServer() !== null;
    }

    /**
     * A stable, non-empty device id for playback-session tracking — derived from
     * the host and config location so it is consistent across runs without
     * needing to be persisted.
     */
    public static function deviceId(): string
    {
        $host = gethostname();
        if (!is_string($host) || $host === '') {
            $host = 'host';
        }

        return 'phlix-console-' . substr(sha1($host . '|' . self::dir()), 0, 16);
    }

    /**
     * Is this server URL plain HTTP — login passwords, API keys and session
     * tokens crossing the wire unencrypted [review console__secaudit,
     * M-CONSOLE-52]? The console keeps http:// usable (LAN and dev servers are
     * a real user's reality) but never lets it be silent: this predicate is
     * the single source for every insecure-connection warning surface.
     */
    public static function isInsecureUrl(string $url): bool
    {
        return str_starts_with(strtolower(trim($url)), 'http://');
    }

    /**
     * Normalise a user-entered server URL: trim, default to https://, and
     * strip any trailing slash. Returns '' for blank input.
     */
    public static function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $url) !== 1) {
            $url = 'https://' . $url;
        }

        $url = rtrim($url, '/');

        // Idempotence + hostless refusal: "https://" (or "https:///x") has no
        // host, and re-normalising the stripped "https:" would otherwise
        // persist "https://https:". Refuse (blank) instead.
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }

        return $url;
    }

    /**
     * Does the normalised URL have a shape a server could ever have? http(s)
     * scheme, a host, and filter_var-valid (refuses absurd lengths, non-ASCII
     * host labels, spaces). Shared gate for the wizard, the servers screen and
     * the headless CLI.
     */
    public static function isPlausibleServerUrl(string $url): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            return false;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }

        return filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private static function extractLabelFromUrl(string $url): string
    {
        $parsed = parse_url($url);
        if (is_array($parsed) && isset($parsed['host'])) {
            return $parsed['host'];
        }

        // [S-shell-014] the hostless fallback is the picker's default label —
        // it rides the catalog like the roster-loop fallback; en renders the
        // same 'Server'.
        return Lang::t('server.default_label');
    }

    /**
     * Opaque 32-hex server-entry id for a genuinely NEW server (the wizard /
     * withServerUrl). Not an RFC 4122 UUID: the wire never parses it, it is
     * only a stable local key.
     */
    private static function generateOpaqueId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Stable 32-hex server-entry id DERIVED from a normalized URL [review
     * console__shell #008]: the legacy migration and id-less roster rows must
     * land the same key on every load, so tokens and id-keyed state follow
     * the server across boots. Same shape as {@see self::generateOpaqueId()}.
     */
    private static function serverIdForUrl(string $normalizedUrl): string
    {
        return substr(sha1('phlix-console-server-id|' . $normalizedUrl), 0, 32);
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
