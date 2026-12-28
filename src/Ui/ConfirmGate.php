<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use Phlix\Console\I18n\Lang;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Style\Style;

/**
 * THE canonical destructive-confirm gate [review phlix-console-admin-024].
 *
 * One immutable VO plus one key-driven state machine replaces the three
 * hand-rolled screen dialects (y/n, type-and-autofire, type-and-Enter-submit)
 * and the near-identical per-screen confirm VOs (the PendingAction family)
 * that this gate replaces.
 *
 * MIGRATION CENSUS [review console-shell-034, S-shell-035]: the replacement is
 * NOT complete. Fourteen screens route through this gate — thirteen host the
 * armed slot via {@see \Phlix\Console\Screen\HostsConfirmGate} and
 * AdminDuplicatesScreen holds the field directly — but three media VOs still
 * hand-roll the typed-word machine —
 * {@see \Phlix\Console\Screen\CollectionPendingAction},
 * {@see \Phlix\Console\Screen\PlaylistPendingAction} and
 * {@see \Phlix\Console\Screen\HistoryClearPendingAction} — each with its own
 * `word()` / `isConfirmed()` / `withTyped()` and none of this gate's
 * backspace, stray-key, mismatch-sentence or chord-rejection arms. They are
 * kept-local pending the in-repo lift recorded as L-11 in
 * docs/dev/upstream-lifts.md, and each carries a pointer here; the
 * duplication is intentional and census-visible, not a silent fork.
 *
 * A screen arms a gate (via the factories below), renders {@see self::prompt()}
 * (or the pieces), and funnels every key while armed through
 * {@see self::handleKey()} — the screens keep only their fire/cancel policies.
 *
 * Baked-in semantics inherited from the shipped prereqs:
 *  - the confirm word is FIXED APP TEXT [review phlix-console-admin-004],
 *    never server data, and isConfirmed() keeps the non-empty belt;
 *  - the word renders single-quoted and bolded [reviews phlix-console-admin-054,
 *    CU-030] with the `Type 'word'` adjacency the grammar tests assert;
 *  - canonical grammar is consequence → instruction → live echo [reviews
 *    phlix-console-admin-020, phlix-console-admin-029]; a mistyped Enter-submit
 *    names the expected token via {@see self::mismatchSentence()};
 *  - ctrl/alt chords carry commands, never text [M-CONSOLE-65 / CONSOLIDATED
 *    M16]: handleKey() ignores modifier chords outright;
 *  - the typed budget bills DISPLAY CELLS of the fixed word
 *    [review console__screens-055] unless the site pins a CODEPOINT ceiling
 *    [M-CONSOLE-67] via the codepointBudget parameter;
 *  - the (y/n) suffix and the typed instruction prose resolve through the
 *    catalogs [review console-admin-047] — English renders byte-identically
 *    to the absorbed dialects, and no locale ever sees fixed-English
 *    affordance prose.
 *
 * GRAMMAR LAW [S-cadmin-009 / review console-admin-014] — one grammar, no
 * per-screen dials; the drift this law cures was three screens each picking
 * their own stray/backspace posture:
 *  - PRECEDENCE: while a gate is armed it owns the keys. A screen must route
 *    every KeyMsg through {@see self::handleKey()} BEFORE any of its own
 *    bindings, back navigation (Esc/q) included; the gate's cancel arm is
 *    the path, not a belt.
 *  - STRAY: in MODE_YESNO a key that is neither y nor n/Esc is ignored — the
 *    gate stays armed and no request is ever issued on a stray key.
 *  - BACKSPACE: every MODE_TYPED gate (auto-fire and Enter-submit alike)
 *    edits its buffer with Backspace — one mistype never strands the
 *    operator; Esc still disarms.
 */
