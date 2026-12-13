<?php

namespace App\Services;

use App\Models\EmployeeProfile;
use Carbon\Carbon;

class WorkingDayCalculator
{
    public const SCHEDULE_OFFICE = 'office';

    public const SCHEDULE_SHIFT = 'shift';

    /** @var list<int> */
    public const OFFICE_ISO_DAYS = [1, 2, 3, 4, 5];

    /**
     * Determine whether an employee follows a fixed Mon–Fri office schedule
     * or a 6-working-day shift schedule with 1 rotating day off (store & event).
     *
     * Priority:
     * 1. Assigned store/location type (`stores.type`):
     *    - `store` or `event` -> shift
     *    - `head_office` -> office
     * 2. Fallback to `job_information.work_location` when no store is assigned:
     *    - `store` or `event` -> shift
     *    - `office`, `remote`, or other -> office
     */
    public function resolveScheduleType(EmployeeProfile $employee): string
    {
        $employee->loadMissing('jobInformation.store');
        $jobInfo = $employee->jobInformation;

        $storeType = strtolower(trim((string) ($jobInfo?->store?->type ?? '')));
        if (in_array($storeType, ['store', 'event'], true)) {
            return self::SCHEDULE_SHIFT;
        }
        if ($storeType === 'head_office') {
            return self::SCHEDULE_OFFICE;
        }

        $rawWorkLoc = $jobInfo?->work_location;
        $workLoc = $rawWorkLoc instanceof \BackedEnum
            ? strtolower((string) $rawWorkLoc->value)
            : strtolower(trim((string) ($rawWorkLoc ?? 'office')));

        if (in_array($workLoc, ['store', 'event'], true)) {
            return self::SCHEDULE_SHIFT;
        }

        return self::SCHEDULE_OFFICE;
    }

    public function isShiftStaff(EmployeeProfile $employee): bool
    {
        return $this->resolveScheduleType($employee) === self::SCHEDULE_SHIFT;
    }

    /**
     * Fixed ISO weekdays for office staff; all 7 days are potentially scheduled for shift staff.
     *
     * @return list<int>
     */
    public function getIsoWorkingDays(EmployeeProfile $employee): array
    {
        return $this->isShiftStaff($employee)
            ? [1, 2, 3, 4, 5, 6, 7]
            : self::OFFICE_ISO_DAYS;
    }

    /**
     * Rotating day-off quota for a span of $calendarDays:
     * Jatah Libur = ceil($calendarDays / 7)
     */
    public function countShiftOffDays(int $calendarDays): int
    {
        if ($calendarDays <= 0) {
            return 0;
        }

        return (int) ceil($calendarDays / 7);
    }

    /**
     * Working days quota for shift staff (store & event) in a span of $calendarDays:
     * Hari Kerja = $calendarDays - ceil($calendarDays / 7)
     * Examples: 31 -> 26, 30 -> 25, 7 -> 6.
     */
    public function countShiftWorkingDays(int $calendarDays): int
    {
        if ($calendarDays <= 0) {
            return 0;
        }

        return max(0, $calendarDays - $this->countShiftOffDays($calendarDays));
    }

    /**
     * Count working days in [startDate, endDate] inclusive for an employee.
     */
    public function countWorkingDaysInRange(EmployeeProfile $employee, Carbon $startDate, Carbon $endDate): int
    {
        $start = $startDate->copy()->startOfDay();
        $end = $endDate->copy()->startOfDay();

        if ($start->gt($end)) {
            return 0;
        }

        if ($this->isShiftStaff($employee)) {
            $calendarDays = (int) $start->diffInDays($end) + 1;

            return $this->countShiftWorkingDays($calendarDays);
        }

        $count = 0;
        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            if (in_array($cursor->dayOfWeekIso, self::OFFICE_ISO_DAYS, true)) {
                $count++;
            }
            $cursor->addDay();
        }

        return $count;
    }

    /**
     * Count leave days deducted for a leave request [startDate, endDate] inclusive.
     * - Office: Mon–Fri working days within the range.
     * - Shift (store/event): calendar days minus ceil(days / 7) for spans >= 7 days
     *   (e.g. 7 calendar days -> 6 leave days), or exact calendar days for short spans (1–6 days).
     */
    public function countLeaveDays(EmployeeProfile $employee, Carbon $startDate, Carbon $endDate): int
    {
        $start = $startDate->copy()->startOfDay();
        $end = $endDate->copy()->startOfDay();

        if ($start->gt($end)) {
            return 0;
        }

        if ($this->isShiftStaff($employee)) {
            $calendarDays = (int) $start->diffInDays($end) + 1;
            if ($calendarDays < 7) {
                return $calendarDays;
            }

            return max(1, $calendarDays - $this->countShiftOffDays($calendarDays));
        }

        return $this->countWorkingDaysInRange($employee, $start, $end);
    }
}
