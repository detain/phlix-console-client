<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

/**
 * Immutable hub pairing wizard state machine. Tracks the phase, user input
 * buffer and claim details. Failures never park the wizard in a phase of
 * their own: the screen closes it and toasts the reason. The poll countdown
 * is NOT wizard state — the screen's {@see \Phlix\Console\Ui\Poll} owns the
 * live budget the timer decrements [review console-admin-030].
 *
 * @readonly
 */
final readonly class PairingWizard
{
    // Phase constants
    private const PHASE_IDLE = 0;
    private const PHASE_WAITING_FOR_URL = 1;
    private const PHASE_POLLING = 3;

    private function __construct(
        private int $phase,
        private string $inputBuffer,
        private string $claimCode,
        private string $claimId,
        private string $hubUrl,
    ) {
    }

    public static function idle(): self
    {
        return new self(self::PHASE_IDLE, '', '', '', '');
    }

    public static function waitingForUrl(): self
    {
        return new self(self::PHASE_WAITING_FOR_URL, '', '', '', '');
    }

    /**
     * @param string $claimCode Human-readable claim code (e.g. "ABCD-1234")
     * @param string $claimId   Opaque claim ID for polling
     * @param string $hubUrl    The hub base URL
     */
    public static function showingCode(string $claimCode, string $claimId, string $hubUrl): self
    {
        return new self(self::PHASE_POLLING, '', $claimCode, $claimId, $hubUrl);
    }

    public function phase(): int
    {
        return $this->phase;
    }

    public function inputBuffer(): string
    {
        return $this->inputBuffer;
    }

    public function claimCode(): string
    {
        return $this->claimCode;
    }

    public function claimId(): string
    {
        return $this->claimId;
    }

    public function hubUrl(): string
    {
        return $this->hubUrl;
    }

    public function isIdle(): bool
    {
        return $this->phase === self::PHASE_IDLE;
    }

    public function isWaitingForUrl(): bool
    {
        return $this->phase === self::PHASE_WAITING_FOR_URL;
    }

    /** Append a character to the URL input buffer. */
    public function appendChar(string $char): self
    {
        return new self(
            $this->phase,
            $this->inputBuffer . $char,
            $this->claimCode,
            $this->claimId,
            $this->hubUrl,
        );
    }

    // Phase query helpers (for use in statusLine / hint)
    public function isPolling(): bool
    {
        return $this->phase === self::PHASE_POLLING;
    }
}
