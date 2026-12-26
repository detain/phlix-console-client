<?php

/**
 * Guard against the M-CONSOLE-02 class (review console__a11y): six shipped
 * player keys — `a`/`A` audio-track picker, `S` subtitle-track picker,
 * `C` chapter picker, `w`/`W` "For You" recommendations, `y`/`Y` SyncPlay
 * modal, `z`/`Z` sleep timer — lived in src/Screen/PlayerScreen.php's key
 * handler while appearing in NO documentation key table.
 *
 * The real key list is parsed from the code (`token_get_all`, never
 * restated from prose) and pinned against both docs that carry a player
 * key table: the "Media playback" table in docs/clients/console.md and the
 * "**In the player:**" line in README.md. A new handler arm without docs
 * reddens the suite; a renamed/removed arm reddens the census pin and its
 * message directs code and docs to move together — the same doctrine as
 * TokenFileNameDocsTest for the token-file name.
 *
 * Case law encoded here: an arm listing BOTH cases of a letter is
 * case-insensitive and docs write it lowercase (siblings `f`, `v`, `n`);
 * an arm listing ONLY the shift case is a distinct action and docs must
 * show it uppercase (sibling: detail-screen `C` cast). That is why `S` and
 * `C` are uppercase pins: unshifted `s` skips intro/outro and `c` toggles
 * captions, and each picker consumes its shift rune before those arms.
 *
 * Arm-shape law pins (S-playback-056, finding console-playback-074): the
 * old prose law "shift-runes open pickers, plain-runes act" matched only
 * the two genuinely split letters — `S`/`s` and `C`/`c` — while most picker
 * arms (`v`, `a`, `w`, `y`, `z`) answer both of their cases. The handleKey
 * docblock now states the real law (split letters: shift rune opens the
 * picker, plain rune acts; every other letter answers both cases alike) and
 * the arm-shape tests below derive each arm's case-set from the token
 * stream and assert it against that law, so drift reddens in either
 * direction — a new one-case arm for an unsplit letter as much as a
 * both-case arm swallowing a split letter's shift rune.
 *
 * Narrative pins (M-CONSOLE-16, review console__docmaint): the key lists
 * alone proved not enough — the README Status blockquote and the
 * docs/clients/console.md Overview feature list narrated Phases 0-8 and
 * casting while never naming the SHIPPED feature areas behind those keys
 * (SyncPlay watch groups, the in-player sleep timer, the track pickers).
 * Prose cannot be token-parsed like a table, so each feature area is
 * pinned per surface by required phrases; a rewritten narrative that drops
 * an area reddens its row here and the message says exactly which surface
 * and phrase moved.
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Docs;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PlayerKeyDocsTest extends TestCase
{
    /** Source of truth: the player screen's key handler. */
    private const PLAYER_SOURCE = 'src/Screen/PlayerScreen.php';

    /** Section marker of the player table in docs/clients/console.md. */
    private const CONSOLE_SECTION = '#### Media playback';

    /** Section marker of the player line in README.md. */
    private const README_MARKER = '**In the player:**';

    /** Marker that opens the README.md Status narrative blockquote. */
    private const README_STATUS_MARKER = '> **Status:';

    /** Heading of the docs/clients/console.md narrative section. */
    private const CONSOLE_OVERVIEW_MARKER = '## Overview';

    /**
     * Feature areas the Status / Overview narratives must name alongside
     * the key lists (M-CONSOLE-16): each entry is the family label mapped
     * to the phrases its narrative surface must carry (case-insensitive,
     * all required). A shipped feature area dropped from the prose reddens
     * its row.
     *
     * @var array<string, list<string>>
     */
    private const NARRATIVE_FEATURE_AREAS = [
        'SyncPlay watch groups' => ['SyncPlay', 'group'],
        'sleep timer' => ['sleep timer'],
        'track pickers' => ['audio', 'subtitle', 'chapter', 'picker'],
    ];

    /**
     * The full census of letters the player handles, in documented form
     * (first-appearance order). A new or removed rune arm reddens this
     * pin: document the key in BOTH docs and rotate the list in the same
     * change. The six missing from every table (a, S, C, w, y, z) are
     * exactly what review console__a11y found (M-CONSOLE-02).
     */
    private const DOCUMENTED_KEYS = ['r', 'q', 'l', 'f', 'v', 'a', 'S', 'C', 's', 'o', 'c', 'n', 'p', 'w', 'y', 'z'];

    /**
     * The two letters whose cases drive different things [S-playback-056,
     * finding console-playback-074]: the shift rune opens a picker, the
     * plain rune acts. Every other handled letter must answer both of its
     * cases alike — the arm-shape tests below enforce the law in both
     * directions, so a new split letter must be registered here AND in the
     * handleKey docblock in the same change.
     *
     * @var array<string, string> act rune => picker rune
     */
    private const SPLIT_LETTERS = ['s' => 'S', 'c' => 'C'];

    public function testTheExtractedPlayerKeyCensusMatchesThePinnedList(): void
    {
        self::assertSame(
            self::DOCUMENTED_KEYS,
            self::extractHandledKeys(),
            self::PLAYER_SOURCE . ' key handling drifted from the census: add or remove the row in README.md '
            . 'AND docs/clients/console.md, then rotate DOCUMENTED_KEYS here, in the same change.'
        );
    }

    /**
     * Every letter outside the split pair answers BOTH of its cases in one
     * arm — the uniform half of the handleKey case law. A new plain-only or
     * shift-only arm for any other letter reddens here (S-playback-056).
     */
    public function testEveryUnsplitLetterArmAnswersBothCases(): void
    {
        $offenders = [];
        foreach (self::extractRuneChains() as $index => $chain) {
            $letters = self::alphaLiterals($chain);
            if ($letters === []) {
                continue;
            }

            $letter = strtolower($letters[0]);
            if (isset(self::SPLIT_LETTERS[$letter])) {
                continue; // pinned by the split-arm test below
            }

            if (!in_array($letter, $letters, true) || !in_array(strtoupper($letter), $letters, true)) {
                $offenders[] = "arm #{$index} ('" . implode("'/'", $letters) . "')";
            }
        }

        self::assertSame(
            [],
            $offenders,
            'Player key arms drifted from the case law stated in the handleKey docblock: every letter '
            . 'outside the split pair must answer both of its cases in one arm. Offending arm(s): '
            . implode(', ', $offenders) . ' — make the arm case-insensitive, or register the letter in '
            . 'SPLIT_LETTERS here AND in the docblock law, in the same change (S-playback-056).'
        );
    }

    /**
     * The split letters answer their shift rune through the picker arm and
     * their plain rune through the act arm, and the picker arm sits FIRST in
     * handleKey so it consumes the shift rune before the act arm can see it
     * (S-playback-056). A split letter gaining a both-case arm, losing an
     * arm, or having its order flipped reddens here.
     */
    public function testSplitLettersAnswerShiftPickerBeforePlainAct(): void
    {
        $chains = self::extractRuneChains();

        foreach (self::SPLIT_LETTERS as $act => $picker) {
            $pickerAt = null;
            $actAt = null;
            $bothAt = null;
            foreach ($chains as $index => $chain) {
                $letters = self::alphaLiterals($chain);
                $hasAct = in_array($act, $letters, true);
                $hasPicker = in_array($picker, $letters, true);
                if (!$hasAct && !$hasPicker) {
                    continue;
                }

                if ($hasAct && $hasPicker) {
                    $bothAt = $index;
                } elseif ($hasPicker) {
                    $pickerAt ??= $index;
                } else {
                    $actAt ??= $index;
                }
            }

            self::assertNull(
                $bothAt,
                "An arm answers both '{$picker}' and '{$act}', but '{$act}' is a split letter under the "
                . 'handleKey case law — the shift rune belongs to the picker arm alone (S-playback-056).'
            );
            self::assertNotNull(
                $pickerAt,
                "The '{$picker}' picker arm for split letter '{$act}' disappeared — both docs still "
                . 'advertise shift-' . $picker . ' as the picker key (S-playback-056).'
            );
            self::assertNotNull(
                $actAt,
                "The '{$act}' act arm for split letter '{$picker}' disappeared — both docs still "
                . 'advertise plain ' . $act . ' as the acting key (S-playback-056).'
            );
            self::assertLessThan(
                $actAt,
                $pickerAt,
                "The '{$picker}' picker arm must precede the '{$act}' act arm in handleKey so the picker "
                . 'consumes the shift rune first (handleKey case law, S-playback-056).'
            );
        }
    }

    /**
     * The law the two arm-shape tests encode must stay stated in the code
     * itself — the docblock sentence is what the finding said the docs
     * contradicted, so deleting it while the shapes stay pinned would undo
     * the cure (S-playback-056).
     */
    public function testTheCaseLawIsStatedAtTheHandler(): void
    {
        $source = self::readRepoFile(self::PLAYER_SOURCE);

        foreach (['Key law', 'shift rune opens the picker', 'answers both cases alike'] as $phrase) {
            self::assertStringContainsString(
                $phrase,
                $source,
                'The handleKey docblock no longer states "' . $phrase . '" — the arm-shape tests above '
                . 'encode the law that must stay stated in ' . self::PLAYER_SOURCE . ' (S-playback-056): '
                . 'restore the sentence, or move the law and these assertions in the same change.'
            );
        }
    }

    public function testEveryHandledPlayerKeyIsListedInTheConsoleDocTable(): void
    {
        $listed = self::mediaPlaybackTableKeys();
        $missing = array_values(array_diff(self::extractHandledKeys(), $listed));

        self::assertSame(
            [],
            $missing,
            'The "Media playback" table in docs/clients/console.md is missing player keys handled by '
            . self::PLAYER_SOURCE . ': ' . implode(', ', $missing)
            . ' — every shipped key must be in the table (M-CONSOLE-02).'
        );
    }

    public function testEveryHandledPlayerKeyIsListedInTheReadmePlayerLine(): void
    {
        $listed = self::readmePlayerLineKeys();
        $missing = array_values(array_diff(self::extractHandledKeys(), $listed));

        self::assertSame(
            [],
            $missing,
            'The "**In the player:**" line in README.md is missing player keys handled by '
            . self::PLAYER_SOURCE . ': ' . implode(', ', $missing)
            . ' — every shipped key must be in the line (M-CONSOLE-02).'
        );
    }

    /**
     * The narrative surfaces must describe the shipped feature areas the
     * keys belong to, not just list the keys (M-CONSOLE-16): a rewritten
     * Status blockquote or Overview list that silently drops SyncPlay
     * watch groups, the sleep timer, or the track pickers reddens its row.
     */
    #[DataProvider('narrativeCoverageProvider')]
    public function testTheNarrativeSurfaceNamesEachFeatureArea(string $surface, string $area, array $phrases): void
    {
        $text = match ($surface) {
            'README.md Status blockquote' => self::readmeStatusNarrative(),
            'docs/clients/console.md Overview list' => self::consoleOverviewNarrative(),
            default => throw new RuntimeException('Unknown narrative surface: ' . $surface . '.'),
        };

        $missing = array_values(array_filter(
            $phrases,
            static fn (string $phrase): bool => stripos($text, $phrase) === false
        ));

        self::assertSame(
            [],
            $missing,
            sprintf(
                'The %s no longer names the "%s" feature area (missing phrase(s): %s) — the player '
                . 'key lists and the shipped feature areas behind them must move together '
                . '(M-CONSOLE-16): restore the prose or rotate NARRATIVE_FEATURE_AREAS here, in the '
                . 'same change.',
                $surface,
                $area,
                implode(', ', $missing)
            )
        );
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function narrativeCoverageProvider(): iterable
    {
        foreach (self::NARRATIVE_FEATURE_AREAS as $area => $phrases) {
            yield 'README status names ' . $area => ['README.md Status blockquote', $area, $phrases];
            yield 'console Overview names ' . $area => ['docs/clients/console.md Overview list', $area, $phrases];
        }
    }

    /**
     * Every single-letter `$msg->rune` key the player compares, in
     * first-appearance order and documented case form, parsed from the
     * token stream so prose and code can never drift apart silently again.
     *
     * @return list<string>
     */
    private static function extractHandledKeys(): array
    {
        $keys = [];
        foreach (self::extractRuneChains() as $chain) {
            $key = self::documentedForm($chain);
            if ($key !== null && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Every `` $x->rune === 'lit' `` comparison chain in the player source,
     * in first-appearance order: one entry per arm, holding that arm's
     * literals (`` $x->rune === 'a' || $x->rune === 'A' `` is one chain of
     * two). The census maps these to documented keys; the case-law tests
     * read the chains directly, so arm shapes are pinned from code and never
     * restated from prose.
     *
     * @return list<list<string>>
     */
    private static function extractRuneChains(): array
    {
        $tokens = token_get_all(self::readRepoFile(self::PLAYER_SOURCE));
        $total = count($tokens);
        $chains = [];

        for ($i = 0; $i < $total; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== 'rune') {
                continue;
            }

            $literalPos = $i;
            $literal = self::literalAfterRune($tokens, $i, $literalPos);
            if ($literal === null) {
                continue;
            }

            $literals = [$literal];
            while (true) {
                $nextRune = self::nextRuneInChain($tokens, $literalPos);
                if ($nextRune === null) {
                    break;
                }
                $chainPos = $nextRune;
                $chainLiteral = self::literalAfterRune($tokens, $nextRune, $chainPos);
                if ($chainLiteral === null) {
                    break;
                }
                $literals[] = $chainLiteral;
                $literalPos = $chainPos;
            }

            $chains[] = $literals;
            $i = $literalPos;
        }

        return $chains;
    }

    /**
     * The single alphabetic literals of one arm chain — the cases that arm
     * answers.
     *
     * @param list<string> $chain
     *
     * @return list<string>
     */
    private static function alphaLiterals(array $chain): array
    {
        return array_values(array_filter(
            $chain,
            static fn (string $literal): bool => strlen($literal) === 1 && ctype_alpha($literal)
        ));
    }

    /**
     * The form docs must use for one arm's literals: a lowercase member
     * wins (the arm is case-insensitive, docs write it lowercase like the
     * `f`/`v`/`n` siblings); otherwise the lone shift-case stands (docs
     * must write it uppercase, like `S` and `C`).
     *
     * @param list<string> $literals
     */
    private static function documentedForm(array $literals): ?string
    {
        $lower = null;
        $upper = null;
        foreach ($literals as $literal) {
            if (strlen($literal) !== 1 || !ctype_alpha($literal)) {
                continue;
            }
            if (ctype_lower($literal)) {
                $lower ??= $literal;
            } else {
                $upper ??= $literal;
            }
        }

        return $lower ?? $upper;
    }

    /**
     * The literal of a `` $x->rune === 'lit' `` comparison whose `rune`
     * token sits at $runePos; $literalPos comes back with the index of the
     * literal token (unchanged when null is returned).
     *
     * @param list<string|int|array{int,string,int}> $tokens
     */
    private static function literalAfterRune(array $tokens, int $runePos, ?int &$literalPos): ?string
    {
        $eq = self::skipWhitespace($tokens, $runePos);
        if ($eq === null || !is_array($tokens[$eq]) || $tokens[$eq][0] !== T_IS_IDENTICAL) {
            return null;
        }
        $lit = self::skipWhitespace($tokens, $eq);
        if ($lit === null || !is_array($tokens[$lit]) || $tokens[$lit][0] !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }

        $literalPos = $lit;

        return trim((string) $tokens[$lit][1], "'\"");
    }

    /**
     * Index of the `rune` token of the next `` || $x->rune === `` link in
     * the chain starting after the literal at $literalPos; null when the
     * chain ends. Note `` || `` tokenises as T_BOOLEAN_OR (T_LOGICAL_OR is
     * the `or` keyword).
     *
     * @param list<string|int|array{int,string,int}> $tokens
     */
    private static function nextRuneInChain(array $tokens, int $literalPos): ?int
    {
        $or = self::skipWhitespace($tokens, $literalPos);
        if ($or === null || !is_array($tokens[$or]) || $tokens[$or][0] !== T_BOOLEAN_OR) {
            return null;
        }
        $var = self::skipWhitespace($tokens, $or);
        if ($var === null || !is_array($tokens[$var]) || $tokens[$var][0] !== T_VARIABLE) {
            return null;
        }
        $arrow = self::skipWhitespace($tokens, $var);
        if ($arrow === null || !is_array($tokens[$arrow]) || $tokens[$arrow][0] !== T_OBJECT_OPERATOR) {
            return null;
        }
        $rune = self::skipWhitespace($tokens, $arrow);
        if (
            $rune === null
            || !is_array($tokens[$rune])
            || $tokens[$rune][0] !== T_STRING
            || $tokens[$rune][1] !== 'rune'
        ) {
            return null;
        }

        return $rune;
    }

    /**
     * Column-1 keys of the "Media playback" table in
     * docs/clients/console.md (single letters in backticks).
     *
     * @return list<string>
     */
    private static function mediaPlaybackTableKeys(): array
    {
        $doc = self::readRepoFile('docs/clients/console.md');
        $start = strpos($doc, self::CONSOLE_SECTION);
        if ($start === false) {
            throw new RuntimeException(
                'docs/clients/console.md no longer has a "' . self::CONSOLE_SECTION . '" section; '
                . 'relocate the player key table and update ' . self::class . ' in the same change.'
            );
        }

        $rest = substr($doc, $start + strlen(self::CONSOLE_SECTION));
        $break = preg_match('/^#{3,5} /m', $rest, $hit, PREG_OFFSET_CAPTURE);
        $section = $break === 1 ? substr($rest, 0, $hit[0][1]) : $rest;

        $keys = [];
        foreach (explode("\n", $section) as $line) {
            if (!str_starts_with($line, '|')) {
                continue;
            }
            $columnOne = explode('|', $line)[1];
            foreach (self::backtickLetters($columnOne) as $key) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Letters used on the "**In the player:**" line of README.md.
     *
     * @return list<string>
     */
    private static function readmePlayerLineKeys(): array
    {
        $doc = self::readRepoFile('README.md');
        $start = strpos($doc, self::README_MARKER);
        if ($start === false) {
            throw new RuntimeException(
                'README.md no longer carries "' . self::README_MARKER . '"; relocate the player key '
                . 'line and update ' . self::class . ' in the same change.'
            );
        }

        $rest = substr($doc, $start + strlen(self::README_MARKER));
        $end = strpos($rest, "\n\n");
        $line = $end === false ? $rest : substr($rest, 0, $end);

        return self::backtickLetters($line);
    }

    /**
     * The Status narrative blockquote of README.md: the line opened by
     * "> **Status:" through the last consecutive ">"-prefixed line (the
     * quote ends at the first line without the marker).
     */
    private static function readmeStatusNarrative(): string
    {
        $doc = self::readRepoFile('README.md');
        $start = strpos($doc, self::README_STATUS_MARKER);
        if ($start === false) {
            throw new RuntimeException(
                'README.md no longer opens a "' . self::README_STATUS_MARKER . '" Status blockquote; '
                . 'relocate the feature narrative and update ' . self::class . ' in the same change.'
            );
        }

        $lines = [];
        foreach (explode("\n", substr($doc, $start)) as $line) {
            if (!str_starts_with($line, '>')) {
                break;
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * The "## Overview" section of docs/clients/console.md: heading to
     * the next '## ' heading — the scope where the "**Key features:**"
     * list lives.
     */
    private static function consoleOverviewNarrative(): string
    {
        $doc = self::readRepoFile('docs/clients/console.md');
        $start = strpos($doc, self::CONSOLE_OVERVIEW_MARKER);
        if ($start === false) {
            throw new RuntimeException(
                'docs/clients/console.md no longer has a "' . self::CONSOLE_OVERVIEW_MARKER . '" section; '
                . 'relocate the Overview narrative and update ' . self::class . ' in the same change.'
            );
        }

        $rest = substr($doc, $start + strlen(self::CONSOLE_OVERVIEW_MARKER));
        $break = preg_match('/^## /m', $rest, $hit, PREG_OFFSET_CAPTURE);

        return $break === 1 ? substr($rest, 0, $hit[0][1]) : $rest;
    }

    /**
     * Single alphabetic characters wrapped in backticks, in order.
     *
     * @return list<string>
     */
    private static function backtickLetters(string $text): array
    {
        preg_match_all('/`([^`]+)`/', $text, $matches);

        return array_values(array_filter(
            $matches[1],
            static fn (string $span): bool => strlen($span) === 1 && ctype_alpha($span)
        ));
    }

    /**
     * Index of the next non-whitespace token after $from, or null at EOF.
     *
     * @param list<string|int|array{int,string,int}> $tokens
     */
    private static function skipWhitespace(array $tokens, int $from): ?int
    {
        $total = count($tokens);
        for ($p = $from + 1; $p < $total; $p++) {
            if (!is_array($tokens[$p]) || $tokens[$p][0] !== T_WHITESPACE) {
                return $p;
            }
        }

        return null;
    }

    private static function readRepoFile(string $relative): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relative;
        if (!is_file($path)) {
            throw new RuntimeException($relative . ' moved or was deleted; update ' . self::class . '.');
        }

        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read ' . $relative . '.');
        }

        return $contents;
    }
}
