<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\I18n;

use Phlix\Console\I18n\Locale;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Toast punctuation law, in two ratified halves:
 *
 * 1. M-CONSOLE-09 (review console__copywriter m2): the composed exception
 *    family is normalized at runtime by ExceptionSentences::terminate(); the
 *    ERROR/INFO/WARNING literals that bypass it must end their sentence, and
 *    a colon-terminated literal is a prefix template whose tail is dynamic
 *    prose ('Failed to X: ') — such a prefix may carry trailing whitespace
 *    around its slot, as the parameterized 'Watch group: {message}' toast
 *    line does (player.syncplay_error since [S-playback-41]; the SyncPlay
 *    brand prefix retired by [S-playback-016]).
 * 2. CU-029 (review console__writer #3, wave w12 L1): SUCCESS toasts take NO
 *    trailing period — the period-less success sentences ('Profile created',
 *    'Tuners rescanned', 'Plugin installed') were the majority and this trip
 *    was the drift. Error-path punctuation stays as law (1) ratified it.
 *
 * Both halves are pinned here — directly, for every
 * `ShowToastMsg::kind('<literal>')` call site parsed from source with
 * token_get_all (never restated from prose), and by named guard for the
 * ternary-fallback / mutationCmd-label shapes the parser cannot see through.
 *
 * The scanner leg is itself tripwired: testTheScannerLegConvictsItsOwnFixture
 * runs it over an embedded four-arm source and pins the exact conviction
 * list. That fixture is the measure-from-red the leg lacked for two eras —
 * a string-vs-array token compare (`$tokens[$j] !== '::'`, where '::'
 * arrives as a T_DOUBLE_COLON array token) had silently blinded the whole
 * scan, and a planted violation survived green [review w12 L1 round-2 Major].
 */
final class ToastSentencePunctuationTest extends TestCase
{
    /**
     * Sentence-final characters; ':' marks a concatenation prefix template
     * (whose trailing space before the `.` is lawful). One ellipsis form
     * only [review w12 L1 round-2 info 2]. The CJK full-width marks `。！？`
     * join the Latin class [S-screens-009 r1 Major]: without them the measure
     * is blind to the ideographic full stop this step swept from the ja
     * catalog, and the ja arm of the period-free catalog pin below would be
     * vacuous — a re-added 。 would survive green. Widening is conviction-only:
     * the scanner and terminated-shape legs only ever see Latin `.`-terminated
     * English, so the added marks cannot loosen them.
     */
    private const TERMINATED = '/[.!?:…。！？]\s*$/u';

    /**
     * The four ShowToastMsg factories, grouped by the punctuation law they
     * follow: 'success' is the CU-029 period-less family; the rest keep the
     * M-CONSOLE-09 terminated-sentence family.
     */
    private const SUCCESS_KIND = 'success';

    /**
     * Direct string-literal first arguments of ShowToastMsg factories in src/
     * must follow their kind's law: error/info/warning sentences end with
     * punctuation (a ':' prefix template counts); success sentences carry no
     * trailing punctuation at all.
     */
    public function testEveryDirectToastLiteralFollowsItsKindsPunctuationLaw(): void
    {
        $violations = [];
        foreach (self::phpFiles() as $file) {
            foreach (self::scanSource((string) file_get_contents($file)) as $violation) {
                $violations[] = basename($file) . ' ' . $violation;
            }
        }

        $this->assertSame([], $violations, 'toast punctuation drift: ' . implode(', ', $violations));
    }

    /**
     * Tripwire-theater cure [review w12 L1 round-2 Major]: the scanner must
     * convict on a known-bad fixture, so a future regression that blinds it
     * (an inverted token compare, a dropped arm) reddens here even while
     * src/ happens to be clean. The four arms pin both directions: the two
     * violations named, the two lawful shapes refused.
     */
    public function testTheScannerLegConvictsItsOwnFixture(): void
    {
        $source = "<?php\n"
            . "ShowToastMsg::success('Saved the record.');\n"
            . "ShowToastMsg::error('Nothing happened');\n"
            . "ShowToastMsg::success('Tuners rescanned');\n"
            . "ShowToastMsg::warning('Failed to load: ' . \$e);\n";

        $this->assertSame([
            "2: 'Saved the record.' (a success toast must carry no trailing punctuation)",
            "3: 'Nothing happened' (a error toast must end its sentence)",
        ], self::scanSource($source));
    }

    /**
     * [S-screens-009 r1 Major] the widened TERMINATED class must actually SEE
     * the CJK terminal marks, or the ja arm of the period-free catalog pin
     * below is vacuous — a re-added 。 would survive green. Plant each mark and
     * demand conviction, and prove the swept value still measures period-free;
     * the scanner leg (this class's other consumer) is shown convicting a
     * success toast closed by the ideographic full stop, so the widening is
     * proven in the direction that matters.
     */
    public function testTheTerminatedMeasureConvictsItsOwnCjkFixture(): void
    {
        foreach (['。', '！', '？'] as $mark) {
            $this->assertSame(
                1,
                preg_match(self::TERMINATED, '追加しました' . $mark),
                "TERMINATED must convict a sentence ending in the CJK mark $mark",
            );
        }

        $this->assertSame(
            0,
            preg_match(self::TERMINATED, 'プレイリスト「{name}」に追加しました'),
            'the swept ja success value must measure period-free under the widened law',
        );

        $this->assertSame(
            ["2: '追加しました。' (a success toast must carry no trailing punctuation)"],
            self::scanSource("<?php\nShowToastMsg::success('追加しました。');\n"),
            'the scanner leg must convict a success toast closed by the ideographic full stop',
        );
    }

    /**
     * [S-shell-19] the two App-level playback failure sentences retired their
     * `self::CONST` carriers into the catalog — re-anchored to the en.php
     * values the Lang::t calls now render (the sanctioned [S-screens-23]
     * 'parental.done' rotation precedent): the terminated-shape law survives,
     * only its carrier moved.
     */
    public function testAppPlaybackFailureSentencesStayTerminated(): void
    {
        $catalog = require dirname(__DIR__, 2) . '/resources/lang/en.php';
        foreach (['audio.play_track_failed', 'audio.play_audiobook_failed'] as $key) {
            $value = $catalog[$key] ?? null;
            $this->assertIsString($value, "en catalog must carry $key [S-shell-19]");
            $this->assertSame(
                1,
                preg_match(self::TERMINATED, $value),
                "the App playback failure sentence for $key ('$value') must end its sentence",
            );
        }
    }

    /**
     * [S-screens-009] the detail add-to-playlist toast renders from the
     * catalog at runtime (Lang::t + str_replace in DetailScreen), invisible
     * to the literal scanner — pin the period-less success law on the value
     * in every shipped catalog, not just the en.php word pin below.
     */
    public function testAddedToPlaylistToastIsPeriodFreeInEveryCatalog(): void
    {
        $dir = dirname(__DIR__, 2) . '/resources/lang';
        foreach (Locale::SUPPORTED as $locale) {
            /** @var array<string, string> $catalog */
            $catalog = require $dir . '/' . $locale . '.php';
            $value = $catalog['detail.added_to_playlist'] ?? null;
            $this->assertIsString($value, "$locale catalog must carry detail.added_to_playlist");
            $this->assertSame(
                0,
                preg_match(self::TERMINATED, $value),
                "the add-to-playlist success toast ('$value', $locale) must carry no trailing punctuation",
            );
        }
    }

    /**
     * Named SUCCESS fallbacks the parser cannot see through (mutationCmd
     * labels, ternary-fallback acks) — each pinned period-less, the
     * terminated shape explicitly refused [CU-029].
     */
    public function testNamedSuccessFallbacksCarryNoTrailingPeriod(): void
    {
        $pins = [
            // [S-admin-31bb, 2026-12] the create/update acks moved into the
            // catalog with the users screen wave (admin.users.created /
            // admin.users.updated) — pinned on en.php below; the screen keeps
            // only its 'Done' mention (the toast is now the catalog sentence).
            'src/Screen/AdminUsersScreen.php' => ['Done'],
            // [S-admin-31c, 2026-12] the libraries ack ('admin.libraries.
            // job_queued') and the profiles toasts ('admin.user_profiles.
            // toast_done'/'toast_created'/'toast_updated'/'toast_deleted'/
            // 'toast_pin_cleared'/'toast_pin_updated') moved into the catalog
            // with the admin i18n chain — period-less law pinned on en.php
            // below, where the values now live.
            // [S-screens-23] the parental success fallback moved into the
            // catalog ('parental.done'); pin the period-less word on its
            // new carrier instead of the (now Lang::t-wrapped) screen.
            // [S-screens-23d, 2026-12] the same rotation for the shares
            // trio: accept/reject/revoke acks and the 'Done' frame word
            // now live as catalog values (shared_with_me.accepted/
            // rejected/done, federation_shares.revoked/done) with the
            // screens resolving them at runtime — en.php carries the
            // period-less law for all of them.
            // [S-screens-26] the playlist create/add acks and the invite
            // revoke ack joined the period-less success family (revoke now
            // emits as success too, matching the shares trio voice).
            'resources/lang/en.php' => ['Done', 'Share accepted', 'Share rejected', 'Share revoked',
                'Invite link revoked', 'Playlist "{name}" created', 'Added "{name}" to the playlist',
                // [S-admin-31bb] the live-tv + users admin wave success acks
                // now live as catalog values (admin.users.approved / disabled /
                // deleted / rejected / admins_updated / created / updated and
                // the admin.livetv.* action family) — period-less law carried.
                'User approved', 'User disabled', 'User deleted', 'User rejected',
                'Admin privileges updated', 'User created', 'User updated',
                'Tuners rescanned', 'Tuner disabled', 'Tuner enabled', 'Channel disabled',
                'Channel enabled', 'Tuner deleted', 'Recording deleted', 'Series rule deleted',
                'Series rule created', 'Recording scheduled', 'Series rule updated',
                'Tuner renamed', 'Channel renamed',
                // [S-admin-31c, 2026-12] the libraries job ack and the
                // profiles/backup success toasts entered the catalog with the
                // admin i18n chain (admin.libraries.job_queued, the
                // admin.user_profiles.toast_* family, and the admin.backup.*
                // acks) — period-less law carried on their catalog values.
                'Library job queued', 'Profile created', 'Profile updated',
                'Profile deleted', 'PIN cleared', 'PIN updated',
                'Backup created', 'Backup deleted', 'Backup restored',
                'Backup uploaded to S3', 'Schedule updated',
                // [S-screens-009, 2026-12] the detail add-to-playlist toast
                // shed its stray period to join this family — the value is
                // interpolated at runtime via Lang::t so the literal scanner
                // cannot see it; pin the period-less catalog form on en.php
                // (mirrors swept in the same commit).
                'Added to playlist "{name}"'],
        ];
        foreach ($pins as $relative => $sentences) {
            $source = (string) file_get_contents(__DIR__ . '/../../' . $relative);
            foreach ($sentences as $sentence) {
                $this->assertStringContainsString(
                    "'{$sentence}'",
                    $source,
                    "{$relative}: success fallback '{$sentence}' must be present",
                );
                $this->assertStringNotContainsString(
                    "'{$sentence}.",
                    $source,
                    "{$relative}: the period-ful success fallback '{$sentence}.' must not come back",
                );
            }
        }
    }

    /**
     * Named NON-toast fallbacks (rendered as screen body prose or error
     * lines, invisible to the literal scan): these keep the terminated
     * sentence law — the CU-029 period-less law is for success TOASTS only,
     * so the un-terminated shape is the regression being refused here.
     */
    public function testNamedFallbackSentencesOutsideSuccessToastsStayTerminated(): void
    {
        $pins = [
            'resources/lang/en.php' => ['Could not complete the action', 'Restart signal sent'],
        ];
        foreach ($pins as $relative => $sentences) {
            $source = (string) file_get_contents(__DIR__ . '/../../' . $relative);
            foreach ($sentences as $sentence) {
                $this->assertStringContainsString(
                    "'{$sentence}.",
                    $source,
                    "{$relative}: body/error sentence '{$sentence}' must stay terminated",
                );
            }
        }
    }

    /**
     * The docblock echo of the subtitle toast must carry the same string as
     * the code (review-era drift: prose quoted the old period-less form).
     * Error-family toast: the terminated law (1) applies.
     */
    public function testSubtitleToastDocblockEchoesTheTerminatedLiteral(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../src/Screen/PlayerScreen.php');

        $this->assertStringContainsString("'Could not load the subtitles.'", $source);
        $this->assertStringNotContainsString("'Could not load subtitles'", $source);
    }

    /**
     * Punctuation law for one source: every `ShowToastMsg::kind('literal'…)`
     * whose first argument opens with a string literal must follow its
     * kind's law. Line-numbered, human-readable violations.
     *
     * @return list<string> one entry per convicted call site
     */
    private static function scanSource(string $source): array
    {
        $violations = [];
        $tokens = token_get_all($source);
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== 'ShowToastMsg') {
                continue;
            }
            $j = self::nextMeaningful($tokens, $i + 1);
            if ($j === null || !is_array($tokens[$j]) || $tokens[$j][0] !== T_DOUBLE_COLON) {
                continue;
            }
            $k = self::nextMeaningful($tokens, $j + 1);
            if (
                $k === null || !is_array($tokens[$k]) || $tokens[$k][0] !== T_STRING
                || !in_array($tokens[$k][1], ['error', 'success', 'info', 'warning'], true)
            ) {
                continue;
            }
            $kind = $tokens[$k][1];
            $open = self::nextMeaningful($tokens, $k + 1);
            if ($open === null || $tokens[$open] !== '(') {
                continue;
            }
            $lit = self::nextMeaningful($tokens, $open + 1);
            if ($lit === null || !is_array($tokens[$lit]) || $tokens[$lit][0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue; // dynamic first arg: self::CONST, ternary, concatenation…
            }
            $raw = $tokens[$lit][1];
            $inner = substr($raw, 1, -1);
            $isTerminated = preg_match(self::TERMINATED, $inner) === 1;
            if ($kind === self::SUCCESS_KIND ? $isTerminated : !$isTerminated) {
                $law = $kind === self::SUCCESS_KIND
                    ? 'a success toast must carry no trailing punctuation'
                    : 'a ' . $kind . ' toast must end its sentence';
                $violations[] = $tokens[$lit][2] . ": '{$inner}' ({$law})";
            }
        }

        return $violations;
    }

    /** @return iterable<string> every src/ PHP file, path-normalized */
    private static function phpFiles(): iterable
    {
        $root = new RecursiveDirectoryIterator(
            __DIR__ . '/../../src',
            RecursiveDirectoryIterator::SKIP_DOTS,
        );
        foreach (new RecursiveIteratorIterator($root) as $info) {
            if ($info->isFile() && $info->getExtension() === 'php') {
                yield (string) $info->getPathname();
            }
        }
    }

    /**
     * @param array<int, mixed> $tokens
     *
     * @return int|null next non-whitespace, non-comment index
     */
    private static function nextMeaningful(array $tokens, int $from): ?int
    {
        for ($i = $from, $n = count($tokens); $i < $n; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }
}
