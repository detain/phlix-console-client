<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\ShowToastMsg;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Util\Semaphore;

/**
 * The revocation-queue seam, extracted out of the App god class [S-shell-026,
 * funded by the owner n22 bulk go — the seat names this the most cohesive
 * first cut].
 *
 * Owns the whole lifecycle of a queued server-side revoke: minting the
 * fingerprint-only queue row [review phlix-console-shell-038], its vault
 * custody [review console-shell-011], the dedup and age laws on the roster
 * [review console-shell-010], settling rows off the on-disk queue, and the
 * boot drain that dials every owed revoke through the bounded parallel gather
 * [S-shell-033]. App keeps only the call sites: boot hands the drain its
 * ApiClient and Config, and the live logout and remove-server flows queue and
 * settle through the same public members.
 *
 * The bodies are the verbatim move — per-row accounting, disclosures and
 * error-log lines are unchanged (test-neutral: the unit suite pins the same
 * behavior through this class now, and no golden moved).
 */
final class RevocationDrain
{
    /**
     * Rows the boot revocation drain keeps in flight at once [S-shell-033]:
     * revokes are independent best-effort dials, so a slow or unreachable
     * server must not stall the rest of the queue behind it. The cap is
     * disclosed here and in the drain's docblock; the accounting per row is
     * identical to the old sequential chain.
     */
    public const REVOCATION_CONCURRENCY = 4;

    /**
     * One queue row for [review phlix-console-shell-038]: the normalised URL
     * to dial plus the VAULT FINGERPRINT naming the bearer to revoke [review
     * console-shell-011], stamped with the queue time the boot drain ages it
     * from [review console-shell-010]. The raw secret never enters the row —
     * it rides {@see TokenStore::parkRevocation()} into the 0600 vault, so a
     * config.json (or its backup) discloses WHICH token is owed a revoke
     * without handing out the token itself. Tokens are never queued in a
     * shape the row law rejects (same pattern load() enforces).
     *
     * @return array{server_url:string,token_ref:string,added_at:int}
     */
    public static function revocationRow(string $url, string $accessToken): array
    {
        return [
            'server_url' => Config::normalizeUrl($url),
            'token_ref' => TokenStore::fingerprint($accessToken),
            'added_at' => time(),
        ];
    }

    /**
     * The vault the revocation queue parks its secrets in [review
     * console-shell-011]. Resolved lazily through {@see TokenStore::default()}
     * so every caller honours the same fail-closed custody gate the sign-in
     * path runs through; a test redirects XDG_CONFIG_HOME and the vault
     * follows.
     */
    private static function revocationVault(): TokenStore
    {
        return TokenStore::default();
    }

    /**
     * Park the bearer a queue row names [review console-shell-011] before the
     * row itself is written: a row whose secret never reached the vault is
     * still queued (the owed revoke stays on the record), and the boot drain
     * discloses it as lost rather than dialling nothing in silence. A vault
     * that cannot be written is therefore logged, never fatal — the local
     * drop must not hinge on it [038].
     */
    private static function parkQueuedRevocationSecret(string $accessToken): void
    {
        try {
            self::revocationVault()->parkRevocation($accessToken);
        } catch (\Throwable $e) {
            error_log('phlix-console: could not park the revocation secret: ' . $e->getMessage());
        }
    }

    /**
     * Append $row to $roster, deduplicated on (server_url, token_ref).
     * A dedup hit returns the roster untouched — the row keeps the added_at
     * it was FIRST queued with, so a re-queued revoke ages from its original
     * sight, not from the retry [review console-shell-010].
     *
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $roster
     *
     * @return list<array{server_url:string,token_ref:string,added_at:int}>
     */
    public static function revocationQueueRow(array $roster, string $url, string $tokenRef): array
    {
        foreach ($roster as $row) {
            if ($row['server_url'] === $url && $row['token_ref'] === $tokenRef) {
                return $roster;
            }
        }

        $roster[] = ['server_url' => $url, 'token_ref' => $tokenRef, 'added_at' => time()];

        return $roster;
    }

    /**
     * Queue one revocation for a boot-drain retry, re-reading the config so
     * the row is appended to the CURRENT roster (a whole-document save of a
     * stale in-memory copy would clobber keys a live UI action just wrote).
     * Best-effort: the in-memory queue already carries the row; a failed
     * write only loses the retry, never the local drop [038]. The bearer is
     * parked in the vault FIRST [review console-shell-011] so a row that
     * lands on disk always has a secret behind it.
     *
     * @param array{server_url:string,token_ref:string,added_at:int} $row
     */
    public static function persistQueuedRevocation(array $row, string $accessToken): void
    {
        self::parkQueuedRevocationSecret($accessToken);

        try {
            $fresh = Config::load();
            $fresh->withPendingRevocations(
                self::revocationQueueRow($fresh->pendingRevocations, $row['server_url'], $row['token_ref']),
            )->save();
        } catch (\Throwable $e) {
            error_log('phlix-console: could not queue revocation retry: ' . $e->getMessage());
        }
    }

