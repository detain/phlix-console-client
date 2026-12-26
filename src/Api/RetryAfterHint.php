<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api;

use Psr\Http\Message\ResponseInterface;

/**
 * The Retry-After law: the server's rate-limit hint, read off a response.
 *
 * ## Why the law lives here (finding console-api-016)
 *
 * {@see ApiClient} used to reach into {@see BrowserTransport::retryAfterSeconds()}
 * statically to pull the hint off the 429 it was about to type as an error, so
 * the API kernel named the one production HTTP transport sitting behind its
 * seam. The hint of a 429 arriving through any OTHER transport — a scripted
 * {@see \Phlix\Console\Tests\Api\FakeTransport}, a hub-side adapter — was then
 * read by a class the caller never wired, and retry-aware client behaviour
 * could only be exercised against the real browser. The hint is a pure function
 * of the RESPONSE the transport handed back, so its home is one law class the
 * client and the transport both consult, not a static member of a single
 * implementation. This is the shape console-api-017 wants for the family: when
 * the HTTP kernel moves to a shared library, the hint law travels with it
 * instead of being re-copied.
 *
 * ## What the parser accepts (finding console-api-008)
 *
 * RFC 9110 §10.2.3 allows two forms and only two: `delay-seconds` (a
 * non-negative integer) and an IMF-fixdate HTTP-date. Both are honoured here,
 * and nothing else is invented: an absent header, garbage, or a relative string
 * that is not a date all yield null so the caller keeps its default posture.
 * The year-token guard in front of the date parse stops PHP's lenient date
 * parser from minting hints out of junk like `-5`.
 *
 * ## What this class does NOT decide (finding console-api-002)
 *
 * Clamping. The raw hint is returned as the server sent it — up to the 9-digit
 * ceiling the delay-seconds form can carry — because the two consumers bound it
 * differently: {@see BrowserTransport} clamps a wait it is about to arm a timer
 * with (and surfaces the typed {@see RetryAfterError} when the clamped wait no
 * longer fits the caller's budget), while {@see ApiClient} hands the number to
 * a store or a screen that schedules its own backoff. A ceiling applied here
 * would be one transport's law wearing the other's clothes.
 */
final class RetryAfterHint
{
    /**
     * Parse the Retry-After header of a response into seconds [finding
     * console-api-008]. Accepts the two RFC 9110 §10.2.3 forms:
     * delay-seconds (non-negative integer) and an IMF-fixdate HTTP-date
     * ('Mon, 02 Jan 2023 12:00:00 GMT') measured against the present clock
     * (a past date clamps to 0.0 — the retry may proceed immediately).
     * Anything else — absent header, garbage, a relative string that is not
     * a date — yields null so the caller keeps its default posture; the
     * year token guard stops PHP's lenient date parser from inventing hints
     * out of junk like '-5'.
     */
    public static function secondsFrom(ResponseInterface $response): ?float
    {
        $header = trim($response->getHeaderLine('Retry-After'));
        if ($header === '') {
            return null;
        }
        if (preg_match('/^\d{1,9}$/', $header) === 1) {
            return (float) $header;
        }
        if (preg_match('/\b(?:19|20)\d{2}\b/', $header) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat(
            'D, d M Y H:i:s \G\M\T',
            $header,
            new \DateTimeZone('UTC'),
        );
        if ($date === false) {
            return null;
        }

        return max(0.0, (float) ($date->getTimestamp() - time()));
    }

    /** Static hint-law home — never instantiated. */
    private function __construct()
    {
    }
}
