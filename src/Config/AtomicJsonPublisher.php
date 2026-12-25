<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Config;

/**
 * The console's atomic JSON write protocol, shared by its two disk-custody
 * classes ({@see Config} and {@see TokenStore}) [review console__shell #002 #009 #010 #036].
 *
 * A publish() lands a payload in hard steps: an exclusive ('x') temp file
 * created under a 0o077 umask so its inode is born 0600 — never even
 * momentarily world-readable — then a write that must land the FULL byte
 * length of the payload (a positive short count from ENOSPC/EIO aborts and
 * discards the temp; a truncated document never renames over the good file),
 * then fflush + fsync, rename into place, and a best-effort directory fsync
 * so the rename itself survives a crash. The mode travels with the inode, so
 * there is deliberately no post-rename chmod step.
 *
 * Publishes run inside a locked() section: every writer of a document
 * serialises through a dot-prefixed sidecar lock file so read-merge-write
 * cycles cannot interleave. The sidecar is a dot-file, so the store's
 * directory hygiene (glob('*')) never sees it as content. Callers that
 * publish or sweep must HOLD the lock — publishJson()/sweepOwnDebris() never
 * re-acquire it: flock is not reentrant within a process, and a writer that
 * took it twice would deadlock on its own section. Acquisition is BOUNDED
 * (the vendor AtomicJsonFile::withWriteLock idiom): LOCK_EX|LOCK_NB polled
 * to a deadline, so a co-operator wedged inside its critical section yields
 * a loud 'config locked' failure instead of freezing the event loop
 * [review console-shell-007].
 *
 * sweep() runs at load with best-effort semantics: crash leftovers from a
 * prior interrupted write are unlinked — only this document's own name family
 * (the randomized '<basename>.<hex>.tmp' form and the legacy
 * '<basename>.tmp' form), never a live writer's in-flight temp (the sweep
 * holds the lock), never a foreign file.
 */
final class AtomicJsonPublisher
{
    /**
     * How long locked() polls for the exclusive sidecar lock before failing
     * loud [review console-shell-007] — the name mirrors the vendor's
     * AtomicJsonFile::LOCK_TIMEOUT_SECONDS. Public so the contention test
     * bounds its wall-clock assertions against the real value rather than a
     * duplicated literal.
     */
    public const LOCK_TIMEOUT_SECONDS = 5.0;

    /** Poll interval between LOCK_NB acquisition attempts (vendor idiom). */
    private const LOCK_POLL_MICROS = 20_000;

    /** @var \Closure(resource, string): (int|false) */
    private readonly \Closure $writePayload;

    /**
     * @param \Closure(resource, string): (int|false)|null $writePayload seam
     *     for the payload-write step (tests convict the short-write abort
     *     without faking a full disk); defaults to a plain fwrite()
     */
    public function __construct(
        ?\Closure $writePayload = null,
    ) {
        $this->writePayload = $writePayload ?? static function ($handle, string $payload): int|false {
            /** @var resource $handle */
            return fwrite($handle, $payload);
        };
    }

