<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Models\EmployeeProfile;
use App\Models\EmploymentLetter;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmploymentLetterService
{
    private const ROMAN_MONTHS = [
        1 => 'I',
        2 => 'II',
        3 => 'III',
        4 => 'IV',
        5 => 'V',
        6 => 'VI',
        7 => 'VII',
        8 => 'VIII',
        9 => 'IX',
        10 => 'X',
        11 => 'XI',
        12 => 'XII',
    ];

    private const INDONESIAN_MONTHS = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    public function __construct(
        private MfaAuditLogger $auditLogger
    ) {}

    public function findEmployeeWithTrashed(int|string $id): EmployeeProfile
    {
        return EmployeeProfile::withTrashed()
            ->with([
                'user' => fn ($q) => $q->withTrashed(),
                'jobInformation.store' => fn ($q) => $q->withTrashed(),
            ])
            ->findOrFail($id);
    }

    public function assertEligible(EmployeeProfile $employee): void
    {
        $job = $employee->jobInformation;
        if (! $job) {
            throw ValidationException::withMessages([
                'employee' => ['Employee has no job information record.'],
            ]);
        }

        $empType = $job->employment_type instanceof \BackedEnum
            ? strtolower($job->employment_type->value)
            : strtolower((string) $job->employment_type);
        if ($empType === 'vendor') {
            throw ValidationException::withMessages([
                'employee' => ['Employment certificate is only available for internal employees, not vendors.'],
            ]);
        }

        $status = $job->status instanceof \BackedEnum
            ? strtolower($job->status->value)
            : strtolower((string) $job->status);
        if (! in_array($status, JobStatus::inactiveValues(), true)) {
            throw ValidationException::withMessages([
                'employee' => ['Employment certificate can only be issued for resigned or inactive employees.'],
            ]);
        }

        if (empty($job->end_date)) {
            throw ValidationException::withMessages([
                'end_date' => ['Effective end date must be set before generating an employment certificate.'],
            ]);
        }
    }

    public function getDefaultSigner(): array
    {
        $name = trim((string) config('company.hr_signer_name', ''));
        $title = trim((string) config('company.hr_signer_title', ''));

        return [
            'signer_name' => $name !== '' ? $name : 'HRD PT Toys City',
            'signer_title' => $title !== '' ? $title : 'HR Manager',
        ];
    }

    public static function formatTitleCase(?string $value): string
    {
        $trimmed = preg_replace('/\s+/', ' ', trim((string) $value));
        if ($trimmed === '' || $trimmed === null) {
            return '—';
        }

        $isAllLower = mb_strtolower($trimmed, 'UTF-8') === $trimmed;
        $isAllUpper = mb_strtoupper($trimmed, 'UTF-8') === $trimmed;

        // Preserve mixed-case names and acronyms (e.g. "HRD PT Toys City", "McDonald")
        if (! $isAllLower && ! $isAllUpper) {
            return $trimmed;
        }

        return mb_convert_case($trimmed, MB_CASE_TITLE, 'UTF-8');
    }

    public function validateSigner(string $signerName, string $signerTitle): void
    {
        $name = trim($signerName);
        $title = trim($signerTitle);

        if ($name === '') {
            throw ValidationException::withMessages([
                'signer_name' => ['Signer name is required.'],
            ]);
        }
        if (mb_strlen($name) > 100) {
            throw ValidationException::withMessages([
                'signer_name' => ['Signer name must not exceed 100 characters.'],
            ]);
        }
        if ($title === '') {
            throw ValidationException::withMessages([
                'signer_title' => ['Signer title is required.'],
            ]);
        }
        if (mb_strlen($title) > 100) {
            throw ValidationException::withMessages([
                'signer_title' => ['Signer title must not exceed 100 characters.'],
            ]);
        }
        if (mb_strtolower($name, 'UTF-8') === mb_strtolower($title, 'UTF-8')) {
            throw ValidationException::withMessages([
                'signer_title' => ['Signer title must not be identical to signer name.'],
            ]);
        }
    }

    public function updateSigner(
        EmployeeProfile $employee,
        User $actor,
        string $signerName,
        string $signerTitle,
        ?Request $request = null
    ): EmploymentLetter {
        $this->validateSigner($signerName, $signerTitle);

        $letter = EmploymentLetter::where('employee_profile_id', $employee->id)->firstOrFail();
        $oldName = $letter->signer_name;
        $oldTitle = $letter->signer_title;

        $letter->update([
            'signer_name' => trim($signerName),
            'signer_title' => trim($signerTitle),
        ]);

        $this->auditLogger->log('employment_letter_signer_updated', $actor, $request, [
            'employee_profile_id' => $employee->id,
            'employee_code' => $employee->code,
            'letter_number' => $letter->letter_number,
            'old_signer_name' => $oldName,
            'new_signer_name' => $letter->signer_name,
            'old_signer_title' => $oldTitle,
            'new_signer_title' => $letter->signer_title,
        ], 200);

        return $letter->fresh();
    }

    public function generateOrGet(
        EmployeeProfile $employee,
        User $actor,
        ?string $signerName = null,
        ?string $signerTitle = null,
        ?Request $request = null
    ): EmploymentLetter {
        $this->assertEligible($employee);

        $defaults = $this->getDefaultSigner();
        $resolvedName = trim((string) ($signerName ?? '')) !== '' ? trim((string) $signerName) : $defaults['signer_name'];
        $resolvedTitle = trim((string) ($signerTitle ?? '')) !== '' ? trim((string) $signerTitle) : $defaults['signer_title'];

        $this->validateSigner($resolvedName, $resolvedTitle);

        $created = false;

        $letter = DB::transaction(function () use ($employee, $actor, $resolvedName, $resolvedTitle, &$created) {
            $existing = EmploymentLetter::query()
                ->where('employee_profile_id', $employee->id)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing;
            }

            $now = Carbon::now('Asia/Jakarta');
            $year = (int) $now->format('Y');
            $month = (int) $now->format('n');
            $romanMonth = self::ROMAN_MONTHS[$month] ?? 'I';

            // Lock existing letters for the current year to guarantee gap-free sequential numbering
            $lastSequence = EmploymentLetter::query()
                ->whereYear('issued_at', $year)
                ->lockForUpdate()
                ->get(['letter_number'])
                ->map(function ($row) {
                    if (preg_match('/^(\d+)\//', (string) $row->letter_number, $m)) {
                        return (int) $m[1];
                    }

                    return 0;
                })
                ->max() ?? 0;

            $nextSeq = $lastSequence + 1;
            $letterNumber = sprintf('%03d/SKK/HRD-TC/%s/%d', $nextSeq, $romanMonth, $year);

            $created = true;

            return EmploymentLetter::create([
                'employee_profile_id' => $employee->id,
                'letter_number' => $letterNumber,
                'issued_at' => $now->toDateString(),
                'signer_name' => $resolvedName,
                'signer_title' => $resolvedTitle,
                'issued_by' => $actor->id,
            ]);
        });

        $this->recordAuditLog(
            $created ? 'employment_letter_generated' : 'employment_letter_reused',
            $actor,
            $employee,
            $letter,
            $request
        );

        return $letter;
    }

    public function buildPdf(EmploymentLetter $letter, EmployeeProfile $employee, User $actor, ?Request $request = null): array
    {
        $this->assertEligible($employee);

        $logoDataUri = null;
        $logoPath = config('company.logo_path');
        if (is_string($logoPath) && is_file($logoPath)) {
            $mime = mime_content_type($logoPath) ?: 'image/png';
            $logoDataUri = 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($logoPath));
        }

        $job = $employee->jobInformation;
        $startDate = $job?->start_date ? $this->formatIndonesianDate($job->start_date) : '—';
        $endDate = $job?->end_date ? $this->formatIndonesianDate($job->end_date) : '—';
        $issuedDate = $this->formatIndonesianDate($letter->issued_at ?? Carbon::now('Asia/Jakarta'));

        $data = [
            'companyName' => config('company.name', 'PT Toys City'),
            'companyAddress' => config('company.address', ''),
            'companyPhone' => config('company.phone', ''),
            'companyEmail' => config('company.email', ''),
            'companyCity' => config('company.city', 'Bekasi'),
            'logoDataUri' => $logoDataUri,
            'letterNumber' => $letter->letter_number,
            'signerName' => self::formatTitleCase($letter->signer_name),
            'signerTitle' => trim((string) $letter->signer_title),
            'employeeName' => self::formatTitleCase($employee->user?->name),
            'employeeCode' => $employee->code ?? '—',
            'lastJobTitle' => $job?->job_title ?? '—',
            'workLocation' => $job?->store?->name ?? 'Head Office',
            'startDateFormatted' => $startDate,
            'endDateFormatted' => $endDate,
            'issuedDateFormatted' => $issuedDate,
        ];

        $pdf = Pdf::loadView('pdf.employment-letter', $data)
            ->setPaper('a4', 'portrait');

        $codeSlug = Str::slug((string) ($employee->code ?: 'emp-'.$employee->id), '-');
        $dateStamp = Carbon::parse($letter->issued_at ?? now())->format('Ymd');
        $filename = "surat-keterangan-kerja_{$codeSlug}_{$dateStamp}.pdf";

        $this->recordAuditLog('employment_letter_downloaded', $actor, $employee, $letter, $request);

        return [
            'content' => $pdf->output(),
            'filename' => $filename,
        ];
    }

    public function formatIndonesianDate(mixed $date): string
    {
        $carbon = $date instanceof Carbon ? $date : Carbon::parse($date);
        $day = $carbon->format('j');
        $month = self::INDONESIAN_MONTHS[(int) $carbon->format('n')] ?? $carbon->format('F');
        $year = $carbon->format('Y');

        return "{$day} {$month} {$year}";
    }

    private function recordAuditLog(
        string $event,
        User $actor,
        EmployeeProfile $employee,
        EmploymentLetter $letter,
        ?Request $request = null
    ): void {
        $this->auditLogger->log($event, $actor, $request, [
            'employee_profile_id' => $employee->id,
            'employee_code' => $employee->code,
            'letter_number' => $letter->letter_number,
            'signer_name' => $letter->signer_name,
            'signer_title' => $letter->signer_title,
        ], 200);
    }
}
