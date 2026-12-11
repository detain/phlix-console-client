<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use React\Http\Message\Response;

/**
 * Golden matrix of the envelope CLASSIFICATION outcomes of
 * {@see ApiClient::decode()} [S-api-18 red-first pin].
 *
 * This file exists BEFORE the delegation onto
 * {@see \Phlix\Shared\Http\Envelope::classify()} and pins the observable
 * verdict of every cell of the classification table at the current code:
 * which arm a body lands on (returned payload, or thrown typed error), the
 * exact nominated message, the status carried, and the exact body attached.
 * The delegation must keep every pin here byte-identical — the pins are the
 * differential the step's acceptance demands ("byte-identical envelope
 * classification differential, old decode vs new").
 *
 * Scope note: this golden walks the CLASSIFICATION only. The JSON-triage
 * arms (invalid JSON, scalar bodies, whitespace-empty, the $ackOnly logout
 * exemption) are transport-facing consumer policy that the shared kernel
 * deliberately does NOT cross (its docblock names them as consumer-local),
 * and they stay pinned by their own [console-api-012/013/017] tests inside
 * ApiClientTest. Display sanitization of the nominated message and body
 * leaves is likewise consumer policy and stays pinned there
 * ([console-api-044]). Reflection calls decode() directly so token, refresh,
 * and retry machinery cannot blur the table under test.
 */
final class ApiClientEnvelopeClassificationGoldenTest extends TestCase
{
    private const INVALID_RESPONSE = 'The server sent a malformed response. Please try again.';

    private const GENERIC_FAILED = 'Request failed';

    /**
     * UNWRAP: 2xx `{success:true, data:<array>}` returns exactly the `data`
     * member (both a list body and a map body), never the wrapper.
     */
    public function testUnwrapReturnsTheDataMemberExactly(): void
    {
        self::assertSame(
            ['x' => 1, 'y' => [2, 3]],
            $this->decode(200, '{"success":true,"data":{"x":1,"y":[2,3]},"count":1}'),
        );
        self::assertSame(
            ['items' => ['a', 'b']],
            $this->decode(206, '{"success":true,"data":{"items":["a","b"]}}'),
        );
    }

    /**
     * INVALID_DATA: 2xx `{success:true, data:<non-array>}` is a server
     * contract break — typed ApiError carrying the curated invalid-response
     * sentence, the request status, and the WHOLE decoded body.
     */
    public function testInvalidDataArmFailsClosedWithWholeBody(): void
    {
        foreach (
            [
                'string' => ['{"success":true,"data":"x"}', 'x'],
                'null' => ['{"success":true,"data":null}', null],
                'int' => ['{"success":true,"data":42}', 42],
            ] as $name => [$raw, $dataValue]
        ) {
            $error = $this->decodeError(200, $raw);
            self::assertInstanceOf(ApiError::class, $error, $name);
            self::assertSame(self::INVALID_RESPONSE, $error->getMessage(), $name);
            self::assertSame(200, $error->statusCode, $name);
            self::assertSame(
                ['success' => true, 'data' => $dataValue],
                $error->body,
                $name . ': body carries the whole envelope',
            );
        }
    }

    /**
     * ERROR (2xx, success:false): nominated from `message` then `error`
     * (first string member wins), fallback copy when neither qualifies,
     * typed ApiError carrying the status and the whole body.
     */
    public function testSuccessFalseErrorArmPrecedenceAndFallback(): void
    {
        $error = $this->decodeError(200, '{"success":false,"message":"m-first","error":"e-second"}');
        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('m-first', $error->getMessage(), 'message outranks error on 2xx');
        self::assertSame(200, $error->statusCode);
        self::assertSame(['success' => false, 'message' => 'm-first', 'error' => 'e-second'], $error->body);

        $error = $this->decodeError(200, '{"success":false,"error":"e-only"}');
        self::assertSame('e-only', $error->getMessage());

        // Non-string members do not qualify: isset() semantics — null and
        // int `message` values fall through to `error`, then to the copy.
        $error = $this->decodeError(200, '{"success":false,"message":null,"error":"e-real"}');
        self::assertSame('e-real', $error->getMessage(), 'null message does not qualify');

        $error = $this->decodeError(200, '{"success":false}');
        self::assertSame(self::GENERIC_FAILED, $error->getMessage(), 'no string member: curated fallback');
        self::assertSame(['success' => false], $error->body);
    }

    /**
     * BARE (2xx non-success shapes): `{success:true}` without a `data`
     * member, a non-boolean `success`, a body with no `success` key at all,
     * and top-level JSON lists — all pass the whole decoded body through
     * unchanged (lists keep their integer keys).
     */
    public function testBareArmsPassTheWholeBodyThrough(): void
    {
        self::assertSame(
            ['success' => true],
            $this->decode(200, '{"success":true}'),
            'success:true without data is bare',
        );
        self::assertSame(
            ['success' => 'yes'],
            $this->decode(200, '{"success":"yes"}'),
            'non-boolean success is bare',
        );
        self::assertSame(
            ['success' => 1, 'data' => ['x' => 1]],
            $this->decode(200, '{"success":1,"data":{"x":1}}'),
            'int success (true-ish) is still bare',
        );
        self::assertSame(
            ['a' => 1, 'b' => 2],
            $this->decode(200, '{"a":1,"b":2}'),
            'bare object without success',
        );
        self::assertSame(
            [0 => 'x', 1 => 'y'],
            $this->decode(200, '["x","y"]'),
            'top-level list keeps integer keys',
        );
    }

