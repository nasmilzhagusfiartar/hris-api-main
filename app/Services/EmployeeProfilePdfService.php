<?php

namespace App\Services;

use App\Interfaces\SettingRepositoryInterface;
use App\Models\EmployeeProfile;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;

class EmployeeProfilePdfService
{
    private const ALLOWED_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    public function __construct(
        private SettingRepositoryInterface $settingRepository,
        private MfaAuditLogger $auditLogger
    ) {}

    /**
     * Mask sensitive numeric/identity values by default (e.g. 3174********0001).
     */
    public static function maskSensitive(?string $value): string
    {
        $clean = trim((string) $value);
        if ($clean === '') {
            return '-';
        }

        $len = mb_strlen($clean);
        if ($len <= 4) {
            return str_repeat('*', max(1, $len - 1)).mb_substr($clean, -1);
        }
        if ($len <= 7) {
            return mb_substr($clean, 0, 2).str_repeat('*', $len - 4).mb_substr($clean, -2);
        }

        return mb_substr($clean, 0, 4).str_repeat('*', $len - 8).mb_substr($clean, -4);
    }

    /**
     * Determine whether the actor is permitted to include salary in the exported PDF.
     */
    public function canIncludeSalary(User $actor): bool
    {
        return $actor->hasRole('super-admin')
            || $actor->hasAnyPermission(['payroll-list', 'payroll-menu', 'payroll-process']);
    }

    /**
     * Determine whether the actor is permitted to view unmasked sensitive data.
     */
    public function canShowFullSensitive(User $actor): bool
    {
        return $actor->hasAnyRole(['super-admin', 'hr']);
    }

    /**
     * Generate the PDF document, filename, and record an audit log entry.
     *
     * @param  array{include_salary?: bool, show_full_sensitive?: bool, is_self_export?: bool}  $options
     * @return array{content: string, filename: string, meta: array<string, mixed>}
     */
    public function generate(EmployeeProfile $employee, User $actor, Request $request, array $options = []): array
    {
        $employee->loadMissing([
            'user.roles',
            'jobInformation.store',
            'jobInformation.team',
            'teamMembers' => fn ($q) => $q->whereNull('left_at')->with('team.store'),
            'educations',
            'workExperiences',
            'familyMembers',
            'certifications',
            'emergencyContacts',
            'bankInformation',
        ]);
        $actor->loadMissing('roles');

        $isSelfExport = (bool) ($options['is_self_export'] ?? false);
        $includeSalary = (bool) ($options['include_salary'] ?? false) && $this->canIncludeSalary($actor);
        $showFullSensitive = ! $isSelfExport
            && (bool) ($options['show_full_sensitive'] ?? false)
            && $this->canShowFullSensitive($actor);

        $company = $this->settingRepository->getCompanySettings();
        $nowWib = Carbon::now('Asia/Jakarta');

        $actorRoles = $actor->roles->pluck('name')->values()->all();
        $actorRoleLabel = ! empty($actorRoles)
            ? implode(', ', array_map(fn (string $r) => strtoupper($r) === 'HR' ? 'HR' : ucwords(str_replace('-', ' ', $r)), $actorRoles))
            : 'User';

        $generatedAtWib = $nowWib->format('d M Y, H:i').' WIB';
        $printDateWib = $nowWib->format('d M Y');

        $job = $employee->jobInformation;
        $activeTeamNames = $employee->teamMembers
            ->map(fn ($tm) => $tm->team?->name)
            ->filter()
            ->unique()
            ->values()
            ->all();
        if (empty($activeTeamNames) && $job?->team?->name) {
            $activeTeamNames = [$job->team->name];
        }

        $identityDisplay = $showFullSensitive
            ? ($employee->identity_number ?: '-')
            : self::maskSensitive($employee->identity_number);

        $npwpDisplay = $showFullSensitive
            ? ($employee->npwp ?: '-')
            : self::maskSensitive($employee->npwp);

        $bpjsHealthDisplay = $showFullSensitive
            ? ($employee->bpjs_health_number ?: '-')
            : self::maskSensitive($employee->bpjs_health_number);

        $bpjsEmploymentDisplay = $showFullSensitive
            ? ($employee->bpjs_employment_number ?: '-')
            : self::maskSensitive($employee->bpjs_employment_number);

        $bankAccountDisplay = $showFullSensitive
            ? ($employee->bankInformation?->account_number ?: '-')
            : self::maskSensitive($employee->bankInformation?->account_number);

        $canViewReligionBlood = $isSelfExport || $actor->hasAnyRole(['super-admin', 'hr']);

        $tenure = $this->formatTenure($job?->start_date, $job?->end_date);
        $photoDataUri = $this->resolveLocalPublicImageDataUri($employee->user?->profile_photo);
        $companyLogoDataUri = $this->resolveLocalPublicImageDataUri($company['logo'] ?? null);

        $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($employee->code ?: 'EMP'.$employee->id)) ?: ('EMP'.$employee->id);
        $filename = sprintf('employee-%s-%s.pdf', $safeCode, $nowWib->format('Ymd'));

