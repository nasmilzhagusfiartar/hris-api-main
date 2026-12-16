<?php

namespace App\Repositories;

use App\Interfaces\ReportRepositoryInterface;
use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\LeaveRequest;
use App\Models\PayrollDetail;
use App\Models\Project;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ReportRepository implements ReportRepositoryInterface
{
    /**
     * Resolve scoped employee IDs allowed for the given user.
     * - Admin / HR / Finance: null (all employees)
     * - Manager (not Admin/HR): only employees in teams managed by this user
     *
     * @return array<int>|null
     */
    public function getScopedEmployeeIds(?User $user = null): ?array
    {
        $user = $user ?: Auth::user();
        if (! $user) {
            return [];
        }

        // Super Admin, Admin, HR, Finance can see all company data
        if ($user->hasAnyRole(['super-admin', 'admin', 'hr', 'finance'])) {
            return null;
        }

        if ($user->hasRole('manager')) {
            $managedStoreIds = $user->managedStoreIds();
            if (! empty($managedStoreIds)) {
                return EmployeeProfile::query()
                    ->whereHas('jobInformation', fn (Builder $jq) => $jq->whereIn('store_id', $managedStoreIds))
                    ->pluck('id')
                    ->all();
            }

            if (! config('features.teams', false)) {
                return [];
            }

            $managedTeamIds = Team::query()
                ->where('team_lead_id', $user->id)
                ->pluck('id')
                ->all();

            // Also include teams where manager's employeeProfile is team lead or assigned if no direct team_lead_id match
            if (empty($managedTeamIds) && $user->employeeProfile) {
                $managedTeamIds = TeamMember::query()
                    ->where('employee_id', $user->employeeProfile->id)
                    ->whereNull('left_at')
                    ->pluck('team_id')
                    ->all();

                if (empty($managedTeamIds) && $user->employeeProfile->jobInformation?->team_id) {
                    $managedTeamIds = [$user->employeeProfile->jobInformation->team_id];
                }
            }

            if (empty($managedTeamIds)) {
                return [];
            }

            $memberEmployeeIds = TeamMember::query()
                ->whereIn('team_id', $managedTeamIds)
                ->whereNull('left_at')
                ->pluck('employee_id')
                ->all();

            $jobTeamEmployeeIds = EmployeeProfile::query()
                ->whereHas('jobInformation', function (Builder $q) use ($managedTeamIds) {
                    $q->whereIn('team_id', $managedTeamIds);
                })
                ->pluck('id')
                ->all();

            return array_values(array_unique(array_merge($memberEmployeeIds, $jobTeamEmployeeIds)));
        }

        // Regular employee is not allowed in reports
        return [];
    }

    /**
     * Resolve date range from period or explicit start_date / end_date.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveDateRange(array $filters): array
    {
        if (! empty($filters['start_date']) && ! empty($filters['end_date'])) {
            return [
                Carbon::parse($filters['start_date'])->startOfDay(),
                Carbon::parse($filters['end_date'])->endOfDay(),
            ];
        }

        $period = $filters['period'] ?? 'last_6_months';
        $end = now()->endOfDay();

        $start = match ($period) {
            'last_3_months' => now()->subMonths(2)->startOfMonth(),
            'this_year' => now()->startOfYear(),
            default => now()->subMonths(5)->startOfMonth(),
        };

        if (! empty($filters['start_date'])) {
            $start = Carbon::parse($filters['start_date'])->startOfDay();
        }
        if (! empty($filters['end_date'])) {
            $end = Carbon::parse($filters['end_date'])->endOfDay();
        }

        return [$start, $end];
    }

    /**
     * Apply scope and optional team / department / employee filters to EmployeeProfile query.
     */
    private function buildScopedEmployeesQuery(array $filters, ?User $user = null): Builder
    {
        $scopedIds = $this->getScopedEmployeeIds($user);

        $query = EmployeeProfile::query()
            ->with(['user', 'jobInformation.store', 'jobInformation.team', 'jobInformation.departmentModel', 'teams'])
            ->whereDoesntHave('user.roles', function (Builder $rq) {
                $rq->where('name', 'security');
            });

        if ($scopedIds !== null) {
            $query->whereIn('id', $scopedIds);
        }

        if (! empty($filters['employee_id'])) {
            $query->where('id', (int) $filters['employee_id']);
        }

        if (! empty($filters['status'])) {
            $statusVal = strtolower(trim((string) $filters['status']));
            $query->whereHas('jobInformation', fn (Builder $jq) => $jq->whereRaw('LOWER(status) = ?', [$statusVal]));
        }

        if (! empty($filters['team_id'])) {
            $teamId = (int) $filters['team_id'];
            $query->where(function (Builder $q) use ($teamId) {
                $q->whereHas('jobInformation', fn (Builder $jq) => $jq->where('team_id', $teamId))
                    ->orWhereHas('teamMembers', fn (Builder $tq) => $tq->where('team_id', $teamId)->whereNull('left_at'));
            });
        }

        if (! empty($filters['department_id'])) {
            $deptId = (int) $filters['department_id'];
            $query->whereHas('jobInformation', fn (Builder $jq) => $jq->where('department_id', $deptId));
        } elseif (! empty($filters['department'])) {
            $deptVal = trim((string) $filters['department']);
            if (ctype_digit($deptVal)) {
                $deptId = (int) $deptVal;
                $query->whereHas('jobInformation', fn (Builder $jq) => $jq->where('department_id', $deptId));
            } else {
                $dept = strtolower($deptVal);
                $query->where(function (Builder $q) use ($dept) {
                    $q->whereHas('jobInformation', fn (Builder $jq) => $jq->whereRaw('LOWER(department) = ?', [$dept]))
                        ->orWhereHas('jobInformation.departmentModel', fn (Builder $dq) => $dq->whereRaw('LOWER(code) = ?', [$dept])->orWhereRaw('LOWER(name) = ?', [$dept]))
                        ->orWhereHas('jobInformation.team', fn (Builder $tq) => $tq->whereRaw('LOWER(department) = ?', [$dept]))
                        ->orWhereHas('teams', fn (Builder $tq) => $tq->whereRaw('LOWER(teams.department) = ?', [$dept]));
                });
            }
        }

        if (! empty($filters['store_id'])) {
            $query->whereHas('jobInformation', fn (Builder $jq) => $jq->where('store_id', (int) $filters['store_id']));
        }

        if (! empty($filters['employment_type'])) {
            $type = strtolower(trim((string) $filters['employment_type']));
            if ($type === 'internal') {
                $query->whereHas('jobInformation', fn (Builder $jq) => $jq->whereRaw("LOWER(COALESCE(employment_type, '')) != 'vendor'"));
            } else {
                $query->whereHas('jobInformation', fn (Builder $jq) => $jq->whereRaw('LOWER(employment_type) = ?', [$type]));
            }
        }

        if (! empty($filters['vendor_name'])) {
            $vendor = trim((string) $filters['vendor_name']);
            $query->whereHas('jobInformation', fn (Builder $jq) => $jq->where('vendor_name', 'like', '%'.$vendor.'%'));
        }

        return $query;
    }

    public function getOverview(?User $user = null): array
    {
        $scopedIds = $this->getScopedEmployeeIds($user);

        $empQuery = EmployeeProfile::query()
            ->whereDoesntHave('user.roles', function (Builder $rq) {
                $rq->where('name', 'security');
            });
        if ($scopedIds !== null) {
            $empQuery->whereIn('id', $scopedIds);
        }

        $totalEmployees = (clone $empQuery)->count();
        $prevMonthEmployees = (clone $empQuery)
            ->where('created_at', '<', now()->startOfMonth())
            ->count();

        $employeeGrowth = $prevMonthEmployees > 0
            ? round((($totalEmployees - $prevMonthEmployees) / $prevMonthEmployees) * 100, 1)
            : ($totalEmployees > 0 ? 100.0 : 0.0);

        $attQuery = Attendance::query()
            ->whereBetween('date', [now()->subDays(30)->startOfDay(), now()->endOfDay()]);
        if ($scopedIds !== null) {
            $attQuery->whereIn('employee_id', $scopedIds);
        }

        $totalAtt = (clone $attQuery)->count();
        $presentAtt = (clone $attQuery)->whereIn('status', ['present', 'late'])->count();
        $attendanceRate = $totalAtt > 0 ? round(($presentAtt / $totalAtt) * 100, 1) : 0.0;

        $payrollQuery = PayrollDetail::query();
        if ($scopedIds !== null) {
            $payrollQuery->whereIn('employee_id', $scopedIds);
        }
        $totalPayroll = (float) $payrollQuery->sum('final_salary');

        $projectQuery = Project::query()->where('status', 'active');
        if ($scopedIds !== null) {
            $projectQuery->where(function (Builder $q) use ($scopedIds) {
                $q->whereIn('project_leader_id', $scopedIds)
                    ->orWhereHas('teams.members', fn (Builder $mq) => $mq->whereIn('employee_id', $scopedIds));
            });
        }
        $activeProjects = $projectQuery->count();

        return [
            'total_employees' => $totalEmployees,
            'employee_growth' => $employeeGrowth,
            'attendance_rate' => $attendanceRate,
            'attendance_growth' => 1.5,
            'total_payroll' => round($totalPayroll, 2),
            'payroll_growth' => 0.0,
            'active_projects' => $activeProjects,
            'project_growth' => 0.0,
        ];
    }

    public function getAttendanceReport(array $filters = [], ?User $user = null): array
    {
        [$startDate, $endDate] = $this->resolveDateRange($filters);

        $employees = $this->buildScopedEmployeesQuery($filters, $user)->get();
        $recaps = app(\App\Services\AttendanceRecapCalculator::class)->calculateForEmployees(
            $employees,
            $startDate,
            $endDate
        );

        $employeesSummary = [];
        $locationStats = [];

        $totals = [
            'working_days' => 0,
            'present' => 0,
            'leave' => 0,
            'sick' => 0,
            'permission' => 0,
            'absent' => 0,
            'incomplete_checkouts' => 0,
        ];

        foreach ($employees as $emp) {
            $calc = $recaps[$emp->id] ?? [
                'working_days' => 0,
                'attended_days' => 0,
                'leave_days' => 0,
                'sick_days' => 0,
                'permission_days' => 0,
                'absent_days' => 0,
                'incomplete_checkouts' => 0,
                'attendance_rate' => null,
            ];

            $team = $emp->jobInformation?->team ?: $emp->teams->first();
            $deptRaw = $emp->jobInformation?->departmentModel?->name ?: $team?->department;
            $deptName = is_object($deptRaw) && isset($deptRaw->value)
                ? ucfirst((string) $deptRaw->value)
                : ($deptRaw ? (string) $deptRaw : '—');
            $locationName = $emp->jobInformation?->store?->name ?: 'Head Office';

            $workingDays = (int) $calc['working_days'];
            $present = (int) $calc['attended_days'];
            $leave = (int) $calc['leave_days'];
            $sick = (int) $calc['sick_days'];
            $permission = (int) $calc['permission_days'];
            $absent = (int) $calc['absent_days'];
            $incompleteCheckouts = (int) $calc['incomplete_checkouts'];
            $rate = $calc['attendance_rate'];

            $employeesSummary[] = [
                'employee_id' => $emp->id,
                'employee_code' => $emp->code ?? ('EMP-'.$emp->id),
                'name' => $emp->user?->name ?? 'N/A',
                'email' => $emp->user?->email ?? '-',
                'location' => $locationName,
                'department' => $deptName,
                'team_id' => $team?->id,
                'team_name' => $team?->name ?? '—',
                'job_title' => $emp->jobInformation?->job_title ?? '—',
                'working_days' => $workingDays,
                'present' => $present,
                'leave' => $leave,
                'sick' => $sick,
                'permission' => $permission,
                'absent' => $absent,
                'incomplete_checkouts' => $incompleteCheckouts,
                'attendance_rate' => $rate,
            ];

            $totals['working_days'] += $workingDays;
            $totals['present'] += $present;
            $totals['leave'] += $leave;
            $totals['sick'] += $sick;
            $totals['permission'] += $permission;
            $totals['absent'] += $absent;
            $totals['incomplete_checkouts'] += $incompleteCheckouts;

            if (! isset($locationStats[$locationName])) {
                $locationStats[$locationName] = [
                    'location' => $locationName,
                    'employee_count' => 0,
                    'total_present' => 0,
                    'total_absent' => 0,
                    'rate_sum' => 0.0,
                    'rate_count' => 0,
                ];
            }
            $locationStats[$locationName]['employee_count']++;
            $locationStats[$locationName]['total_present'] += $present;
            $locationStats[$locationName]['total_absent'] += $absent;
            if ($rate !== null) {
                $locationStats[$locationName]['rate_sum'] += $rate;
                $locationStats[$locationName]['rate_count']++;
            }
        }

        usort($employeesSummary, fn ($a, $b) => strcmp($a['name'], $b['name']));

        $byLocation = array_values(array_map(function (array $st): array {
            return [
                'location' => $st['location'],
                'employee_count' => $st['employee_count'],
                'total_present' => $st['total_present'],
                'total_absent' => $st['total_absent'],
                'average_rate' => $st['rate_count'] > 0
                    ? round($st['rate_sum'] / $st['rate_count'], 1)
                    : null,
            ];
        }, $locationStats));
        usort($byLocation, fn ($a, $b) => strcmp($a['location'], $b['location']));

        return [
            'by_location' => $byLocation,
            'employees_summary' => $employeesSummary,
            'totals' => $totals,
            'filters' => [
                'period' => $filters['period'] ?? 'last_6_months',
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'store_id' => $filters['store_id'] ?? null,
                'team_id' => $filters['team_id'] ?? null,
                'department' => $filters['department'] ?? null,
                'employee_id' => $filters['employee_id'] ?? null,
            ],
        ];
    }

    public function getPayrollReport(array $filters = [], ?User $user = null): array
    {
        [$startDate, $endDate] = $this->resolveDateRange($filters);

        // Exclude vendor employees explicitly from payroll recap
        $employeesQuery = $this->buildScopedEmployeesQuery($filters, $user)
            ->whereDoesntHave('jobInformation', function (Builder $jq) {
                $jq->whereRaw("LOWER(employment_type) = 'vendor'");
            });
        $employees = $employeesQuery->get();
        $employeeIds = $employees->pluck('id')->all();

        // Available payroll periods formatted as 16–15 (e.g., "16 Okt – 15 Nov 2026")
        $monthNamesId = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
            5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
            9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
        ];
        $formatPeriodLabel = static function (\App\Models\Payroll $p) use ($monthNamesId): string {
            if ($p->period_start && $p->period_end) {
                $ps = Carbon::parse($p->period_start);
                $pe = Carbon::parse($p->period_end);
                $startStr = $ps->day.' '.$monthNamesId[$ps->month].($ps->year !== $pe->year ? ' '.$ps->year : '');
                $endStr = $pe->day.' '.$monthNamesId[$pe->month].' '.$pe->year;

                return "{$startStr} – {$endStr}";
            }
            $sm = Carbon::parse($p->salary_month);
            $ps = $sm->copy()->subMonthNoOverflow()->day(16);
            $pe = $sm->copy()->day(15);
            $startStr = $ps->day.' '.$monthNamesId[$ps->month].($ps->year !== $pe->year ? ' '.$ps->year : '');
            $endStr = $pe->day.' '.$monthNamesId[$pe->month].' '.$pe->year;

            return "{$startStr} – {$endStr}";
        };

        $allPayrolls = \App\Models\Payroll::query()
            ->orderByDesc('salary_month')
            ->get();

        $availablePeriods = $allPayrolls->map(fn ($p) => [
            'id' => $p->id,
            'salary_month' => Carbon::parse($p->salary_month)->format('Y-m'),
            'label' => $formatPeriodLabel($p),
            'period_start' => $p->period_start ? Carbon::parse($p->period_start)->toDateString() : null,
            'period_end' => $p->period_end ? Carbon::parse($p->period_end)->toDateString() : null,
            'status' => $p->status,
        ])->values()->all();

        // Determine target payroll(s)
        $selectedPayroll = null;
        if (! empty($filters['payroll_id'])) {
            $selectedPayroll = $allPayrolls->firstWhere('id', (int) $filters['payroll_id']);
        } elseif (! empty($filters['salary_month'])) {
            $targetYm = trim((string) $filters['salary_month']);
            $selectedPayroll = $allPayrolls->first(
                fn ($p) => Carbon::parse($p->salary_month)->format('Y-m') === $targetYm
            );
        } elseif ($allPayrolls->isNotEmpty() && empty($filters['all_periods'])) {
            $selectedPayroll = $allPayrolls->first();
        }

        // Details query for the selected period (or date range if none) — preserves historical soft-deleted employees!
        $detailsQuery = PayrollDetail::query()
            ->with([
                'payroll',
                'employee' => fn ($eq) => $eq->withTrashed(),
                'employee.user' => fn ($uq) => $uq->withTrashed(),
                'employee.jobInformation.store',
                'employee.jobInformation.departmentModel',
                'employee.jobInformation.team',
                'employee.teams',
            ])
            ->whereDoesntHave('employee', function (Builder $eq) {
                $eq->withTrashed()->whereHas('jobInformation', function (Builder $jq) {
                    $jq->whereRaw("LOWER(employment_type) = 'vendor'");
                });
            });

        // Respect role scope & optional filters (store_id / department_id / department) INCLUDING soft-deleted employees
        $scopedIds = $this->getScopedEmployeeIds($user);
        if ($scopedIds !== null) {
            $detailsQuery->whereIn('employee_id', $scopedIds);
        }
        if (! empty($filters['store_id'])) {
            $storeId = (int) $filters['store_id'];
            $detailsQuery->whereHas('employee', fn (Builder $eq) => $eq->withTrashed()->whereHas('jobInformation', fn (Builder $jq) => $jq->where('store_id', $storeId)));
        }
        if (! empty($filters['department_id'])) {
            $deptId = (int) $filters['department_id'];
            $detailsQuery->whereHas('employee', fn (Builder $eq) => $eq->withTrashed()->whereHas('jobInformation', fn (Builder $jq) => $jq->where('department_id', $deptId)));
        } elseif (! empty($filters['department'])) {
            $deptVal = strtolower(trim((string) $filters['department']));
            $detailsQuery->whereHas('employee', fn (Builder $eq) => $eq->withTrashed()->whereHas('jobInformation', function (Builder $jq) use ($deptVal) {
                $jq->whereRaw('LOWER(department) = ?', [$deptVal])
                    ->orWhereHas('departmentModel', fn (Builder $dq) => $dq->whereRaw('LOWER(code) = ?', [$deptVal])->orWhereRaw('LOWER(name) = ?', [$deptVal]));
            }));
        }

        if ($selectedPayroll) {
            $detailsQuery->where('payroll_id', $selectedPayroll->id);
        } else {
            $detailsQuery->whereHas('payroll', function (Builder $q) use ($startDate, $endDate) {
                $q->whereBetween('salary_month', [
                    $startDate->copy()->startOfMonth()->toDateString(),
                    $endDate->copy()->endOfMonth()->toDateString(),
                ]);
            });
        }

        if (! empty($filters['status'])) {
            $statusFilter = strtolower(trim((string) $filters['status']));
            $detailsQuery->whereHas('payroll', function (Builder $q) use ($statusFilter) {
                $q->whereRaw('LOWER(status) = ?', [$statusFilter]);
            });
        }

        $details = $detailsQuery->get();

        // Build per-employee recap rows (NO bank account numbers; uses snapshots for historical immutability)
        $employeeRows = [];
        $locationMap = [];
        $deptMap = [];

        $totalBase = 0.0;
        $totalDeductions = 0.0;
        $totalNet = 0.0;

        foreach ($details as $detail) {
            $emp = $detail->employee;
            $ji = $emp?->jobInformation;
            $team = $ji?->team ?: $emp?->teams?->first();

            $locationName = $detail->employee_location_snapshot ?: ($ji?->store?->name ?: 'Head Office');
            $deptRaw = $ji?->departmentModel?->name ?: ($ji?->department ?: $team?->department);
            $deptName = is_object($deptRaw) && isset($deptRaw->value)
                ? ucfirst((string) $deptRaw->value)
                : (trim((string) $deptRaw) !== '' ? (string) $deptRaw : '—');

            $baseSalary = round((float) ($detail->original_salary ?? 0), 2);
            $netSalary = round((float) ($detail->final_salary ?? 0), 2);
            $deductions = $detail->deduction_amount !== null
                ? round((float) $detail->deduction_amount, 2)
                : round(max(0, $baseSalary - $netSalary), 2);
            $status = $detail->payroll?->status ?? 'pending';
            $empAccountStatus = $detail->resolveEmployeeAccountStatus();

            $totalBase += $baseSalary;
            $totalDeductions += $deductions;
            $totalNet += $netSalary;

            $employeeRows[] = [
                'id' => $detail->id,
                'employee_id' => $detail->employee_id,
                'code' => $detail->employee_code_snapshot ?: ($emp?->code ?? '—'),
                'name' => $detail->employee_name_snapshot ?: ($emp?->user?->name ?? '—'),
                'employee_account_status' => $empAccountStatus,
                'location' => $locationName,
                'department' => $deptName,
                'job_title' => $detail->employee_job_title_snapshot ?: ($ji?->job_title ?? '—'),
                'base_salary' => $baseSalary,
                'working_days' => (int) ($detail->working_days ?: 0),
                'attended_days' => (int) ($detail->attended_days ?? 0),
                'absent_days' => (int) ($detail->absent_days ?? 0),
                'deductions' => $deductions,
                'net_salary' => $netSalary,
                'status' => $status,
            ];

            if (! isset($locationMap[$locationName])) {
                $locationMap[$locationName] = [
                    'location' => $locationName,
                    'employees_count' => 0,
                    'total_base_salary' => 0.0,
                    'total_deductions' => 0.0,
                    'total_net_salary' => 0.0,
                ];
            }
            $locationMap[$locationName]['employees_count']++;
            $locationMap[$locationName]['total_base_salary'] += $baseSalary;
            $locationMap[$locationName]['total_deductions'] += $deductions;
            $locationMap[$locationName]['total_net_salary'] += $netSalary;

            if (! isset($deptMap[$deptName])) {
                $deptMap[$deptName] = [
                    'department' => $deptName,
                    'employees_count' => 0,
                    'total_base_salary' => 0.0,
                    'total_deductions' => 0.0,
                    'total_net_salary' => 0.0,
                    'amount' => 0.0,
                ];
            }
            $deptMap[$deptName]['employees_count']++;
            $deptMap[$deptName]['total_base_salary'] += $baseSalary;
            $deptMap[$deptName]['total_deductions'] += $deductions;
            $deptMap[$deptName]['total_net_salary'] += $netSalary;
            $deptMap[$deptName]['amount'] += $netSalary;
        }

        usort($employeeRows, fn ($a, $b) => strcmp($a['name'], $b['name']));

        $byLocation = array_values(array_map(function ($row) {
            $row['total_base_salary'] = round($row['total_base_salary'], 2);
            $row['total_deductions'] = round($row['total_deductions'], 2);
            $row['total_net_salary'] = round($row['total_net_salary'], 2);

            return $row;
        }, $locationMap));

        $byDepartment = array_values(array_map(function ($row) {
            $row['total_base_salary'] = round($row['total_base_salary'], 2);
            $row['total_deductions'] = round($row['total_deductions'], 2);
            $row['total_net_salary'] = round($row['total_net_salary'], 2);
            $row['amount'] = round($row['amount'], 2);

            return $row;
        }, $deptMap));

        // Monthly trend across range
        $trendDetails = empty($employeeIds)
            ? collect()
            : PayrollDetail::query()
                ->with('payroll')
                ->whereIn('employee_id', $employeeIds)
                ->whereDoesntHave('employee.jobInformation', fn (Builder $jq) => $jq->whereRaw("LOWER(employment_type) = 'vendor'"))
                ->whereHas('payroll', function (Builder $q) use ($startDate, $endDate) {
                    $q->whereBetween('salary_month', [
                        $startDate->copy()->startOfMonth()->toDateString(),
                        $endDate->copy()->endOfMonth()->toDateString(),
                    ]);
                })
                ->get();

        $categories = [];
        $amounts = [];
        $cursor = $startDate->copy()->startOfMonth();
        $endMonth = $endDate->copy()->endOfMonth();
        while ($cursor->lte($endMonth)) {
            $monthKey = $cursor->format('Y-m');
            $categories[] = $cursor->format('M Y');
            $monthSum = $trendDetails->filter(function ($d) use ($monthKey) {
                return $d->payroll && Carbon::parse($d->payroll->salary_month)->format('Y-m') === $monthKey;
            })->sum('final_salary');
            $amounts[] = round((float) $monthSum, 2);
            $cursor->addMonth();
        }

        $totalCount = count($employeeRows);
        $activePeriod = $selectedPayroll
            ? [
                'id' => $selectedPayroll->id,
                'salary_month' => Carbon::parse($selectedPayroll->salary_month)->format('Y-m'),
                'label' => $formatPeriodLabel($selectedPayroll),
                'period_start' => $selectedPayroll->period_start ? Carbon::parse($selectedPayroll->period_start)->toDateString() : null,
                'period_end' => $selectedPayroll->period_end ? Carbon::parse($selectedPayroll->period_end)->toDateString() : null,
                'status' => $selectedPayroll->status,
            ]
            : [
                'id' => null,
                'salary_month' => now('Asia/Jakarta')->format('Y-m'),
                'label' => $startDate->format('d M Y').' – '.$endDate->format('d M Y'),
                'period_start' => $startDate->toDateString(),
                'period_end' => $endDate->toDateString(),
                'status' => null,
            ];

        return [
            'available_periods' => $availablePeriods,
            'active_period' => $activePeriod,
            'summary' => [
                'total_employees_paid' => $totalCount,
                'total_base_salary' => round($totalBase, 2),
                'total_deductions' => round($totalDeductions, 2),
                'total_net_salary' => round($totalNet, 2),
                'average_net_salary' => $totalCount > 0 ? round($totalNet / $totalCount, 2) : 0.0,
            ],
            'employees' => $employeeRows,
            'by_location' => $byLocation,
            'trend' => [
                'categories' => $categories,
                'amount' => $amounts,
            ],
        ];
    }

    public function getEmployeeReport(array $filters = [], ?User $user = null): array
    {
        $effectiveFilters = $filters;
        if (! array_key_exists('status', $effectiveFilters) || $effectiveFilters['status'] === null || $effectiveFilters['status'] === '') {
            $effectiveFilters['status'] = 'active';
        } elseif (strtolower((string) $effectiveFilters['status']) === 'all') {
            unset($effectiveFilters['status']);
        }

        $employees = $this->buildScopedEmployeesQuery($effectiveFilters, $user)->get();

        $typeCounts = [];
        $employeeRows = [];

        foreach ($employees as $emp) {
            $team = $emp->jobInformation?->team ?: $emp->teams->first();
            $deptRaw = $emp->jobInformation?->departmentModel?->name ?: $team?->department;
            $deptName = is_object($deptRaw) && isset($deptRaw->value)
                ? ucfirst((string) $deptRaw->value)
                : (trim((string) $deptRaw) !== '' ? (string) $deptRaw : '—');

            $locationName = $emp->jobInformation?->store?->name ?: 'Head Office';
            $jobTitle = trim((string) ($emp->jobInformation?->job_title ?? '')) ?: '—';

            $rawType = $emp->jobInformation?->employment_type;
            $typeVal = $rawType instanceof \BackedEnum ? strtolower($rawType->value) : strtolower((string) ($rawType ?: 'full_time'));
            $typeLabel = match ($typeVal) {
                'full_time' => 'Full Time',
                'part_time' => 'Part Time',
                'contract' => 'Kontrak',
                'intern', 'internship' => 'Magang',
                'vendor' => 'Vendor',
                default => ucwords(str_replace(['_', '-'], ' ', $typeVal)),
            };
            $typeCounts[$typeLabel] = ($typeCounts[$typeLabel] ?? 0) + 1;

            $rawStatus = $emp->jobInformation?->status;
            $statusVal = $rawStatus instanceof \BackedEnum ? strtolower($rawStatus->value) : strtolower((string) ($rawStatus ?: 'active'));
            $statusLabel = match ($statusVal) {
                'active' => 'Aktif',
                'on_leave' => 'Cuti',
                'resigned' => 'Resign',
                'inactive' => 'Nonaktif',
                'terminated' => 'Diberhentikan',
                default => ucfirst($statusVal),
            };

            $startDateIso = $emp->jobInformation?->start_date
                ? Carbon::parse($emp->jobInformation->start_date)->format('Y-m-d')
                : null;
            $startDateFormatted = $startDateIso
                ? \App\Helpers\IndonesianDateHelper::formatDate($startDateIso)
                : '—';

            $employeeRows[] = [
                'employee_id' => $emp->id,
                'code' => $emp->code ?: ('EMP-'.$emp->id),
                'name' => $emp->user?->name ?: '—',
                'location' => $locationName,
                'department' => $deptName,
                'job_title' => $jobTitle,
                'employment_type' => $typeLabel,
                'status' => $statusLabel,
                'start_date' => $startDateFormatted,
                'start_date_iso' => $startDateIso,
            ];
        }

        usort($employeeRows, fn ($a, $b) => strcmp($a['name'], $b['name']));

        $byEmploymentType = [];
        foreach ($typeCounts as $type => $count) {
            $byEmploymentType[] = [
                'type' => $type,
                'total' => $count,
            ];
        }
        usort($byEmploymentType, fn ($a, $b) => $b['total'] <=> $a['total']);

        return [
            'employees' => $employeeRows,
            'by_employment_type' => $byEmploymentType,
            'total_employees' => count($employeeRows),
        ];
    }

    public function getActivityLog(?User $user = null): array
    {
        $scopedIds = $this->getScopedEmployeeIds($user);

        $activities = [];

        $attQuery = Attendance::with('employee.user')->orderByDesc('created_at')->limit(5);
        if ($scopedIds !== null) {
            $attQuery->whereIn('employee_id', $scopedIds);
        }

        foreach ($attQuery->get() as $att) {
            $activities[] = [
                'id' => 'att-' . $att->id,
                'actor' => $att->employee?->user?->name ?? 'Employee',
                'action' => 'recorded attendance (' . ucfirst((string) $att->status) . ') on',
                'target' => Carbon::parse($att->date)->format('d M Y'),
                'created_at' => $att->created_at?->toIso8601String() ?? now()->toIso8601String(),
            ];
        }

        $leaveQuery = LeaveRequest::with('employee.user')->orderByDesc('created_at')->limit(5);
        if ($scopedIds !== null) {
            $leaveQuery->whereIn('employee_id', $scopedIds);
        }

        foreach ($leaveQuery->get() as $leave) {
            $activities[] = [
                'id' => 'leave-' . $leave->id,
                'actor' => $leave->employee?->user?->name ?? 'Employee',
                'action' => 'submitted a leave request for',
                'target' => $leave->total_days . ' day(s)',
                'created_at' => $leave->created_at?->toIso8601String() ?? now()->toIso8601String(),
            ];
        }

        usort($activities, fn ($a, $b) => strcmp($b['created_at'], $a['created_at']));

        return array_slice($activities, 0, 8);
    }
}
