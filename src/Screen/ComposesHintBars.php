<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Ui\Help;

/**
 * State-composed hint bar for the list screens that carry a delete-confirm
 * frame and the playlist/collection create flow [phlix-console-screens-057]
 * (S-screens-21 fix1: the Collections/Playlists twin pair was extracted from
 * two byte-identical copies into this single source — the body is verbatim,
 * only its location changed, exactly as the M37 concern batch did).
 *
 * The hint row names ONLY affordances the CURRENT state arms: the empty and
 * loading list frames never advertise 'd  delete' or the navigation keys,
 * the delete-confirm frame carries the single armed Escape key, and the
 * create overlay bars per phase (transport keys are inert while the library
 * fetch or the POST is in flight — those frames print an empty bar).
 *
 * The all-live list frame returns the host's HINT literal byte-identically —
 * the docs census (CollectionsClaimsDocsTest) parses that constant from the
 * SCREEN source, so the constants stay declared by the host and composition
 * is runtime-only.
 *
 * The host declares `private ?string $error`, `private $pendingDelete`,
 * `private ?PlaylistCreateState $pendingCreate`, `private array $items`,
 * `private bool $loading`, and the HINT constant; single source is pinned by
 * {@see \Phlix\Console\Tests\Unit\Screen\ScreenConcernSingleSourceTest}.
 * [S-shell-014] the failed-load bar composes at runtime from the catalog-
 * backed {@see Help::retry()} / {@see Help::backDual()} accessors — the
 * retired ERROR_HINT constant could not call the catalog from const context.
 */
trait ComposesHintBars
{
    private function hintBar(): string
    {
        if ($this->error !== null) {
            return $this->renderErrorHint();
        }

        if ($this->pendingDelete !== null) {
            // The confirm frame arms exactly one key: Escape unwinds it. The
            // typed 'delete' confirmation is spelled by the prompt line, and
            // q is NOT a cancel here (handleDeleteConfirmKey accumulates it).
            return Help::cancel();
        }

        if ($this->pendingCreate !== null) {
            return $this->createHintBar($this->pendingCreate);
        }

        [$allLive, $live] = Help::segments([
            [Help::backDual(), true],
            ['↑↓  navigate', count($this->items) >= 2],
            ['↵  open', $this->items !== []],
            ['d  delete', $this->items !== []],
            ['n  new', !$this->loading],
        ]);

        if ($allLive) {
            return self::HINT;
        }

        return $live;
    }

    /**
     * The failed-load bar: retry plus the dual back pair, composed from the
     * catalog-backed vocabulary accessors [S-shell-014 — the retired
     * `Help::RETRY . ENTRY_GAP . Help::BACK_DUAL` ERROR_HINT constant could
     * not stay a constant once the words rode the catalogs; en renders the
     * same bytes the constant printed].
     */
    private function renderErrorHint(): string
    {
        return Help::retry() . Help::ENTRY_GAP . Help::backDual();
    }

    /**
     * The create flow arms per-phase keys only: transport keys are inert while
     * the POST is in flight, so those frames carry an empty bar rather than
     * advertising dead letters [phlix-console-screens-057].
     */
    private function createHintBar(PlaylistCreateState $create): string
    {
        if (
            $create->phase === PlaylistCreateState::PHASE_LOADING
            || $create->phase === PlaylistCreateState::PHASE_SUBMIT
        ) {
            return '';
        }

        $entries = [];

        if ($create->phase === PlaylistCreateState::PHASE_LIBRARY) {
            if (count($create->libraries) >= 2) {
                $entries[] = ['key' => '↑↓', 'label' => 'choose'];
            }

            if ($create->libraries !== []) {
                // Enter advances the picked library to the name step — the
                // same spelling the overlay's own hint line uses.
                $entries[] = ['key' => Help::ENTER, 'label' => 'name'];
            }

            // Escape tears the whole create flow down.
            $entries[] = ['key' => 'Esc', 'label' => 'cancel'];
        } else {
            // PHASE_NAME: submit is gated on a typed name and a picked library.
            if ($create->name !== '' && $create->libraryId() !== '') {
                $entries[] = ['key' => Help::ENTER, 'label' => 'create'];
            }

            // Escape unwinds one step, back to the library picker.
            $entries[] = ['key' => 'Esc', 'label' => 'back'];
        }

        return Help::bar($entries);
    }
}
