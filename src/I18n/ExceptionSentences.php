<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\I18n;

use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\NetworkError;
use Phlix\Console\Ui\Truncate;
use SugarCraft\Core\Util\Sanitize;

/**
 * Turns a {@see \Throwable} into a single end-user-safe sentence.
 *
 * Doctrine — the line between wire prose and internals (review
 * console__copywriter M11, corrected code-first by review
 * console-screens-007):
 *
 *  - `ApiError` / `AuthError` carry TWO things: the server's stable machine
 *    `errorCode` and its English `message`. The estate error-code doctrine
 *    (@phlix/contracts src/errors.ts — servers speak codes, clients speak
 *    languages) makes the CODE the renderable half: when it has a row in
 *    {@see self::CODE_KEYS} below, that localized catalog line renders and the
 *    server's prose never reaches the screen. {@see SyncPlayErrors} applies
 *    the same doctrine to the websocket boundary.
 *  - Wire PROSE is last resort, never a pass-through: an error with no code
 *    (older servers, and the endpoints that still send none) or with one this
 *    table has no row for yet arrives flattened, cell-capped, RE-sanitized at
 *    this display boundary and sentence-terminated — a toast can neither paint
 *    a control sequence nor end mid-word.
 *  - `NetworkError` is the transport family (DNS, refused, TLS, timeout).
 *    Raw cURL/socket prose is host and protocol detail: it rides the
 *    exception's `previous` chain to the log and never into the UI. The
 *    user gets the curated {@see network()} sentence.
 *  - Any other `Throwable` is program state leaking text (`SQLSTATE[...]`,
 *    filesystem paths, type errors). It is logged; the user gets the
 *    generic sentence, or a screen-supplied curated fallback.
 *
 * Same doctrine forbids nesting two sentence prefixes — a composed toast
 * renders its context clause plus AT MOST one sanitized reason; a curated
 * network sentence or a local-throw context stands alone. Every diagnostic
 * dropped from the UI is preserved on the log surface via `error_log()`,
 * the established sink in this codebase.
 */
final class ExceptionSentences
{
    /** Longest reason clause allowed into a one-line toast (render cells). */
    private const REASON_MAX_CELLS = 160;

    /**
     * Characters {@see self::terminate()} accepts as already ending a sentence.
     *
     * The Latin `.` `!` `?`, the ellipsis, and the CJK stop families: the
     * ideographic full stop `。` (U+3002) — how all 364 terminated lines of the
     * shipped ja catalog close — plus the full-width twins of the three ASCII
     * marks (`．` U+FF0E, `！` U+FF01, `？` U+FF1F) and the half-width stop `｡`
     * (U+FF61). The class was `/[.!?…]$/u`, Latin-only, so a correctly
     * terminated CJK sentence was closed twice and the seam rendered on screen:
     * `満員です。.` [review console-screens-009].
     *
     * Widening it is recognition only. What gets APPENDED to a line that chose
     * no final mark stays the Latin `.`, because which stop glyph an
     * unterminated sentence earns is a copy decision for the catalogs, not
     * something this display boundary invents; the ja context clauses screens
     * hand in (which end on a bare verb, `…削除できませんでした`) are the
     * lines that rule still applies to.
     *
     * The set is measured, not guessed: `ExceptionSentencesTest` sweeps every
     * shipped catalog for the characters its lines end on, classifies each one
     * as sentence-final or as a label/bracket tail, and probes every
     * sentence-final mark back through this class — so a stop this set misses
     * cannot survive green, and a mark a catalog later grows is reported by
     * codepoint rather than quietly sitting outside the law.
     */
    private const FINAL_MARKS = '.!?…。．｡！？';

    /**
     * Server wire error codes (the @phlix/contracts registry, carried on the
     * REST/hub Error envelope's top-level `code` and read onto
     * {@see \Phlix\Console\Api\ApiError::$errorCode} by
     * ApiClient::serverErrorCode()) mapped to catalog keys — the
     * error-code-first half of the doctrine, the REST twin of
     * {@see SyncPlayErrors::CODE_KEYS}.
     *
     * The table deliberately carries a row only for a code this client already
     * has a localized line for: no new prose is minted here, so every entry
     * resolves in all seven shipped catalogs. A code with no row yet is NOT a
     * licence to render the server's English — it takes the caller's curated
     * fallback (or the house generic), exactly the
     * {@see SyncPlayErrors::localize()} fallback chain, so the display keeps
     * one localized voice in every locale [review console-screens-007].
     *
     * `stream.limit` is the registry's bare twin of `stream.limit_exceeded`
     * (same refusal, two wire spellings), so both resolve to one key, the way
     * SyncPlayErrors maps a SCREAMING carrier and its dotted twin to one line.
     *
     * No auth-session-expiry rows: `auth.required` / `auth.unauthenticated` /
     * `auth.invalid_token` all mean "sign in again", and that sentence already
     * has exactly two owners — `TranslatesAuthErrors` (every screen escalates
     * an `AuthError` through it BEFORE any sentence ladder is reached) and the
     * ApiClient refresh raise-site. A third arm here would render the same
     * line from a second place and break the single-source law
     * `AppSessionTranslationTest` pins, so those codes keep falling to the
     * caller's curated fallback (login passes `auth.signin_failed`).
     *
     * @var array<string, string>
     */
    private const CODE_KEYS = [
        'auth.invalid_credentials' => 'auth.signin_failed',
        'auth.missing_credentials' => 'auth.signin_failed',
        'auth.user_not_found' => 'auth.signin_failed',
        'auth.account_pending' => 'auth.register_pending',
        'auth.signups_disabled' => 'auth.register_disabled',
        'auth.account_disabled' => 'auth.register_disabled',
        'access.scheduled' => 'player.access_schedule_denied',
        'stream.limit_exceeded' => 'player.stream_limit_denied',
        'stream.limit' => 'player.stream_limit_denied',
        'syncplay.create_failed' => 'syncplay.create_failed',
        'syncplay.join_failed' => 'syncplay.join_failed',
        'syncplay.leave_failed' => 'syncplay.leave_failed',
        'syncplay.group_limit_reached' => 'syncplay.group_limit_reached',
        'syncplay.group_not_found' => 'syncplay.group_not_found',
        'syncplay.invalid_password' => 'syncplay.invalid_password',
        'syncplay.group_full' => 'syncplay.group_full',
        'syncplay.queue_limit_exceeded' => 'syncplay.queue_limit_exceeded',
    ];

