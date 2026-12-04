<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * A tailed log payload, covering both server shapes:
 *
 *  - `GET /api/v1/admin/logs/tail?file=…` → `{file, lines, truncated}` (one file;
 *    `file` set, `files` empty).
 *  - `GET /api/v1/admin/logs/tail-all` → `{files, lines, truncated}` (every file
 *    pre-merged chronologically, each line prefixed with its source; `file` null,
 *    `files` populated).
 *
 * `lines` are already in display order; `truncated` is true when older lines were
 * dropped. Tolerant; immutable.
 */
final readonly class LogTail
{
    /**
     * @param list<string> $files the merged sources (all-tail) — empty for one file
     * @param list<string> $lines the tail lines, in display order
     */
    public function __construct(
        public ?string $file,
        public array $files,
        public array $lines,
        public bool $truncated,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            file: Coerce::nstr($data['file'] ?? null),
            files: array_map(self::scrub(...), Coerce::stringList($data['files'] ?? null)),
            lines: array_map(self::scrub(...), Coerce::stringList($data['lines'] ?? null)),
            truncated: Coerce::bool($data['truncated'] ?? false),
        );
    }

    /**
     * [S-admin-13, finding 019; widened S-admin-13b, r1 INFO decision row] The
     * belt's byte class, deliberately byte-level (no /u flag): /u makes a
     * subject that is not valid UTF-8 fail the whole replace — exactly the
     * mangled lines the belt exists for. Alternatives are ordered:
     *
     *  1. \xC2[\x80-\x9F] — a C1 codepoint (U+0080-U+009F) encoded as a UTF-8
     *     pair: CSI \xc2\x9b, the cursor-move introducer, is honored by any
     *     terminal in UTF-8 mode. C2 is never legal as a continuation byte
     *     (continuations are 80-BF), so the pair cannot live inside a
     *     different character and stripping it cannot cost collateral.
     *  2. The shelter branch consumes every well-formed 2-, 3- or 4-byte
     *     sequence and fails it with (*SKIP)(*FAIL), so real text passes
     *     untouched: continuation bytes legally fall in 0x80-0x9F all the time
     *     (U+1D11E is F0 9D 84 9E) and those bytes are not C1 in context. Lead
     *     ranges are disjoint, so a sequence can only match its own shape.
     *  3. The raw class — C0 except TAB/LF, DEL, and any 0x80-0x9F byte the
     *     shelter did not claim: unsheltered, 0x9B is the same cursor-move
     *     byte on a legacy 8-bit terminal, and in broken-sequence context
     *     nothing renderable is lost with it.
     */
    private const BELT_PATTERN = '/
          \xC2[\x80-\x9F]
        |(?:
            [\xF0-\xF4][\x80-\xBF]{3}
            |[\xE0-\xEF][\x80-\xBF]{2}
            |[\xC2-\xDF][\x80-\xBF]
        )(*SKIP)(*FAIL)
        |[\x00-\x08\x0B-\x1F\x7F\x80-\x9F]
    /x';

    /**
     * [S-admin-13, finding 019; widened S-admin-13b] Entry-point belt: fold CR
     * line endings to LF and run {@see self::BELT_PATTERN} — every C0 control
     * except TAB/LF, DEL, and the C1 class in both its UTF-8 pair form and its
     * raw-byte form — so a tailed line is safe-by-construction for any
     * consumer, while well-formed multibyte UTF-8 stays byte-identical. Coerce
     * already runs each entry through {@see \SugarCraft\Core\Util\Sanitize} on
     * the way in; this belt is deliberately redundant — log readers also
     * construct a LogTail through the public constructor, and the DTO must not
     * be the reason a terminal bell or a cursor-move byte reaches a frame.
     * Embedded LFs survive here (they are entry structure); the screen flattens
     * them to physical rows when paging [finding 037].
     */
    private static function scrub(string $line): string
    {
        $folded = str_replace(["\r\n", "\r"], "\n", $line);

        return preg_replace(self::BELT_PATTERN, '', $folded) ?? '';
    }
}
