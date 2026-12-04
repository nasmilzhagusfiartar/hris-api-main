<?php

namespace App\Http\Controllers;

use App\Exports\AttendanceReportExport;
use App\Exports\GenericReportExport;
use App\Exports\PayrollRecapExport;
use App\Helpers\ResponseHelper;
use App\Interfaces\ReportRepositoryInterface;
use App\Interfaces\SettingRepositoryInterface;
use App\Services\MfaAuditLogger;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Middleware\PermissionMiddleware;

class ReportController extends Controller implements HasMiddleware
{
    public function __construct(
        private ReportRepositoryInterface $reportRepository,
        private SettingRepositoryInterface $settingRepository,
        private MfaAuditLogger $auditLogger
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware(
                PermissionMiddleware::using(['report-view']),
                only: ['overview', 'attendance', 'employees', 'activityLog', 'projectFinancialSummary']
            ),
            new Middleware(
                PermissionMiddleware::using(['report-export']),
                only: ['exportOverview', 'exportAttendance', 'exportAttendanceExcel', 'exportEmployees', 'exportProjectFinancialSummary']
            ),
            new Middleware(
                PermissionMiddleware::using(['payroll-report-view']),
                only: ['payroll']
            ),
            new Middleware(
                PermissionMiddleware::using(['payroll-report-export']),
                only: ['exportPayroll']
            ),
        ];
    }

    /**
     * Build standard export metadata and log report_exported to Audit Log.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function buildExportMetaAndLog(Request $request, string $reportType, string $format, array $filters, string $filename): array
    {
        $actor = $request->user();
        $actor?->loadMissing('roles');
        $company = $this->settingRepository->getCompanySettings();
        $nowWib = Carbon::now('Asia/Jakarta');

        $actorRoles = $actor ? $actor->roles->pluck('name')->values()->all() : [];
        $actorRoleLabel = ! empty($actorRoles)
            ? implode(', ', array_map(fn (string $r) => strtoupper($r) === 'HR' ? 'HR' : ucwords(str_replace('-', ' ', $r)), $actorRoles))
            : 'User';

        $periodLabel = match ($filters['period'] ?? 'last_6_months') {
            'last_3_months' => 'Last 3 Months',
            'this_year' => 'This Year',
            default => 'Last 6 Months',
        };
        if (! empty($filters['start_date']) || ! empty($filters['end_date'])) {
            $periodLabel = ($filters['start_date'] ?? '...').' s/d '.($filters['end_date'] ?? '...');
        }

        $filterParts = [];
        foreach (['store_id' => 'Store #', 'department_id' => 'Dept #', 'department' => 'Dept: ', 'employment_type' => 'Type: ', 'vendor_name' => 'Vendor: '] as $k => $prefix) {
            if (! empty($filters[$k])) {
                $filterParts[] = $prefix.$filters[$k];
            }
        }

        $meta = [
            'company_name' => $company['company_name'] ?? 'PT Hero Intiputra',
            'actor_name' => $actor?->name ?? 'User',
            'actor_role' => $actorRoleLabel,
            'generated_at_wib' => $nowWib->format('d M Y, H:i').' WIB',
            'period_label' => $periodLabel,
            'filter_summary' => implode(', ', $filterParts),
        ];

        $this->auditLogger->log('report_exported', $actor, $request, [
            'report_type' => $reportType,
            'format' => $format,
            'filters' => array_filter($filters, fn ($v) => $v !== null && $v !== ''),
            'filename' => $filename,
            'exported_at' => $nowWib->toIso8601String(),
        ], 200);

        return $meta;
    }

    public function exportOverview(Request $request)
    {
        $validated = $request->validate([
            'format' => 'nullable|string|in:pdf,xlsx',
            'period' => 'nullable|string|in:last_3_months,last_6_months,this_year',
        ]);

        try {
            $format = $validated['format'] ?? 'pdf';
            $nowWib = Carbon::now('Asia/Jakarta');
            $filename = 'report-overview-'.$nowWib->format('Ymd-Hi').'.'.$format;
            $meta = $this->buildExportMetaAndLog($request, 'overview', $format, $validated, $filename);

            $overview = $this->reportRepository->getOverview(Auth::user());
            $rows = [
                ['Total Employees', (string) ($overview['total_employees'] ?? 0)],
                ['Attendance Rate (%)', (string) ($overview['attendance_rate'] ?? 0).'%'],
                ['Total Payroll (Rp)', 'Rp '.number_format((float) ($overview['total_payroll'] ?? 0), 0, ',', '.')],
                ['Active Projects', (string) ($overview['active_projects'] ?? 0)],
            ];

            if ($format === 'xlsx') {
                return Excel::download(
                    new GenericReportExport('Overview Report', ['Metric', 'Value'], $rows, $meta),
                    $filename
                );
            }

            $pdf = Pdf::loadView('pdf.report-generic', [
                'title' => 'HRIS Overview Report',
                'meta' => $meta,
                'sections' => [
                    [
                        'title' => 'Executive Summary Metrics',
                        'headings' => ['Metric', 'Value'],
                        'rows' => $rows,
                    ],
                ],
            ])->setOption('isRemoteEnabled', false)->setPaper('a4', 'landscape');

            return response($pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function exportAttendance(Request $request)
    {
        $validated = $request->validate([
            'format' => 'nullable|string|in:pdf,xlsx',
            'period' => 'nullable|string|in:last_3_months,last_6_months,this_year',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'team_id' => 'nullable|integer',
            'department_id' => 'nullable|integer|min:1',
            'department' => 'nullable|string|max:100',
            'store_id' => 'nullable|integer',
            'employment_type' => 'nullable|string|max:50',
            'vendor_name' => 'nullable|string|max:255',
            'employee_id' => 'nullable|integer',
        ]);

        try {
            $format = $validated['format'] ?? 'pdf';
            $nowWib = Carbon::now('Asia/Jakarta');
            $filename = 'report-attendance-'.$nowWib->format('Ymd-Hi').'.'.$format;
            $meta = $this->buildExportMetaAndLog($request, 'attendance', $format, $validated, $filename);

            $report = $this->reportRepository->getAttendanceReport($validated, Auth::user());

            if ($format === 'xlsx') {
                return Excel::download(new AttendanceReportExport($report['employees_summary'] ?? []), $filename);
            }

            $deptRows = collect($report['by_department'] ?? [])
                ->map(fn ($d) => [$d['department'] ?? '-', ($d['rate'] ?? 0).'%'])
                ->values()
                ->all();

            $empRows = collect($report['employees_summary'] ?? [])
                ->map(fn ($e) => [
                    $e['employee_code'] ?? '-',
                    $e['name'] ?? '-',
                    $e['department'] ?? '-',
                    (string) ($e['present'] ?? 0),
                    (string) ($e['late'] ?? 0),
                    (string) ($e['permission'] ?? 0),
                    (string) ($e['sick'] ?? 0),
                    (string) ($e['absent'] ?? 0),
                    ($e['attendance_rate'] ?? 0).'%',
                ])
                ->values()
                ->all();

            $pdf = Pdf::loadView('pdf.report-generic', [
                'title' => 'Attendance Summary Report',
                'meta' => $meta,
                'sections' => [
                    [
                        'title' => 'Attendance Rate by Department',
                        'headings' => ['Department', 'Attendance Rate (%)'],
                        'rows' => $deptRows,
                    ],
                    [
                        'title' => 'Employee Attendance Breakdown',
                        'headings' => ['Code', 'Employee', 'Department', 'Present', 'Late', 'Leave', 'Sick', 'Absent', 'Rate'],
                        'rows' => $empRows,
                    ],
                ],
            ])->setOption('isRemoteEnabled', false)->setPaper('a4', 'landscape');

            return response($pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function exportEmployees(Request $request)
    {
        $validated = $request->validate([
            'format' => 'nullable|string|in:pdf,xlsx',
            'period' => 'nullable|string|in:last_3_months,last_6_months,this_year',
            'team_id' => 'nullable|integer',
            'department_id' => 'nullable|integer|min:1',
            'department' => 'nullable|string|max:100',
            'store_id' => 'nullable|integer',
            'employment_type' => 'nullable|string|max:50',
            'vendor_name' => 'nullable|string|max:255',
        ]);

        try {
            $format = $validated['format'] ?? 'pdf';
            $nowWib = Carbon::now('Asia/Jakarta');
            $filename = 'report-employees-'.$nowWib->format('Ymd-Hi').'.'.$format;
            $meta = $this->buildExportMetaAndLog($request, 'employees', $format, $validated, $filename);

            $report = $this->reportRepository->getEmployeeReport($validated, Auth::user());

            $deptRows = collect($report['by_department'] ?? [])
                ->map(fn ($d) => [$d['department'] ?? '-', (string) ($d['total'] ?? 0)])
                ->values()
                ->all();

            $typeRows = collect($report['by_employment_type'] ?? [])
                ->map(fn ($t) => [$t['type'] ?? '-', (string) ($t['total'] ?? 0)])
                ->values()
                ->all();

            if ($format === 'xlsx') {
                return Excel::download(
                    new GenericReportExport('Employees Report', ['Department', 'Total Employees'], $deptRows, $meta),
                    $filename
                );
            }

            $pdf = Pdf::loadView('pdf.report-generic', [
                'title' => 'Employees Distribution Report',
                'meta' => $meta,
                'sections' => [
                    [
                        'title' => 'Employees by Department',
                        'headings' => ['Department', 'Total Employees'],
                        'rows' => $deptRows,
                    ],
                    [
                        'title' => 'Employees by Employment Type',
                        'headings' => ['Employment Type', 'Total Employees'],
                        'rows' => $typeRows,
                    ],
                ],
            ])->setOption('isRemoteEnabled', false)->setPaper('a4', 'landscape');

            return response($pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function overview()
    {
        try {
            $data = $this->reportRepository->getOverview(Auth::user());

            return ResponseHelper::jsonResponse(true, 'Report Overview Retrieved Successfully', $data, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Failed to load report overview.', null, 500);
        }
    }

    public function attendance(Request $request)
    {
        $validated = $request->validate([
            'period' => 'nullable|string|in:last_3_months,last_6_months,this_year',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'team_id' => 'nullable|integer',
            'department_id' => 'nullable|integer|min:1',
            'department' => 'nullable|string|max:100',
            'store_id' => 'nullable|integer',
            'employment_type' => 'nullable|string|max:50',
            'vendor_name' => 'nullable|string|max:255',
            'employee_id' => 'nullable|integer',
        ]);

        try {
            $data = $this->reportRepository->getAttendanceReport($validated, Auth::user());

            return ResponseHelper::jsonResponse(true, 'Attendance Report Retrieved Successfully', $data, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Failed to load attendance report.', null, 500);
        }
    }

    public function exportAttendanceExcel(Request $request)
    {
        $validated = $request->validate([
            'period' => 'nullable|string|in:last_3_months,last_6_months,this_year',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'team_id' => 'nullable|integer',
            'department_id' => 'nullable|integer|min:1',
            'department' => 'nullable|string|max:100',
            'store_id' => 'nullable|integer',
            'employment_type' => 'nullable|string|max:50',
            'vendor_name' => 'nullable|string|max:255',
            'employee_id' => 'nullable|integer',
        ]);

        $report = $this->reportRepository->getAttendanceReport($validated, Auth::user());
        $filename = 'attendance-report-'.Carbon::now('Asia/Jakarta')->format('Ymd-Hi').'.xlsx';
        $this->buildExportMetaAndLog($request, 'attendance', 'xlsx', $validated, $filename);

        return Excel::download(new AttendanceReportExport($report['employees_summary'] ?? []), $filename);
    }

    public function payroll(Request $request)
    {
        $validated = $request->validate([
            'period' => 'nullable|string|in:last_3_months,last_6_months,this_year',
            'payroll_id' => 'nullable|integer|min:1',
            'salary_month' => 'nullable|string|regex:/^\d{4}-\d{2}$/',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'team_id' => 'nullable|integer',
            'department_id' => 'nullable|integer|min:1',
            'department' => 'nullable|string|max:100',
            'store_id' => 'nullable|integer|min:1',
            'status' => 'nullable|string|in:pending,processing,paid',
        ]);

        try {
            $data = $this->reportRepository->getPayrollReport($validated, Auth::user());

            return ResponseHelper::jsonResponse(true, 'Payroll Report Retrieved Successfully', $data, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function exportPayroll(Request $request)
    {
        $validated = $request->validate([
            'format' => 'required|string|in:xlsx,pdf',
            'period' => 'nullable|string|in:last_3_months,last_6_months,this_year',
            'payroll_id' => 'nullable|integer|min:1',
            'salary_month' => 'nullable|string|regex:/^\d{4}-\d{2}$/',
            'department_id' => 'nullable|integer|min:1',
            'department' => 'nullable|string|max:100',
            'store_id' => 'nullable|integer|min:1',
            'status' => 'nullable|string|in:pending,processing,paid',
        ]);

        try {
            $actor = $request->user();
            $actor->loadMissing('roles');

            $report = $this->reportRepository->getPayrollReport($validated, $actor);
            $company = $this->settingRepository->getCompanySettings();
            $nowWib = Carbon::now('Asia/Jakarta');

            $actorRoles = $actor->roles->pluck('name')->values()->all();
            $actorRoleLabel = ! empty($actorRoles)
                ? implode(', ', array_map(fn (string $r) => strtoupper($r) === 'HR' ? 'HR' : ucwords(str_replace('-', ' ', $r)), $actorRoles))
                : 'User';

            $periodYm = str_replace('-', '', (string) ($report['active_period']['salary_month'] ?? $nowWib->format('Y-m')));
            $todayYmd = $nowWib->format('Ymd');
            $format = $validated['format'];
            $filename = "payroll-report-{$periodYm}-{$todayYmd}.{$format}";

            $filterParts = [];
            if (! empty($validated['store_id'])) {
                $filterParts[] = 'Store #'.$validated['store_id'];
            }
            if (! empty($validated['department'])) {
                $filterParts[] = 'Dept: '.$validated['department'];
            }
            if (! empty($validated['status'])) {
                $filterParts[] = 'Status: '.ucfirst($validated['status']);
            }

            $meta = [
                'company_name' => $company['company_name'] ?? 'PT Hero Intiputra',
                'actor_name' => $actor->name ?? 'User',
                'actor_role' => $actorRoleLabel,
                'generated_at_wib' => $nowWib->format('d M Y, H:i').' WIB',
                'filter_summary' => implode(', ', $filterParts),
            ];

            $this->auditLogger->log(
                'payroll_report_exported',
                $actor,
                $request,
                [
                    'actor_id' => $actor->id,
                    'actor_name' => $actor->name,
                    'actor_roles' => $actorRoles,
                    'period' => $report['active_period']['label'] ?? null,
                    'salary_month' => $report['active_period']['salary_month'] ?? null,
                    'filters' => array_filter([
                        'payroll_id' => $validated['payroll_id'] ?? null,
                        'salary_month' => $validated['salary_month'] ?? null,
                        'store_id' => $validated['store_id'] ?? null,
                        'department' => $validated['department'] ?? null,
                        'status' => $validated['status'] ?? null,
                    ], fn ($v) => $v !== null && $v !== ''),
                    'format' => $format,
                    'filename' => $filename,
                    'rows_count' => count($report['employees'] ?? []),
                    'exported_at' => $nowWib->toIso8601String(),
                ],
                200
            );

            if ($format === 'xlsx') {
                return Excel::download(new PayrollRecapExport($report, $meta), $filename);
            }

            $pdf = Pdf::loadView('pdf.payroll-recap', [
                'report' => $report,
                'meta' => $meta,
            ]);
            $pdf->setOption('isRemoteEnabled', false);
            $pdf->setPaper('a4', 'landscape');

            return response($pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function employees(Request $request)
    {
        $validated = $request->validate([
            'period' => 'nullable|string|in:last_3_months,last_6_months,this_year',
            'team_id' => 'nullable|integer',
            'department_id' => 'nullable|integer|min:1',
            'department' => 'nullable|string|max:100',
            'store_id' => 'nullable|integer',
            'employment_type' => 'nullable|string|max:50',
            'vendor_name' => 'nullable|string|max:255',
        ]);

        try {
            $data = $this->reportRepository->getEmployeeReport($validated, Auth::user());

            return ResponseHelper::jsonResponse(true, 'Employee Report Retrieved Successfully', $data, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Failed to load employee report.', null, 500);
        }
    }

    public function activityLog()
    {
        try {
            $data = $this->reportRepository->getActivityLog(Auth::user());

            return ResponseHelper::jsonResponse(true, 'Activity Log Retrieved Successfully', $data, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Failed to load activity log.', null, 500);
        }
    }

    /**
     * Build scoped Project Financial Summary rows and aggregate totals.
     *
     * @return array{rows: array<int, array<string, mixed>>, summary: array<string, mixed>, filters: array<string, mixed>}
     */
    private function buildProjectFinancialSummaryData(Request $request): array
    {
        $validated = $request->validate([
            'store_id' => 'nullable|integer|exists:stores,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'type' => 'nullable|string',
            'status' => 'nullable|string',
        ]);

        $user = $request->user();
        $storeId = isset($validated['store_id']) ? (int) $validated['store_id'] : null;

        $query = \App\Models\Project::query()
            ->accessibleBy($user)
            ->with(['store:id,code,name,type'])
            ->when($storeId, function ($q) use ($storeId, $user) {
                if ($user && $user->isStoreHead()) {
                    $managed = array_map('intval', $user->managedStoreIds());
                    if (! in_array($storeId, $managed, true)) {
                        $q->whereRaw('1 = 0');

                        return;
                    }
                }
                $q->where('store_id', $storeId);
            })
            ->when(! empty($validated['start_date']), fn ($q) => $q->whereDate('start_date', '>=', $validated['start_date']))
            ->when(! empty($validated['end_date']), fn ($q) => $q->whereDate('start_date', '<=', $validated['end_date']))
            ->when(! empty($validated['type']), fn ($q) => $q->where('type', $validated['type']))
            ->when(! empty($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->orderByDesc('start_date');

        $projects = $query->get();

        $totalBudget = 0.0;
        $totalActualCost = 0.0;
        $totalTargetSales = 0.0;
        $totalActualSales = 0.0;

        $rows = $projects->map(function (\App\Models\Project $p) use (&$totalBudget, &$totalActualCost, &$totalTargetSales, &$totalActualSales) {
            $budget = $p->budget !== null ? (float) (string) $p->budget : 0.0;
            $actualCost = $p->actual_cost !== null ? (float) (string) $p->actual_cost : null;
            $variance = $actualCost !== null ? ($actualCost - $budget) : null;
            $isOverBudget = $actualCost !== null && $budget > 0 && $actualCost > $budget;

            $supportsSales = $p->supportsSalesTarget();
            $targetSales = $supportsSales && $p->target_sales !== null ? (float) (string) $p->target_sales : null;
            $actualSales = $supportsSales && $p->actual_sales !== null ? (float) (string) $p->actual_sales : null;
            $salesAchievementPct = ($targetSales !== null && $targetSales > 0 && $actualSales !== null)
                ? round(($actualSales / $targetSales) * 100, 1)
                : null;

            $totalBudget += $budget;
            if ($actualCost !== null) {
                $totalActualCost += $actualCost;
            }
            if ($targetSales !== null) {
                $totalTargetSales += $targetSales;
            }
            if ($actualSales !== null) {
                $totalActualSales += $actualSales;
            }

            $typeEnum = \App\Enums\ProjectType::tryFrom((string) $p->type);
            $statusEnum = \App\Enums\ProjectStatus::tryFrom((string) $p->status);

            return [
                'id' => $p->id,
                'name' => $p->name,
                'store_id' => $p->store_id,
                'store_name' => $p->store?->name ?? '-',
                'type' => $p->type,
                'type_label' => $typeEnum?->label() ?? ucwords(str_replace('_', ' ', (string) $p->type)),
                'status' => $p->status,
                'status_label' => $statusEnum?->label() ?? ucwords(str_replace('_', ' ', (string) $p->status)),
                'start_date' => $p->start_date?->format('Y-m-d'),
                'end_date' => $p->end_date?->format('Y-m-d'),
                'budget' => $p->budget !== null ? $budget : null,
                'actual_cost' => $actualCost,
                'cost_variance' => $variance,
                'is_over_budget' => $isOverBudget,
                'supports_sales_target' => $supportsSales,
                'target_sales' => $targetSales,
                'actual_sales' => $actualSales,
                'sales_achievement_pct' => $salesAchievementPct,
            ];
        })->values()->all();

        $totalVariance = $totalActualCost - $totalBudget;
        $totalAchievementPct = $totalTargetSales > 0 ? round(($totalActualSales / $totalTargetSales) * 100, 1) : null;

        return [
            'rows' => $rows,
            'summary' => [
                'project_count' => count($rows),
                'total_budget' => $totalBudget,
                'total_actual_cost' => $totalActualCost,
                'total_variance' => $totalVariance,
                'is_over_budget' => $totalBudget > 0 && $totalActualCost > $totalBudget,
                'total_target_sales' => $totalTargetSales,
                'total_actual_sales' => $totalActualSales,
                'total_sales_achievement_pct' => $totalAchievementPct,
            ],
            'filters' => $validated,
        ];
    }

    /**
     * GET /api/v1/reports/project-financial-summary
     */
    public function projectFinancialSummary(Request $request)
    {
        $data = $this->buildProjectFinancialSummaryData($request);

        return ResponseHelper::jsonResponse(
            true,
            'Project financial summary retrieved successfully.',
            [
                'rows' => $data['rows'],
                'summary' => $data['summary'],
            ],
            200
        );
    }

    /**
     * GET /api/v1/reports/project-financial-summary/export
     */
    public function exportProjectFinancialSummary(Request $request)
    {
        $data = $this->buildProjectFinancialSummaryData($request);
        $filename = 'project-financial-summary-'.now('Asia/Jakarta')->format('Y-m-d').'.xlsx';
        $meta = $this->buildExportMetaAndLog($request, 'project_financial_summary', 'xlsx', $data['filters'], $filename);

        $headings = [
            'Project Name',
            'Location',
            'Type',
            'Status',
            'Start Date',
            'End Date',
            'Budget (Rp)',
            'Actual Cost (Rp)',
            'Variance (Rp)',
            'Target Sales (Rp)',
            'Actual Sales (Rp)',
            'Sales Achievement (%)',
        ];

        $excelRows = array_map(function ($r) {
            return [
                $r['name'],
                $r['store_name'],
                $r['type_label'],
                $r['status_label'],
                $r['start_date'] ?? '-',
                $r['end_date'] ?? '-',
                $r['budget'] !== null ? $r['budget'] : 0,
                $r['actual_cost'] !== null ? $r['actual_cost'] : '-',
                $r['cost_variance'] !== null ? $r['cost_variance'] : '-',
                $r['target_sales'] !== null ? $r['target_sales'] : '-',
                $r['actual_sales'] !== null ? $r['actual_sales'] : '-',
                $r['sales_achievement_pct'] !== null ? $r['sales_achievement_pct'].'%' : '-',
            ];
        }, $data['rows']);

        $excelRows[] = [
            'TOTAL',
            '',
            '',
            '',
            '',
            '',
            $data['summary']['total_budget'],
            $data['summary']['total_actual_cost'],
            $data['summary']['total_variance'],
            $data['summary']['total_target_sales'],
            $data['summary']['total_actual_sales'],
            $data['summary']['total_sales_achievement_pct'] !== null ? $data['summary']['total_sales_achievement_pct'].'%' : '-',
        ];

        return Excel::download(
            new GenericReportExport('Project Financial Summary', $headings, $excelRows, $meta),
            $filename
        );
    }
}
