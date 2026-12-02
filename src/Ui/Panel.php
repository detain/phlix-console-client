<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

/**
 * The client's single titled-panel renderer.
 *
 * AdminDashboardScreen and AdminMetricsScreen each carried a private static
 * panel() with byte-identical bodies apart from one defensive branch: the
 * metrics twin returned '' for an empty line list so its body()'s
 * array_filter could drop the whole section. Every live call site on both
 * screens passes at least one line — empty data renders an explicit
 * placeholder row at the call site — so the twins agreed everywhere it
 * mattered. The fold keeps the stricter guard: zero lines render nothing.
 */
final class Panel
{
    /**
     * A titled panel: the heading, then each line indented two further
     * spaces. An empty line list renders nothing ('').
     *
     * @param list<string> $lines
     */
    public static function titled(string $title, array $lines): string
    {
        if ($lines === []) {
            return '';
        }

        $out = '  ' . $title;
        foreach ($lines as $line) {
            $out .= "\n    " . $line;
        }

        return $out;
    }
}