    /** House sentence for the unreachable-server family (App.php proves the style). */
    public static function network(): string
    {
        return Lang::t('errors.network');
    }

    /**
     * Standalone sentence for $e (login-headline shape).
     *
     * @param string      $logContext labels the error_log line for diagnosis
     * @param string|null $generic    curated fallback replacing the generic
     *                                unexpected-error sentence for this screen
     */
    public static function sentence(\Throwable $e, string $logContext = 'ui', ?string $generic = null): string
    {
        if ($e instanceof NetworkError) {
            self::log($logContext, $e);

            return self::network();
        }
        $reason = self::reason($e, $logContext);
        if ($reason !== null) {
            return $reason;
        }

        self::log($logContext, $e);

        return $generic ?? Lang::t('errors.unexpected');
    }

    /**
     * $context clause with at most one sanitized reason appended — never a
     * second sentence prefix. Sites whose catch can see API or transport
     * failures (server add, watch-group load/create/join, playback start).
     */
    public static function composed(string $context, \Throwable $e, ?string $logContext = null): string
    {
        $label = $logContext ?? $context;
        if ($e instanceof NetworkError) {
            self::log($label, $e);

            return self::network();
        }
        $reason = self::reason($e, $label);
        if ($reason !== null) {
            return $context . ': ' . $reason;
        }

        self::log($label, $e);

        return self::terminate($context);
    }

    /**
     * Context sentence alone; everything $e carries goes to the log.
     * For catches over purely local operations (config persistence) and for
     * fallback notices whose context already states the whole outcome
     * ("…using local config.", "Settings saved locally, …").
     */
    public static function contextOnly(string $context, \Throwable $e, ?string $logContext = null): string
    {
        self::log($logContext ?? $context, $e);

        return self::terminate($context);
    }

    /**
     * The displayable reason $e carries, or null when it carries nothing this
     * ladder may put on screen (not an API error at all, or an API error whose
     * code has no table row yet — the caller's curated fallback owns that).
     *
     * Three arms, in doctrine order:
     *  1. a known wire code renders its localized catalog line and the
     *     server's English prose goes to the log;
     *  2. a code this table has no row for renders nothing and leaves the log
     *     to the caller — never the untranslated server sentence;
     *  3. a codeless wire reason (older servers, and the endpoints still
     *     sending none) is flattened, re-sanitized at this display boundary,
     *     cell-capped and sentence-terminated [reviews console-screens-007,
     *     console-screens-008].
     */
    private static function reason(\Throwable $e, string $logContext): ?string
    {
        if ($e instanceof NetworkError || !$e instanceof ApiError) {
            return null;
        }

        $code = $e->errorCode;
        if ($code !== null) {
            $key = self::CODE_KEYS[$code] ?? null;
            if ($key === null) {
                // No row yet: nothing displayable and nothing dropped — the
                // caller logs the code+prose pair under its own context and
                // renders its curated fallback.
                return null;
            }
            self::log($logContext, $e);

            return Lang::t($key);
        }

        $prose = self::clamp(Sanitize::untrustedForDisplay($e->getMessage()));

        return $prose === '' ? null : self::terminate($prose);
    }

    /** Flatten multi-line transport noise and cap to one toast line of cells. */
    private static function clamp(string $text): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $text));

        return Truncate::withEllipsis($flat, self::REASON_MAX_CELLS);
    }

    private static function terminate(string $sentence): string
    {
        // Build the recognition class from FINAL_MARKS so the sweep test and
        // this gate can never drift apart on which marks count [review
        // console-screens-009]: a string ending in any of them is already a
        // sentence and stays byte-for-byte as it is.
        $class = '/[' . preg_quote(self::FINAL_MARKS, '/') . ']$/u';

        return preg_match($class, $sentence) === 1 ? $sentence : $sentence . '.';
    }

    /**
     * Diagnostic prose goes here — the log surface, never the render surface.
     * The log surface itself is off-canvas by venue: bin/phlix redirects
     * error_log to a file under the config dir at boot and App::boot repeats
     * the belt, so under the alternate-screen TUI this sink can only be the
     * file, never stderr-painted rows [review console__screens-007].
     */
    private static function log(string $context, \Throwable $e): void
    {
        $line = $e::class . ': ' . $e->getMessage();
        if ($e instanceof ApiError && $e->errorCode !== null) {
            // The code is what selected (or failed to select) the rendered
            // line, so it belongs on the diagnostic beside the prose.
            $line .= ' [' . $e->errorCode . ']';
        }
        $previous = $e->getPrevious();
        if ($previous !== null) {
            // The source fixes park raw transport/provenance detail in the
            // chain, so the log line must unwrap it for diagnosis.
            $line .= ' <- ' . $previous::class . ': ' . $previous->getMessage();
        }

        // Contexts whose sentence already ends in 'failed' must not double
        // the word on the log line [review w12 L1 round-2 info 4].
        $prefix = str_ends_with($context, 'failed') ? $context : $context . ' failed';

        error_log($prefix . ': ' . $line);
    }
}
