<?php

namespace App\Http\Controllers;

use App\Exports\AttendanceReportExport;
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
                only: ['overview', 'attendance', 'employees', 'activityLog', 'exportAttendanceExcel']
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
        $filename = 'attendance-report-' . now()->format('Y-m-d') . '.xlsx';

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
}
