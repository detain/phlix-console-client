<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin\Parental;

use Phlix\Console\Api\Dto\Coerce;

/**
 * Days of the week used in access schedules.
 *
 * `days_of_week` is server-sourced text, so it is neutralised at parse via
 * {@see Coerce::stringList()} (C22 "neutralize at ingest" law): the parental
 * screen echoes the list into a sugar-forms `Input::withValue()` prefill, and
 * sugar-forms Input has NO render-boundary sanitizer (unlike sugar-table
 * cells) — a raw day string carrying ESC/CSI sequences paints straight
 * through `Input::view()` (reproduced live in review console__tuispec,
 * M-CONSOLE-33__r1).
 */
final readonly class AccessSchedule
{
    public const VALID_DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /**
     * @param list<string> $daysOfWeek
     */
    public function __construct(
        public int $id,
        // S325b: CHAR(36) UUID string per @phlix/contracts v0.4.4 (S234) — the
        // old `int` typing collapsed every real profile id to 0.
        public string $profileId,
        public string $name,
        public string $startTime,
        public string $endTime,
        public array $daysOfWeek,
        public bool $isActive,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: Coerce::int($data['id'] ?? 0),
            profileId: Coerce::str($data['profile_id'] ?? ''),
            name: Coerce::str($data['name'] ?? ''),
            startTime: Coerce::str($data['start_time'] ?? '00:00:00'),
            endTime: Coerce::str($data['end_time'] ?? '23:59:59'),
            daysOfWeek: Coerce::stringList($data['days_of_week'] ?? null),
            isActive: Coerce::bool($data['is_active'] ?? true),
        );
    }

    /**
     * Decode the parental schedules rail's stripped list into schedule rows.
     *
     * @return list<self>
     */
    public static function listFromArray(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $row) {
            if (is_array($row)) {
                $out[] = self::fromArray($row);
            }
        }

        return $out;
    }

    /**
     * @return array{id: int, profile_id: string, name: string, start_time: string, end_time: string, days_of_week: list<string>, is_active: bool}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'profile_id' => $this->profileId,
            'name' => $this->name,
            'start_time' => $this->startTime,
            'end_time' => $this->endTime,
            'days_of_week' => $this->daysOfWeek,
            'is_active' => $this->isActive,
        ];
    }
}
