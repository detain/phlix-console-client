<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\I18n;

use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\NetworkError;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\I18n\Locale;
use Phlix\Console\Ui\Chrome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;

/**
 * Regression tests for review console__copywriter [M6]: raw exception/server
 * text must never be appended whole into end-user toasts (internals leak),
 * and composition sites must never nest two sentence prefixes
 * ("Could not add server: Could not reach the server: cURL error 7…").
 *
 * Doctrine under test (see the class docblock of {@see ExceptionSentences}):
 * the server's stable machine CODE selects the rendered line — the REST twin
 * of {@see \Phlix\Console\I18n\SyncPlayErrors} [review console-screens-007];
 * only a codeless wire reason (server prose with no code beside it) is
 * displayable as text, and then flattened, sanitized, cell-capped and
 * sentence-terminated [review console-screens-008]. PHP/socket/cURL internals
 * — SQLSTATE text, filesystem paths, transport prose — reach the log surface
 * only.
 *
 * Mutation teeth: reverting the `friendlyError()` delegation, the ApiClient
 * NetworkError source fix, the CODE_KEYS table, the terminate() on the wire
 * tail, or the ladder arms reddens the named tests below (the AppTest
 * headline pin covers the login integration path).
 */
final class ExceptionSentencesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Locale-pinned arms below must not inherit whichever locale the
        // previous test in the process left active.
        T::reset();
    }

    protected function tearDown(): void
    {
        T::reset();
        parent::tearDown();
    }

    /**
     * A transport/database-shaped payload carrying every internal-info class
     * named in the review: SQLSTATE, credentials-bearing host, home path,
     * raw cURL prose, and a local process failure. None of these tokens may
     * ever appear in a user-facing sentence.
     */
    private const HOSTILE = "SQLSTATE[HY000] [1045] Access denied for user 'phlix'@'10.0.0.7' "
        . '/home/deploy/.phlix/config.json cURL error 7: Failed to connect to 192.168.1.50 port 8097 '
        . 'mpv IPC /usr/bin/mpv exited status 1';

    /** @return list<string> substrings of HOSTILE to assert absence of, one per leak class */
    private static function hostileTokens(): array
    {
        return ['SQLSTATE', "'phlix'@", '10.0.0.7', '/home/deploy', 'cURL error', '192.168.1.50', 'mpv IPC'];
    }

    /**
     * Fail-loud tripwire: the payload really carries every token we assert
     * absent below — if HOSTILE is ever edited thinner, the tests would
     * pass vacuously.
     */
    public function testTheHostilePayloadCarriesEveryAssertedToken(): void
    {
        foreach (self::hostileTokens() as $token) {
            self::assertStringContainsString($token, self::HOSTILE, "HOSTILE payload lost token {$token}");
        }
    }

    // ---- ladder: unknown throwables never leak --------------------------

    public function testUnknownThrowableGetsGenericSentenceNotInternals(): void
    {
        $text = ExceptionSentences::sentence(new \RuntimeException(self::HOSTILE), 'login');

        self::assertSame('Something went wrong. Check the log for details.', $text);
        self::assertInternalsAbsent($text);
    }

    public function testScreenSuppliedGenericReplacesTheDefaultSentence(): void
    {
        self::assertSame(
            'Action failed.',
            ExceptionSentences::sentence(new \TypeError(self::HOSTILE), 'parental controls action', 'Action failed.'),
        );
    }

    // ---- ladder: network family -------------------------------------------

    public function testNetworkErrorRendersTheHouseSentenceWithoutTransportProse(): void
    {
        // Post source-fix shape: raw prose rides `previous`, never the message.
        $error = new NetworkError(ExceptionSentences::network(), 0, null, new \RuntimeException(self::HOSTILE));

        $text = ExceptionSentences::sentence($error, 'login');

        self::assertSame('Could not reach the server. Check the URL and your connection.', $text);
        self::assertInternalsAbsent($text);
    }

    public function testLegacyPrefixedNetworkErrorStillRendersCuratedSentence(): void
    {
        // Belt-and-braces: even if some path re-introduces the appended
        // construction, the ladder classifies by TYPE and the raw tail is
        // still dropped. This is the friendlyError-reversion mutation tooth.
        $error = new NetworkError(
            'Could not reach the server: ' . self::HOSTILE,
            0,
            null,
            new \RuntimeException(self::HOSTILE),
        );

        $text = ExceptionSentences::sentence($error, 'login');

        self::assertSame('Could not reach the server. Check the URL and your connection.', $text);
        self::assertInternalsAbsent($text);
    }

    // ---- ladder: codeless wire prose is displayable, but shaped ----------

    public function testCodelessWireProseRendersAsATerminatedSentence(): void
    {
        // [review console-screens-008] the wire arm used to return the server
        // string verbatim, so a message minted without a final mark painted a
        // toast ending mid-word while every localized arm guaranteed one. The
        // tail now shares terminate() with them; an already-terminated server
        // sentence is untouched byte-for-byte.
        self::assertSame(
            'Invalid username or password.',
            ExceptionSentences::sentence(new AuthError('Invalid username or password', 401), 'login'),
        );
        self::assertSame(
            'Group is full.',
            ExceptionSentences::sentence(new ApiError('Group is full.', 409), 'syncplay'),
        );
    }

    public function testAnEmptyCodelessReasonRendersTheFallbackNotALonePeriod(): void
    {
        // Whitespace-only server prose clamps to '' — the ladder must treat it
        // as "no reason" rather than terminate it into a one-dot toast.
        self::assertSame(
            'Could not start playback.',
            ExceptionSentences::composed('Could not start playback', new ApiError("  \n ", 500)),
        );
    }

    public function testTheCodelessWireTailIsSanitizedAtTheDisplayBoundary(): void
    {
        // ApiClient::decode() sanitizes the message at the transport boundary,
        // but ExceptionSentences is the DISPLAY boundary and does not assume
        // every ApiError was minted there: a control sequence must not reach a
        // toast from a hand-thrown or future-constructed error either.
        $text = ExceptionSentences::sentence(new ApiError("Payload\x1b[2J accepted\x00", 500), 'detail');

        self::assertStringNotContainsString("\x1b", $text);
        self::assertStringNotContainsString('[2J', $text);
        self::assertStringNotContainsString("\x00", $text);
        self::assertSame('Payload accepted.', $text);
    }

    public function testWireProseIsFlattenedAndCellCapped(): void
    {
        $multiline = "line one\n" . str_repeat('x', 300) . "\nline three";

        $text = ExceptionSentences::sentence(new ApiError($multiline, 500), 'detail');

        self::assertStringNotContainsString("\n", $text);
        self::assertLessThanOrEqual(160, mb_strwidth($text, 'UTF-8'));
        self::assertStringEndsWith('…', $text);
    }

    // ---- terminate(): the final-punctuation class covers the CJK stops ----

    /**
     * Sentences that ALREADY closed themselves, one per final-mark family
     * [review console-screens-009]. terminate()'s class used to be `[.!?…]`,
     * Latin-only, so a Japanese or Chinese line — correctly ended by its own
     * catalog — was closed a second time and the seam rendered on screen
     * (`そのウォッチグループは満員です。.`). Both families the finding names
     * are pinned: the ideographic full stop `。` (U+3002, how all 364
     * terminated lines of the shipped ja catalog end) and the full-width/half-
     * width stop forms `．`/`｡` (U+FF0E/U+FF61, the zh shapes), plus the
     * full-width exclamation and question marks the ja catalog also carries.
     *
     * @return array<string, array{0: string}>
     */
    public static function terminatedSentences(): array
    {
        return [
            'Latin full stop' => ['Group is full.'],
            'Latin exclamation' => ['Watch group created!'],
            'Latin question' => ['Record the whole series?'],
            'ellipsis' => ['Loading recommendations…'],
            'CJK ideographic full stop (ja family)' => ['そのウォッチグループは満員です。'],
            'CJK full-width full stop (zh family)' => ['无法连接到服务器．'],
            'CJK half-width full stop' => ['接続できませんでした｡'],
            'CJK full-width exclamation' => ['エラーです！'],
            'CJK full-width question' => ['シリーズ全体を録画しますか？'],
        ];
    }

    #[DataProvider('terminatedSentences')]
    public function testASentenceAlreadyClosedByItsOwnFinalMarkIsUntouched(string $sentence): void
    {
        self::assertSame(
            $sentence,
            ExceptionSentences::sentence(new ApiError($sentence, 500), 'detail'),
            sprintf(
                'a line ending in %s (U+%04X) must pass through byte-for-byte',
                mb_substr($sentence, -1, null, 'UTF-8'),
                mb_ord(mb_substr($sentence, -1, null, 'UTF-8'), 'UTF-8'),
            ),
        );
    }

    public function testAnUnterminatedSentenceStillEarnsTheLatinPeriodNotACjkStop(): void
    {
        // Widening RECOGNITION did not widen what is APPENDED. A line that
        // chose no final mark still closes with `.`, in every locale — the ja
        // context clauses screens hand in end on a bare verb
        // (`…削除できませんでした`) and take the Latin dot. Which stop glyph a
        // sentence earns is catalog copy, not something the display boundary
        // invents; the CJK marks above are accepted, never produced.
        self::assertSame(
            'Could not start playback: プレイリストを削除できませんでした.',
            ExceptionSentences::composed(
                'Could not start playback',
                new ApiError('プレイリストを削除できませんでした', 500),
            ),
        );
        self::assertSame(
            'プレイリストを削除できませんでした.',
            ExceptionSentences::contextOnly('プレイリストを削除できませんでした', new \RuntimeException(self::HOSTILE)),
        );
    }

    /**
     * The acceptance's catalog sweep: every character any shipped catalog
     * line ends on is measured against the class terminate() actually uses
     * (read off `FINAL_MARKS`, so the sweep and the gate cannot drift). A
     * mark that closes a sentence but sits outside the class is a failure
     * naming its codepoint; the label, colon-prefix, bracket, quote and
     * pictograph tails that are deliberately NOT sentence stops are allowed
     * for by name, so the sweep reports drift instead of re-litigating
     * typography.
     */
    public function testNoCatalogLineEndsOnASentenceMarkTheClassMisses(): void
    {
        $marks = self::finalMarks();
        $missed = [];
        $seen = [];

        foreach (self::catalogLines() as $key => $line) {
            $mark = mb_substr($line, -1, null, 'UTF-8');
            if (preg_match('/[\p{L}\p{N}]/u', $mark) === 1) {
                continue; // the line chose no final mark at all; terminate() closes it
            }
            $seen[$mark] = ($seen[$mark] ?? 0) + 1;
            if (in_array($mark, $marks, true) || self::isNonSentenceTail($mark)) {
                continue;
            }
            $missed[] = sprintf('%s ends %s (U+%04X)', $mark, $key, mb_ord($mark, 'UTF-8'));
        }

        $census = [];
        foreach ($seen as $mark => $count) {
            $census[] = sprintf('%s U+%04X x%d', $mark, mb_ord($mark, 'UTF-8'), $count);
        }

        self::assertSame(
            [],
            $missed,
            'a catalog line ends on a sentence mark outside FINAL_MARKS: ' . implode(', ', $missed)
                . ' — final marks found in the catalogs: ' . implode(', ', $census),
        );
        // Tripwire-theater cure: the sweep must actually see both families the
        // dataset above pins, or it passes vacuously.
        self::assertArrayHasKey('。', $seen, 'the ja catalog no longer ends any line in 。 — re-anchor the CJK pin');
        self::assertArrayHasKey('.', $seen, 'no catalog line ends in a Latin full stop — the pin is vacuous');
    }

    /**
     * The characters terminate() recognizes, read from the source constant it
     * builds its class from — derive, never restate.
     *
     * @return list<string>
     */
    private static function finalMarks(): array
    {
        $constant = (new \ReflectionClass(ExceptionSentences::class))->getReflectionConstant('FINAL_MARKS');
        self::assertNotFalse($constant, 'ExceptionSentences must keep a FINAL_MARKS constant for the sweep to measure');

        /** @var string $value */
        $value = $constant->getValue();

        return array_values(array_unique(preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }

    /**
     * Tails that are not sentence stops: the colon prefix templates (whose
     * dynamic tail the composed toast supplies — the same law
     * ToastSentencePunctuationTest ratifies), bracket/quote/placeholder
     * closures, commas, and the glyph tails a hint row or a dash placeholder
     * ends on.
     */
    private static function isNonSentenceTail(string $mark): bool
    {
        return in_array(
            $mark,
            [':', '：', ';', ')', '）', '(', '}', ']', '[', '"', '“', '”', '«', '»', ',', '，', '、', '-', '–', '—', '%', '*', '/', '✓', '⏰'],
            true,
        );
    }

    /**
     * Every shipped catalog line, trimmed, keyed `locale.key`.
     *
     * @return array<string, string>
     */
    private static function catalogLines(): array
    {
        $lines = [];
        foreach (Locale::SUPPORTED as $locale) {
            /** @var array<string, mixed> $catalog */
            $catalog = require dirname(__DIR__, 2) . '/resources/lang/' . $locale . '.php';
            foreach ($catalog as $key => $value) {
                if (!is_string($value)) {
                    continue;
                }
                $trimmed = trim($value);
                if ($trimmed !== '') {
                    $lines[$locale . '.' . $key] = $trimmed;
                }
            }
        }

        return $lines;
    }

    // ---- code-first: a carried wire code outranks server prose -----------

    public function testCodeCarryingApiErrorRendersTheTableEntryNotServerProse(): void
    {
        // [review console-screens-007] estate error-code doctrine (@phlix/
        // contracts src/errors.ts): servers speak codes, clients speak
        // languages. The SyncPlay websocket mapper has honoured it since
        // S-playback-41; the REST ApiError path rendered the envelope's English
        // `error` member verbatim, so a de user read one untranslated server
        // sentence in the middle of their own language.
        $error = new AuthError('Invalid username or password', 401, null, null, 'auth.invalid_credentials');

        $text = ExceptionSentences::sentence($error, 'login');

        self::assertSame('Could not sign in. Please try again.', $text);
        self::assertStringNotContainsString(
            'Invalid username or password',
            $text,
            'a code with a table row must render the row, never the server prose',
        );
    }

    public function testComposedToastKeepsOneLocalizedVoiceForACodedError(): void
    {
        // The Detail/Collections/Playlists/Browse toast shape: the context
        // clause and the reason clause are both catalog lines.
        $error = new ApiError('Cannot join: group is full', 409, null, null, 'syncplay.group_full');

        self::assertSame(
            'Failed to join room: That watch group is full.',
            ExceptionSentences::composed('Failed to join room', $error),
        );
    }

    public function testACodedErrorSpeaksTheActiveLocale(): void
    {
        // The acceptance's "one consistent voice in non-en locales", pinned on
        // the four catalogs carrying a translation of this line.
        $lines = [
            'en' => 'That watch group is full.',
            'de' => 'Diese synchronisierte Gruppe ist voll.',
            'es' => 'Ese grupo de visionado está lleno.',
            'ja' => 'そのウォッチグループは満員です。',
        ];

        foreach ($lines as $locale => $line) {
            T::setLocale($locale);

            $text = ExceptionSentences::sentence(
                new ApiError('Group is full.', 409, null, null, 'syncplay.group_full'),
                'syncplay',
            );

            self::assertSame($line, $text, "locale {$locale} must render its own catalog line for the wire code");
            self::assertStringNotContainsString(
                'Group is full',
                $text,
                "server English leaked into the {$locale} toast",
            );
        }
    }

    public function testRegistryTwinsResolveToTheSameCatalogLine(): void
    {
        // stream.limit is the registry's bare twin of stream.limit_exceeded:
        // two wire spellings of one refusal, one line — the SyncPlayErrors
        // carrier/twin law applied to the REST table.
        $rendered = [];
        foreach (['stream.limit', 'stream.limit_exceeded'] as $code) {
            $rendered[$code] = ExceptionSentences::sentence(
                new ApiError('Concurrent stream cap reached for this profile', 429, null, null, $code),
                'player',
            );
        }

        self::assertSame(
            $rendered['stream.limit'],
            $rendered['stream.limit_exceeded'],
            'twin codes must render byte-identically',
        );
        self::assertSame('Stream limit reached. Stop another stream to continue watching.', $rendered['stream.limit']);
    }

    public function testUnmappedCodeRendersTheCuratedFallbackNotServerEnglish(): void
    {
        // A code minted after this table — or one this client has no line for
        // — must not reopen the leak the table closed. This is exactly the
        // SyncPlayErrors::localize() unknown-code arm: log the pair, render a
        // localized line.
        $error = new ApiError('Some brand new server diagnostic', 400, null, null, 'metadata.no_match');

        self::assertSame(
            'Could not load the favorites.',
            ExceptionSentences::sentence($error, 'favorites', Lang::t('errors.load_failed_favorites')),
        );
        self::assertSame(
            'Something went wrong. Check the log for details.',
            ExceptionSentences::sentence($error, 'favorites'),
        );
        self::assertSame(
            'Could not remove the item.',
            ExceptionSentences::composed('Could not remove the item', $error),
        );
    }

    public function testTheWireCodeAndServerProseRideTheLogSurface(): void
    {
        // Nothing the display drops may be lost: the mapped arm renders its
        // catalog line and logs the server's code+prose pair, and the unmapped
        // arm's fallback leg names the code that selected nothing.
        $logFile = (string) tempnam(sys_get_temp_dir(), 'phlix-console-wire-code-log-');
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            ExceptionSentences::sentence(
                new ApiError('Group is full.', 409, null, null, 'syncplay.group_full'),
                'watch group join',
            );
            ExceptionSentences::composed(
                'Could not load rooms',
                new ApiError('No such title', 404, null, null, 'metadata.no_match'),
            );
            $log = (string) file_get_contents($logFile);
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
            unlink($logFile);
        }

        self::assertStringContainsString(
            'watch group join failed: Phlix\Console\Api\ApiError: Group is full. [syncplay.group_full]',
            $log,
        );
        self::assertStringContainsString(
            'Could not load rooms failed: Phlix\Console\Api\ApiError: No such title [metadata.no_match]',
            $log,
        );
    }

    // ---- composition: never nest two sentence prefixes -------------------

    public function testComposedDedupsNetworkErrorToTheHouseSentenceAlone(): void
    {
        $error = new NetworkError(ExceptionSentences::network(), 0, null, new \RuntimeException(self::HOSTILE));

        $text = ExceptionSentences::composed('Could not add server', $error);

        self::assertSame('Could not reach the server. Check the URL and your connection.', $text);
        self::assertStringNotContainsString('Could not add server', $text, 'context prefix must not survive dedup');
        self::assertInternalsAbsent($text);
    }

    public function testComposedKeepsExactlyOneWireReason(): void
    {
        self::assertSame(
            'Failed to join room: Invalid group password.',
            ExceptionSentences::composed('Failed to join room', new ApiError('Invalid group password.', 403)),
        );
    }

    public function testComposedLocalThrowRendersContextSentenceAlone(): void
    {
        $text = ExceptionSentences::composed('Could not start playback', new \RuntimeException(self::HOSTILE));

        self::assertSame('Could not start playback.', $text);
        self::assertInternalsAbsent($text);
    }

    public function testContextOnlyNeverAppendsAnything(): void
    {
        $text = ExceptionSentences::contextOnly(
            'Could not save server URL',
            new \RuntimeException(self::HOSTILE),
            'save server URL to /home/u/.phlix/config.json',
        );

        self::assertSame('Could not save server URL.', $text);
        self::assertInternalsAbsent($text);
    }

    public function testContextOnlyKeepsFallbackBearingContextIntact(): void
    {
        // Boot-path shape: the context clause already states the outcome
        // ("…using local config"); a NetworkError must not replace it.
        $error = new NetworkError(ExceptionSentences::network(), 0, null, new \RuntimeException(self::HOSTILE));

        self::assertSame(
            'Could not fetch server settings, using local config.',
            ExceptionSentences::contextOnly('Could not fetch server settings, using local config', $error),
        );
    }

    // ---- log sink: the 'failed' suffix never doubles ---------------------

    public function testTheLogSinkNeverDoublesTheFailedWord(): void
    {
        // Review w12 L1 round-2 info 4: contexts whose sentence already ends
        // in 'failed' were logged '...failed failed: ...'. The two contexts
        // the review named ('SyncPlay socket join failed' at the PlayerScreen
        // socket-join arm; 'Settings saved locally, but server sync failed'
        // at the App settings arm) were the live witnesses then — the join
        // row has since been retired [console-playback-006], so this pin
        // carries the 'failed'-ending shape as a synthetic context: the
        // discriminator under test is the suffix rule, not the catalog. Both
        // arms pinned: a 'failed'-ending context stays single; a plain
        // context still gains its ' failed' suffix, byte-identical to the
        // pre-cure template.
        $logFile = (string) tempnam(sys_get_temp_dir(), 'phlix-console-exception-log-');
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            ExceptionSentences::composed('SyncPlay socket join failed', new \RuntimeException(self::HOSTILE));
            ExceptionSentences::composed('Could not add server', new \RuntimeException(self::HOSTILE));
            $log = (string) file_get_contents($logFile);
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
            unlink($logFile);
        }

        self::assertStringContainsString('SyncPlay socket join failed: RuntimeException: ' . self::HOSTILE, $log);
        self::assertStringNotContainsString('failed failed', $log);
        self::assertStringContainsString('Could not add server failed: RuntimeException: ' . self::HOSTILE, $log);
    }

    // ---- source boundary: ApiClient mints clean NetworkErrors ------------

    public function testNetworkErrorMessageIsTheCuratedSentence(): void
    {
        // The construction sites (ApiClient exchange arms) must mint the
        // house sentence as the message — this pins what they pass; the
        // end-to-end proof against raw text is ApiClientTest + AppTest.
        self::assertSame(
            'Could not reach the server. Check the URL and your connection.',
            ExceptionSentences::network(),
        );
    }

    // ---- render surface: captured frame carries no internals -------------

    public function testHostileInternalsNeverReachTheCapturedDisplayFrame(): void
    {
        $sentences = [
            ExceptionSentences::sentence(new \RuntimeException(self::HOSTILE), 'login'),
            ExceptionSentences::composed('Failed to load rooms', new \RuntimeException(self::HOSTILE)),
            ExceptionSentences::contextOnly('Could not save settings', new \RuntimeException(self::HOSTILE)),
        ];

        foreach ($sentences as $sentence) {
            $frame = Chrome::frame('Sign in to Phlix.', $sentence, 'Esc  back', 80, 10);

            foreach (self::hostileTokens() as $token) {
                self::assertStringNotContainsString($token, $frame, "token {$token} leaked into the rendered frame");
            }
        }
    }

    private static function assertInternalsAbsent(string $text): void
    {
        foreach (self::hostileTokens() as $token) {
            self::assertStringNotContainsString($token, $text, "internal detail {$token} leaked into user-facing text");
        }
    }
}