    /**
     * Drop confirmed rows from the on-disk queue — and, from the boot drain,
     * the rows past the disclosed retry window [review console-shell-010] and
     * the rows whose bearer the vault can no longer name [review
     * console-shell-011], which leave without a dial — and persist the
     * remainder [038]. Every row that leaves the queue also has its parked
     * secret retired, so the vault never hoards a bearer nothing will dial
     * again. Returns the still-pending count, or -1 when the queue could not
     * be written (a broken disk must not block the boot command — the rows
     * stay queued and the retry is honest).
     *
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $confirmed
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $expired
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $lost
     */
    public static function settleQueuedRevocations(array $confirmed, array $expired = [], array $lost = []): int
    {
        try {
            $fresh = Config::load();
            $dropped = array_merge($confirmed, $expired, $lost);
            $remaining = $dropped === [] ? $fresh->pendingRevocations : array_values(array_filter(
                $fresh->pendingRevocations,
                static function (array $row) use ($dropped): bool {
                    foreach ($dropped as $done) {
                        if (
                            $done['server_url'] === $row['server_url']
                            && $done['token_ref'] === $row['token_ref']
                        ) {
                            return false;
                        }
                    }

                    return true;
                },
            ));
            if ($dropped !== [] && count($remaining) !== count($fresh->pendingRevocations)) {
                $fresh->withPendingRevocations($remaining)->save();
                self::retireParkedSecrets($dropped, $remaining);
            }

            return count($remaining);
        } catch (\Throwable $e) {
            error_log('phlix-console: could not settle the revocation queue: ' . $e->getMessage());

            return -1;
        }
    }

    /**
     * Retire the vault secrets behind rows that just left the queue [review
     * console-shell-011] — but only the refs no still-pending row names, so
     * two rows sharing one bearer (the same token queued against two URLs)
     * cannot have their secret dropped while one revoke is still owed.
     * Best-effort: a vault write failure loses a parked secret's cleanup, not
     * the settled queue.
     *
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $dropped
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $remaining
     */
    private static function retireParkedSecrets(array $dropped, array $remaining): void
    {
        $pending = array_column($remaining, 'token_ref');
        $refs = array_values(array_unique(array_filter(
            array_column($dropped, 'token_ref'),
            static fn (string $ref): bool => !in_array($ref, $pending, true),
        )));
        if ($refs === []) {
            return;
        }

        try {
            self::revocationVault()->dropRevocations($refs);
        } catch (\Throwable $e) {
            error_log('phlix-console: could not retire parked revocation secrets: ' . $e->getMessage());
        }
    }

    /**
     * Close out one revoke from a live flow [038]: a confirmed revoke (or a
     * bearer the server already considers dead) settles the queue row; any
     * other failure leaves it queued for the boot drain. The disclosure
     * message stays exactly the pre-#038 one — the count surfacing is the
     * boot drain's job, not this toast's.
     *
     * @param array{server_url:string,token_ref:string,added_at:int}|null $row
     */
    public static function finishQueuedRevocation(?array $row, \Throwable $error): void
    {
        if ($row === null) {
            return;
        }

        if ($error instanceof ApiError && ($error->statusCode === 401 || $error->statusCode === 403)) {
            self::settleQueuedRevocations([$row]);
        }
    }

