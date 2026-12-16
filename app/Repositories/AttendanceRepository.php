<?php

namespace App\Repositories;

use App\Constants\CacheConstants;
use App\DTOs\AttendanceDto;
use App\Interfaces\AttendanceRepositoryInterface;
use App\Models\Attendance;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AttendanceRepository implements AttendanceRepositoryInterface
{
    /**
     * Get employee_profiles.id values that belong to users with the 'security' role (excluded from attendance calculations).
     *
     * @return array<int>
     */
    private function getSecurityEmployeeIds(): array
    {
        return DB::table('employee_profiles')
            ->join('model_has_roles', function ($join) {
                $join->on('employee_profiles.user_id', '=', 'model_has_roles.model_id')
                    ->where('model_has_roles.model_type', '=', \App\Models\User::class);
            })
            ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
            ->where('roles.name', 'security')
            ->pluck('employee_profiles.id')
            ->all();
    }

    public function getAll(
        ?string $search,
        ?string $date,
        ?int $limit,
        bool $execute,
        ?string $status = null,
        ?int $storeId = null,
        ?int $departmentId = null,
        bool $incompleteCheckout = false
    ): Builder|Collection {
        $excludedIds = $this->getSecurityEmployeeIds();
        $authUser = Auth::user();
        $managedStoreIds = ($authUser && $authUser->isStoreHead()) ? $authUser->managedStoreIds() : null;

        $query = Attendance::with(['employee.user', 'employee.jobInformation.team', 'employee.jobInformation.departmentModel'])
            ->when(! empty($excludedIds), function ($q) use ($excludedIds) {
                $q->whereNotIn('employee_id', $excludedIds);
            })
            ->when($managedStoreIds !== null, function ($q) use ($managedStoreIds) {
                $q->whereHas('employee.jobInformation', function ($jq) use ($managedStoreIds) {
                    $jq->whereIn('store_id', $managedStoreIds);
                });
            })
            ->when($storeId !== null, function ($q) use ($storeId, $managedStoreIds) {
                if ($managedStoreIds !== null && ! in_array($storeId, $managedStoreIds, true)) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                $q->whereHas('employee.jobInformation', function ($jq) use ($storeId) {
                    $jq->where('store_id', $storeId);
                });
            })
            ->when($departmentId !== null, function ($q) use ($departmentId) {
                $q->whereHas('employee.jobInformation', function ($jq) use ($departmentId) {
                    $jq->where('department_id', $departmentId);
                });
            })
            ->when($status !== null && $status !== '', function ($q) use ($status) {
                $q->where('status', $status);
            })
            ->when($incompleteCheckout, function ($q) {
                $startOfMonth = now()->startOfMonth()->toDateString();
                $today = now()->toDateString();
                $q->whereDate('date', '>=', $startOfMonth)
                    ->whereDate('date', '<', $today)
                    ->whereNotNull('check_in')
                    ->whereNull('check_out');
            })
            ->where(function ($query) use ($search, $date) {
                if ($search) {
                    $query->search($search);
                }

                if ($date) {
                    // Use direct comparison instead of whereDate for better performance
                    $query->whereBetween('date', [
                        $date.' 00:00:00',
                        $date.' 23:59:59',
                    ]);
                }
            })
            ->orderBy('created_at', 'desc');

        if ($limit) {
            $query->take($limit);
        }

        if ($execute) {
            return $query->get();
        }

        return $query;
    }

    public function getAllPaginated(
        ?string $search,
        int $rowPerPage,
        ?string $date = null,
        ?string $status = null,
        ?int $storeId = null,
        ?int $departmentId = null
    ): LengthAwarePaginator {
        $query = $this->getAll(
            $search,
            $date,
            null, // limit
            false,
            $status,
            $storeId,
            $departmentId
        );

        return $query->paginate($rowPerPage);
    }

    public function getById(
        string $id
    ): Attendance {
        $attendance = Attendance::with(['employee.user', 'employee.jobInformation'])
            ->findOrFail($id);

        $authUser = Auth::user();
        if ($authUser) {
            $isOrgWide = $authUser->hasAnyRole(['super-admin', 'admin', 'hr']);
            if (! $isOrgWide) {
                if ($authUser->isStoreHead()) {
                    $empStoreId = $attendance->employee?->jobInformation?->store_id;
                    if ($empStoreId === null || ! in_array((int) $empStoreId, $authUser->managedStoreIds(), true)) {
                        throw new \Symfony\Component\HttpKernel\Exception\HttpException(
                            403,
                            'You do not have permission to view attendance records outside your store.'
                        );
                    }
                } else {
                    $myEmployeeId = $authUser->employeeProfile?->id;
                    if (! $myEmployeeId || (int) $attendance->employee_id !== (int) $myEmployeeId) {
                        throw new \Symfony\Component\HttpKernel\Exception\HttpException(
                            403,
                            'You do not have permission to view this attendance record.'
                        );
                    }
                }
            }
        }

        return $attendance;
    }

    public function getMyAttendances(): Collection
    {
        $employeeId = Auth::user()?->employeeProfile?->id;
        if (! $employeeId) {
            return new Collection;
        }

        return Attendance::with(['employee.user'])
            ->where('employee_id', $employeeId)
            ->whereDate('date', '>=', now()->subDays(6)->startOfDay())
            ->whereDate('date', '<=', now()->endOfDay())
            ->orderBy('date', 'desc')
            ->get();
    }

    public function getMyAttendanceStatistics()
    {
        $employeeId = Auth::user()?->employeeProfile?->id;
        $totalDays = now()->day; // Days elapsed in current month

        if (! $employeeId) {
            return [
                'total_days' => $totalDays,
                'present_days' => 0,
                'sick_days' => 0,
                'absent_days' => 0,
                'average_hours' => null,
                'leave_balance' => 0,
                'leave_pending' => 0,
                'leave_available' => 0,
                'leave_eligible' => false,
                'leave_eligible_from' => null,
                'leave_eligible_from_label' => null,
            ];
        }

        $employee = Auth::user()->employeeProfile;
        $startOfMonth = now()->startOfMonth()->toDateString();
        $endOfMonth = now()->endOfMonth()->toDateString();

        $monthRecords = Attendance::where('employee_id', $employeeId)
            ->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->get(['status', 'check_in', 'check_out']);

        $presentDays = 0;
        $sickDays = 0;
        $absentDays = 0;
        $totalMinutes = 0;
        $completedSessions = 0;

        foreach ($monthRecords as $rec) {
            $statusVal = $rec->status instanceof \BackedEnum ? $rec->status->value : (string) $rec->status;
            if ($statusVal === 'present') {
                $presentDays++;
            } elseif ($statusVal === 'sick' || $statusVal === 'sick_leave') {
                $sickDays++;
            } elseif ($statusVal === 'absent') {
                $absentDays++;
            }

            if ($rec->check_in && $rec->check_out) {
                $in = Carbon::parse($rec->check_in);
                $out = Carbon::parse($rec->check_out);
                if ($out->greaterThan($in)) {
                    $totalMinutes += $in->diffInMinutes($out);
                    $completedSessions++;
                }
            }
        }

        $averageHours = $completedSessions > 0
            ? round(($totalMinutes / 60) / $completedSessions, 1)
            : null;

        $leaveSummary = app(\App\Services\LeaveBalanceService::class)->getAnnualLeaveSummary($employee);

        return [
            'total_days' => $totalDays,
            'present_days' => $presentDays,
            'sick_days' => $sickDays,
            'absent_days' => $absentDays,
            'average_hours' => $averageHours,
            'leave_balance' => $leaveSummary['remaining'],
            'leave_pending' => $leaveSummary['pending'],
            'leave_available' => $leaveSummary['available'],
            'leave_eligible' => $leaveSummary['eligible'],
            'leave_eligible_from' => $leaveSummary['eligible_from'],
            'leave_eligible_from_label' => $leaveSummary['eligible_from_label'],
        ];
    }

    public function getLastAttendanceByEmployee(): ?Attendance
    {
        $employeeId = Auth::user()?->employeeProfile?->id;
        if (! $employeeId) {
            return null;
        }

        return Attendance::with(['employee.user'])
            ->where('employee_id', $employeeId)
            ->whereDate('date', now()->toDateString())
            ->first();
    }

    public function checkIn(array $data): Attendance
    {
        return DB::transaction(function () use ($data) {
            $employeeId = Auth::user()?->employeeProfile?->id;
            if (! $employeeId) {
                throw new \Exception('No employee profile associated with this account');
            }

            $existingAttendance = Attendance::where('employee_id', $employeeId)
                ->whereDate('date', now()->toDateString())
                ->first();

            if ($existingAttendance) {
                throw new \Exception('Employee has already checked in today');
            }

            $attendanceData = array_merge($data, [
                'date' => Carbon::now()->toDateString(),
                'check_in' => Carbon::now(),
                'status' => 'present',
            ]);

            $attendanceDto = AttendanceDto::fromArray($attendanceData);

            $created = Attendance::create($attendanceDto->toArray());
            $this->clearAttendanceCache();
            return $created;
        });
    }

    public function checkOut(array $data): Attendance
    {
        return DB::transaction(function () use ($data) {
            $employeeId = Auth::user()?->employeeProfile?->id;
            if (! $employeeId) {
                throw new \Exception('No employee profile associated with this account');
            }

            $attendance = Attendance::where('employee_id', $employeeId)
                ->whereDate('date', now()->toDateString())
                ->whereNull('check_out')
                ->first();

            if (! $attendance) {
                throw new \Exception('No check-in record found for today');
            }

            $checkOutTime = Carbon::now();

            $updateData = array_merge($data, [
                'check_out' => $checkOutTime,
            ]);

            $attendanceDto = AttendanceDto::fromArrayForUpdate($updateData, $attendance);
            $attendance->update($attendanceDto->toArray());
            $this->clearAttendanceCache();

            return $attendance->load(['employee.user']);
        });
    }

    public function getStatistics()
    {
        $authUser = Auth::user();
        $managedStoreIds = ($authUser && $authUser->isStoreHead()) ? $authUser->managedStoreIds() : null;
        $scopeKey = $managedStoreIds !== null ? 'stores_'.implode('_', $managedStoreIds) : 'all';
        $cacheKey = CacheConstants::CACHE_KEY_ATTENDANCE_STATISTICS.$scopeKey.'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, 10, function () use ($managedStoreIds) {
            $excludedIds = $this->getSecurityEmployeeIds();
            $today = now()->format('Y-m-d');
            $yesterday = now()->subDay()->format('Y-m-d');
            $startOfMonth = now()->startOfMonth()->format('Y-m-d');
            $lastWeekStart = now()->subWeek()->startOfWeek()->format('Y-m-d');
            $lastWeekEnd = now()->subWeek()->endOfWeek()->format('Y-m-d');

            $scopedEmployeeIds = null;
            if ($managedStoreIds !== null) {
                $scopedEmployeeIds = empty($managedStoreIds)
                    ? []
                    : DB::table('job_information')
                        ->whereIn('store_id', $managedStoreIds)
                        ->pluck('employee_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();
            }

            // Single optimized query for attendance stats (today, yesterday, incomplete check-outs this month)
            $attendanceStats = DB::table('attendances')
                ->when(! empty($excludedIds), fn ($q) => $q->whereNotIn('employee_id', $excludedIds))
                ->when($scopedEmployeeIds !== null, function ($q) use ($scopedEmployeeIds) {
                    if (empty($scopedEmployeeIds)) {
                        $q->whereRaw('1 = 0');
                    } else {
                        $q->whereIn('employee_id', $scopedEmployeeIds);
                    }
                })
                ->selectRaw("
                    COUNT(CASE
                        WHEN DATE(date) = ?
                        AND status = 'present'
                        THEN 1
                    END) as present_today,
                    COUNT(CASE
                        WHEN DATE(date) = ?
                        AND status = 'present'
                        THEN 1
                    END) as present_yesterday,
                    COUNT(CASE
                        WHEN DATE(date) = ?
                        AND status = 'absent'
                        THEN 1
                    END) as absent_today,
                    COUNT(CASE
                        WHEN DATE(date) = ?
                        AND status = 'absent'
                        THEN 1
                    END) as absent_yesterday,
                    COUNT(CASE
                        WHEN DATE(date) >= ?
                        AND DATE(date) < ?
                        AND check_in IS NOT NULL
                        AND check_out IS NULL
                        THEN 1
                    END) as incomplete_checkouts,
                    COUNT(CASE
                        WHEN DATE(date) BETWEEN ? AND ?
                        AND status = 'present'
                        THEN 1
                    END) as last_week_present
                ", [
                    $today,
                    $yesterday,
                    $today,
                    $yesterday,
                    $startOfMonth,
                    $today,
                    $lastWeekStart,
                    $lastWeekEnd,
                ])
                ->first();

            // Remote workers today
            $remoteToday = DB::table('attendances')
                ->join('employee_profiles', 'attendances.employee_id', '=', 'employee_profiles.id')
                ->join('job_information', 'employee_profiles.id', '=', 'job_information.employee_id')
                ->where('attendances.date', '>=', $today.' 00:00:00')
                ->where('attendances.date', '<=', $today.' 23:59:59')
                ->where('job_information.work_location', 'remote')
                ->when($managedStoreIds !== null, function ($q) use ($managedStoreIds) {
                    if (empty($managedStoreIds)) {
                        $q->whereRaw('1 = 0');
                    } else {
                        $q->whereIn('job_information.store_id', $managedStoreIds);
                    }
                })
                ->count();

            // Leave requests stats (exclude own pending requests from approval queue count)
            $ownEmployeeId = Auth::user()?->employeeProfile?->id;
            $leaveStats = DB::table('leave_requests')
                ->whereNull('deleted_at')
                ->when($scopedEmployeeIds !== null, function ($q) use ($scopedEmployeeIds) {
                    if (empty($scopedEmployeeIds)) {
                        $q->whereRaw('1 = 0');
                    } else {
                        $q->whereIn('employee_id', $scopedEmployeeIds);
                    }
                })
                ->selectRaw("
                    COUNT(CASE
                        WHEN status = 'approved'
                        AND start_date <= ?
                        AND end_date >= ?
                        THEN 1
                    END) as on_leave_today,
                    COUNT(CASE WHEN status = 'pending' AND (? IS NULL OR employee_id != ?) THEN 1 END) as pending_requests
                ", [$today, $today, $ownEmployeeId, $ownEmployeeId])
                ->first();

            // Get employee count (excluding security role, respecting location scope)
            $totalEmployees = DB::table('employee_profiles')
                ->when(! empty($excludedIds), fn ($q) => $q->whereNotIn('id', $excludedIds))
                ->when($scopedEmployeeIds !== null, function ($q) use ($scopedEmployeeIds) {
                    if (empty($scopedEmployeeIds)) {
                        $q->whereRaw('1 = 0');
                    } else {
                        $q->whereIn('id', $scopedEmployeeIds);
                    }
                })
                ->count();

            // Calculate rates
            $presentToday = (int) $attendanceStats->present_today;
            $presentYesterday = (int) $attendanceStats->present_yesterday;
            $absentToday = (int) $attendanceStats->absent_today;
            $absentYesterday = (int) $attendanceStats->absent_yesterday;
            $lastWeekPresent = (int) $attendanceStats->last_week_present;

            $attendanceRate = $totalEmployees > 0
                ? round(($presentToday / $totalEmployees) * 100, 1)
                : 0;

            $lastWeekDays = 5;
            $lastWeekRate = $totalEmployees > 0 && $lastWeekDays > 0
                ? round(($lastWeekPresent / ($totalEmployees * $lastWeekDays)) * 100, 1)
                : 0;

            return [
                'present_today' => $presentToday,
                'present_change' => $presentToday - $presentYesterday,
                'absent_today' => $absentToday,
                'absent_change' => $absentToday - $absentYesterday,
                'incomplete_checkouts' => (int) $attendanceStats->incomplete_checkouts,
                'on_leave_today' => (int) $leaveStats->on_leave_today,
                'remote_today' => $remoteToday,
                'attendance_rate' => $attendanceRate,
                'rate_change' => round($attendanceRate - $lastWeekRate, 1),
                'pending_requests' => (int) $leaveStats->pending_requests,
            ];
        });
    }

    /**
     * Clear attendance statistics cache
     */
    public function clearAttendanceCache(): void
    {
        cache()->forget(CacheConstants::CACHE_KEY_ATTENDANCE_STATISTICS.now()->format('Y-m-d-H'));
    }
}
