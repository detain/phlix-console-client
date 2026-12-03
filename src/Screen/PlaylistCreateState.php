<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use SugarCraft\Core\Util\Width;

/**
 * Immutable state for the playlist-creation flow that the Playlists and
 * Collections screens arm with `n` [S-console-once-14b].
 *
 * The flow is a three-step walk — pick a library, type a name, POST
 * /api/v1/playlists — shared verbatim by both list screens, mirroring
 * the pendingDelete accumulation law: modifier-free characters only
 * [M-CONSOLE-65], and the name is capped so the prompt cannot outgrow
 * the frame.
 */
final readonly class PlaylistCreateState
{
    public const PHASE_LOADING = 'loading';
    public const PHASE_LIBRARY = 'library';
    public const PHASE_NAME = 'name';
    public const PHASE_SUBMIT = 'submit';

    /** Upper bound in display cells, so CJK input is bounded honestly. */
    private const MAX_NAME_CELLS = 60;

    /**
     * @param self::PHASE_* $phase
     * @param list<array{id: string, name: string}> $libraries
     */
    public function __construct(
        public string $phase,
        public array $libraries = [],
        public int $libraryIndex = 0,
        public string $name = '',
    ) {
    }

    public static function loading(): self
    {
        return new self(self::PHASE_LOADING);
    }

    /** @param list<array{id: string, name: string}> $libraries */
    public function withLibraries(array $libraries): self
    {
        return new self(self::PHASE_LIBRARY, $libraries, 0, $this->name);
    }

    public function nextLibrary(): self
    {
        if ($this->libraries === []) {
            return $this;
        }

        return new self($this->phase, $this->libraries, ($this->libraryIndex + 1) % count($this->libraries), $this->name);
    }

    public function prevLibrary(): self
    {
        if ($this->libraries === []) {
            return $this;
        }

        $count = count($this->libraries);

        return new self($this->phase, $this->libraries, ($this->libraryIndex - 1 + $count) % $count, $this->name);
    }

    public function toNamePhase(): self
    {
        return new self(self::PHASE_NAME, $this->libraries, $this->libraryIndex, $this->name);
    }

    public function toLibraryPhase(): self
    {
        return new self(self::PHASE_LIBRARY, $this->libraries, $this->libraryIndex, $this->name);
    }

    public function toSubmitPhase(): self
    {
        return new self(self::PHASE_SUBMIT, $this->libraries, $this->libraryIndex, $this->name);
    }

    public function withNameTyped(string $rune): self
    {
        if ($rune === '') {
            return $this;
        }

        $next = $this->name . $rune;
        if (Width::string($next) > self::MAX_NAME_CELLS) {
            return $this;
        }

        return new self($this->phase, $this->libraries, $this->libraryIndex, $next);
    }

    public function backspace(): self
    {
        if ($this->name === '') {
            return $this;
        }

        // Cut the last codepoint, never a raw byte [S-console-once-14b].
        $codes = preg_split('//u', $this->name, -1, PREG_SPLIT_NO_EMPTY);
        if ($codes === false) {
            return $this;
        }
        array_pop($codes);

        return new self($this->phase, $this->libraries, $this->libraryIndex, implode('', $codes));
    }

    public function libraryId(): string
    {
        return (string) ($this->libraries[$this->libraryIndex]['id'] ?? '');
    }

    public function libraryName(): string
    {
        return (string) ($this->libraries[$this->libraryIndex]['name'] ?? '');
    }
}
