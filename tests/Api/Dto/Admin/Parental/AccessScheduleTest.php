<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin\Parental;

use Phlix\Console\Api\Dto\Admin\Parental\AccessSchedule;
use PHPUnit\Framework\TestCase;

final class AccessScheduleTest extends TestCase
{
    public function testFromArrayMapsAllFields(): void
    {
        $schedule = AccessSchedule::fromArray([
            'id' => 1,
            'profile_id' => 'prof-5',
            'name' => 'Weekend Nights',
            'start_time' => '18:00:00',
            'end_time' => '22:00:00',
            'days_of_week' => ['sat', 'sun'],
            'is_active' => true,
        ]);

        self::assertSame(1, $schedule->id);
        self::assertSame('prof-5', $schedule->profileId);
        self::assertSame('Weekend Nights', $schedule->name);
        self::assertSame('18:00:00', $schedule->startTime);
        self::assertSame('22:00:00', $schedule->endTime);
        self::assertSame(['sat', 'sun'], $schedule->daysOfWeek);
        self::assertTrue($schedule->isActive);
    }

    public function testFromArrayDefaults(): void
    {
        $schedule = AccessSchedule::fromArray([]);

        self::assertSame(0, $schedule->id);
        self::assertSame('', $schedule->profileId);
        self::assertSame('', $schedule->name);
        self::assertSame('00:00:00', $schedule->startTime);
        self::assertSame('23:59:59', $schedule->endTime);
        self::assertSame([], $schedule->daysOfWeek);
        self::assertTrue($schedule->isActive);
    }

    /**
     * M-CONSOLE-33 law change: days route through Coerce::stringList (neutralise
     * at ingest — sugar-forms Input has no render sanitizer). Scalars coerce
     * (123 → '123' survives as text); null/false/non-scalars fold away — the
     * old is_string gate that dropped them silently is the bypass shape.
     */
    public function testFromArrayCoercesScalarDaysAndDropsNonScalars(): void
    {
        $schedule = AccessSchedule::fromArray([
            'days_of_week' => ['mon', null, false, 'tue', 123, 'wed'],
        ]);

        self::assertSame(['mon', 'tue', '123', 'wed'], $schedule->daysOfWeek);
    }

    public function testFromArrayHandlesNonArrayDays(): void
    {
        $schedule = AccessSchedule::fromArray([
            'days_of_week' => 'not-an-array',
        ]);

        self::assertSame([], $schedule->daysOfWeek);
    }

    public function testToArrayReturnsAllFields(): void
    {
        $schedule = new AccessSchedule(
            id: 2,
            profileId: 'prof-10',
            name: 'After School',
            startTime: '15:00:00',
            endTime: '20:00:00',
            daysOfWeek: ['mon', 'tue', 'wed', 'thu', 'fri'],
            isActive: false,
        );

        $arr = $schedule->toArray();

        self::assertSame(2, $arr['id']);
        self::assertSame('prof-10', $arr['profile_id']);
        self::assertSame('After School', $arr['name']);
        self::assertSame('15:00:00', $arr['start_time']);
        self::assertSame('20:00:00', $arr['end_time']);
        self::assertSame(['mon', 'tue', 'wed', 'thu', 'fri'], $arr['days_of_week']);
        self::assertFalse($arr['is_active']);
    }

    public function testValidDaysConstant(): void
    {
        self::assertSame(
            ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'],
            AccessSchedule::VALID_DAYS
        );
    }

    public function testListFromArraySkipsNonArrayRows(): void
    {
        $rows = AccessSchedule::listFromArray([
            ['id' => 1, 'name' => 'Weekend Nights'],
            'garbage',
            ['id' => 2, 'name' => 'After School'],
        ]);

        self::assertCount(2, $rows);
        self::assertContainsOnlyInstancesOf(AccessSchedule::class, $rows);
        self::assertSame(1, $rows[0]->id);
        self::assertSame('After School', $rows[1]->name);
    }

    public function testListFromArrayToleratesScalarInput(): void
    {
        self::assertSame([], AccessSchedule::listFromArray('nope'));
    }
}