        $footerText = sprintf(
            'Generated by %s (%s) on %s — HIP HRIS',
            $actor->name,
            $actorRoleLabel,
            $generatedAtWib
        );

        $pdf = Pdf::setOption([
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
            'isPhpEnabled' => false,
            'defaultFont' => 'DejaVu Sans',
        ])->loadView('pdf.employee-profile', [
            'company' => $company,
            'companyLogoDataUri' => $companyLogoDataUri,
            'employee' => $employee,
            'job' => $job,
            'activeTeamNames' => $activeTeamNames,
            'photoDataUri' => $photoDataUri,
            'identityDisplay' => $identityDisplay,
            'npwpDisplay' => $npwpDisplay,
            'bpjsHealthDisplay' => $bpjsHealthDisplay,
            'bpjsEmploymentDisplay' => $bpjsEmploymentDisplay,
            'bankAccountDisplay' => $bankAccountDisplay,
            'canViewReligionBlood' => $canViewReligionBlood,
            'showFullSensitive' => $showFullSensitive,
            'includeSalary' => $includeSalary,
            'tenure' => $tenure,
            'printDateWib' => $printDateWib,
            'footerText' => $footerText,
        ])->setPaper('a4', 'portrait');

        // Render and stamp page numbers ("Page X of Y") in the bottom-right footer of every page
        $dompdf = $pdf->getDomPDF();
        $dompdf->render();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $canvas->page_text(505, 812, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 8, [0.42, 0.45, 0.50]);

        $content = $dompdf->output();

        $meta = [
            'employee_profile_id' => $employee->id,
            'employee_code' => $employee->code,
            'target_user_id' => $employee->user_id,
            'actor_id' => $actor->id,
            'actor_name' => $actor->name,
            'actor_roles' => $actorRoles,
            'is_self_export' => $isSelfExport,
            'include_salary' => $includeSalary,
            'show_full_sensitive' => $showFullSensitive,
            'filename' => $filename,
            'ip_address' => $request->ip() ?: '127.0.0.1',
            'exported_at' => $nowWib->toIso8601String(),
        ];

        $this->auditLogger->log('employee_exported', $actor, $request, $meta, 200);

        return [
            'content' => $content,
            'filename' => $filename,
            'meta' => $meta,
        ];
    }

    private function formatTenure(?Carbon $startDate, ?Carbon $endDate): string
    {
        if (! $startDate) {
            return '-';
        }

        $end = $endDate ?: Carbon::now('Asia/Jakarta');
        if ($end->lt($startDate)) {
            return '0 months';
        }

        $diff = $startDate->diff($end);
        $parts = [];
        if ($diff->y > 0) {
            $parts[] = $diff->y.' '.($diff->y === 1 ? 'year' : 'years');
        }
        if ($diff->m > 0) {
            $parts[] = $diff->m.' '.($diff->m === 1 ? 'month' : 'months');
        }
        if (empty($parts)) {
            return $diff->d > 0 ? $diff->d.' '.($diff->d === 1 ? 'day' : 'days') : '< 1 month';
        }

        return implode(' ', $parts);
    }

    /**
     * Load an image strictly from local storage/app/public (never remote URLs) as a base64 data URI.
     */
    private function resolveLocalPublicImageDataUri(?string $path): ?string
    {
        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        // Reject external URLs to strictly prevent SSRF
        if (preg_match('#^https?://#i', trim($path))) {
            return null;
        }

        $cleanRelative = ltrim((string) preg_replace('#^/?storage/#', '', trim($path)), '/');
        if ($cleanRelative === '' || str_contains($cleanRelative, '..')) {
            return null;
        }

        $storageRoot = realpath(storage_path('app/public'));
        if ($storageRoot === false) {
            return null;
        }

        $fullPath = realpath($storageRoot.DIRECTORY_SEPARATOR.$cleanRelative);
        if ($fullPath === false || ! str_starts_with($fullPath, $storageRoot.DIRECTORY_SEPARATOR) || ! is_file($fullPath)) {
            return null;
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($fullPath);
        if (! is_string($mime)) {
            return null;
        }

        // Convert local AVIF profile photos to PNG in-memory for DomPDF compatibility (fallback to initials if GD AVIF unavailable)
        if ($mime === 'image/avif') {
            if (! function_exists('imagecreatefromavif')) {
                return null;
            }
            $img = @\imagecreatefromavif($fullPath);
            if (! $img) {
                return null;
            }
            ob_start();
            \imagepng($img);
            $pngBytes = ob_get_clean();
            \imagedestroy($img);
            if (! is_string($pngBytes) || $pngBytes === '') {
                return null;
            }

            return 'data:image/png;base64,'.base64_encode($pngBytes);
        }

        if (! in_array($mime, self::ALLOWED_IMAGE_MIMES, true)) {
            return null;
        }

        $bytes = @file_get_contents($fullPath);
        if ($bytes === false || $bytes === '') {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }
}
