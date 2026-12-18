<?php

namespace App\Services;

use App\Interfaces\SettingRepositoryInterface;
use App\Models\EmployeeProfile;
use App\Models\LeaveRequest;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class LeaveBalanceService
{
    public function __construct(
        private WorkingDayCalculator $workingDayCalculator
    ) {}

    /**
     * Resolve configured ISO working days (1=Mon..7=Sun) for an employee's schedule.
     *
     * @return list<int>
     */
    public function getWorkingDaysForEmployee(EmployeeProfile $employee): array
    {
        return $this->workingDayCalculator->getIsoWorkingDays($employee);
    }

    /**
     * Count leave working days between $startDate and $endDate (inclusive) based on employee schedule.
     * - Office: Mon–Fri working days.
     * - Shift (store & event): calendar days minus ceil(days / 7) for spans >= 7 days.
     */
    public function countWorkingDays(EmployeeProfile $employee, Carbon $startDate, Carbon $endDate): int
    {
        return $this->workingDayCalculator->countLeaveDays($employee, $startDate, $endDate);
    }

    /**
     * Split a leave request's working days across calendar years (handles cross-year spans like Dec 28 – Jan 3).
     *
     * @return array<int, int> Map of calendar year => working days attributed to that year
     */
    public function splitDaysByYear(EmployeeProfile $employee, Carbon $startDate, Carbon $endDate): array
    {
        $start = $startDate->copy()->startOfDay();
        $end = $endDate->copy()->startOfDay();

        if ($end->lt($start)) {
            return [];
        }

        if ($start->year === $end->year) {
            return [$start->year => $this->countWorkingDays($employee, $start, $end)];
        }

        $totalDays = $this->countWorkingDays($employee, $start, $end);
        $rawPerYear = [];
        for ($y = $start->year; $y <= $end->year; $y++) {
            $yearStart = $y === $start->year ? $start->copy() : Carbon::create($y, 1, 1)->startOfDay();
            $yearEnd = $y === $end->year ? $end->copy() : Carbon::create($y, 12, 31)->startOfDay();
            $rawPerYear[$y] = $this->countWorkingDays($employee, $yearStart, $yearEnd);
        }

        // For shift schedules spanning >=7 days across a year boundary, the 1-day-per-7 rest discount
        // applies to the full span; apportion any difference so the sum of per-year days equals totalDays.
        $rawSum = array_sum($rawPerYear);
        $diff = $rawSum - $totalDays;
        if ($diff > 0) {
            $yearsDesc = array_reverse(array_keys($rawPerYear));
            foreach ($yearsDesc as $y) {
                if ($diff <= 0) {
                    break;
                }
                $deduct = min($diff, $rawPerYear[$y]);
                $rawPerYear[$y] -= $deduct;
                $diff -= $deduct;
            }
        }

        return $rawPerYear;
    }

    /**
     * Count leave working days of a request that fall within $targetYear.
     */
    public function countDaysInYear(EmployeeProfile $employee, Carbon $startDate, Carbon $endDate, int $targetYear): int
    {
        $split = $this->splitDaysByYear($employee, $startDate, $endDate);

        return (int) ($split[$targetYear] ?? 0);
    }

    /**
     * Compute annual leave entitlement, usage, and remaining balance for a calendar year.
     *
     * Rules:
     * - Quota from config('leave.annual_quota', 12), resets every January 1.
     * - Tenure < config('leave.min_tenure_months', 12) from job_information.start_date -> 0 entitled.
     * - Only APPROVED annual_leave requests in the target calendar year reduce balance (counted in working days).
     * - Applies equally to all employees including vendor employees.
     *
     * @return array<string, mixed>
     */
    public function getAnnualLeaveSummary(EmployeeProfile $employee, ?int $year = null, ?Carbon $asOf = null): array
    {
        $employee->loadMissing('jobInformation');

        $targetYear = $year ?? now()->year;
        $referenceDate = ($asOf ?? now())->copy()->startOfDay();
        $quota = (int) config('leave.annual_quota', 12);
        $minTenureMonths = (int) config('leave.min_tenure_months', 12);

        $startDateRaw = $employee->jobInformation?->start_date;
        $eligibleFrom = $startDateRaw
            ? Carbon::parse($startDateRaw)->addMonthsNoOverflow($minTenureMonths)->startOfDay()
            : null;

        $isEligible = $eligibleFrom === null || $referenceDate->greaterThanOrEqualTo($eligibleFrom);

        $yearStartStr = sprintf('%04d-01-01', $targetYear);
        $yearEndStr = sprintf('%04d-12-31', $targetYear);

        $approvedAnnual = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->where('leave_type', 'annual_leave')
            ->whereDate('start_date', '<=', $yearEndStr)
            ->whereDate('end_date', '>=', $yearStartStr)
            ->get(['start_date', 'end_date', 'total_days']);

        $used = 0;
        foreach ($approvedAnnual as $req) {
            if ($req->start_date && $req->end_date) {
                $start = Carbon::parse($req->start_date);
                $end = Carbon::parse($req->end_date);
                $wd = $this->countDaysInYear($employee, $start, $end, $targetYear);
                $used += $wd > 0 ? $wd : ($start->year === $targetYear && $end->year === $targetYear ? (int) $req->total_days : 0);
            } else {
                $used += (int) $req->total_days;
            }
        }

        $pendingAnnual = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'pending')
            ->where('leave_type', 'annual_leave')
            ->whereDate('start_date', '<=', $yearEndStr)
            ->whereDate('end_date', '>=', $yearStartStr)
            ->get(['start_date', 'end_date', 'total_days']);

        $pending = 0;
        foreach ($pendingAnnual as $req) {
            if ($req->start_date && $req->end_date) {
                $start = Carbon::parse($req->start_date);
                $end = Carbon::parse($req->end_date);
                $wd = $this->countDaysInYear($employee, $start, $end, $targetYear);
                $pending += $wd > 0 ? $wd : ($start->year === $targetYear && $end->year === $targetYear ? (int) $req->total_days : 0);
            } else {
                $pending += (int) $req->total_days;
            }
        }

        $entitled = $isEligible ? $quota : 0;
        $remaining = $isEligible ? max(0, $entitled - $used) : 0;
        $available = $isEligible ? max(0, $entitled - $used - $pending) : 0;

        return [
            'year' => $targetYear,
            'quota' => $quota,
            'entitled' => $entitled,
            'used' => $used,
            'pending' => $pending,
            'remaining' => $remaining,
            'available' => $available,
            'eligible' => $isEligible,
            'eligible_from' => $eligibleFrom?->format('Y-m-d'),
            'eligible_from_label' => (! $isEligible && $eligibleFrom)
                ? 'Eligible from '.$eligibleFrom->format('d M Y')
                : null,
        ];
    }

    /**
     * Validate that an employee can submit an annual leave request for the given date range.
     * Returns the number of working days to record on the request.
     *
     * @throws ValidationException
     */
    public function assertCanRequestAnnualLeave(EmployeeProfile $employee, Carbon $startDate, Carbon $endDate): int
    {
        $workingDays = $this->countWorkingDays($employee, $startDate, $endDate);
        if ($workingDays <= 0) {
            throw ValidationException::withMessages([
                'start_date' => ['The selected date range does not include any working days for your location.'],
            ]);
        }

        $daysByYear = $this->splitDaysByYear($employee, $startDate, $endDate);
        foreach ($daysByYear as $year => $daysForYear) {
            if ($daysForYear <= 0) {
                continue;
            }

            $asOfDate = $year === $startDate->year ? $startDate : Carbon::create($year, 1, 1)->startOfDay();
            $summary = $this->getAnnualLeaveSummary($employee, $year, $asOfDate);

            if (! $summary['eligible']) {
                $label = $summary['eligible_from_label'] ?? 'minimum 12 months tenure required';

                throw ValidationException::withMessages([
                    'leave_type' => ["You are not eligible for annual leave yet ({$label})."],
                ]);
            }

            if ($daysForYear > $summary['available']) {
                $availWord = $summary['available'] === 1 ? 'day' : 'days';
                $reqWord = $daysForYear === 1 ? 'day' : 'days';
                $yearSuffix = count($daysByYear) > 1 ? " for {$year}" : '';
                $message = $summary['pending'] > 0
                    ? "You can request up to {$summary['available']} more {$availWord} of annual leave{$yearSuffix} ({$summary['pending']} already pending approval). This request needs {$daysForYear} working {$reqWord}{$yearSuffix}."
                    : "Your remaining annual leave{$yearSuffix} is {$summary['remaining']} {$availWord}. This request needs {$daysForYear} working {$reqWord}{$yearSuffix}.";

                throw ValidationException::withMessages([
                    'leave_type' => [$message],
                ]);
            }
        }

        return $workingDays;
    }

    /**
     * Re-check balance at approval time to prevent negative annual leave balance.
     *
     * @throws ValidationException
     */
    public function assertCanApproveAnnualLeave(LeaveRequest $leaveRequest): void
    {
        $leaveTypeVal = $leaveRequest->leave_type instanceof \BackedEnum
            ? (string) $leaveRequest->leave_type->value
            : (string) $leaveRequest->leave_type;

        if ($leaveTypeVal !== 'annual_leave') {
            return;
        }

        $employee = $leaveRequest->employee;
        if (! $employee) {
            return;
        }

        $startDate = Carbon::parse($leaveRequest->start_date);
        $endDate = Carbon::parse($leaveRequest->end_date);
        $daysByYear = $this->splitDaysByYear($employee, $startDate, $endDate);
        if (empty($daysByYear)) {
            $daysByYear = [$startDate->year => (int) $leaveRequest->total_days];
        }

        foreach ($daysByYear as $year => $daysNeeded) {
            if ($daysNeeded <= 0) {
                continue;
            }

            $asOfDate = $year === $startDate->year ? $startDate : Carbon::create($year, 1, 1)->startOfDay();
            $summary = $this->getAnnualLeaveSummary($employee, $year, $asOfDate);

            if (! $summary['eligible']) {
                $label = $summary['eligible_from_label'] ?? 'minimum 12 months tenure required';

                throw ValidationException::withMessages([
                    'leave_request' => ["Cannot approve this request because the employee is not eligible for annual leave yet ({$label})."],
                ]);
            }

            if ($daysNeeded > $summary['remaining']) {
                $remWord = $summary['remaining'] === 1 ? 'day' : 'days';
                $reqWord = $daysNeeded === 1 ? 'day' : 'days';
                $yearSuffix = count($daysByYear) > 1 ? " for {$year}" : '';

                throw ValidationException::withMessages([
                    'leave_request' => [
                        "Cannot approve this request. The employee's remaining annual leave{$yearSuffix} is {$summary['remaining']} {$remWord}, while this request needs {$daysNeeded} working {$reqWord}{$yearSuffix}.",
                    ],
                ]);
            }
        }
    }
}