    /**
     * Run $work while holding this document's exclusive sidecar lock; fails
     * loud when the lock cannot be taken — an uncoordinated write is exactly
     * what the lock exists to prevent.
     *
     * [review console-shell-007] Acquisition is BOUNDED, the vendor
     * AtomicJsonFile::withWriteLock idiom: a bare flock(LOCK_EX) waits
     * forever, so a live co-operator stuck INSIDE its critical section (a
     * crashed holder is fine — the kernel releases) froze the whole console
     * with it. LOCK_EX|LOCK_NB polled to LOCK_TIMEOUT_SECONDS turns that
     * freeze into a loud 'config locked' RuntimeException within ~5 s. A
     * flock failure that is NOT contention ($wouldBlock false: an
     * EBADF/EINTR-class real error) is reported immediately with the OS
     * reason — a wedged peer and a broken fd are different diagnoses.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function locked(string $path, \Closure $work): mixed
    {
        $lockPath = self::lockPath($path);
        $handle = @fopen($lockPath, 'cb');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open lock file: {$lockPath}");
        }

        $acquired = false;
        $deadline = microtime(true) + self::LOCK_TIMEOUT_SECONDS;
        do {
            $wouldBlock = false;
            if (@flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                $acquired = true;
                break;
            }
            if (!$wouldBlock) {
                // Not contention: a real flock error (EBADF/EINTR class).
                // Report the OS reason immediately — do not mask a broken fd
                // behind a timeout message the reader cannot act on.
                $reason = (string) (error_get_last()['message'] ?? 'unknown flock error');
                fclose($handle);
                throw new \RuntimeException("Cannot lock file: {$lockPath}: {$reason}");
            }
            usleep(self::LOCK_POLL_MICROS);
        } while (microtime(true) < $deadline);

        if (!$acquired) {
            fclose($handle);
            throw new \RuntimeException(
                "config locked: another process holds {$lockPath} for over "
                . self::LOCK_TIMEOUT_SECONDS . ' s — the write was NOT performed',
            );
        }
        // The sidecar never carries payload, but it should not advertise more
        // reach than the document it guards.
        @chmod($lockPath, 0o600);

        try {
            return $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Best-effort crash-leftover sweep ahead of a read: when the lock cannot
     * even be opened (an unwritable directory can never host a live temp of
     * ours), skip quietly — the read itself reports any real failure.
     */
    public static function sweep(string $path): void
    {
        if (!is_dir(dirname($path))) {
            return;
        }

        $lockPath = self::lockPath($path);
        $handle = @fopen($lockPath, 'cb');
        if ($handle === false) {
            return;
        }
        // The same reach law locked() obeys: this fopen can be the one that
        // CREATES the sidecar, and a sidecar born at the fopen default mode
        // (0666 & ~umask) advertises more reach than the document it guards
        // [review console__shell #022]. Placed before the flock arm so the
        // mode is healed even when the lock cannot be taken — the file exists
        // either way.
        @chmod($lockPath, 0o600);
        if (flock($handle, LOCK_EX)) {
            self::sweepOwnDebris($path);
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }

    /**
     * Unlink stale temps from this document's own name family. The caller
     * holds the lock; foreign names are never touched [review console__shell #036].
     */
    public static function sweepOwnDebris(string $path): void
    {
        $dir = dirname($path);
        $base = basename($path);

        foreach ([glob($dir . '/' . $base . '.*.tmp'), glob($dir . '/' . $base . '.tmp')] as $matches) {
            foreach ($matches ?: [] as $stale) {
                @unlink($stale);
            }
        }
    }

    /**
     * Encode and publish a document. The caller holds the lock.
     *
     * @param array<string, mixed> $document
     */
    public function publishJson(string $path, array $document, string $label): void
    {
        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            // Abort before the temp exists: an unencodable payload previously
            // reached file_put_contents() as false and was written as a
            // 0-byte document the rename then promoted over the good file
            // [review console__shell #009].
            throw new \RuntimeException('Cannot encode ' . $label . ' file payload: ' . json_last_error_msg());
        }

        $this->publish($path, $json, $label);
    }

    /**
     * Publish a pre-encoded payload atomically. The caller holds the lock.
     */
    public function publish(string $path, string $payload, string $label): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        // Create the temp file under a 0o077 umask so its inode is born 0600;
        // the inode then travels into place through rename(). If the
        // exclusive open fails, that is a hard error: the old fall-through to
        // a non-exclusive file_put_contents() would have followed a planted
        // symlink or landed the temp with default permissions
        // [review console__shell #002].
        $previousUmask = umask(0o077);
        $handle = @fopen($tmp, 'x');
        umask($previousUmask);
        if (!is_resource($handle)) {
            throw new \RuntimeException("Cannot create {$label} temp file: {$tmp}");
        }

        $written = ($this->writePayload)($handle, $payload);
        if ($written !== strlen($payload)) {
            // false OR a positive short count (ENOSPC / EIO mid-stream): the
            // document on disk would be truncated — discard the temp and
            // keep the good file [review console__shell #010].
            fclose($handle);
            @unlink($tmp);
            throw new \RuntimeException("Cannot write {$label} file: {$path}");
        }

        if (!fflush($handle)) {
            fclose($handle);
            @unlink($tmp);
            throw new \RuntimeException("Cannot write {$label} file: {$path}");
        }
        if (function_exists('fsync')) {
            @fsync($handle);
        }
        fclose($handle);

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot write {$label} file: {$path}");
        }

        self::syncDirectory(dirname($path));
    }

    /** Best-effort directory fsync so the rename itself survives a crash. */
    private static function syncDirectory(string $dir): void
    {
        $handle = @fopen($dir, 'rb');
        if (!is_resource($handle)) {
            return;
        }
        if (function_exists('fsync')) {
            @fsync($handle);
        }
        fclose($handle);
    }

    private static function lockPath(string $path): string
    {
        return dirname($path) . '/.' . basename($path) . '.lock';
    }
}
