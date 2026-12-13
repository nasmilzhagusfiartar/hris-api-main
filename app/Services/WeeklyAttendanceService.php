<?php

namespace App\Services;

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class WeeklyAttendanceService
{
    public function __construct(
        private WorkingDayCalculator $workingDayCalculator
    ) {}

    /**
     * Build weekly attendance summary for the authenticated employee's own record.
     */
    public function getMyWeekly(User $user, ?string $weekStart = null): array
    {
        $monday = $this->resolveWeekMonday($weekStart);
        $sunday = $monday->copy()->addDays(6);
        $days = $this->buildWeekDays($monday);

        $employee = EmployeeProfile::with(['user:id,name,email,profile_photo', 'jobInformation.store:id,name,type'])
            ->where('user_id', $user->id)
            ->first();

        if (! $employee) {
            return [
                'week_start' => $monday->toDateString(),
                'week_end' => $sunday->toDateString(),
                'days' => $days,
                'rows' => [],
            ];
        }

        $rows = $this->buildEmployeeRows(collect([$employee]), $monday, $sunday, $days);

        return [
            'week_start' => $monday->toDateString(),
            'week_end' => $sunday->toDateString(),
            'days' => $days,
            'rows' => $rows,
        ];
    }

    /**
     * Build weekly attendance matrix for HR / Manager / Admin respecting location scope.
     */
    public function getTeamWeekly(
        User $actor,
        ?string $weekStart = null,
        ?int $storeId = null,
        ?string $search = null,
        int $limit = 50
    ): array {
        $monday = $this->resolveWeekMonday($weekStart);
        $sunday = $monday->copy()->addDays(6);
        $days = $this->buildWeekDays($monday);

        $query = EmployeeProfile::query()
            ->with(['user:id,name,email,profile_photo', 'jobInformation.store:id,name,type'])
            ->whereHas('jobInformation', fn ($q) => $q->where('status', 'active'))
            ->whereDoesntHave('user.roles', fn ($q) => $q->where('name', 'security'));

        $managedStoreIds = $actor->scopedStoreIds();
        if ($managedStoreIds !== null) {
            $query->whereHas('jobInformation', fn ($q) => $q->whereIn('store_id', $managedStoreIds));
        }

        if ($storeId !== null) {
            if ($managedStoreIds !== null && ! in_array($storeId, $managedStoreIds, true)) {
                return [
                    'week_start' => $monday->toDateString(),
                    'week_end' => $sunday->toDateString(),
                    'days' => $days,
                    'rows' => [],
                ];
            }
            $query->whereHas('jobInformation', fn ($q) => $q->where('store_id', $storeId));
        }

        if ($search !== null && trim($search) !== '') {
            $term = trim($search);
            $query->where(function ($q) use ($term) {
                $q->where('code', 'like', "%{$term}%")
                    ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$term}%"));
            });
        }

        $employees = $query->orderBy('id')->limit(max(1, min(200, $limit)))->get();
        $rows = $this->buildEmployeeRows($employees, $monday, $sunday, $days);

        return [
            'week_start' => $monday->toDateString(),
            'week_end' => $sunday->toDateString(),
            'days' => $days,
            'rows' => $rows,
        ];
    }

    private function resolveWeekMonday(?string $weekStart): Carbon
    {
        $tz = 'Asia/Jakarta';
        if ($weekStart) {
            return Carbon::parse($weekStart, $tz)->startOfWeek(Carbon::MONDAY);
        }

        return Carbon::now($tz)->startOfWeek(Carbon::MONDAY);
    }

    /**
     * @return array<int, array{date: string, day_name: string, day_short: string, day_of_week_iso: int, is_today: bool}>
     */
    private function buildWeekDays(Carbon $monday): array
    {
        $today = Carbon::now('Asia/Jakarta')->toDateString();
        $days = [];

        for ($i = 0; $i < 7; $i++) {
            $d = $monday->copy()->addDays($i);
            $days[] = [
                'date' => $d->toDateString(),
                'day_name' => $d->format('l'),
                'day_short' => $d->format('D'),
                'day_of_week_iso' => (int) $d->dayOfWeekIso,
                'is_today' => $d->toDateString() === $today,
            ];
        }

        return $days;
    }

    /**
     * @param  Collection<int, EmployeeProfile>  $employees
     * @param  array<int, array<string, mixed>>  $days
     * @return array<int, array<string, mixed>>
     */
    private function buildEmployeeRows(Collection $employees, Carbon $monday, Carbon $sunday, array $days): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $employeeIds = $employees->pluck('id')->all();
        $startStr = $monday->toDateString();
        $endStr = $sunday->toDateString();
        $todayStr = Carbon::now('Asia/Jakarta')->toDateString();

        $attendances = Attendance::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('date', [$startStr, $endStr])
            ->get()
            ->groupBy('employee_id');

        $approvedLeaves = LeaveRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $endStr)
            ->whereDate('end_date', '>=', $startStr)
            ->get()
            ->groupBy('employee_id');

        $rows = [];

        foreach ($employees as $employee) {
            $scheduleType = $this->workingDayCalculator->resolveScheduleType($employee);
            $isShift = $scheduleType === WorkingDayCalculator::SCHEDULE_SHIFT;
            $workingDays = $this->workingDayCalculator->getIsoWorkingDays($employee);
            $expectedWorkingDays = $isShift ? 6 : 5;

            $empAttendances = ($attendances->get($employee->id) ?? collect())
                ->keyBy(fn (Attendance $a) => Carbon::parse($a->date)->toDateString());
            $empLeaves = $approvedLeaves->get($employee->id) ?? collect();

            $dayStatuses = [];
            $summary = [
                'present' => 0,
                'permission' => 0,
                'sick' => 0,
                'leave' => 0,
                'absent' => 0,
                'non_working' => 0,
                'off_or_absent' => 0,
            ];

            foreach ($days as $day) {
                $dateStr = $day['date'];
                $isoDay = $day['day_of_week_iso'];
                $isWorkingDay = in_array($isoDay, $workingDays, true);

                /** @var Attendance|null $att */
                $att = $empAttendances->get($dateStr);
                $status = null;
                $checkIn = null;
                $checkOut = null;

                if ($att) {
                    $rawStatus = $att->status instanceof AttendanceStatus
                        ? $att->status->value
                        : (string) $att->status;
                    $status = $this->normalizeAttendanceStatus($rawStatus);
                    $checkIn = $att->check_in ? Carbon::parse($att->check_in)->format('H:i') : null;
                    $checkOut = $att->check_out ? Carbon::parse($att->check_out)->format('H:i') : null;
                } else {
                    $matchingLeave = $empLeaves->first(function (LeaveRequest $lr) use ($dateStr) {
                        $s = Carbon::parse($lr->start_date)->toDateString();
                        $e = Carbon::parse($lr->end_date)->toDateString();

                        return $dateStr >= $s && $dateStr <= $e;
                    });

                    if ($matchingLeave) {
                        $leaveType = is_object($matchingLeave->leave_type) && property_exists($matchingLeave->leave_type, 'value')
                            ? $matchingLeave->leave_type->value
                            : (string) $matchingLeave->leave_type;
                        $status = $this->normalizeLeaveType($leaveType);
                    } elseif ($isShift) {
                        // Shift staff have 1 rotating day off per week: do not label a single day as "Absent"
                        $status = $dateStr <= $todayStr ? 'off_or_absent' : 'upcoming';
                    } elseif (! $isWorkingDay) {
                        $status = 'non_working';
                    } elseif ($dateStr < $todayStr) {
                        $status = 'absent';
                    } else {
                        $status = 'upcoming';
                    }
                }

                if (isset($summary[$status])) {
                    $summary[$status]++;
                }

                $dayStatuses[] = [
                    'date' => $dateStr,
                    'day_short' => $day['day_short'],
                    'is_working_day' => $isWorkingDay,
                    'status' => $status,
                    'check_in' => $checkIn,
                    'check_out' => $checkOut,
                ];
            }

            $rows[] = [
                'employee_id' => $employee->id,
                'employee_code' => $employee->code,
                'employee_name' => $employee->user?->name ?? 'Employee',
                'location' => $employee->jobInformation?->store?->name ?? 'Head Office',
                'schedule_type' => $scheduleType,
                'expected_working_days' => $expectedWorkingDays,
                'working_days' => $workingDays,
                'days' => $dayStatuses,
                'summary' => $summary,
            ];
        }

        return $rows;
    }

    private function normalizeAttendanceStatus(string $raw): string
    {
        return match (strtolower($raw)) {
            'present', 'late', 'half_day' => 'present',
            'sick', 'sick_leave' => 'sick',
            'permission' => 'permission',
            'annual_leave', 'on_leave', 'leave' => 'leave',
            'absent' => 'absent',
            default => 'present',
        };
    }

    private function normalizeLeaveType(string $leaveType): string
    {
        return match (strtolower($leaveType)) {
            'sick', 'sick_leave' => 'sick',
            'personal', 'personal_leave', 'emergency', 'emergency_leave', 'permission' => 'permission',
            default => 'leave',
        };
    }
}
