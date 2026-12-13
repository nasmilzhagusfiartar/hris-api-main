<?php

namespace App\Services;

use App\Interfaces\SettingRepositoryInterface;
use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\LeaveRequest;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AttendanceRecapCalculator
{
    public const DEFAULT_WORK_DAYS_BY_LOCATION = [
        'office' => [1, 2, 3, 4, 5],
        'event' => [1, 2, 3, 4, 5, 6, 7],
        'remote' => [1, 2, 3, 4, 5],
        'store' => [1, 2, 3, 4, 5, 6],
    ];

    public function __construct(
        private SettingRepositoryInterface $settingRepository
    ) {}

    /**
     * Calculate working days, attendance counts, approved leave breakdown,
     * absent days (Alfa), incomplete check-outs, and attendance rate for each employee
     * in [periodStart, periodEnd]. Shared by Payroll generation and Attendance Recap report.
     *
     * @param  Collection<int, EmployeeProfile>  $employees
     * @param  array<string, array<int, int>>|null  $workDaysByLocation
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

        if ($workDaysByLocation === null) {
            $companySettings = $this->settingRepository->getCompanySettings();
            $workDaysByLocation = $companySettings['work_days_by_location'] ?? self::DEFAULT_WORK_DAYS_BY_LOCATION;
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

        $leaveDatesByEmployee = [];
        foreach ($approvedLeaves as $leave) {
            $cursor = Carbon::parse($leave->start_date)->startOfDay();
            $leaveEnd = Carbon::parse($leave->end_date)->startOfDay();
            if ($cursor->lt($periodStartDay)) {
                $cursor = $periodStartDay->copy();
            }
            if ($leaveEnd->gt($periodEndDay)) {
                $leaveEnd = $periodEndDay->copy();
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
                $leaveDatesByEmployee[$leave->employee_id][$cursor->format('Y-m-d')] = $bucket;
                $cursor->addDay();
            }
        }

        $today = now()->startOfDay();
        $evaluationEnd = $today->lt($periodEndDay) ? $today : $periodEndDay->copy();

        $results = [];

        foreach ($employees as $employee) {
            $jobInfo = $employee->jobInformation;
            $workLocation = $jobInfo?->work_location instanceof \BackedEnum
                ? $jobInfo->work_location->value
                : strtolower((string) ($jobInfo?->work_location ?? 'office'));

            $allowedDays = $workDaysByLocation[$workLocation]
                ?? ($workLocation === 'event'
                    ? [1, 2, 3, 4, 5, 6, 7]
                    : ($workLocation === 'store' ? [1, 2, 3, 4, 5, 6] : [1, 2, 3, 4, 5]));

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

            $fullPeriodWorkingDays = 0;
            $workingDays = 0;
            $presentDays = 0;
            $lateDays = 0;
            $leaveDays = 0;
            $sickDays = 0;
            $permissionDays = 0;
            $absentDays = 0;
            $incompleteCheckouts = 0;

            $empAttendance = $attendanceByEmployee[$employee->id] ?? [];
            $empLeaves = $leaveDatesByEmployee[$employee->id] ?? [];

            $cursor = $effectiveStart->copy();
            while ($cursor->lte($periodEndDay)) {
                if (in_array($cursor->dayOfWeekIso, $allowedDays, true)) {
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
                ? round(($attendedDays / $denominator) * 100, 1)
                : null;

            $results[$employee->id] = [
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

        return $results;
    }
}
