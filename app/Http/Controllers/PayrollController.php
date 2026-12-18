<?php

namespace App\Http\Controllers;

use App\Exports\PayrollExport;
use App\Helpers\ResponseHelper;
use App\Http\Resources\PaginateResource;
use App\Http\Resources\PayrollDetailResource;
use App\Http\Resources\PayrollResource;
use App\Interfaces\PayrollRepositoryInterface;
use App\Jobs\GeneratePayrollJob;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Middleware\PermissionMiddleware;

class PayrollController extends Controller implements HasMiddleware
{
    private PayrollRepositoryInterface $payrollRepository;

    public function __construct(PayrollRepositoryInterface $payrollRepository)
    {
        $this->payrollRepository = $payrollRepository;
    }

    public static function middleware()
    {
        return [
            new Middleware(PermissionMiddleware::using(['payroll-list']), only: ['index', 'getAllPaginated', 'show', 'getDetails', 'exportExcel']),
            new Middleware(PermissionMiddleware::using(['payroll-create']), only: ['generate']),
            new Middleware(PermissionMiddleware::using(['payroll-edit']), only: ['updateDetail']),
            new Middleware(PermissionMiddleware::using(['payroll-process']), only: ['markAsPaid']),
            new Middleware(PermissionMiddleware::using(['payroll-statistics']), only: ['getStatistics', 'getPayrollStatistics']),
            new Middleware(PermissionMiddleware::using(['profile-view']), only: ['getMyPayslips', 'getMyPayslip', 'downloadMyPayslip']),
        ];
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if ($request->user()?->isVendorEmployee()) {
            return ResponseHelper::jsonResponse(false, 'Vendor employees are excluded from Payroll and Payslips.', null, 403);
        }

        try {
            $limit = max(1, min(500, (int) ($request->limit ?? 100)));
            $payrolls = $this->payrollRepository->getAll(
                $request->search,
                $limit,
                true
            );

            return ResponseHelper::jsonResponse(true, 'Payroll Retrieved Successfully', PayrollResource::collection($payrolls), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Get all payrolls with pagination
     */
    public function getAllPaginated(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string',
            'row_per_page' => 'nullable|integer',
            'page' => 'nullable|integer',
        ]);

        try {
            $payrolls = $this->payrollRepository->getAllPaginated(
                $validated['search'] ?? null,
                $validated['row_per_page'] ?? 10
            );

            return ResponseHelper::jsonResponse(true, 'Payroll Retrieved Successfully', PaginateResource::make($payrolls, PayrollResource::class), 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Display the specified resource (summary only, without details)
     */
    public function show(string $id)
    {
        try {
            $payroll = $this->payrollRepository->getById($id);

            return ResponseHelper::jsonResponse(true, 'Payroll Retrieved Successfully', new PayrollResource($payroll), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Payroll Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Get payroll details with pagination (OPTIMIZED for large datasets)
     */
    public function getDetails(Request $request, string $id)
    {
        $validated = $request->validate([
            'per_page' => 'nullable|integer|min:10|max:100',
            'page' => 'nullable|integer|min:1',
            'search' => 'nullable|string|max:150',
            'department_id' => 'nullable|integer|exists:departments,id',
            'position' => 'nullable|string|max:150',
        ]);

        try {
            $perPage = (int) ($validated['per_page'] ?? 50);
            $details = $this->payrollRepository->getPayrollDetailsPaginated(
                $id,
                $perPage,
                $validated['search'] ?? null,
                isset($validated['department_id']) ? (int) $validated['department_id'] : null,
                $validated['position'] ?? null
            );

            return ResponseHelper::jsonResponse(
                true,
                'Payroll Details Retrieved Successfully',
                PaginateResource::make($details, PayrollDetailResource::class),
                200
            );
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Payroll Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Generate payroll for a specific month (Queued for background processing)
     */
    public function generate(Request $request)
    {
        $validated = $request->validate([
            'salary_month' => 'required|date_format:Y-m',
        ]);

        try {
            // Parse salary month
            $month = Carbon::parse($validated['salary_month'])->startOfMonth();

            // Check if payroll for this month already exists
            $existingPayroll = Payroll::where('salary_month', $month->format('Y-m-d'))->first();

            if ($existingPayroll) {
                return ResponseHelper::jsonResponse(
                    false,
                    'Payroll for ' . $month->format('F Y') . ' already exists',
                    null,
                    400
                );
            }

            $payroll = $this->payrollRepository->generatePayroll($validated['salary_month']);
            $skippedZeroSalary = (int) $payroll->skippedZeroSalaryCount;
            $isEarlyGeneration = (bool) $payroll->isEarlyGeneration;

            return ResponseHelper::jsonResponse(
                true,
                'Payroll generated successfully.',
                [
                    'id' => $payroll->id,
                    'salary_month' => $month->format('F Y'),
                    'period_start' => $payroll->period_start?->format('Y-m-d'),
                    'period_end' => $payroll->period_end?->format('Y-m-d'),
                    'pay_date' => $payroll->pay_date?->format('Y-m-d'),
                    'status' => $payroll->status,
                    'employee_count' => $payroll->payrollDetails->count(),
                    'skipped_zero_salary_count' => $skippedZeroSalary,
                    'is_early_generation' => $isEarlyGeneration,
                ],
                200
            );
        } catch (\Throwable $e) {
            return ResponseHelper::handleException($e, 400);
        }
    }

    /**
     * Update payroll detail (notes and final_salary)
     */
    public function updateDetail(Request $request, string $id)
    {
        $validated = $request->validate([
            'notes' => 'nullable|string',
            'final_salary' => 'nullable|numeric|min:0',
        ]);

        try {
            $payrollDetail = $this->payrollRepository->updatePayrollDetail($id, $validated);

            return ResponseHelper::jsonResponse(true, 'Payroll Detail Updated Successfully', new PayrollDetailResource($payrollDetail), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Payroll Detail Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::handleException($e, 400);
        }
    }

    /**
     * Mark payroll as paid
     */
    public function markAsPaid(Request $request, string $id)
    {
        $validated = $request->validate([
            'payment_date' => 'required|date',
        ]);

        try {
            $payroll = $this->payrollRepository->markAsPaid($id, $validated['payment_date']);

            return ResponseHelper::jsonResponse(true, 'Payroll Marked as Paid Successfully', new PayrollResource($payroll), 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Payroll Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::handleException($e, 400);
        }
    }

    /**
     * Get payroll statistics
     */
    public function getStatistics()
    {
        try {
            $statistics = $this->payrollRepository->getStatistics();

            return ResponseHelper::jsonResponse(true, 'Payroll Statistics Retrieved Successfully', $statistics, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Get specific payroll statistics
     */
    public function getPayrollStatistics(string $id)
    {
        try {
            $statistics = $this->payrollRepository->getPayrollStatistics($id);

            return ResponseHelper::jsonResponse(true, 'Payroll Statistics Retrieved Successfully', $statistics, 200);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Payroll Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Export payroll to Excel
     */
    public function exportExcel(Request $request, string $id)
    {
        try {
            // Verify payroll exists
            $payroll = Payroll::findOrFail($id);

            $actor = $request->user();
            $actor?->loadMissing('roles');
            $actorRoles = $actor ? $actor->roles->pluck('name')->values()->all() : [];
            $actorRoleLabel = ! empty($actorRoles)
                ? implode(', ', array_map(fn (string $r) => strtoupper($r) === 'HR' ? 'HR' : ucwords(str_replace('-', ' ', $r)), $actorRoles))
                : 'User';

            $nowWib = Carbon::now('Asia/Jakarta');
            $meta = [
                'company_name' => config('company.name', 'PT Toys City'),
                'actor_name' => $actor?->name ?? 'Pengguna',
                'actor_role' => $actorRoleLabel,
                'generated_at_wib' => \App\Helpers\IndonesianDateHelper::formatDateTimeWib($nowWib),
            ];

            $periodYm = Carbon::parse($payroll->salary_month)->format('Ym');
            $filename = "rekap-gaji_{$periodYm}.xlsx";

            // Export to Excel
            return Excel::download(new PayrollExport($id, $meta), $filename);
        } catch (ModelNotFoundException $e) {
            return ResponseHelper::jsonResponse(false, 'Payroll Not Found', null, 404);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Self-service: list authenticated employee's own payslips.
     */
    public function getMyPayslips(Request $request)
    {
        if ($request->user()?->isVendorEmployee()) {
            return ResponseHelper::jsonResponse(false, 'Vendor employees are excluded from Payroll and Payslips.', null, 403);
        }

        $validated = $request->validate([
            'search' => 'nullable|string|max:100',
            'year' => 'nullable|integer|min:2000|max:2100',
            'row_per_page' => 'nullable|integer|min:1|max:50',
            'page' => 'nullable|integer|min:1',
        ]);

        $perPage = (int) ($validated['row_per_page'] ?? 12);
        $employeeId = $request->user()?->employeeProfile?->id;

        if (! $employeeId) {
            return ResponseHelper::jsonResponse(true, 'My Payslips Retrieved Successfully', [
                'data' => [],
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $perPage,
                    'total' => 0,
                    'from' => null,
                    'to' => null,
                ],
            ], 200);
        }

        try {
            $query = PayrollDetail::with(['payroll', 'employee.user', 'employee.jobInformation'])
                ->where('employee_id', $employeeId)
                ->whereHas('payroll');

            if (! empty($validated['year'])) {
                $year = (int) $validated['year'];
                $query->whereHas('payroll', function ($q) use ($year) {
                    $q->whereYear('salary_month', $year);
                });
            }

            if (! empty($validated['search'])) {
                $search = trim($validated['search']);
                $query->whereHas('payroll', function ($q) use ($search) {
                    $q->where('salary_month', 'like', "%{$search}%")
                        ->orWhere('status', 'like', "%{$search}%");
                });
            }

            $paginator = $query->orderByDesc('created_at')->paginate($perPage);

            $items = $paginator->getCollection()->map(fn (PayrollDetail $detail) => $this->formatMyPayslip($detail))->values();

            return ResponseHelper::jsonResponse(true, 'My Payslips Retrieved Successfully', [
                'data' => $items,
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                ],
            ], 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    /**
     * Self-service: show a single payslip owned by the authenticated employee.
     */
    public function getMyPayslip(Request $request, string $id)
    {
        if ($request->user()?->isVendorEmployee()) {
            return ResponseHelper::jsonResponse(false, 'Vendor employees are excluded from Payroll and Payslips.', null, 403);
        }

        $employeeId = $request->user()?->employeeProfile?->id;
        if (! $employeeId) {
            if (PayrollDetail::whereKey($id)->exists()) {
                \App\Services\AuditLogger::accessDenied($request, $request->user(), 404, [
                    'detail' => 'resource belongs to another user',
                    'resource_type' => 'payslip',
                    'resource_id' => $id,
                ]);
            }

            return ResponseHelper::jsonResponse(false, 'Payslip Not Found', null, 404);
        }

        $detail = PayrollDetail::with(['payroll', 'employee.user', 'employee.jobInformation'])
            ->where('employee_id', $employeeId)
            ->find($id);

        if (! $detail) {
            if (PayrollDetail::whereKey($id)->exists()) {
                \App\Services\AuditLogger::accessDenied($request, $request->user(), 404, [
                    'detail' => 'resource belongs to another user',
                    'resource_type' => 'payslip',
                    'resource_id' => $id,
                ]);
            }

            return ResponseHelper::jsonResponse(false, 'Payslip Not Found', null, 404);
        }

        return ResponseHelper::jsonResponse(true, 'Payslip Retrieved Successfully', $this->formatMyPayslip($detail), 200);
    }

    /**
     * Self-service: download authenticated employee's payslip as PDF.
     */
    public function downloadMyPayslip(Request $request, string $id)
    {
        if ($request->user()?->isVendorEmployee()) {
            return ResponseHelper::jsonResponse(false, 'Vendor employees are excluded from Payroll and Payslips.', null, 403);
        }

        $employeeId = $request->user()?->employeeProfile?->id;
        if (! $employeeId) {
            if (PayrollDetail::whereKey($id)->exists()) {
                \App\Services\AuditLogger::accessDenied($request, $request->user(), 404, [
                    'detail' => 'resource belongs to another user',
                    'resource_type' => 'payslip',
                    'resource_id' => $id,
                ]);
            }

            return ResponseHelper::jsonResponse(false, 'Payslip Not Found', null, 404);
        }

        $detail = PayrollDetail::with([
            'payroll',
            'employee' => fn ($q) => $q->withTrashed(),
            'employee.user' => fn ($q) => $q->withTrashed(),
            'employee.jobInformation.store',
            'employee.bankInformation',
        ])
            ->where('employee_id', $employeeId)
            ->find($id);

        if (! $detail) {
            if (PayrollDetail::whereKey($id)->exists()) {
                \App\Services\AuditLogger::accessDenied($request, $request->user(), 404, [
                    'detail' => 'resource belongs to another user',
                    'resource_type' => 'payslip',
                    'resource_id' => $id,
                ]);
            }

            return ResponseHelper::jsonResponse(false, 'Payslip Not Found', null, 404);
        }

        $formatted = $this->formatMyPayslip($detail);
        $user = $request->user();
        $user?->loadMissing('roles');
        $role = $user?->roles?->pluck('name')->first() ?? 'employee';
        $roleLabel = strtolower($role) === 'hr' ? 'HR' : ucwords(str_replace('-', ' ', $role));

        $periodYm = $detail->payroll?->salary_month
            ? Carbon::parse($detail->payroll->salary_month)->format('Ym')
            : now('Asia/Jakarta')->format('Ym');
        $periodLabel = $detail->payroll?->salary_month
            ? \App\Helpers\IndonesianDateHelper::formatMonthYear($detail->payroll->salary_month)
            : '—';
        $periodRange = ($formatted['period_start'] && $formatted['period_end'])
            ? \App\Helpers\IndonesianDateHelper::formatRange($formatted['period_start'], $formatted['period_end'])
            : $periodLabel;

        $payDateRaw = $detail->payroll?->pay_date ?? $detail->payroll?->payment_date;
        $payDateLabel = $payDateRaw ? \App\Helpers\IndonesianDateHelper::formatDate($payDateRaw) : '—';
        $statusLabel = match (strtolower((string) $formatted['status'])) {
            'paid' => 'Dibayar',
            'processing' => 'Diproses',
            default => 'Draft',
        };

        $employeeName = $detail->employee_name_snapshot ?: ($detail->employee?->user?->name ?? $user?->name ?? '—');
        $employeeCode = $detail->employee_code_snapshot ?: ($detail->employee?->code ?? 'EMP');
        $jobTitle = $detail->employee_job_title_snapshot ?: ($detail->employee?->jobInformation?->job_title ?? '—');
        $locationName = $detail->employee_location_snapshot ?: ($detail->employee?->jobInformation?->store?->name ?? 'Head Office');

        $bankName = $detail->employee?->bankInformation?->bank_name ?? '';
        $rawAccount = $detail->employee?->bankInformation?->account_number ?? '';
        $maskedBankAccount = $rawAccount !== ''
            ? \App\Services\EmployeeProfilePdfService::maskSensitive($rawAccount)
            : '';

        $nowWib = Carbon::now('Asia/Jakarta');
        $meta = [
            'company_name' => config('company.name', 'PT Toys City'),
            'actor_name' => $user?->name ?? 'Pengguna',
            'actor_role' => $roleLabel,
            'printed_date_id' => \App\Helpers\IndonesianDateHelper::formatDate($nowWib),
            'generated_at_wib' => \App\Helpers\IndonesianDateHelper::formatDateTimeWib($nowWib),
            'signer_title' => 'HRD / Finance',
        ];

        $pdf = Pdf::loadView('pdf.payslip', [
            'title' => 'SLIP GAJI KARYAWAN',
            'meta' => $meta,
            'infoRows' => [
                ['label' => 'Nama Karyawan', 'value' => $employeeName],
                ['label' => 'Kode Karyawan', 'value' => $employeeCode],
                ['label' => 'Jabatan', 'value' => $jobTitle],
                ['label' => 'Lokasi', 'value' => $locationName],
                ['label' => 'Periode Gaji', 'value' => $periodRange],
                ['label' => 'Tanggal Gajian', 'value' => $payDateLabel],
                ['label' => 'Status', 'value' => $statusLabel],
                ['label' => 'Tanggal Cetak', 'value' => $meta['printed_date_id']],
            ],
            'workingDays' => $formatted['working_days'],
            'attendedDays' => $formatted['attended_days'],
            'sickDays' => $formatted['sick_days'],
            'permissionDays' => $formatted['permission_days'],
            'leaveDays' => $formatted['leave_days'],
            'absentDays' => $formatted['absent_days'],
            'grossSalary' => $formatted['gross_salary'],
            'totalDeductions' => $formatted['total_deductions'],
            'netSalary' => $formatted['net_salary'],
            'bankName' => $bankName,
            'maskedBankAccount' => $maskedBankAccount,
            'notes' => $formatted['notes'],
        ])
            ->setOption('isRemoteEnabled', false)
            ->setOption('isPhpEnabled', true)
            ->setPaper('a4', 'portrait');

        $safeCode = strtolower(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $employeeCode) ?: 'emp');
        $filename = "slip-gaji_{$safeCode}_{$periodYm}.pdf";

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function formatMyPayslip(PayrollDetail $detail): array
    {
        $payroll = $detail->payroll;
        $deduction = $detail->deduction_amount !== null && (float) $detail->deduction_amount > 0
            ? (float) $detail->deduction_amount
            : max(0.0, (float) $detail->original_salary - (float) $detail->final_salary);

        return [
            'id' => $detail->id,
            'payroll_id' => $detail->payroll_id,
            'period' => $payroll?->salary_month,
            'period_start' => $payroll?->period_start,
            'period_end' => $payroll?->period_end,
            'payment_date' => $payroll?->payment_date,
            'status' => $payroll?->status ?? 'pending',
            'basic_salary' => (float) $detail->original_salary,
            'gross_salary' => (float) $detail->original_salary,
            'original_salary' => (float) $detail->original_salary,
            'total_deductions' => round($deduction, 2),
            'deduction_amount' => round($deduction, 2),
            'net_salary' => (float) $detail->final_salary,
            'final_salary' => (float) $detail->final_salary,
            'working_days' => (int) ($detail->working_days ?? 0),
            'attended_days' => (int) ($detail->attended_days ?? 0),
            'present_days' => max(0, (int) ($detail->attended_days ?? 0) - (int) ($detail->late_days ?? 0)),
            'late_days' => (int) ($detail->late_days ?? 0),
            'sick_days' => (int) ($detail->sick_days ?? 0),
            'permission_days' => (int) ($detail->permission_days ?? 0),
            'leave_days' => (int) ($detail->leave_days ?? 0),
            'absent_days' => (int) ($detail->absent_days ?? 0),
            'notes' => $detail->notes,
        ];
    }
}
