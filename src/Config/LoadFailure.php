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
     */
    public function message(): string
    {
        return Lang::t($this->code->value, $this->params);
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
