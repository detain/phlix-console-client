<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Config;

use Phlix\Console\I18n\Lang;

/**
 * One load failure: a machine code plus the parameters its sentence needs.
 *
 * [review console__shell #015] Pairs with {@see LoadErrorCode}. The payload
 * holds NO prose — Config and TokenStore stay locale-free — and every display
 * seam (boot toast band, setup wizard, `phlix doctor`) renders through
 * {@see message()} at the moment the user sees it, so a German user reads
 * German even though the failure was minted in the data layer.
 */
final readonly class LoadFailure
{
    /**
     * @param array<string, scalar> $params interpolation parameters for the
     *                                       code's catalog sentence (path,
     *                                       reason, keys, count — the code
     *                                       decides which its sentence uses)
     */
    public function __construct(
        public LoadErrorCode $code,
        public array $params = [],
    ) {
    }

    /**
     * The user's-locale sentence for this failure, rendered at display time.
     *
     * [S-shell-030] A count-bearing failure renders its catalog's _one/_many
     * pair (CLDR plural arms, same shape as boot.revocation_pending_*): the
     * producer's count selects the arm — '1 saved token entry was …' never
     * again renders as '1 saved token entries were …' — and the machine code
     * stays the base key, so doctor and tests keep citing one stable name.
     * Codes whose sentence carries no count render the base key unchanged.
     */
    public function message(): string
    {
        $key = $this->code->value;
        if (array_key_exists('count', $this->params)) {
            $key .= ((int) $this->params['count']) === 1 ? '_one' : '_many';
        }

        return Lang::t($key, $this->params);
    }

    /**
     * The stable machine identifier (the catalog key itself), for CLI
     * diagnostics — the doctor leads with it so the diagnosis survives a
     * terminal whose locale has no catalog.
     */
    public function machineCode(): string
    {
        return $this->code->value;
    }
}