    /**
     * The empty payload exception stays on the table: a truly empty body
     * resolves to the sanctioned empty success [].
     */
    public function testEmptyBodyFoldsToEmptySuccess(): void
    {
        self::assertSame([], $this->decode(200, ''));
        self::assertSame([], $this->decode(200, "  \n"));
    }

    /**
     * ERROR (non-2xx): nominated from `error` ONLY — a `message` member is
     * NOT consulted in this band — with the status-specific fallback copy
     * when `error` is absent, and the whole body attached.
     */
    public function testNon2xxErrorArmIsErrorKeyOnly(): void
    {
        $error = $this->decodeError(404, '{"error":"not found","message":"ignored"}');
        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('not found', $error->getMessage(), 'error only: message is ignored on non-2xx');
        self::assertSame(404, $error->statusCode);
        self::assertSame(['error' => 'not found', 'message' => 'ignored'], $error->body);

        $error = $this->decodeError(500, '{"message":"ignored on 500 too"}');
        self::assertSame('Request failed (HTTP 500)', $error->getMessage());

        $error = $this->decodeError(500, '{}');
        self::assertSame('Request failed (HTTP 500)', $error->getMessage());

        $error = $this->decodeError(199, '{"error":"weird band"}');
        self::assertSame('weird band', $error->getMessage(), 'below-200 lands on the ERROR band too');
    }

    /**
     * The 401 specialization stays a consumer taxonomy decision on top of
     * the classification: AuthError, same nomination law.
     */
    public function testUnauthorizedRaisesAuthError(): void
    {
        $error = $this->decodeError(401, '{"error":"bad token"}');
        self::assertInstanceOf(AuthError::class, $error);
        self::assertSame('bad token', $error->getMessage());
        self::assertSame(['error' => 'bad token'], $error->body);

        $error = $this->decodeError(401, '{}');
        self::assertInstanceOf(AuthError::class, $error);
        self::assertSame('Request failed (HTTP 401)', $error->getMessage());
    }

    /**
     * The 429 specialization keeps the Retry-After hint surface (finding
     * console-api-008): the hint is merged into the typed error body under
     * the reserved key, on top of the same ERROR classification.
     */
    public function testRateLimitedCarriesTheRetryAfterHint(): void
    {
        $response = new Response(429, ['Retry-After' => '7'], '{"error":"slow down"}');

        $error = $this->capture(fn (): array => $this->invokeDecode($response));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('slow down', $error->getMessage());
        self::assertSame(429, $error->statusCode);
        self::assertSame(
            ['error' => 'slow down', 'retry_after_seconds' => 7.0],
            $error->body,
            'hint merged under the reserved key (float, as BrowserTransport measures it)',
        );
    }

    /**
     * Every success-shaped, data-bearing 2xx returns the payload even when
     * the payload is itself hostile-looking data: classification is not
     * sanitization, and UNWRAP bodies never route through the throw-time
     * leaf sanitizer.
     */
    public function testUnwrapPayloadIsNotRewritten(): void
    {
        self::assertSame(
            ['note' => "keep\x07 as-is"],
            $this->decode(200, '{"success":true,"data":{"note":"keep\\u0007 as-is"}}'),
        );
    }

    // ---- harness ---------------------------------------------------------

    /**
     * @return array<array-key,mixed> the resolved payload
     */
    private function decode(int $status, string $raw): array
    {
        $outcome = $this->capture(fn (): array => $this->invokeDecode(new Response($status, [], $raw)));
        self::assertIsArray($outcome, 'expected a resolution, not a throw');

        return $outcome;
    }

    private function decodeError(int $status, string $raw): ApiError
    {
        $error = $this->capture(fn (): array => $this->invokeDecode(new Response($status, [], $raw)));
        self::assertInstanceOf(ApiError::class, $error);

        return $error;
    }

    /**
     * @param callable():array<array-key,mixed> $run
     * @return array<array-key,mixed>|\Throwable
     */
    private function capture(callable $run): array|\Throwable
    {
        try {
            return $run();
        } catch (ApiError $error) {
            return $error;
        }
    }

    /**
     * @return array<array-key,mixed>
     */
    private function invokeDecode(ResponseInterface $response): array
    {
        $method = new \ReflectionMethod(ApiClient::class, 'decode');
        $method->setAccessible(true);

        /** @var array<array-key,mixed> $decoded */
        $decoded = $method->invoke(null, $response);

        return $decoded;
    }
}
