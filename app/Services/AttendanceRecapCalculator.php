<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\LeaveRequest;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AttendanceRecapCalculator
{
    public function __construct(
        private WorkingDayCalculator $workingDayCalculator
    ) {}

    /**
     * Calculate working days, attendance counts, approved leave breakdown,
     * absent days (Alfa), incomplete check-outs, and attendance rate for each employee
     * in [periodStart, periodEnd]. Shared by Payroll generation and Attendance Recap report.
     *
     * Rules (centralized via WorkingDayCalculator):
     * - Office / Head Office / Remote: Mon–Fri fixed schedule, Alfa counted per date.
     * - Store & Event (Shift): 6 working days/week with 1 rotating day off (quota-based):
     *   Jatah Libur = ceil(calendar_days / 7)
     *   Hari Kerja  = calendar_days - Jatah Libur
     *   Alfa        = max(0, Hari Kerja_eval - (Hadir + Cuti + Sakit + Izin))
     * - Clipped from employee start_date for new hires, and end_date for resigned/inactive staff.
     *
     * @param  Collection<int, EmployeeProfile>  $employees
     * @param  array<string, array<int, int>>|null  $workDaysByLocation  Deprecated, ignored (kept for signature compatibility)
     * @return array<int, array<string, mixed>> Keyed by employee_id
     */
    public function calculateForEmployees(
        Collection $employees,
        Carbon $periodStart,
        Carbon $periodEnd,
        ?array $workDaysByLocation = null
    ): array {
        if ($employees->isEmpty()) {
            return [];
        }

        $periodStartDay = $periodStart->copy()->startOfDay();
        $periodEndDay = $periodEnd->copy()->startOfDay();
        $employeeIds = $employees->pluck('id')->all();

        $attendanceRows = Attendance::whereIn('employee_id', $employeeIds)
            ->whereBetween('date', [
                $periodStartDay->format('Y-m-d H:i:s'),
                $periodEndDay->copy()->endOfDay()->format('Y-m-d H:i:s'),
            ])
            ->get(['employee_id', 'date', 'status', 'check_in', 'check_out']);

        $attendanceByEmployee = [];
        foreach ($attendanceRows as $row) {
            $dateKey = Carbon::parse($row->date)->format('Y-m-d');
            $statusVal = $row->status instanceof \BackedEnum ? $row->status->value : (string) $row->status;
            $attendanceByEmployee[$row->employee_id][$dateKey] = [
                'status' => strtolower($statusVal),
                'has_check_in' => $row->check_in !== null,
                'has_check_out' => $row->check_out !== null,
            ];
        }

        $approvedLeaves = LeaveRequest::whereIn('employee_id', $employeeIds)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $periodEndDay->format('Y-m-d'))
            ->whereDate('end_date', '>=', $periodStartDay->format('Y-m-d'))
            ->get(['employee_id', 'leave_type', 'start_date', 'end_date']);

        $leavesByEmployee = $approvedLeaves->groupBy('employee_id');

        $today = now()->startOfDay();
        $evaluationEnd = $today->lt($periodEndDay) ? $today : $periodEndDay->copy();

        $results = [];

        foreach ($employees as $employee) {
            $employee->loadMissing('jobInformation.store');
            $jobInfo = $employee->jobInformation;
            $scheduleType = $this->workingDayCalculator->resolveScheduleType($employee);
            $isShift = $scheduleType === WorkingDayCalculator::SCHEDULE_SHIFT;

            $employeeStart = $jobInfo?->start_date
                ? Carbon::parse($jobInfo->start_date)->startOfDay()
                : $periodStartDay->copy();

            $effectiveStart = $employeeStart->gt($periodStartDay)
                ? $employeeStart
                : $periodStartDay->copy();

            $employeeEndDay = $jobInfo?->end_date
                ? Carbon::parse($jobInfo->end_date)->startOfDay()
                : null;

            $effectiveEndDay = ($employeeEndDay && $employeeEndDay->lt($periodEndDay))
                ? $employeeEndDay
                : $periodEndDay->copy();

            $empAttendance = $attendanceByEmployee[$employee->id] ?? [];
            $empLeaveRequests = $leavesByEmployee->get($employee->id) ?? collect();

            if ($isShift) {
                $results[$employee->id] = $this->calculateShiftEmployee(
                    $employee,
                    $effectiveStart,
                    $effectiveEndDay,
                    $periodEndDay,
                    $evaluationEnd,
                    $today,
                    $empAttendance,
                    $empLeaveRequests
                );
            } else {
                $results[$employee->id] = $this->calculateOfficeEmployee(
                    $effectiveStart,
                    $effectiveEndDay,
                    $periodEndDay,
                    $evaluationEnd,
                    $today,
                    $empAttendance,
                    $empLeaveRequests
                );
            }
        }

        return $results;
    }

    /**
     * @param  array<string, array{status: string, has_check_in: bool, has_check_out: bool}>  $empAttendance
     * @param  Collection<int, LeaveRequest>  $empLeaveRequests
     * @return array<string, mixed>
     */
    private function calculateOfficeEmployee(
        Carbon $effectiveStart,
        Carbon $effectiveEndDay,
        Carbon $periodEndDay,
        Carbon $evaluationEnd,
        Carbon $today,
        array $empAttendance,
        Collection $empLeaveRequests
    ): array {
        $empLeaves = $this->expandLeaveDates($empLeaveRequests, $effectiveStart, $effectiveEndDay);

        $fullPeriodWorkingDays = 0;
        $workingDays = 0;
        $presentDays = 0;
        $lateDays = 0;
        $leaveDays = 0;
        $sickDays = 0;
        $permissionDays = 0;
        $absentDays = 0;
        $incompleteCheckouts = 0;

        $cursor = $effectiveStart->copy();
        while ($cursor->lte($periodEndDay)) {
            if (in_array($cursor->dayOfWeekIso, WorkingDayCalculator::OFFICE_ISO_DAYS, true)) {
                $fullPeriodWorkingDays++;

                if ($cursor->lte($effectiveEndDay)) {
                    $workingDays++;
                    $dateKey = $cursor->format('Y-m-d');
                    $att = $empAttendance[$dateKey] ?? null;
                    $attStatus = $att['status'] ?? null;

                    if ($attStatus === 'present') {
                        $presentDays++;
                        if ($att['has_check_in'] && ! $att['has_check_out'] && $cursor->lt($today)) {
                            $incompleteCheckouts++;
                        }
                    } elseif ($attStatus === 'late') {
                        $lateDays++;
                        if ($att['has_check_in'] && ! $att['has_check_out'] && $cursor->lt($today)) {
                            $incompleteCheckouts++;
                        }
                    } elseif ($attStatus === 'sick') {
                        $sickDays++;
                    } elseif ($attStatus === 'permission') {
                        $permissionDays++;
                    } elseif (isset($empLeaves[$dateKey])) {
                        $bucket = $empLeaves[$dateKey];
                        if ($bucket === 'sick') {
                            $sickDays++;
                        } elseif ($bucket === 'leave') {
                            $leaveDays++;
                        } else {
                            $permissionDays++;
                        }
                    } elseif ($attStatus === 'absent') {
                        $absentDays++;
                    } elseif ($cursor->lte($evaluationEnd)) {
                        $absentDays++;
                    }
                }
            }
            $cursor->addDay();
        }

        $attendedDays = $presentDays + $lateDays;
        $denominator = $workingDays - $leaveDays - $sickDays - $permissionDays;
        $attendanceRate = $denominator > 0
            ? min(100.0, round(($attendedDays / $denominator) * 100, 1))
            : null;

        return [
            'schedule_type' => WorkingDayCalculator::SCHEDULE_OFFICE,
            'full_period_working_days' => $fullPeriodWorkingDays,
            'working_days' => $workingDays,
            'present_days' => $presentDays,
            'late_days' => $lateDays,
            'attended_days' => $attendedDays,
            'leave_days' => $leaveDays,
            'sick_days' => $sickDays,
            'permission_days' => $permissionDays,
            'absent_days' => $absentDays,
            'incomplete_checkouts' => $incompleteCheckouts,
            'attendance_rate' => $attendanceRate,
        ];
    }

    /**
     * Quota-based calculation for store & event shift staff (6 working days/week, 1 rotating day off).
     *
     * @param  array<string, array{status: string, has_check_in: bool, has_check_out: bool}>  $empAttendance
     * @param  Collection<int, LeaveRequest>  $empLeaveRequests
     * @return array<string, mixed>
     */
    private function calculateShiftEmployee(
        EmployeeProfile $employee,
        Carbon $effectiveStart,
        Carbon $effectiveEndDay,
        Carbon $periodEndDay,
        Carbon $evaluationEnd,
        Carbon $today,
        array $empAttendance,
        Collection $empLeaveRequests
    ): array {
        $fullPeriodCalendarDays = $effectiveStart->lte($periodEndDay)
            ? ((int) $effectiveStart->diffInDays($periodEndDay) + 1)
            : 0;
        $fullPeriodWorkingDays = $this->workingDayCalculator->countShiftWorkingDays($fullPeriodCalendarDays);

        $effectiveCalendarDays = $effectiveStart->lte($effectiveEndDay)
            ? ((int) $effectiveStart->diffInDays($effectiveEndDay) + 1)
            : 0;
        $workingDays = $this->workingDayCalculator->countShiftWorkingDays($effectiveCalendarDays);

        $evalEnd = $effectiveEndDay->lt($evaluationEnd) ? $effectiveEndDay->copy() : $evaluationEnd->copy();
        $evalCalendarDays = $effectiveStart->lte($evalEnd)
            ? ((int) $effectiveStart->diffInDays($evalEnd) + 1)
            : 0;
        $expectedWorkingDaysSoFar = $this->workingDayCalculator->countShiftWorkingDays($evalCalendarDays);

        $presentDays = 0;
        $lateDays = 0;
        $sickDays = 0;
        $permissionDays = 0;
        $leaveDays = 0;
        $incompleteCheckouts = 0;
        $attendedDateSet = [];

        if ($effectiveStart->lte($effectiveEndDay)) {
            $cursor = $effectiveStart->copy();
            while ($cursor->lte($effectiveEndDay)) {
                $dateKey = $cursor->format('Y-m-d');
                $att = $empAttendance[$dateKey] ?? null;
                $attStatus = $att['status'] ?? null;

                if ($attStatus === 'present') {
                    $presentDays++;
                    $attendedDateSet[$dateKey] = true;
                    if ($att['has_check_in'] && ! $att['has_check_out'] && $cursor->lt($today)) {
                        $incompleteCheckouts++;
                    }
                } elseif ($attStatus === 'late') {
                    $lateDays++;
                    $attendedDateSet[$dateKey] = true;
                    if ($att['has_check_in'] && ! $att['has_check_out'] && $cursor->lt($today)) {
                        $incompleteCheckouts++;
                    }
                } elseif ($attStatus === 'sick') {
                    $sickDays++;
                    $attendedDateSet[$dateKey] = true;
                } elseif ($attStatus === 'permission') {
                    $permissionDays++;
                    $attendedDateSet[$dateKey] = true;
                }

                $cursor->addDay();
            }

            // Approved leave requests clipped to [effectiveStart, effectiveEndDay],
            // applying the rotating day-off quota for spans >= 7 days.
            foreach ($empLeaveRequests as $leave) {
                $lStart = Carbon::parse($leave->start_date)->startOfDay();
                $lEnd = Carbon::parse($leave->end_date)->startOfDay();
                if ($lStart->lt($effectiveStart)) {
                    $lStart = $effectiveStart->copy();
                }
                if ($lEnd->gt($effectiveEndDay)) {
                    $lEnd = $effectiveEndDay->copy();
                }
                if ($lStart->gt($lEnd)) {
                    continue;
                }

                // Count non-overlapping calendar days in this leave request
                $nonOverlapDays = 0;
                $c = $lStart->copy();
                while ($c->lte($lEnd)) {
                    if (! isset($attendedDateSet[$c->format('Y-m-d')])) {
                        $nonOverlapDays++;
                    }
                    $c->addDay();
                }
                if ($nonOverlapDays <= 0) {
                    continue;
                }

                $countedDays = $nonOverlapDays >= 7
                    ? max(1, $nonOverlapDays - $this->workingDayCalculator->countShiftOffDays($nonOverlapDays))
                    : $nonOverlapDays;

                $typeVal = $leave->leave_type instanceof \BackedEnum
                    ? strtolower($leave->leave_type->value)
                    : strtolower((string) $leave->leave_type);

                $bucket = match ($typeVal) {
                    'sick', 'sick_leave' => 'sick',
                    'annual', 'annual_leave' => 'leave',
                    default => 'permission',
                };

                if ($bucket === 'sick') {
                    $sickDays += $countedDays;
                } elseif ($bucket === 'leave') {
                    $leaveDays += $countedDays;
                } else {
                    $permissionDays += $countedDays;
                }
            }
        }

        $attendedDays = $presentDays + $lateDays;
        $coveredDays = $attendedDays + $leaveDays + $sickDays + $permissionDays;
        $absentDays = max(0, $expectedWorkingDaysSoFar - $coveredDays);

        $denominator = $workingDays - $leaveDays - $sickDays - $permissionDays;
        $attendanceRate = $denominator > 0
            ? min(100.0, round(($attendedDays / $denominator) * 100, 1))
            : null;

        return [
            'schedule_type' => WorkingDayCalculator::SCHEDULE_SHIFT,
            'full_period_working_days' => $fullPeriodWorkingDays,
            'working_days' => $workingDays,
            'present_days' => $presentDays,
            'late_days' => $lateDays,
            'attended_days' => $attendedDays,
            'leave_days' => $leaveDays,
            'sick_days' => $sickDays,
            'permission_days' => $permissionDays,
            'absent_days' => $absentDays,
            'incomplete_checkouts' => $incompleteCheckouts,
            'attendance_rate' => $attendanceRate,
        ];
    }

    /**
     * Compute aggregate attendance rate across a set of employee recap rows returned by calculateForEmployees().
     * Formula: total attended / total effective working days (working_days - leave - sick - permission) * 100, capped at 100%.
     *
     * @param  array<int, array<string, mixed>>  $recaps
     */
    public function calculateAggregateRate(array $recaps): float
    {
        $totalAttended = 0;
        $totalEffectiveWorkingDays = 0;

        foreach ($recaps as $row) {
            $attended = (int) ($row['attended_days'] ?? 0);
            $working = (int) ($row['working_days'] ?? 0);
            $leave = (int) ($row['leave_days'] ?? 0);
            $sick = (int) ($row['sick_days'] ?? 0);
            $permission = (int) ($row['permission_days'] ?? 0);

            $effectiveDenominator = max(0, $working - $leave - $sick - $permission);
            $totalAttended += $attended;
            $totalEffectiveWorkingDays += $effectiveDenominator;
        }

        if ($totalEffectiveWorkingDays <= 0) {
            return 0.0;
        }

        return min(100.0, round(($totalAttended / $totalEffectiveWorkingDays) * 100, 1));
    }

    /**
     * @param  Collection<int, LeaveRequest>  $empLeaveRequests
     * @return array<string, string>
     */
    private function expandLeaveDates(Collection $empLeaveRequests, Carbon $rangeStart, Carbon $rangeEnd): array
    {
        $map = [];
        foreach ($empLeaveRequests as $leave) {
            $cursor = Carbon::parse($leave->start_date)->startOfDay();
            $leaveEnd = Carbon::parse($leave->end_date)->startOfDay();
            if ($cursor->lt($rangeStart)) {
                $cursor = $rangeStart->copy();
            }
            if ($leaveEnd->gt($rangeEnd)) {
                $leaveEnd = $rangeEnd->copy();
            }
            if ($cursor->gt($leaveEnd)) {
                continue;
            }
            $typeVal = $leave->leave_type instanceof \BackedEnum
                ? strtolower($leave->leave_type->value)
                : strtolower((string) $leave->leave_type);

            $bucket = match ($typeVal) {
                'sick', 'sick_leave' => 'sick',
                'annual', 'annual_leave' => 'leave',
                default => 'permission',
            };

            while ($cursor->lte($leaveEnd)) {
                $map[$cursor->format('Y-m-d')] = $bucket;
                $cursor->addDay();
            }
        }

        return $map;
    }
}
