<?php

namespace App\Repositories;

use App\Constants\CacheConstants;
use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Interfaces\DashboardRepositoryInterface;
use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\LeaveRequest;
use App\Models\ProfileChangeRequest;
use App\Models\Project;
use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class DashboardRepository implements DashboardRepositoryInterface
{
    /**
     * Get employee_profiles.id values belonging to users with the 'security' role.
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

    /**
     * Get managed team IDs and scoped employee IDs for a Manager user.
     *
     * @return array{team_ids: array<int>, employee_ids: array<int>}
     */
    private function getManagerScope($user): array
    {
        $securityEmpIds = $this->getSecurityEmployeeIds();

        // Kepala Toko (Store Head): scoped to ALL teams & employees in their managed store(s)
        if ($user && method_exists($user, 'isStoreHead') && $user->isStoreHead()) {
            $managedStoreIds = $user->managedStoreIds();

            $teamIds = Team::query()
                ->whereIn('store_id', $managedStoreIds)
                ->pluck('id')
                ->all();

            $storeEmpIds = DB::table('job_information')
                ->join('employee_profiles', 'employee_profiles.id', '=', 'job_information.employee_id')
                ->join('users', 'users.id', '=', 'employee_profiles.user_id')
                ->whereIn('job_information.store_id', $managedStoreIds)
                ->whereNull('employee_profiles.deleted_at')
                ->where('users.is_active', true)
                ->whereNotIn('job_information.status', \App\Enums\JobStatus::inactiveValues())
                ->pluck('job_information.employee_id')
                ->all();

            $employeeIds = array_values(array_diff(array_unique($storeEmpIds), $securityEmpIds));

            return [
                'team_ids' => array_values(array_unique($teamIds)),
                'employee_ids' => $employeeIds,
            ];
        }

        $teamIds = Team::query()
            ->where('team_lead_id', $user->id)
            ->pluck('id')
            ->all();

        if (empty($teamIds) && $user->employeeProfile) {
            $teamIds = DB::table('team_members')
                ->where('employee_id', $user->employeeProfile->id)
                ->whereNull('left_at')
                ->pluck('team_id')
                ->all();

            if (empty($teamIds) && $user->employeeProfile->jobInformation?->team_id) {
                $teamIds = [$user->employeeProfile->jobInformation->team_id];
            }
        }

        if (empty($teamIds)) {
            return ['team_ids' => [], 'employee_ids' => []];
        }

        $memberEmpIds = DB::table('team_members')
            ->whereIn('team_id', $teamIds)
            ->whereNull('left_at')
            ->pluck('employee_id')
            ->all();

        $jobEmpIds = DB::table('job_information')
            ->whereIn('team_id', $teamIds)
            ->pluck('employee_id')
            ->all();

        $employeeIds = array_values(array_diff(array_unique(array_merge($memberEmpIds, $jobEmpIds)), $securityEmpIds));

        return [
            'team_ids' => array_values(array_unique($teamIds)),
            'employee_ids' => $employeeIds,
        ];
    }

    /**
     * Canonical active employees query aligned with Store::activeJobInformations():
     * active job status, non-deleted profile, active non-deleted user, excluding hidden roles (super-admin, security).
     *
     * @param  array<int>|null  $storeIds
     */
    private function activeEmployeesQuery(?array $storeIds = null): Builder
    {
        return EmployeeProfile::query()
            ->with(['user', 'jobInformation.store'])
            ->whereNull('employee_profiles.deleted_at')
            ->whereHas('user', function (Builder $uq) {
                $uq->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->whereDoesntHave('roles', function (Builder $rq) {
                        $rq->whereIn('name', ['super-admin', 'security']);
                    });
            })
            ->whereHas('jobInformation', function (Builder $jq) use ($storeIds) {
                $jq->whereNotIn('status', JobStatus::inactiveValues());
                if ($storeIds !== null) {
                    $jq->whereIn('store_id', $storeIds);
                }
            });
    }

    /**
     * Resolve current payroll attendance period (16th of previous month to min(today, 15th of current month))
     * and the immediately preceding payroll period for comparison.
     *
     * @return array{start: Carbon, end: Carbon, prev_start: Carbon, prev_end: Carbon, label: string}
     */
    public static function resolveAttendancePeriod(?Carbon $referenceDate = null): array
    {
        $today = ($referenceDate ? $referenceDate->copy() : now('Asia/Jakarta'))->startOfDay();
        $start = $today->copy()->subMonthNoOverflow()->day(16)->startOfDay();
        $cutoff15 = $today->copy()->day(15)->startOfDay();
        $end = $today->gt($cutoff15) ? $cutoff15 : $today->copy();

        $prevStart = $start->copy()->subMonthNoOverflow()->day(16)->startOfDay();
        $prevEnd = $start->copy()->subDay()->startOfDay();

        $label = $start->year === $end->year
            ? $start->format('d M').' – '.$end->format('d M Y')
            : $start->format('d M Y').' – '.$end->format('d M Y');

        return [
            'start' => $start,
            'end' => $end,
            'prev_start' => $prevStart,
            'prev_end' => $prevEnd,
            'label' => $label,
        ];
    }

    /**
     * Shared "Today" attendance snapshot used by both Dashboard and Attendance statistics.
     * Always filters by active employees in scope and attendance `date` (NOT `created_at`).
     *
     * @param  array<int>|null  $storeIds
     * @return array{date: string, clocked_in: int, on_leave: int, not_clocked_out: int}
     */
    public static function computeTodaySnapshot(?array $storeIds = null, ?Carbon $referenceDate = null): array
    {
        $todayStr = ($referenceDate ? $referenceDate->copy() : now('Asia/Jakarta'))->toDateString();

        if ($storeIds !== null && empty($storeIds)) {
            return [
                'date' => $todayStr,
                'clocked_in' => 0,
                'on_leave' => 0,
                'not_clocked_out' => 0,
            ];
        }

        $activeEmpIds = EmployeeProfile::query()
            ->whereNull('employee_profiles.deleted_at')
            ->whereHas('user', function (Builder $uq) {
                $uq->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->whereDoesntHave('roles', function (Builder $rq) {
                        $rq->whereIn('name', ['super-admin', 'security']);
                    });
            })
            ->whereHas('jobInformation', function (Builder $jq) use ($storeIds) {
                $jq->whereNotIn('status', JobStatus::inactiveValues());
                if ($storeIds !== null) {
                    $jq->whereIn('store_id', $storeIds);
                }
            })
            ->pluck('employee_profiles.id')
            ->all();

        if (empty($activeEmpIds)) {
            return [
                'date' => $todayStr,
                'clocked_in' => 0,
                'on_leave' => 0,
                'not_clocked_out' => 0,
            ];
        }

        $todayAttStats = DB::table('attendances')
            ->whereIn('employee_id', $activeEmpIds)
            ->whereDate('date', $todayStr)
            ->whereNotNull('check_in')
            ->selectRaw('
                COUNT(DISTINCT employee_id) as clocked_in,
                COUNT(DISTINCT CASE WHEN check_out IS NULL THEN employee_id END) as not_clocked_out
            ')
            ->first();

        $onLeaveToday = (int) DB::table('leave_requests')
            ->whereNull('deleted_at')
            ->whereIn('employee_id', $activeEmpIds)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $todayStr)
            ->whereDate('end_date', '>=', $todayStr)
            ->distinct('employee_id')
            ->count('employee_id');

        return [
            'date' => $todayStr,
            'clocked_in' => (int) ($todayAttStats->clocked_in ?? 0),
            'on_leave' => $onLeaveToday,
            'not_clocked_out' => (int) ($todayAttStats->not_clocked_out ?? 0),
        ];
    }

    /**
     * Compute shared HR/Admin/Manager dashboard metrics for an optional store scope.
     *
     * @param  array<int>|null  $storeIds
     * @return array<string, mixed>
     */
    private function computeOperationalStatistics($user, string $scopeName, ?array $storeIds = null): array
    {
        $today = now('Asia/Jakarta');
        $currentMonth = $today->month;
        $currentYear = $today->year;

        // 1. Active employees (same definition as Locations)
        $activeEmployees = ($storeIds !== null && empty($storeIds))
            ? collect()
            : $this->activeEmployeesQuery($storeIds)->get();

        $totalEmployees = $activeEmployees->count();
        $internalCount = 0;
        $vendorCount = 0;
        $addedThisMonth = 0;

        foreach ($activeEmployees as $emp) {
            $job = $emp->jobInformation;
            $empType = $job?->employment_type instanceof \BackedEnum
                ? strtolower($job->employment_type->value)
                : strtolower((string) ($job?->employment_type ?? ''));

            if ($empType === EmploymentType::VENDOR->value) {
                $vendorCount++;
            } else {
                $internalCount++;
            }

            if ($job?->start_date) {
                $startDate = Carbon::parse($job->start_date);
                if ($startDate->year === $currentYear && $startDate->month === $currentMonth) {
                    $addedThisMonth++;
                }
            }
        }

        // 2. Today snapshot (shared helper with Attendance statistics)
        $todaySnapshot = self::computeTodaySnapshot($storeIds, $today);

        // 3. Pending Approvals (Leave Requests + Profile Change Requests, respecting scope & permissions, excluding own requests)
        $ownEmployeeId = $user?->employeeProfile?->id;
        $authUserId = $user?->id;

        $pendingLeaves = 0;
        $canSeeLeaves = $user && ($user->can('leave-request-approve') || $user->can('leave-request-list'));
        if ($canSeeLeaves && ($storeIds === null || ! empty($storeIds))) {
            $leaveQuery = LeaveRequest::query()
                ->where('status', LeaveRequest::STATUS_PENDING)
                ->when($ownEmployeeId, fn (Builder $q) => $q->where('employee_id', '!=', $ownEmployeeId))
                ->whereHas('employee', function (Builder $eq) use ($storeIds) {
                    $eq->whereNull('deleted_at');
                    if ($storeIds !== null) {
                        $eq->whereHas('jobInformation', fn (Builder $jq) => $jq->whereIn('store_id', $storeIds));
                    }
                });
            $pendingLeaves = (int) $leaveQuery->count();
        }

        $pendingChangeRequests = 0;
        $canReviewChanges = $user && $user->can('profile-change-review');
        if ($canReviewChanges && ($storeIds === null || ! empty($storeIds))) {
            $pcrQuery = ProfileChangeRequest::query()
                ->where('status', ProfileChangeRequest::STATUS_PENDING)
                ->when($authUserId, fn (Builder $q) => $q->where('requested_by', '!=', $authUserId))
                ->when($ownEmployeeId, fn (Builder $q) => $q->where('employee_profile_id', '!=', $ownEmployeeId));
            if ($storeIds !== null) {
                $pcrQuery->whereHas('employeeProfile.jobInformation', fn (Builder $jq) => $jq->whereIn('store_id', $storeIds));
            }
            $pendingChangeRequests = (int) $pcrQuery->count();
        }

        // 4. Projects (computedStatus: ongoing + upcoming, respecting user access scope)
        $scopedProjects = Project::query()
            ->accessibleBy($user)
            ->get(['id', 'status', 'start_date', 'end_date', 'finished_at']);

        $ongoingProjects = 0;
        $upcomingProjects = 0;
        foreach ($scopedProjects as $proj) {
            $computed = $proj->computedStatus();
            if ($computed === 'ongoing') {
                $ongoingProjects++;
            } elseif ($computed === 'upcoming') {
                $upcomingProjects++;
            }
        }

        // 5. Optional legacy sections (only computed when feature flags are enabled)
        $teamsStats = ['total' => 0, 'new_teams' => 0];
        if (config('features.teams', false)) {
            $teamQuery = Team::query()->whereNull('deleted_at');
            if ($storeIds !== null) {
                $teamQuery->whereIn('store_id', $storeIds);
            }
            $teamsStats = [
                'total' => (int) (clone $teamQuery)->count(),
                'new_teams' => (int) (clone $teamQuery)
                    ->whereYear('created_at', $currentYear)
                    ->whereMonth('created_at', $currentMonth)
                    ->count(),
            ];
        }

        $tasksStats = ['completed' => 0, 'change' => 0];
        if (config('features.project_tasks', false)) {
            $empIds = $activeEmployees->pluck('id')->all();
            $tasksCompleted = empty($empIds)
                ? 0
                : (int) DB::table('project_tasks')
                    ->when($storeIds !== null, fn ($q) => $q->whereIn('assignee_id', $empIds))
                    ->whereIn('status', ['completed', 'done'])
                    ->count();
            $tasksStats = ['completed' => $tasksCompleted, 'change' => 0];
        }

        return [
            'scope' => $scopeName,
            'employees' => [
                'total' => $totalEmployees,
                'internal_count' => $internalCount,
                'vendor_count' => $vendorCount,
                'added_this_month' => $addedThisMonth,
            ],
            'teams' => $teamsStats,
            'today' => $todaySnapshot,
            'pending_approvals' => [
                'total' => $pendingLeaves + $pendingChangeRequests,
                'leave_requests' => $pendingLeaves,
                'change_requests' => $pendingChangeRequests,
            ],
            'tasks' => $tasksStats,
            'projects' => [
                'active' => $ongoingProjects,
                'ongoing' => $ongoingProjects,
                'upcoming' => $upcomingProjects,
                'new_projects' => $upcomingProjects,
            ],
        ];
    }

    public function getStatistics($user = null)
    {
        $user = $user ?: auth()->user();
        $isManagerOnly = $user && $user->hasRole('manager') && ! $user->hasAnyRole(['super-admin', 'admin', 'hr']);
        $isFinanceOnly = $user && $user->hasRole('finance') && ! $user->hasAnyRole(['super-admin', 'admin', 'hr', 'manager']);

        $securityEmpIds = $this->getSecurityEmployeeIds();

        // Finance-only role: payroll-scoped overview without exposing global HRIS employee/team/task stats
        if ($isFinanceOnly) {
            $paidPayrolls = (int) DB::table('payrolls')->whereNull('deleted_at')->where('status', 'paid')->count();
            $pendingPayrolls = (int) DB::table('payrolls')
                ->whereNull('deleted_at')
                ->whereIn('status', ['draft', 'pending', 'processing'])
                ->count();
            $totalPayrollEmployees = (int) DB::table('payroll_details')
                ->when(! empty($securityEmpIds), fn ($q) => $q->whereNotIn('employee_id', $securityEmpIds))
                ->distinct('employee_id')
                ->count('employee_id');

            return [
                'scope' => 'finance',
                'employees' => [
                    'total' => $totalPayrollEmployees,
                    'internal_count' => $totalPayrollEmployees,
                    'vendor_count' => 0,
                    'added_this_month' => 0,
                ],
                'teams' => [
                    'total' => 0,
                    'new_teams' => 0,
                ],
                'today' => null,
                'pending_approvals' => [
                    'total' => 0,
                    'leave_requests' => 0,
                    'change_requests' => 0,
                ],
                'tasks' => [
                    'completed' => $paidPayrolls,
                    'change' => 0,
                ],
                'projects' => [
                    'active' => $pendingPayrolls,
                    'ongoing' => 0,
                    'upcoming' => 0,
                    'new_projects' => 0,
                ],
            ];
        }

        // Manager role: scoped strictly to managed store(s) using the same shared calculators
        if ($isManagerOnly) {
            $managedStoreIds = method_exists($user, 'scopedStoreIds')
                ? ($user->scopedStoreIds() ?? [])
                : [];

            $cacheKey = CacheConstants::CACHE_KEY_DASHBOARD_STATISTICS.'manager_'.$user->id.'_'.now()->format('Y-m-d-H-i');

            return cache()->remember($cacheKey, CacheConstants::FIVE_MINUTES, function () use ($user, $managedStoreIds) {
                return $this->computeOperationalStatistics($user, 'store', $managedStoreIds);
            });
        }

        $userId = $user?->id ?? 0;
        $cacheKey = CacheConstants::CACHE_KEY_DASHBOARD_STATISTICS.'global_'.$userId.'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::FIVE_MINUTES, function () use ($user) {
            return $this->computeOperationalStatistics($user, 'global', null);
        });
    }

    public static function forgetEmployeeStatisticsCache(int $employeeId): void
    {
        $now = now();
        cache()->forget(CacheConstants::CACHE_KEY_DASHBOARD_STATISTICS.'employee_'.$employeeId.'_'.$now->format('Y-m-d-H'));
        cache()->forget(CacheConstants::CACHE_KEY_DASHBOARD_STATISTICS.'employee_'.$employeeId.'_'.$now->copy()->subHour()->format('Y-m-d-H'));
    }

    public function getEmployeeStatistics(int $employeeId)
    {
        $cacheKey = CacheConstants::CACHE_KEY_DASHBOARD_STATISTICS.'employee_'.$employeeId.'_'.now()->format('Y-m-d-H');

        $stats = cache()->remember($cacheKey, CacheConstants::FIVE_MINUTES, function () use ($employeeId) {
            $today = now('Asia/Jakarta')->startOfDay();
            $startOfMonth = $today->copy()->startOfMonth()->toDateString();
            $endOfMonth = $today->copy()->endOfMonth()->toDateString();
            $yesterday = $today->copy()->subDay()->toDateString();

            $attStats = DB::table('attendances')
                ->where('employee_id', $employeeId)
                ->whereBetween('date', [$startOfMonth, $endOfMonth])
                ->selectRaw("
                    COUNT(CASE WHEN status IN ('present', 'late') THEN 1 END) as present_days,
                    COUNT(CASE WHEN status = 'absent' THEN 1 END) as absent_days,
                    COUNT(CASE WHEN status = 'sick_leave' THEN 1 END) as sick_days,
                    COUNT(CASE WHEN status = 'late' THEN 1 END) as late_days
                ")
                ->first();

            $presentDays = (int) ($attStats->present_days ?? 0);
            $absentDays = (int) ($attStats->absent_days ?? 0);
            $sickDays = (int) ($attStats->sick_days ?? 0);
            $lateDays = (int) ($attStats->late_days ?? 0);

            $tasksData = [
                'done' => 0,
                'done_yesterday' => 0,
                'in_progress' => 0,
                'todo' => 0,
                'review' => 0,
            ];

            if (config('features.project_tasks', false)) {
                $taskStats = DB::table('project_tasks')
                    ->where('assignee_id', $employeeId)
                    ->selectRaw("
                        COUNT(CASE WHEN status = 'done' THEN 1 END) as total_done,
                        COUNT(CASE WHEN status = 'in_progress' THEN 1 END) as in_progress,
                        COUNT(CASE WHEN status = 'todo' THEN 1 END) as todo,
                        COUNT(CASE WHEN status = 'review' THEN 1 END) as review,
                        COUNT(CASE
                            WHEN status = 'done'
                            AND DATE(updated_at) = ?
                            THEN 1
                        END) as done_yesterday
                    ", [$yesterday])
                    ->first();

                $tasksData = [
                    'done' => (int) ($taskStats->total_done ?? 0),
                    'done_yesterday' => (int) ($taskStats->done_yesterday ?? 0),
                    'in_progress' => (int) ($taskStats->in_progress ?? 0),
                    'todo' => (int) ($taskStats->todo ?? 0),
                    'review' => (int) ($taskStats->review ?? 0),
                ];
            }

            // Active projects (computedStatus in ongoing/upcoming, excluding soft-deleted)
            $assignedProjects = Project::query()
                ->whereHas('activeMembers', fn (Builder $mq) => $mq->where('employee_id', $employeeId))
                ->get(['id', 'status', 'start_date', 'end_date', 'finished_at'])
                ->filter(fn (Project $p) => in_array($p->computedStatus(), ['ongoing', 'upcoming'], true))
                ->count();

            $ledProjects = Project::query()
                ->where('project_leader_id', $employeeId)
                ->get(['id', 'status', 'start_date', 'end_date', 'finished_at'])
                ->filter(fn (Project $p) => in_array($p->computedStatus(), ['ongoing', 'upcoming'], true))
                ->count();

            return [
                'attendance' => [
                    'present_days' => $presentDays,
                    'absent_days' => $absentDays,
                    'sick_days' => $sickDays,
                    'late_days' => $lateDays,
                ],
                'tasks' => $tasksData,
                'projects' => [
                    'assigned_active' => $assignedProjects,
                    'led_active' => $ledProjects,
                ],
            ];
        });

        // Fresh real-time total_hours_worked (current month) & centralized leave_balance (via LeaveBalanceService)
        $startOfMonth = now()->startOfMonth()->toDateString();
        $endOfMonth = now()->endOfMonth()->toDateString();
        $completedAtts = DB::table('attendances')
            ->where('employee_id', $employeeId)
            ->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->whereNotNull('check_in')
            ->whereNotNull('check_out')
            ->get(['check_in', 'check_out']);

        $totalMinutes = 0;
        foreach ($completedAtts as $att) {
            $in = Carbon::parse($att->check_in);
            $out = Carbon::parse($att->check_out);
            if ($out->greaterThan($in)) {
                $totalMinutes += $in->diffInMinutes($out);
            }
        }

        $stats['total_hours_worked'] = round($totalMinutes / 60, 1);

        $empModel = \App\Models\EmployeeProfile::with('jobInformation')->find($employeeId);
        if ($empModel) {
            $leaveSummary = app(\App\Services\LeaveBalanceService::class)->getAnnualLeaveSummary($empModel);
            $stats['leave_balance'] = $leaveSummary['remaining'];
            $stats['leave_entitled'] = $leaveSummary['entitled'];
            $stats['leave_used'] = $leaveSummary['used'];
            $stats['leave_pending'] = $leaveSummary['pending'];
            $stats['leave_available'] = $leaveSummary['available'];
            $stats['leave_year'] = $leaveSummary['year'];
            $stats['leave_eligible'] = $leaveSummary['eligible'];
            $stats['leave_eligible_from'] = $leaveSummary['eligible_from'];
            $stats['leave_eligible_from_label'] = $leaveSummary['eligible_from_label'];
        } else {
            $stats['leave_balance'] = 0;
            $stats['leave_entitled'] = 0;
            $stats['leave_used'] = 0;
            $stats['leave_pending'] = 0;
            $stats['leave_available'] = 0;
            $stats['leave_year'] = now()->year;
            $stats['leave_eligible'] = false;
            $stats['leave_eligible_from'] = null;
            $stats['leave_eligible_from_label'] = null;
        }

        return $stats;
    }

    /**
     * Build fresh recent activities for a single employee (clock in/out, leaves, profile updates, tasks).
     * Computed outside the 1-hour stats cache so new actions appear immediately.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getEmployeeRecentActivities(int $employeeId): array
    {
        $activities = collect();

        // 1. Clock-in & clock-out records
        $recentAttendances = DB::table('attendances')
            ->where('employee_id', $employeeId)
            ->orderByDesc('date')
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['id', 'status', 'date', 'check_in', 'check_out', 'created_at', 'updated_at']);

        foreach ($recentAttendances as $att) {
            $statusLabel = ucfirst(str_replace('_', ' ', (string) ($att->status ?? 'present')));
            if (! empty($att->check_in)) {
                $checkInTime = strlen((string) $att->check_in) >= 16
                    ? substr((string) $att->check_in, 11, 5)
                    : substr((string) $att->check_in, 0, 5);
                $checkInTimestamp = strlen((string) $att->check_in) >= 16
                    ? (string) $att->check_in
                    : trim(((string) $att->date).' '.((string) $att->check_in));
                $activities->push([
                    'id' => 'att-in-'.$att->id,
                    'type' => 'check_in',
                    'title' => "Clocked in at {$checkInTime} ({$statusLabel})",
                    'created_at' => $checkInTimestamp ?: ($att->created_at ?? $att->date),
                ]);
            } else {
                $activities->push([
                    'id' => 'att-'.$att->id,
                    'type' => 'check_in',
                    'title' => "Attendance recorded ({$statusLabel})",
                    'created_at' => $att->created_at ?? $att->date,
                ]);
            }

            if (! empty($att->check_out)) {
                $checkOutTime = strlen((string) $att->check_out) >= 16
                    ? substr((string) $att->check_out, 11, 5)
                    : substr((string) $att->check_out, 0, 5);
                $checkOutTimestamp = strlen((string) $att->check_out) >= 16
                    ? (string) $att->check_out
                    : trim(((string) $att->date).' '.((string) $att->check_out));
                $activities->push([
                    'id' => 'att-out-'.$att->id,
                    'type' => 'check_out',
                    'title' => "Clocked out at {$checkOutTime}",
                    'created_at' => $checkOutTimestamp ?: ($att->updated_at ?? $att->date),
                ]);
            }
        }

        // 2. Leave requests & status updates
        $recentLeaves = DB::table('leave_requests')
            ->where('employee_id', $employeeId)
            ->orderByDesc('updated_at')
            ->limit(5)
            ->get(['id', 'leave_type', 'status', 'start_date', 'created_at', 'updated_at']);

        foreach ($recentLeaves as $leave) {
            $typeLabel = ucfirst(str_replace('_', ' ', (string) $leave->leave_type));
            $statusLabel = ucfirst((string) $leave->status);
            $activities->push([
                'id' => 'leave-'.$leave->id,
                'type' => 'leave',
                'title' => "Leave request ({$typeLabel} — {$statusLabel})",
                'created_at' => $leave->updated_at ?? $leave->created_at,
            ]);
        }

        // 3. Profile change requests (specific section & review outcome)
        if (DB::getSchemaBuilder()->hasTable('profile_change_requests')) {
            $sectionLabels = [
                'personal_identity' => 'Personal Identity',
                'tax_bpjs' => 'Tax & BPJS',
                'bank_information' => 'Bank Information',
                'family_members' => 'Family Members',
                'educations' => 'Education',
                'work_experiences' => 'Work Experience',
                'certifications' => 'Certifications',
            ];

            $recentChangeRequests = DB::table('profile_change_requests')
                ->where('employee_profile_id', $employeeId)
                ->orderByDesc('updated_at')
                ->limit(8)
                ->get(['id', 'section', 'status', 'created_at', 'updated_at', 'reviewed_at']);

            foreach ($recentChangeRequests as $cr) {
                $secLabel = $sectionLabels[(string) $cr->section]
                    ?? ucwords(str_replace('_', ' ', (string) $cr->section));
                $crStatus = strtolower((string) $cr->status);

                $crTitle = match ($crStatus) {
                    'approved' => "Change request approved ({$secLabel})",
                    'rejected' => "Change request rejected ({$secLabel})",
                    'cancelled' => "Cancelled change request ({$secLabel})",
                    default => "Submitted a change request ({$secLabel})",
                };

                $activities->push([
                    'id' => 'pcr-'.$cr->id,
                    'type' => 'profile',
                    'title' => $crTitle,
                    'created_at' => $cr->reviewed_at ?? $cr->updated_at ?? $cr->created_at,
                ]);
            }
        }

        // 4. Own profile / account updates from permanent audit_logs table
        $userId = DB::table('employee_profiles')
            ->where('id', $employeeId)
            ->value('user_id');

        if ($userId && DB::getSchemaBuilder()->hasTable('audit_logs')) {
            $auditEntries = DB::table('audit_logs')
                ->where('user_id', (int) $userId)
                ->whereIn('type', ['request', 'audit'])
                ->orderByDesc('created_at')
                ->limit(25)
                ->get(['uuid', 'type', 'event', 'content', 'created_at']);

            foreach ($auditEntries as $entry) {
                $content = json_decode((string) $entry->content, true) ?: [];
                $status = (int) ($content['response_status'] ?? 200);
                if ($status >= 400) {
                    continue;
                }

                $uri = strtolower((string) ($content['uri'] ?? ''));
                $method = strtoupper((string) ($content['method'] ?? ''));
                $mfaEvent = (string) ($content['mfa_event'] ?? $entry->event ?? '');

                $title = null;
                $activityType = 'profile';

                if ($mfaEvent === 'mfa_enabled') {
                    $title = 'Enabled Two-Factor Authentication (MFA)';
                    $activityType = 'security';
                } elseif ($mfaEvent === 'mfa_disabled') {
                    $title = 'Disabled Two-Factor Authentication (MFA)';
                    $activityType = 'security';
                } elseif ($mfaEvent === 'recovery_codes_regenerated') {
                    $title = 'Regenerated MFA recovery codes';
                    $activityType = 'security';
                } elseif ($mfaEvent === 'password_changed' || (in_array($method, ['PUT', 'PATCH', 'POST'], true) && str_contains($uri, 'change-password'))) {
                    $title = 'Updated account password';
                    $activityType = 'security';
                } elseif (in_array($method, ['PUT', 'PATCH', 'POST'], true) && str_contains($uri, 'my-profile') && ! str_contains($uri, 'change-requests')) {
                    $title = 'Updated contact & address';
                    $activityType = 'profile';
                }

                if ($title !== null) {
                    $activities->push([
                        'id' => 'audit-'.$entry->uuid,
                        'type' => $activityType,
                        'title' => $title,
                        'created_at' => $entry->created_at,
                    ]);
                }
            }
        }

        // 5. Assigned task updates
        $recentTasks = DB::table('project_tasks')
            ->where('assignee_id', $employeeId)
            ->orderByDesc('updated_at')
            ->limit(5)
            ->get(['id', 'name', 'status', 'updated_at']);

        foreach ($recentTasks as $task) {
            $activities->push([
                'id' => 'task-'.$task->id,
                'type' => 'task_completed',
                'title' => 'Task: '.$task->name.' ('.ucfirst(str_replace('_', ' ', (string) $task->status)).')',
                'created_at' => $task->updated_at,
            ]);
        }

        $sorted = $activities
            ->sortByDesc(fn ($item) => strtotime((string) ($item['created_at'] ?? '')) ?: 0)
            ->values();

        // Merge consecutive identical activities on the same calendar day (e.g., "Updated contact & address (3×)")
        $grouped = [];
        foreach ($sorted as $item) {
            $dayKey = ! empty($item['created_at'])
                ? date('Y-m-d', strtotime((string) $item['created_at']) ?: time())
                : '';
            $baseTitle = (string) ($item['title'] ?? '');
            $lastIndex = count($grouped) - 1;

            if (
                $lastIndex >= 0 &&
                $grouped[$lastIndex]['_base_title'] === $baseTitle &&
                $grouped[$lastIndex]['_day_key'] === $dayKey
            ) {
                $grouped[$lastIndex]['_count']++;
            } else {
                $grouped[] = [
                    'id' => $item['id'],
                    'type' => $item['type'],
                    'title' => $baseTitle,
                    'created_at' => $item['created_at'],
                    '_base_title' => $baseTitle,
                    '_day_key' => $dayKey,
                    '_count' => 1,
                ];
            }
        }

        return collect($grouped)
            ->take(8)
            ->map(function (array $row): array {
                $title = $row['_count'] > 1
                    ? $row['_base_title'].' ('.$row['_count'].'×)'
                    : $row['_base_title'];

                return [
                    'id' => $row['id'],
                    'type' => $row['type'],
                    'title' => $title,
                    'created_at' => $row['created_at'],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Get contextual badge counts for Quick Actions in a single lightweight request
     */
    public function getQuickActionCounts($user): array
    {
        $counts = [
            'pending_leave_requests' => 0,
            'pending_payrolls' => 0,
            'brand_threats_count' => 0,
            'expiring_ssl_count' => 0,
            'breached_emails_count' => 0,
            'failed_logins_24h_count' => 0,
            'my_pending_leaves' => 0,
            'my_pending_tasks' => 0,
        ];

        if (! $user) {
            return $counts;
        }

        $roles = method_exists($user, 'getRoleNames') ? $user->getRoleNames()->toArray() : [];
        $isAdmin = in_array('admin', $roles) || in_array('super-admin', $roles);
        $isSecurity = in_array('security', $roles);
        $isManagerOnly = in_array('manager', $roles) && ! $isAdmin && ! in_array('hr', $roles);
        $isHr = in_array('hr', $roles);
        $isFinance = in_array('finance', $roles);

        if ($isManagerOnly) {
            // Manager only counts pending leave requests from their managed team
            $scope = $this->getManagerScope($user);
            $counts['pending_leave_requests'] = empty($scope['employee_ids'])
                ? 0
                : (int) DB::table('leave_requests')
                    ->whereIn('employee_id', $scope['employee_ids'])
                    ->where('status', 'pending')
                    ->count();
        } elseif ($isAdmin || $isHr || $user->can('leave-request-approve')) {
            $counts['pending_leave_requests'] = (int) DB::table('leave_requests')
                ->where('status', 'pending')
                ->count();
        }

        if ($isAdmin || $isFinance || $user->can('payroll-list')) {
            $counts['pending_payrolls'] = (int) DB::table('payrolls')
                ->where('status', 'pending')
                ->count();
        }

        if ($isAdmin || $isSecurity || $user->can('cti.brand-protection.view')) {
            $secStats = $this->getSecurityStatistics();
            $counts['brand_threats_count'] = (int) ($secStats['suspicious_domains_count'] ?? 0);
            $counts['expiring_ssl_count'] = (int) ($secStats['expiring_ssl_count'] ?? 0);
            $counts['breached_emails_count'] = (int) ($secStats['breached_emails_count'] ?? 0);
            $counts['failed_logins_24h_count'] = (int) ($secStats['failed_logins_24h_count'] ?? 0);
        }

        $employeeId = $user->employeeProfile?->id;
        if ($employeeId) {
            $counts['my_pending_leaves'] = (int) DB::table('leave_requests')
                ->where('employee_id', $employeeId)
                ->where('status', 'pending')
                ->count();

            $counts['my_pending_tasks'] = (int) DB::table('project_tasks')
                ->where('assignee_id', $employeeId)
                ->whereIn('status', ['todo', 'in_progress'])
                ->count();
        }

        return $counts;
    }

    public function getSecurityStatistics(): array
    {
        // 1. Jumlah suspicious domain baru dari BrandScanResult
        $suspiciousDomainsCount = 0;
        $recentBrandThreats = [];
        if (DB::getSchemaBuilder()->hasTable('brand_scan_results')) {
            $suspiciousDomainsCount = (int) DB::table('brand_scan_results')
                ->distinct('domain')
                ->count('domain');

            $recentBrandThreats = DB::table('brand_scan_results')
                ->orderByDesc('created_at')
                ->limit(5)
                ->get(['id', 'domain', 'fuzzer', 'urlscan_status', 'urlscan_malicious', 'urlscan_score', 'created_at'])
                ->toArray();
        }

        // 2. SSL expiring count (only from real DB records if available; no hardcoded dates)
        $expiringSslCount = 0;

        // 3. Jumlah email karyawan terdampak breach
        $breachedEmailsCount = 0;
        $recentBreaches = [];
        if (DB::getSchemaBuilder()->hasTable('breach_checks')) {
            $breachedEmailsCount = (int) DB::table('breach_checks')
                ->where('is_breached', true)
                ->distinct('email')
                ->count('email');

            $recentBreaches = DB::table('breach_checks')
                ->orderByDesc('checked_at')
                ->limit(5)
                ->get(['id', 'email', 'is_breached', 'breaches', 'checked_at'])
                ->map(function ($row) {
                    $row->breaches = is_string($row->breaches)
                        ? (json_decode($row->breaches, true) ?: [])
                        : ($row->breaches ?: []);

                    return $row;
                })
                ->toArray();
        }

        // 4. Login gagal 24 jam terakhir
        $failedLogins24hCount = 0;
        if (DB::getSchemaBuilder()->hasTable('audit_logs')) {
            try {
                $sinceUtc = now()->subHours(24)->setTimezone('UTC')->format('Y-m-d H:i:s');
                $failedLogins24hCount = (int) DB::table('audit_logs')
                    ->where('type', 'request')
                    ->where('created_at', '>=', $sinceUtc)
                    ->where('content', 'like', '%/login%')
                    ->get(['content'])
                    ->filter(function ($entry) {
                        $c = json_decode((string) $entry->content, true) ?: [];
                        $uri = (string) ($c['uri'] ?? '');
                        $status = (int) ($c['response_status'] ?? 200);

                        return stripos($uri, '/login') !== false && $status >= 400;
                    })
                    ->count();
            } catch (\Throwable $e) {
                $failedLogins24hCount = 0;
            }
        }

        // 5. Users without MFA enabled
        $usersWithoutMfaCount = (int) DB::table('users')
            ->whereNull('deleted_at')
            ->whereNull('mfa_enabled_at')
            ->count();

        // 6. Failed MFA attempts in the last 24 hours
        $mfaFailed24hCount = 0;
        if (DB::getSchemaBuilder()->hasTable('audit_logs')) {
            try {
                $sinceUtc = now()->subHours(24)->setTimezone('UTC')->format('Y-m-d H:i:s');
                $mfaFailed24hCount = (int) DB::table('audit_logs')
                    ->where('type', 'request')
                    ->where('created_at', '>=', $sinceUtc)
                    ->where('content', 'like', '%"mfa_event":"mfa_failed"%')
                    ->count();
            } catch (\Throwable $e) {
                $mfaFailed24hCount = 0;
            }
        }

        return [
            'suspicious_domains_count' => $suspiciousDomainsCount,
            'expiring_ssl_count' => $expiringSslCount,
            'breached_emails_count' => $breachedEmailsCount,
            'failed_logins_24h_count' => $failedLogins24hCount,
            'users_without_mfa_count' => $usersWithoutMfaCount,
            'mfa_failed_24h_count' => $mfaFailed24hCount,
            'recent_brand_threats' => $recentBrandThreats,
            'recent_breaches' => $recentBreaches,
        ];
    }

    /**
     * Clear dashboard statistics cache
     */
    public function clearDashboardCache(): void
    {
        cache()->forget(CacheConstants::CACHE_KEY_DASHBOARD_STATISTICS . now()->format('Y-m-d-H'));
    }
}
