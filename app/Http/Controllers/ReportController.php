<?php

namespace App\Http\Controllers;

use App\Exports\AttendanceReportExport;
use App\Exports\EmployeeDataReportExport;
use App\Exports\GenericReportExport;
use App\Exports\PayrollRecapExport;
use App\Helpers\IndonesianDateHelper;
use App\Helpers\ResponseHelper;
use App\Interfaces\ReportRepositoryInterface;
use App\Interfaces\SettingRepositoryInterface;
use App\Models\Store;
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
                PermissionMiddleware::using(['report-export']),
                only: ['exportAttendance', 'exportAttendanceExcel']
            ),
            new Middleware(
                PermissionMiddleware::using(['employee-export']),
                only: ['exportEmployees']
            ),
            new Middleware(
                PermissionMiddleware::using(['payroll-report-export']),
                only: ['exportPayroll', 'payrollPeriods']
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

        $periodLabel = (! empty($filters['start_date']) || ! empty($filters['end_date']))
            ? IndonesianDateHelper::formatRange($filters['start_date'] ?? null, $filters['end_date'] ?? null)
            : '—';

        $locationLabel = 'Semua Lokasi';
        if (! empty($filters['store_id'])) {
            $storeName = Store::where('id', (int) $filters['store_id'])->value('name');
            $locationLabel = $storeName ?: ('Lokasi #'.$filters['store_id']);
        } elseif ($actor && $actor->hasRole('manager') && ! $actor->hasAnyRole(['super-admin', 'admin', 'hr', 'finance']) && $actor->isStoreHead()) {
            $storeNames = Store::whereIn('id', $actor->managedStoreIds())->pluck('name')->all();
            if (! empty($storeNames)) {
                $locationLabel = implode(', ', $storeNames);
            }
        }

        $filterParts = ['Lokasi: '.$locationLabel];
        if (! empty($filters['status'])) {
            $statusLabel = match (strtolower((string) $filters['status'])) {
                'active' => 'Aktif',
                'on_leave' => 'Cuti',
                'resigned' => 'Resign',
                'inactive' => 'Nonaktif',
                'terminated' => 'Diberhentikan',
                'paid' => 'Dibayar',
                'processing' => 'Diproses',
                'pending' => 'Menunggu',
                default => ucfirst((string) $filters['status']),
            };
            $filterParts[] = 'Status: '.$statusLabel;
        }

        $meta = [
            'company_name' => config('company.name', $company['company_name'] ?? 'PT Toys City'),
            'actor_name' => $actor?->name ?? 'Pengguna',
            'actor_role' => $actorRoleLabel,
            'printed_date_id' => IndonesianDateHelper::formatDate($nowWib),
            'generated_at_wib' => IndonesianDateHelper::formatDateTimeWib($nowWib),
            'period_label' => $periodLabel,
            'location_label' => $locationLabel,
            'filter_summary' => implode(' | ', $filterParts),
            'signer_title' => $reportType === 'payroll' ? 'Finance Manager' : 'HR Manager',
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

    private function validateAttendanceExportDateRange(array $validated): ?string
    {
        $start = Carbon::parse($validated['start_date'])->startOfDay();
        $end = Carbon::parse($validated['end_date'])->startOfDay();
        if ($start->diffInDays($end) > 30) {
            return 'Date range cannot exceed 31 days.';
        }

        return null;
    }

    public function exportAttendance(Request $request)
    {
        $validated = $request->validate([
            'format' => 'nullable|string|in:pdf,xlsx',
            'period' => 'nullable|string|in:last_3_months,last_6_months,this_year',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'team_id' => 'nullable|integer',
            'department_id' => 'nullable|integer|min:1',
            'department' => 'nullable|string|max:100',
            'store_id' => 'nullable|integer',
            'employment_type' => 'nullable|string|max:50',
            'vendor_name' => 'nullable|string|max:255',
            'employee_id' => 'nullable|integer',
        ], [
            'start_date.required' => 'Start date is required for attendance export.',
            'end_date.required' => 'End date is required for attendance export.',
            'end_date.after_or_equal' => 'End date must be on or after start date.',
        ]);

        if ($rangeError = $this->validateAttendanceExportDateRange($validated)) {
            return ResponseHelper::jsonResponse(false, $rangeError, [
                'errors' => ['end_date' => [$rangeError]],
            ], 422);
        }

        try {
            $format = $validated['format'] ?? 'pdf';
            $startYmd = Carbon::parse($validated['start_date'])->format('Ymd');
            $endYmd = Carbon::parse($validated['end_date'])->format('Ymd');
            $filename = "rekap-absensi_{$startYmd}-{$endYmd}.{$format}";
            $meta = $this->buildExportMetaAndLog($request, 'attendance', $format, $validated, $filename);

            $report = $this->reportRepository->getAttendanceReport($validated, Auth::user());

            if ($format === 'xlsx') {
                return Excel::download(new AttendanceReportExport($report['employees_summary'] ?? [], $meta), $filename);
            }

            $locRows = collect($report['by_location'] ?? [])
                ->map(fn ($l) => [
                    $l['location'] ?? '—',
                    (string) ($l['employee_count'] ?? 0),
                    (string) ($l['total_present'] ?? 0),
                    (string) ($l['total_absent'] ?? 0),
                    $l['average_rate'] !== null ? number_format((float) $l['average_rate'], 1).'%' : '—',
                ])
                ->values()
                ->all();

            $empRows = collect($report['employees_summary'] ?? [])
                ->values()
                ->map(fn ($e, $idx) => [
                    (string) ($idx + 1),
                    $e['employee_code'] ?? '—',
                    $e['name'] ?? '—',
                    $e['location'] ?? '—',
                    $e['job_title'] ?? '—',
                    (string) ($e['working_days'] ?? 0),
                    (string) ($e['present'] ?? 0),
                    (string) ($e['leave'] ?? 0),
                    (string) ($e['sick'] ?? 0),
                    (string) ($e['permission'] ?? 0),
                    (string) ($e['absent'] ?? 0),
                    (string) ($e['incomplete_checkouts'] ?? 0),
                    $e['attendance_rate'] !== null ? number_format((float) $e['attendance_rate'], 1).'%' : '—',
                ])
                ->all();

            $pdf = Pdf::loadView('pdf.report-generic', [
                'title' => 'REKAP ABSENSI KARYAWAN',
                'meta' => $meta,
                'infoRows' => [
                    ['label' => 'Periode', 'value' => $meta['period_label']],
                    ['label' => 'Filter', 'value' => $meta['filter_summary']],
                    ['label' => 'Tanggal Cetak', 'value' => $meta['printed_date_id']],
                    ['label' => 'Jumlah Karyawan', 'value' => count($empRows).' orang'],
                ],
                'sections' => [
                    [
                        'title' => 'Ringkasan per Lokasi',
                        'neutral_head' => true,
                        'headings' => ['Lokasi', 'Jumlah Karyawan', 'Total Hadir', 'Total Alfa', 'Rata-rata Persentase Kehadiran'],
                        'alignments' => ['left', 'center', 'center', 'center', 'right'],
                        'rows' => $locRows,
                        'empty_message' => 'Tidak ada data absensi untuk filter yang dipilih.',
                    ],
                    [
                        'title' => 'Rincian Absensi per Karyawan',
                        'headings' => ['No', 'Kode', 'Nama', 'Lokasi', 'Jabatan', 'Hari Kerja', 'Hadir', 'Cuti', 'Sakit', 'Izin', 'Alfa', 'Lupa Check-out', 'Persentase Kehadiran'],
                        'alignments' => ['center', 'left', 'left', 'left', 'left', 'center', 'center', 'center', 'center', 'center', 'center', 'center', 'right'],
                        'rows' => $empRows,
                        'empty_message' => 'Tidak ada data absensi karyawan untuk periode ini.',
                    ],
                ],
                'footnote' => 'Catatan: Persentase Kehadiran = Hadir / (Hari Kerja - Cuti - Sakit - Izin) x 100% (tampil "—" jika pembagi 0). Aturan Hari Kerja & Alfa: (1) Kantor/Head Office/Remote = Senin–Jumat tetap, Alfa dihitung per tanggal tanpa absensi/cuti disetujui; (2) Toko & Event/Pameran (Shift 6 hari kerja/minggu, 1 hari libur bergilir) = Jatah Libur ceil(hari/7), Hari Kerja = hari - Jatah Libur, Alfa = maks(0, Hari Kerja - (Hadir + Cuti + Sakit + Izin)). Dihitung mulai tanggal masuk (start date) dan sama dengan aturan potongan payroll.',
            ])
                ->setOption('isRemoteEnabled', false)
                ->setOption('isPhpEnabled', true)
                ->setPaper('a4', 'landscape');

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
            'team_id' => 'nullable|integer',
            'department_id' => 'nullable|integer|min:1',
            'department' => 'nullable|string|max:100',
            'store_id' => 'nullable|integer',
            'status' => 'nullable|string|in:all,active,on_leave,resigned,inactive,terminated',
            'employment_type' => 'nullable|string|max:50',
            'vendor_name' => 'nullable|string|max:255',
        ]);

        if (empty($validated['status'])) {
            $validated['status'] = 'active';
        }

        try {
            $format = $validated['format'] ?? 'pdf';
            $nowWib = Carbon::now('Asia/Jakarta');
            $filename = 'data-karyawan_'.$nowWib->format('Ymd').'.'.$format;
            $meta = $this->buildExportMetaAndLog($request, 'employees', $format, $validated, $filename);

            $report = $this->reportRepository->getEmployeeReport($validated, Auth::user());

            $empRows = collect($report['employees'] ?? [])
                ->values()
                ->map(fn ($e, $idx) => [
                    (string) ($idx + 1),
                    $e['code'] ?? '—',
                    $e['name'] ?? '—',
                    $e['location'] ?? '—',
                    $e['department'] ?? '—',
                    $e['job_title'] ?? '—',
                    $e['employment_type'] ?? '—',
                    $e['status'] ?? '—',
                    $e['start_date'] ?? '—',
                ])
                ->all();

            $typeRows = collect($report['by_employment_type'] ?? [])
                ->map(fn ($t) => [$t['type'] ?? '—', (string) ($t['total'] ?? 0).' orang'])
                ->values()
                ->all();

            $headings = ['No', 'Kode', 'Nama', 'Lokasi', 'Department', 'Jabatan', 'Jenis Karyawan', 'Status', 'Tanggal Masuk'];

            if ($format === 'xlsx') {
                return Excel::download(
                    new EmployeeDataReportExport($report, $meta),
                    $filename
                );
            }

            $statusFilterLabel = match (strtolower((string) $validated['status'])) {
                'all' => 'Semua Status',
                'active' => 'Aktif',
                'on_leave' => 'Cuti',
                'resigned' => 'Resign',
                'inactive' => 'Nonaktif',
                'terminated' => 'Diberhentikan',
                default => ucfirst((string) $validated['status']),
            };

            $pdf = Pdf::loadView('pdf.report-generic', [
                'title' => 'DAFTAR DATA KARYAWAN',
                'meta' => $meta,
                'infoRows' => [
                    ['label' => 'Lokasi', 'value' => $meta['location_label']],
                    ['label' => 'Status Karyawan', 'value' => $statusFilterLabel],
                    ['label' => 'Tanggal Cetak', 'value' => $meta['printed_date_id']],
                    ['label' => 'Total Karyawan', 'value' => count($empRows).' orang'],
                ],
                'sections' => [
                    [
                        'title' => 'Daftar Karyawan',
                        'headings' => $headings,
                        'alignments' => ['center', 'left', 'left', 'left', 'left', 'left', 'left', 'center', 'left'],
                        'rows' => $empRows,
                        'empty_message' => 'Tidak ada data karyawan untuk filter yang dipilih.',
                    ],
                    [
                        'title' => 'Ringkasan per Jenis Karyawan',
                        'neutral_head' => true,
                        'headings' => ['Jenis Karyawan', 'Jumlah'],
                        'alignments' => ['left', 'right'],
                        'rows' => $typeRows,
                        'empty_message' => 'Tidak ada data ringkasan.',
                    ],
                ],
            ])
                ->setOption('isRemoteEnabled', false)
                ->setOption('isPhpEnabled', true)
                ->setPaper('a4', 'landscape');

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
            unset($data['employees_summary']);

            return ResponseHelper::jsonResponse(true, 'Attendance Report Retrieved Successfully', $data, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::jsonResponse(false, 'Failed to load attendance report.', null, 500);
        }
    }

    public function exportAttendanceExcel(Request $request)
    {
        $validated = $request->validate([
            'period' => 'nullable|string|in:last_3_months,last_6_months,this_year',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'team_id' => 'nullable|integer',
            'department_id' => 'nullable|integer|min:1',
            'department' => 'nullable|string|max:100',
            'store_id' => 'nullable|integer',
            'employment_type' => 'nullable|string|max:50',
            'vendor_name' => 'nullable|string|max:255',
            'employee_id' => 'nullable|integer',
        ], [
            'start_date.required' => 'Start date is required for attendance export.',
            'end_date.required' => 'End date is required for attendance export.',
            'end_date.after_or_equal' => 'End date must be on or after start date.',
        ]);

        if ($rangeError = $this->validateAttendanceExportDateRange($validated)) {
            return ResponseHelper::jsonResponse(false, $rangeError, [
                'errors' => ['end_date' => [$rangeError]],
            ], 422);
        }

        $report = $this->reportRepository->getAttendanceReport($validated, Auth::user());
        $filename = 'rekap-absensi_'.Carbon::parse($validated['start_date'])->format('Ymd').'-'.Carbon::parse($validated['end_date'])->format('Ymd').'.xlsx';
        $meta = $this->buildExportMetaAndLog($request, 'attendance', 'xlsx', $validated, $filename);

        return Excel::download(new AttendanceReportExport($report['employees_summary'] ?? [], $meta), $filename);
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
            unset($data['employees']);
            if (isset($data['summary']) && is_array($data['summary'])) {
                unset($data['summary']['average_net_salary']);
            }

            return ResponseHelper::jsonResponse(true, 'Payroll Report Retrieved Successfully', $data, 200);
        } catch (\Throwable $e) {
            return ResponseHelper::serverError($e);
        }
    }

    public function payrollPeriods()
    {
        try {
            $monthNamesId = [
                1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
                5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
                9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
            ];

            $periods = \App\Models\Payroll::query()
                ->orderByDesc('salary_month')
                ->get()
                ->map(function (\App\Models\Payroll $p) use ($monthNamesId): array {
                    $sm = Carbon::parse($p->salary_month);
                    $ps = $p->period_start ? Carbon::parse($p->period_start) : $sm->copy()->subMonthNoOverflow()->day(16);
                    $pe = $p->period_end ? Carbon::parse($p->period_end) : $sm->copy()->day(15);
                    $startStr = $ps->day.' '.$monthNamesId[$ps->month].($ps->year !== $pe->year ? ' '.$ps->year : '');
                    $endStr = $pe->day.' '.$monthNamesId[$pe->month].' '.$pe->year;

                    return [
                        'id' => $p->id,
                        'salary_month' => $sm->format('Y-m'),
                        'label' => "{$startStr} – {$endStr}",
                        'status' => $p->status,
                    ];
                })
                ->values()
                ->all();

            return ResponseHelper::jsonResponse(true, 'Payroll Periods Retrieved Successfully', $periods, 200);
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
            $format = $validated['format'];
            $filename = "rekap-gaji_{$periodYm}.{$format}";

            $locationLabel = 'Semua Lokasi';
            if (! empty($validated['store_id'])) {
                $storeName = Store::where('id', (int) $validated['store_id'])->value('name');
                $locationLabel = $storeName ?: ('Lokasi #'.$validated['store_id']);
            }

            $activePeriod = $report['active_period'] ?? [];
            $periodStartDate = $activePeriod['period_start'] ?? null;
            $periodEndDate = $activePeriod['period_end'] ?? null;
            if (! $periodStartDate && ! empty($activePeriod['salary_month'])) {
                $sm = Carbon::parse($activePeriod['salary_month'].'-01');
                $periodStartDate = $sm->copy()->subMonthNoOverflow()->day(16)->toDateString();
                $periodEndDate = $sm->copy()->day(15)->toDateString();
            }
            $periodLabelLong = ($periodStartDate && $periodEndDate)
                ? IndonesianDateHelper::formatRange($periodStartDate, $periodEndDate)
                : ($activePeriod['label'] ?? '—');

            $payrollModel = ! empty($activePeriod['id'])
                ? \App\Models\Payroll::find((int) $activePeriod['id'])
                : null;
            $payDateRaw = $payrollModel?->pay_date ?? $payrollModel?->payment_date;
            $payDateLabel = $payDateRaw ? IndonesianDateHelper::formatDate($payDateRaw) : '—';

            $printedDateId = IndonesianDateHelper::formatDate($nowWib);
            $generatedAtWib = IndonesianDateHelper::formatDateTimeWib($nowWib);

            $meta = [
                'company_name' => config('company.name', $company['company_name'] ?? 'PT Toys City'),
                'actor_name' => $actor->name ?? 'Pengguna',
                'actor_role' => $actorRoleLabel,
                'printed_date_id' => $printedDateId,
                'generated_at_wib' => $generatedAtWib,
                'period_label' => $periodLabelLong,
                'pay_date_label' => $payDateLabel,
                'location_label' => $locationLabel,
                'filter_summary' => 'Lokasi: '.$locationLabel,
                'signer_title' => 'Finance Manager',
            ];

            $this->auditLogger->log(
                'payroll_report_exported',
                $actor,
                $request,
                [
                    'actor_id' => $actor->id,
                    'actor_name' => $actor->name,
                    'actor_roles' => $actorRoles,
                    'period' => $periodLabelLong,
                    'salary_month' => $activePeriod['salary_month'] ?? null,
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
                'title' => 'REKAP GAJI KARYAWAN',
                'report' => $report,
                'meta' => $meta,
                'infoRows' => [
                    ['label' => 'Periode Payroll', 'value' => $periodLabelLong],
                    ['label' => 'Tanggal Gajian', 'value' => $payDateLabel],
                    ['label' => 'Filter', 'value' => 'Lokasi: '.$locationLabel],
                    ['label' => 'Tanggal Cetak', 'value' => $printedDateId],
                ],
            ]);
            $pdf->setOption('isRemoteEnabled', false);
            $pdf->setOption('isPhpEnabled', true);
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