final readonly class ConfirmGate
{
    /** Confirmed by pressing y; cancelled by n/Esc. */
    public const MODE_YESNO = 'yesno';

    /** Confirmed by typing the fixed word — auto-fires, or submits on Enter. */
    public const MODE_TYPED = 'typed';

    /**
     * @param string      $mode            self::MODE_YESNO | self::MODE_TYPED
     * @param string      $label           what was armed (e.g. 'delete', 'restore') — the screen's action token
     * @param string      $question        the consequence sentence: verb + object + consequence [review phlix-console-admin-020]
     * @param mixed       $payload         the screen's operand (DTO, id, or composite token) the fire closure reads
     * @param string|null $word            MODE_TYPED: the fixed app confirmation word [review phlix-console-admin-004]
     * @param string      $typed           MODE_TYPED: characters typed so far
     * @param bool        $requiresEnter   MODE_TYPED: submit with Enter (restart/update posture) instead of auto-firing on the exact word
     * @param int|null    $codepointBudget MODE_TYPED: codepoint ceiling on the buffer [M-CONSOLE-67]; null bills display cells of the word instead [review console__screens-055]
     */
    public function __construct(
        public string $mode,
        public string $label,
        public string $question,
        public mixed $payload,
        public ?string $word = null,
        public string $typed = '',
        public bool $requiresEnter = false,
        public ?int $codepointBudget = null,
    ) {
        if ($mode !== self::MODE_YESNO && $mode !== self::MODE_TYPED) {
            throw new \LogicException("ConfirmGate: unknown mode '{$mode}'");
        }

        if ($mode === self::MODE_YESNO) {
            if ($word !== null || $requiresEnter || $codepointBudget !== null) {
                throw new \LogicException('ConfirmGate: a (y/n) gate carries no typed-word state');
            }

            return;
        }

        // A typed gate without a fixed word is the self-confirming bug class
        // [review phlix-console-admin-004] made unrepresentable.
        if ($word === null || $word === '') {
            throw new \LogicException('ConfirmGate: a typed gate needs its fixed app word');
        }
        if ($codepointBudget !== null && $codepointBudget < mb_strlen($word, 'UTF-8')) {
            throw new \LogicException("ConfirmGate: the codepoint budget would make the word untypeable");
        }
    }

    /**
     * Arm a lightweight (y/n) confirmation.
     *
     * A stray key is ignored under the single stray policy [S-cadmin-009]:
     * the gate stays armed and no request is ever issued on it.
     *
     * @param mixed $payload the operand the screen's fire closure reads
     */
    public static function yesNo(string $label, string $question, mixed $payload): self
    {
        return new self(
            mode: self::MODE_YESNO,
            label: $label,
            question: $question,
            payload: $payload,
        );
    }

    /**
     * Arm a typed confirmation that fires the instant the exact word lands —
     * the destructive-word family (merge / delete-all / restore).
     *
     * Backspace edits the buffer under the single backspace policy
     * [S-cadmin-009 / review phlix-console-admin-050] — one mistype never
     * strands the operator.
     *
     * @param int|null $codepointBudget ceiling for sites pinned to codepoint math [M-CONSOLE-67]; null bills the word's display cells
     */
    public static function typedAutoFire(
        string $label,
        string $question,
        mixed $payload,
        string $word,
        ?int $codepointBudget = null,
    ): self {
        return new self(
            mode: self::MODE_TYPED,
            label: $label,
            question: $question,
            payload: $payload,
            word: $word,
            codepointBudget: $codepointBudget,
        );
    }

    /**
     * Arm a typed confirmation submitted with Enter — the restart/update
     * posture; the instruction prose says `and press Enter` [CU-030] and a
     * wrong-word Enter routes to the screen's mismatch policy.
     *
     * @param int|null $codepointBudget ceiling for sites pinned to codepoint math [M-CONSOLE-67]
     */
    public static function typedEnter(
        string $label,
        string $question,
        mixed $payload,
        string $word,
        ?int $codepointBudget = null,
    ): self {
        return new self(
            mode: self::MODE_TYPED,
            label: $label,
            question: $question,
            payload: $payload,
            word: $word,
            requiresEnter: true,
            codepointBudget: $codepointBudget,
        );
    }

    /**
     * The confirm instruction, bold-wrapped fixed word [review
     * phlix-console-admin-054]; Enter-submit gates say so in the prose. The
     * prose itself resolves through the catalogs [review console-admin-047] —
     * English renders byte-identically to the absorbed dialects.
     * MODE_TYPED only — fails loud otherwise.
     */
    public function instruction(): string
    {
        $word = $this->word;
        if ($word === null || $word === '') {
            throw new \LogicException('ConfirmGate: only a typed gate has a confirm instruction');
        }

        return Lang::t(
            $this->requiresEnter ? 'confirm.type_and_enter' : 'confirm.type',
            ['word' => Style::new()->bold()->render("'{$word}'")],
        );
    }

    /**
     * The full status-line prompt: consequence → instruction → live echo
     * [reviews phlix-console-admin-020, phlix-console-admin-029]. The (y/n)
     * suffix resolves through the catalogs [review console-admin-047] and the
     * `: {typed}` tail is byte-identical to the dialects this gate absorbs.
     */
    public function prompt(): string
    {
        if ($this->mode === self::MODE_YESNO) {
            return $this->question . Lang::t('confirm.yn_suffix');
        }

        return $this->question . ' ' . $this->instruction() . ': ' . $this->typed;
    }

    /**
     * The mistype refusal sentence naming the expected token [review
     * phlix-console-admin-029] — the canonical `That didn't match 'x'.
     * Nothing was done.` both Enter-submit screens converged on, resolved
     * through the catalogs [review console-admin-047].
     */
    public function mismatchSentence(): string
    {
        $word = $this->word;
        if ($word === null || $word === '') {
            throw new \LogicException('ConfirmGate: only a typed gate has a mistype sentence');
        }

        return Lang::t('confirm.mismatch', ['word' => $word]);
    }

    /** The exact-word test, with the non-empty belt [review phlix-console-admin-004]. */
    public function isConfirmed(): bool
    {
        return $this->typed !== '' && $this->word !== null && $this->typed === $this->word;
    }

    /**
     * With one more typed character, capped by the gate's budget law — an
     * overshoot keeps the current buffer (the prefix freezes, never corrupts).
     */
    public function withTyped(string $char): self
    {
        if ($this->mode !== self::MODE_TYPED) {
            throw new \LogicException('ConfirmGate: a (y/n) gate has no typed buffer');
        }

        $next = $this->typed . $char;
        $overBudget = $this->codepointBudget !== null
            ? mb_strlen($next, 'UTF-8') > $this->codepointBudget
            : DisplayCells::string($next) > DisplayCells::string($this->word ?? '');

        return $overBudget ? $this : $this->withBuffer($next);
    }

    /**
     * One backspace cut, by pinned-encoding codepoint so a wide rune leaves in
     * one press [review phlix-console-admin-050]; no-op on an empty buffer.
     */
    public function withBackspace(): self
    {
        if ($this->mode !== self::MODE_TYPED) {
            throw new \LogicException('ConfirmGate: a (y/n) gate has no typed buffer');
        }

        $length = mb_strlen($this->typed, 'UTF-8');

        return $this->withBuffer(mb_substr($this->typed, 0, max(0, $length - 1), 'UTF-8'));
    }

    /** The same gate with its buffer emptied (a mistyped submit starts fresh). */
    public function withBufferCleared(): self
    {
        return $this->withBuffer('');
    }

    /**
     * THE single confirm state machine [review phlix-console-admin-024].
     * Routes one keypress; returns the screen's own handler result, or null
     * when the key is outside the gate (the screen holds its stay-put posture).
     *
     * @template T
     * @param \Closure(self): T          $onFire     the destructive action, with the confirming gate
     * @param \Closure(): T              $onCancel   disarm (Esc or n; a stray key is ignored and the gate stays armed)
     * @param \Closure(self): T          $onTyped    buffer grew without completing (or a backspace edit)
     * @param (\Closure(self): T)|null   $onMismatch Enter-submit with a wrong (possibly empty) buffer — receives the cleared gate; required for such gates
     *
     * @return T|null
     */
    public function handleKey(
        KeyMsg $msg,
        \Closure $onFire,
        \Closure $onCancel,
        \Closure $onTyped,
        ?\Closure $onMismatch = null,
    ): mixed {
        if ($this->mode === self::MODE_YESNO) {
            if ($msg->type === KeyType::Char && $msg->rune === 'y') {
                return $onFire($this);
            }
            if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'n')) {
                return $onCancel();
            }

            // Single stray policy [S-cadmin-009]: anything else is ignored —
            // the gate stays armed and no request is ever issued on a stray.
            return null;
        }

        if ($msg->type === KeyType::Escape) {
            return $onCancel();
        }

        if ($this->requiresEnter) {
            if ($msg->type === KeyType::Enter) {
                if ($this->isConfirmed()) {
                    return $onFire($this);
                }
                if ($onMismatch === null) {
                    throw new \LogicException('ConfirmGate: an Enter-submit gate needs a mismatch policy');
                }

                return $onMismatch($this->withBufferCleared());
            }

            // Modifier-free typing only [M-CONSOLE-65 / CONSOLIDATED M16].
            if ($msg->type === KeyType::Char && $msg->rune !== '' && !$msg->ctrl && !$msg->alt) {
                return $onTyped($this->withTyped($msg->rune));
            }

            // Enter-submit gates edit too [S-cadmin-009]: one mistype never
            // strands the operator.
            if ($msg->type === KeyType::Backspace && !$msg->ctrl && !$msg->alt) {
                return $onTyped($this->withBackspace());
            }

            return null;
        }

        if ($msg->type === KeyType::Char && $msg->rune !== '' && !$msg->ctrl && !$msg->alt) {
            $next = $this->withTyped($msg->rune);

            return $next->isConfirmed() ? $onFire($next) : $onTyped($next);
        }

        // Single backspace policy [S-cadmin-009]: every typed gate edits.
        if ($msg->type === KeyType::Backspace && !$msg->ctrl && !$msg->alt) {
            return $onTyped($this->withBackspace());
        }

        return null;
    }

    /** Clone-with for the immutable buffer (the constructor guards still pass). */
    private function withBuffer(string $typed): self
    {
        return new self(
            mode: $this->mode,
            label: $this->label,
            question: $this->question,
            payload: $this->payload,
            word: $this->word,
            typed: $typed,
            requiresEnter: $this->requiresEnter,
            codepointBudget: $this->codepointBudget,
        );
    }
}