    /**
     * Boot drain for the [review phlix-console-shell-038] queue: dials each
     * queued server revoke through a bounded parallel gather — at most
     * {@see REVOCATION_CONCURRENCY} rows in flight, the rest queued behind
     * them — settles the confirmed rows on disk, and surfaces the still-pending
     * count as a warning toast so a bearer that outlived its local record is
     * never silently forgotten. Rows whose bearer the server already rejects
     * (401/403) count as confirmed; every other failure stays queued for the
     * next boot. [review console-shell-010] Rows older than the disclosed
     * {@see Config::REVOCATION_MAX_AGE_DAYS}-day window are never dialled:
     * they drop from the queue with their own localized warning, so a server
     * that is permanently gone cannot strand its bearer's row forever.
     * [review console-shell-011] The queue row names its bearer by vault
     * fingerprint, so every dial first resolves the live secret: from the
     * vault, or — for a raw fossil row load() honoured once — from the config
     * instance itself (and that secret is parked in the vault before the dial,
     * so a retryable fossil row survives its rewrite into the reference
     * shape). A row whose secret neither the vault nor the honoured fossil can
     * name is dropped from the queue with its own localized warning: the
     * revoke is un-diallable by definition, and re-dialling nothing every
     * boot would only strand the row forever.
     * Per-row accounting is unchanged from the old ->then chain: every error
     * is captured INSIDE the gather task (Semaphore::map mirrors
     * Promise\all() error semantics, so a rejection escaping $fn would abort
     * the batch and lose the other rows' results). All three disclosures
     * render from the catalog, and the age-out and lost-secret lines stack
     * onto the pending-count warning through {@see ShowToastMsg::appended()} so
     * two same-frame toasts never clobber each other [review console__shell
     * #047].
     */
    public static function pendingRevocationsCmd(ApiClient $api, Config $config): \Closure
    {
        return Cmd::promise(static function () use ($api, $config): PromiseInterface {
            /** @var list<array{server_url:string,token_ref:string,added_at:int}> $confirmed */
            $confirmed = [];
            // [review console-shell-010] The age split runs BEFORE any dial:
            // a row past the window is dropped with a warning, never retried.
            $maxAgeSeconds = Config::REVOCATION_MAX_AGE_DAYS * 86400;
            $now = time();
            /** @var list<array{server_url:string,token_ref:string,added_at:int}> $expired */
            $expired = [];
            // [review console-shell-011] Rows whose bearer the vault cannot
            // name: dropped with their own warning, never dialled, never
            // retried — the secret is gone, so there is nothing to revoke.
            /** @var list<array{server_url:string,token_ref:string,added_at:int}> $lost */
            $lost = [];
            $vault = self::revocationVault();
            $dialable = [];
            /** @var array<string, string> server_url|token_ref => resolved bearer */
            $secrets = [];
            foreach ($config->pendingRevocations as $row) {
                if ($now - $row['added_at'] > $maxAgeSeconds) {
                    $expired[] = $row;
                    continue;
                }

                $secret = $config->legacyRevocationSecret($row['token_ref'])
                    ?? $vault->revocationSecret($row['token_ref']);
                if ($secret === null) {
                    $lost[] = $row;
                    continue;
                }

                // A fossil secret lives only in this instance's memory; park
                // it now so a row that fails retryably below is still diallable
                // on the next boot [review console-shell-011].
                if ($config->legacyRevocationSecret($row['token_ref']) !== null) {
                    try {
                        $vault->parkRevocation($secret);
                    } catch (\Throwable $e) {
                        error_log('phlix-console: could not park the revocation secret: ' . $e->getMessage());
                    }
                }

                $secrets[$row['server_url'] . '|' . $row['token_ref']] = $secret;
                $dialable[] = $row;
            }
            $gather = Semaphore::new(self::REVOCATION_CONCURRENCY);

            return $gather->map(
                $dialable,
                static function (array $row) use ($api, &$confirmed, $secrets): PromiseInterface {
                    // Resolved before the gather: every dialable row has its
                    // secret in the map the split built. The empty-string arm
                    // is the belt — an un-resolved bearer could never be
                    // dialled, so the row stays queued rather than screaming
                    // an empty Authorization at the server.
                    $secret = $secrets[$row['server_url'] . '|' . $row['token_ref']] ?? '';
                    if ($secret === '') {
                        return \React\Promise\resolve(null);
                    }

                    try {
                        $bundle = new TokenBundle($secret, '');
                    } catch (\InvalidArgumentException) {
                        // Unreachable via Config::load's shape filter; belt.
                        return \React\Promise\resolve(null);
                    }

                    return $api->logoutAt($row['server_url'], $bundle)->then(
                        static function (array $_) use ($row, &$confirmed): null {
                            $confirmed[] = $row;

                            return null;
                        },
                        static function (\Throwable $e) use ($row, &$confirmed): null {
                            if ($e instanceof ApiError && ($e->statusCode === 401 || $e->statusCode === 403)) {
                                $confirmed[] = $row;
                            }

                            return null;
                        },
                    );
                },
            )->then(static function () use ($config, &$confirmed, $expired, $lost): ?Msg {
                $remaining = self::settleQueuedRevocations($confirmed, $expired, $lost);
                if ($remaining === -1) {
                    // Queue write is broken: fall back to the in-memory view
                    // minus what this run settled (confirmed rows were tried,
                    // expired rows are gone by law, lost rows cannot be
                    // dialled — none of them retries).
                    $remaining = max(
                        count($config->pendingRevocations) - count($confirmed) - count($expired) - count($lost),
                        0,
                    );
                }

                $toast = null;
                if ($remaining === 1) {
                    $toast = ShowToastMsg::warning(
                        Lang::t('boot.revocation_pending_one'),
                    );
                } elseif ($remaining > 1) {
                    $toast = ShowToastMsg::warning(
                        Lang::t('boot.revocation_pending_many', ['count' => $remaining]),
                    );
                }

                if ($expired !== []) {
                    $ageLine = count($expired) === 1
                        ? Lang::t('boot.revocation_expired_one', ['days' => Config::REVOCATION_MAX_AGE_DAYS])
                        : Lang::t(
                            'boot.revocation_expired_many',
                            ['count' => count($expired), 'days' => Config::REVOCATION_MAX_AGE_DAYS],
                        );
                    $toast = ShowToastMsg::appended($toast, $ageLine);
                }

                if ($lost !== []) {
                    // [review console-shell-011] The vault entry is gone: the
                    // revoke cannot be dialled at all, and the row leaves the
                    // queue with a disclosure rather than stranding a bearer
                    // the client can no longer name.
                    $lostLine = count($lost) === 1
                        ? Lang::t('boot.revocation_lost_one')
                        : Lang::t('boot.revocation_lost_many', ['count' => count($lost)]);
                    $toast = ShowToastMsg::appended($toast, $lostLine);
                }

                return $toast;
            });
        });
    }
}
