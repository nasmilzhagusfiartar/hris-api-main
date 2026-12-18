<?php

namespace App\Repositories;

use App\Constants\CacheConstants;
use App\Interfaces\PayrollRepositoryInterface;
use App\Interfaces\SettingRepositoryInterface;
use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\LeaveRequest;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Services\EmailService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class PayrollRepository implements PayrollRepositoryInterface
{
    protected EmailService $emailService;

    protected SettingRepositoryInterface $settingRepository;

    public function __construct(EmailService $emailService, SettingRepositoryInterface $settingRepository)
    {
        $this->emailService = $emailService;
        $this->settingRepository = $settingRepository;
    }

    public function getAll(
        ?string $search,
        ?int $limit,
        bool $execute
    ): Builder|Collection {
        $query = Payroll::with(['payrollDetails'])
            ->when($search, function ($query) use ($search) {
                $query->whereHas('payrollDetails.employee', function ($q) use ($search) {
                    $q->whereHas('user', function ($userQuery) use ($search) {
                        $userQuery->where('name', 'like', '%' . $search . '%');
                    })
                        ->orWhere('code', 'like', '%' . $search . '%');
                });
            })
            ->orderBy('salary_month', 'desc');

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
        int $rowPerPage
    ): LengthAwarePaginator {
        $query = $this->getAll(
            $search,
            null,
            false
        );

        return $query->paginate($rowPerPage);
    }

    public function getById(string $id): Payroll
    {
        return Payroll::withCount('payrollDetails')
            ->findOrFail($id);
    }

    public function getPayrollDetailsPaginated(
        string $payrollId,
        int $perPage = 50,
        ?string $search = null,
        ?int $departmentId = null,
        ?string $position = null
    ): LengthAwarePaginator {
        // Verify payroll exists
        Payroll::findOrFail($payrollId);

        // Get paginated details with optimized eager loading
        return PayrollDetail::with([
            'employee' => fn ($eq) => $eq->withTrashed(),
            'employee.user' => fn ($uq) => $uq->withTrashed(),
            'employee.jobInformation.store',
            'employee.jobInformation.team',
            'employee.jobInformation.departmentModel',
            'employee.bankInformation',
        ])
            ->where('payroll_id', $payrollId)
            ->when($search !== null && trim($search) !== '', function ($q) use ($search) {
                $like = '%'.trim($search).'%';
                $q->where(function ($sq) use ($like) {
                    $sq->where('employee_name_snapshot', 'like', $like)
                        ->orWhere('employee_code_snapshot', 'like', $like)
                        ->orWhere('employee_job_title_snapshot', 'like', $like)
                        ->orWhereHas('employee', function ($eq) use ($like) {
                            $eq->withTrashed()
                                ->where('code', 'like', $like)
                                ->orWhereHas('user', fn ($uq) => $uq->withTrashed()->where('name', 'like', $like)->orWhere('email', 'like', $like))
                                ->orWhereHas('jobInformation', fn ($jq) => $jq->where('job_title', 'like', $like));
                        });
                });
            })
            ->when($departmentId !== null, function ($q) use ($departmentId) {
                $q->whereHas('employee.jobInformation', function ($jq) use ($departmentId) {
                    $jq->where('department_id', $departmentId);
                });
            })
            ->when($position !== null && trim($position) !== '', function ($q) use ($position) {
                $pos = trim($position);
                $q->whereHas('employee.jobInformation', function ($jq) use ($pos) {
                    $jq->where('job_title', $pos);
                });
            })
            ->orderBy('final_salary', 'desc') // Highest salary first
            ->paginate($perPage);
    }

    /**
     * Resolve payroll cut-off period (default: 16th of previous month to 15th of salary month)
     * and pay date (default: 28th of salary month, never shifted on weekends/holidays).
     *
     * @return array{period_start: Carbon, period_end: Carbon, pay_date: Carbon, cutoff_day: int, pay_day: int}
     */
    public function resolvePayrollPeriod(Carbon $salaryMonth, array $companySettings): array
    {
        $cutoffDay = max(1, min(28, (int) ($companySettings['payroll_cutoff_day'] ?? 15)));
        $payDay = max(1, min(31, (int) ($companySettings['payroll_pay_day'] ?? 28)));

        $monthStart = $salaryMonth->copy()->startOfMonth();
        $periodEnd = $monthStart->copy()->day(min($cutoffDay, $monthStart->daysInMonth))->endOfDay();

        $prevMonth = $monthStart->copy()->subMonthNoOverflow();
        $periodStart = $prevMonth->copy()
            ->day(min($cutoffDay, $prevMonth->daysInMonth))
            ->addDay()
            ->startOfDay();

        $payDate = $monthStart->copy()->day(min($payDay, $monthStart->daysInMonth))->startOfDay();

        return [
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'pay_date' => $payDate,
            'cutoff_day' => $cutoffDay,
            'pay_day' => $payDay,
        ];
    }

    public function generatePayroll(string $salaryMonth): Payroll
    {
        return DB::transaction(function () use ($salaryMonth) {
            $month = Carbon::parse($salaryMonth)->startOfMonth();

            $existingPayroll = Payroll::where('salary_month', $month->format('Y-m-d'))->first();

            if ($existingPayroll) {
                if ($existingPayroll->status === 'paid') {
                    throw new \Exception('Payroll for '.$month->format('F Y').' has already been paid and cannot be recalculated');
                }

                throw new \Exception('Payroll for '.$month->format('F Y').' has already been generated');
            }

            $companySettings = method_exists($this->settingRepository, 'getCompanySettings')
                ? $this->settingRepository->getCompanySettings()
                : [];

            $period = $this->resolvePayrollPeriod($month, $companySettings);
            /** @var Carbon $periodStart */
            $periodStart = $period['period_start'];
            /** @var Carbon $periodEnd */
            $periodEnd = $period['period_end'];
            /** @var Carbon $payDate */
            $payDate = $period['pay_date'];

            $workDaysByLocation = $companySettings['work_days_by_location'] ?? [
                'office' => [1, 2, 3, 4, 5],
                'event' => [1, 2, 3, 4, 5, 6, 7],
                'remote' => [1, 2, 3, 4, 5],
                'store' => [1, 2, 3, 4, 5, 6],
            ];

            $payroll = Payroll::create([
                'salary_month' => $month->format('Y-m-d'),
                'period_start' => $periodStart->format('Y-m-d'),
                'period_end' => $periodEnd->format('Y-m-d'),
                'pay_date' => $payDate->format('Y-m-d'),
                'status' => 'processing',
            ]);

            $inactiveStatuses = \App\Enums\JobStatus::inactiveValues();

            $activeEmployees = EmployeeProfile::with(['jobInformation.store', 'user'])
                ->whereDoesntHave('user.roles', function ($query) {
                    $query->where('name', 'security');
                })
                ->whereHas('jobInformation', function ($query) use ($periodStart, $periodEnd, $inactiveStatuses) {
                    $query->where('employment_type', '!=', 'vendor')
                        ->where(function ($q) use ($periodEnd) {
                            $q->whereNull('start_date')
                                ->orWhereDate('start_date', '<=', $periodEnd->format('Y-m-d'));
                        })
                        ->where(function ($q) use ($periodStart, $inactiveStatuses) {
                            $q->whereNotIn('status', $inactiveStatuses)
                                ->orWhere(function ($sub) use ($periodStart, $inactiveStatuses) {
                                    // Inactive/resigned employees still get prorated pay if their end_date falls inside or after period_start
                                    $sub->whereIn('status', $inactiveStatuses)
                                        ->whereNotNull('end_date')
                                        ->whereDate('end_date', '>=', $periodStart->format('Y-m-d'));
                                });
                        });
                })
                ->get();

            if ($activeEmployees->isEmpty()) {
                throw new \Exception('No active employees found for payroll generation');
            }

            $recaps = app(\App\Services\AttendanceRecapCalculator::class)->calculateForEmployees(
                $activeEmployees,
                $periodStart,
                $periodEnd
            );

            $payrollDetails = [];
            $skippedZeroSalaryCount = 0;

            foreach ($activeEmployees as $employee) {
                $jobInfo = $employee->jobInformation;
                $originalSalary = (float) ($jobInfo->monthly_salary ?? 0);
                if ($originalSalary <= 0) {
                    $skippedZeroSalaryCount++;

                    continue;
                }
                $calc = $recaps[$employee->id] ?? [
                    'full_period_working_days' => 0,
                    'working_days' => 0,
                    'present_days' => 0,
                    'attended_days' => 0,
                    'late_days' => 0,
                    'sick_days' => 0,
                    'permission_days' => 0,
                    'leave_days' => 0,
                    'absent_days' => 0,
                ];

                $fullPeriodWorkingDays = (int) $calc['full_period_working_days'];
                $workingDays = (int) $calc['working_days'];
                $presentDays = (int) $calc['present_days'];
                $attendedDays = (int) $calc['attended_days'];
                $lateDays = (int) $calc['late_days'];
                $sickDays = (int) $calc['sick_days'];
                $permissionDays = (int) $calc['permission_days'];
                $leaveDays = (int) $calc['leave_days'];
                $absentDays = (int) $calc['absent_days'];

                // Prorated base if employee ended mid-period (end_date < period_end)
                $proratedBase = $fullPeriodWorkingDays > 0
                    ? ($originalSalary * ($workingDays / $fullPeriodWorkingDays))
                    : 0.0;

                // Deduction formula: round((basic_salary / full_period_working_days) * absent_days), min 0
                $absenceDeduction = $fullPeriodWorkingDays > 0
                    ? max(0.0, ($originalSalary / $fullPeriodWorkingDays) * $absentDays)
                    : 0.0;

                $finalSalary = max(0.0, round($proratedBase - $absenceDeduction));
                $deduction = max(0.0, round($originalSalary - $finalSalary));

                $payrollDetails[] = [
                    'payroll_id' => $payroll->id,
                    'employee_id' => $employee->id,
                    'employee_name_snapshot' => $employee->user?->name,
                    'employee_code_snapshot' => $employee->code,
                    'employee_location_snapshot' => $jobInfo->store?->name ?: 'Head Office',
                    'employee_job_title_snapshot' => $jobInfo->job_title,
                    'original_salary' => $originalSalary,
                    'final_salary' => $finalSalary,
                    'working_days' => $workingDays,
                    'attended_days' => $attendedDays,
                    'late_days' => $lateDays,
                    'sick_days' => $sickDays,
                    'permission_days' => $permissionDays,
                    'leave_days' => $leaveDays,
                    'absent_days' => $absentDays,
                    'deduction_amount' => $deduction,
                    'notes' => "Working days: {$workingDays} | Present: {$presentDays} | Late: {$lateDays} | Sick: {$sickDays} | Permission: {$permissionDays} | Leave: {$leaveDays} | Absent: {$absentDays} | Deduction: Rp ".number_format($deduction, 0, '.', ','),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if (! empty($payrollDetails)) {
                foreach (array_chunk($payrollDetails, CacheConstants::PAYROLL_BULK_INSERT_CHUNK_SIZE) as $chunk) {
                    DB::table('payroll_details')->insert($chunk);
                }
            }

            $payroll->update(['status' => Payroll::STATUS_DRAFT]);

            $loaded = $payroll->load([
                'payrollDetails.employee.user',
                'payrollDetails.employee.jobInformation.team',
                'payrollDetails.employee.bankInformation',
            ]);
            $loaded->skippedZeroSalaryCount = $skippedZeroSalaryCount;
            $loaded->isEarlyGeneration = now('Asia/Jakarta')->lt($periodEnd);

            return $loaded;
        });
    }

    public function updatePayrollDetail(string $id, array $data): PayrollDetail
    {
        return DB::transaction(function () use ($id, $data) {
            $payrollDetail = PayrollDetail::findOrFail($id);

            if ($payrollDetail->payroll->status === 'paid') {
                throw new \Exception('Cannot update a payroll that has already been paid');
            }

            $updateData = [];
            if (isset($data['notes'])) {
                $updateData['notes'] = $data['notes'];
            }
            if (isset($data['final_salary'])) {
                $updateData['final_salary'] = $data['final_salary'];
            }

            $payrollDetail->update($updateData);

            return $payrollDetail->load([
                'employee.user',
                'employee.jobInformation.team',
                'payroll',
            ]);
        });
    }

    public function markAsPaid(string $payrollId, string $paymentDate): Payroll
    {
        return DB::transaction(function () use ($payrollId, $paymentDate) {
            $payroll = Payroll::findOrFail($payrollId);

            if ($payroll->status === 'paid') {
                throw new \Exception('Payroll has already been paid');
            }

            $payroll->update([
                'status' => 'paid',
                'payment_date' => Carbon::parse($paymentDate)->format('Y-m-d'),
            ]);

            DB::afterCommit(function () use ($payroll) {
                $this->emailService->sendPayrollPaidNotifications($payroll->id);
            });

            return $payroll->loadCount('payrollDetails');
        });
    }

    public function getStatistics()
    {
        $currentYear = now('Asia/Jakarta')->year;

        // Latest non-deleted payroll period (by period_end / salary_month descending)
        $latestPayroll = Payroll::query()
            ->orderByDesc('period_end')
            ->orderByDesc('salary_month')
            ->orderByDesc('id')
            ->first();

        $latestPayload = null;
        if ($latestPayroll) {
            $latestStats = $latestPayroll->payrollDetails()
                ->selectRaw('COUNT(*) as employee_count, COALESCE(SUM(final_salary), 0) as total_amount')
                ->first();

            $periodLabel = null;
            if ($latestPayroll->period_start && $latestPayroll->period_end) {
                $pStart = Carbon::parse($latestPayroll->period_start);
                $pEnd = Carbon::parse($latestPayroll->period_end);
                $periodLabel = $pStart->year === $pEnd->year
                    ? $pStart->format('d M').' – '.$pEnd->format('d M Y')
                    : $pStart->format('d M Y').' – '.$pEnd->format('d M Y');
            } elseif ($latestPayroll->salary_month) {
                $periodLabel = Carbon::parse($latestPayroll->salary_month)->format('F Y');
            }

            $latestPayload = [
                'id' => $latestPayroll->id,
                'period_start' => $latestPayroll->period_start?->format('Y-m-d'),
                'period_end' => $latestPayroll->period_end?->format('Y-m-d'),
                'period_label' => $periodLabel,
                'status' => $latestPayroll->status,
                'total_amount' => round((float) ($latestStats->total_amount ?? 0), 2),
                'employee_count' => (int) ($latestStats->employee_count ?? 0),
            ];
        }

        // Draft payrolls (need processing)
        $draftPayrolls = Payroll::query()
            ->where('status', Payroll::STATUS_DRAFT)
            ->count();

        // Paid payrolls in current year + total net amount paid
        $paidYearIds = Payroll::query()
            ->where('status', Payroll::STATUS_PAID)
            ->where(function ($q) use ($currentYear) {
                $q->whereYear('period_end', $currentYear)
                    ->orWhere(function ($sub) use ($currentYear) {
                        $sub->whereNull('period_end')->whereYear('salary_month', $currentYear);
                    });
            })
            ->pluck('id')
            ->all();

        $paidThisYearCount = count($paidYearIds);
        $paidThisYearTotal = empty($paidYearIds)
            ? 0.0
            : (float) PayrollDetail::whereIn('payroll_id', $paidYearIds)->sum('final_salary');

        return [
            'latest_payroll' => $latestPayload,
            'draft_payrolls' => $draftPayrolls,
            'paid_this_year' => [
                'year' => $currentYear,
                'count' => $paidThisYearCount,
                'total_amount' => round($paidThisYearTotal, 2),
            ],
            // Compatibility keys for FinanceStatistics card
            'total_amount' => $latestPayload['total_amount'] ?? 0,
            'paid_payrolls' => $paidThisYearCount,
            'pending_payrolls' => $draftPayrolls,
        ];
    }

    public function getPayrollStatistics(string $payrollId)
    {
        // Cache key for payroll-specific statistics
        $cacheKey = CacheConstants::CACHE_KEY_PAYROLL_STATISTICS . $payrollId . '_' . now()->format('Y-m-d-H');

        // Cache for 1 hour
        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($payrollId) {
            $payroll = Payroll::findOrFail($payrollId);

            // Get all statistics in optimized queries
            $detailStats = PayrollDetail::where('payroll_id', $payrollId)
                ->selectRaw('
                    COUNT(*) as total_employees,
                    SUM(original_salary) as total_original_salary,
                    SUM(final_salary) as total_final_salary,
                    SUM(original_salary - final_salary) as total_deductions,
                    MAX(final_salary) as highest_salary,
                    MIN(final_salary) as lowest_salary,
                    SUM(attended_days) as total_attended_days,
                    SUM(sick_days) as total_sick_days,
                    SUM(absent_days) as total_absent_days
                ')
                ->first();

            return [
                'payroll_id' => $payroll->id,
                'salary_month' => $payroll->salary_month,
                'period_start' => $payroll->period_start?->format('Y-m-d'),
                'period_end' => $payroll->period_end?->format('Y-m-d'),
                'pay_date' => $payroll->pay_date?->format('Y-m-d'),
                'status' => $payroll->status,
                'payment_date' => $payroll->payment_date?->format('Y-m-d'),
                'processed_date' => $payroll->created_at->format('Y-m-d'),
                'total_employees' => $detailStats->total_employees ?? 0,
                'total_amount' => round($detailStats->total_final_salary ?? 0, 2),
                'total_original_salary' => round($detailStats->total_original_salary ?? 0, 2),
                'total_deductions' => round($detailStats->total_deductions ?? 0, 2),
                'highest_salary' => round($detailStats->highest_salary ?? 0, 2),
                'lowest_salary' => round($detailStats->lowest_salary ?? 0, 2),
                'total_attended_days' => $detailStats->total_attended_days ?? 0,
                'total_sick_days' => $detailStats->total_sick_days ?? 0,
                'total_absent_days' => $detailStats->total_absent_days ?? 0,
            ];
        });
    }

    /**
     * Calculate working days (exclude weekends: Saturday & Sunday)
     */
    private function calculateWorkingDays(Carbon $startDate, Carbon $endDate): int
    {
        $workingDays = 0;
        $currentDate = $startDate->copy();

        while ($currentDate->lte($endDate)) {
            // Check if not weekend (Saturday = 6, Sunday = 0)
            if (! $currentDate->isWeekend()) {
                $workingDays++;
            }
            $currentDate->addDay();
        }

        return $workingDays;
    }
}
