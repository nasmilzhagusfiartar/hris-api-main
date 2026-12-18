<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\BankName;
use App\Enums\EmploymentType;
use App\Enums\Gender;
use App\Enums\SkillLevel;
use App\Enums\WorkLocation;
use App\Helpers\PhoneNumberHelper;
use App\Models\BankInformation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class EmployeeImportService
{
    public const MAX_ROWS = 1000;

    /**
     * Minimal template headers: required columns first (marked with * or conditional), then optional.
     * Deliberately excludes Password, Peran, Tanggal Lahir, Jenis Kelamin, Lokasi Kerja,
     * Nama Pemilik Rekening, Tipe Rekening, and Level Keahlian (auto-filled or optional).
     *
     * @var array<int, string>
     */
    public const TEMPLATE_HEADERS = [
        // Required / conditional-required (columns A..K, red header)
        'Nama Lengkap*',
        'Email*',
        'NIK*',
        'No. HP*',
        'Lokasi*',
        'Jabatan*',
        'Tanggal Masuk*',
        'Jenis Karyawan*',
        'Nama Vendor',
        'Gaji Bulanan',
        'No. Rekening BCA',
        // Optional (columns L..P, gray header)
        'Tempat Lahir',
        'Alamat',
        'Kota',
        'Kode Pos',
        'Status Kerja',
    ];

    public const REQUIRED_HEADER_COUNT = 11;

    /**
     * Map minimal Indonesian headers, legacy 22-column Indonesian headers, and technical English headers
     * (after stripping trailing '*') to canonical keys.
     *
     * @var array<string, string>
     */
    private const HEADER_MAP = [
        'nama lengkap' => 'name',
        'nama' => 'name',
        'name' => 'name',
        'email' => 'email',
        'peran' => 'role',
        'role' => 'role',
        'nik' => 'identity_number',
        'identity_number' => 'identity_number',
        'no. hp' => 'phone',
        'no hp' => 'phone',
        'phone' => 'phone',
        'tanggal lahir' => 'date_of_birth',
        'date_of_birth' => 'date_of_birth',
        'jenis kelamin' => 'gender',
        'gender' => 'gender',
        'tempat lahir' => 'place_of_birth',
        'place_of_birth' => 'place_of_birth',
        'alamat' => 'address',
        'address' => 'address',
        'kota' => 'city',
        'city' => 'city',
        'kode pos' => 'postal_code',
        'postal_code' => 'postal_code',
        'lokasi' => 'location',
        'nama lokasi' => 'location',
        'store_code' => 'location',
        'location' => 'location',
        'jabatan' => 'job_title',
        'job_title' => 'job_title',
        'jenis karyawan' => 'employment_type',
        'employment_type' => 'employment_type',
        'status kerja' => 'work_status',
        'work_status' => 'work_status',
        'lokasi kerja' => 'work_location',
        'work_location' => 'work_location',
        'tanggal masuk' => 'start_date',
        'start_date' => 'start_date',
        'gaji bulanan' => 'monthly_salary',
        'monthly_salary' => 'monthly_salary',
        'level keahlian' => 'skill_level',
        'skill_level' => 'skill_level',
        'bank_name' => 'bank_name',
        'no. rekening bca' => 'account_number',
        'no rekening bca' => 'account_number',
        'no. rekening' => 'account_number',
        'account_number' => 'account_number',
        'nama pemilik rekening' => 'account_holder_name',
        'account_holder_name' => 'account_holder_name',
        'tipe rekening' => 'account_type',
        'account_type' => 'account_type',
        'team_name' => 'team_name',
        'nama vendor' => 'vendor_name',
        'vendor_name' => 'vendor_name',
    ];

    public function __construct(
        private MfaAuditLogger $auditLogger
    ) {}

    /**
     * Build the minimal .xlsx import template binary with Data Karyawan + Referensi + Petunjuk sheets,
     * text formatting on digit columns (rows 2..1001), dropdown validations, and one auto-ignored CONTOH row.
     */
    public function generateTemplateBinary(): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Data Karyawan');

        foreach (self::TEMPLATE_HEADERS as $idx => $colLabel) {
            $colLetter = Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValue("{$colLetter}1", $colLabel);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $reqLastCol = Coordinate::stringFromColumnIndex(self::REQUIRED_HEADER_COUNT);
        $optFirstCol = Coordinate::stringFromColumnIndex(self::REQUIRED_HEADER_COUNT + 1);
        $lastColLetter = Coordinate::stringFromColumnIndex(count(self::TEMPLATE_HEADERS));

        // Red header for required/conditional columns (A..K)
        $sheet->getStyle("A1:{$reqLastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'B91C1C'],
            ],
        ]);

        // Gray header for optional columns (L..P)
        $sheet->getStyle("{$optFirstCol}1:{$lastColLetter}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '4B5563'],
            ],
        ]);

        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->freezePane('A2');

        // Format text ('@') on first 1,000 data rows (rows 2..1001) for digit-string columns:
        // C = NIK*, D = No. HP*, K = No. Rekening BCA, O = Kode Pos
        foreach (['C', 'D', 'K', 'O'] as $textCol) {
            $sheet->getStyle("{$textCol}2:{$textCol}1001")
                ->getNumberFormat()
                ->setFormatCode(NumberFormat::FORMAT_TEXT);
        }

        // Referensi Sheet
        $refSheet = $spreadsheet->createSheet();
        $refSheet->setTitle('Referensi');

        $stores = Store::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'type']);
        $vendors = $this->getExistingVendorNames();

        $refSheet->setCellValue('A1', 'Lokasi Aktif');
        $refSheet->setCellValue('B1', 'Tipe Lokasi');
        $refSheet->setCellValue('D1', 'Jenis Karyawan');
        $refSheet->setCellValue('E1', 'Status Kerja');
        $refSheet->setCellValue('F1', 'Nama Vendor');

        foreach ($stores as $i => $s) {
            $r = $i + 2;
            $refSheet->setCellValue("A{$r}", $s->name);
            $refSheet->setCellValue("B{$r}", $s->type === Store::TYPE_HEAD_OFFICE ? 'Head Office' : 'Toko');
        }

        $empCategoryList = ['Internal', 'Vendor'];
        $workStatusList = ['Full Time', 'Part Time', 'Kontrak', 'Magang'];

        foreach ($empCategoryList as $i => $val) {
            $refSheet->setCellValue('D'.($i + 2), $val);
        }
        foreach ($workStatusList as $i => $val) {
            $refSheet->setCellValue('E'.($i + 2), $val);
        }
        foreach ($vendors as $i => $vendorName) {
            $refSheet->setCellValue('F'.($i + 2), $vendorName);
        }

        foreach (['A', 'B', 'D', 'E', 'F'] as $col) {
            $refSheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Apply Excel list validations on rows 2..200 of Data Karyawan sheet
        $validations = [
            'H' => ['formula' => 'Referensi!$D$2:$D$'.(count($empCategoryList) + 1), 'strict' => true], // Jenis Karyawan*
            'P' => ['formula' => 'Referensi!$E$2:$E$'.(count($workStatusList) + 1), 'strict' => true],  // Status Kerja
        ];
        if ($stores->count() > 0) {
            $validations['E'] = ['formula' => 'Referensi!$A$2:$A$'.($stores->count() + 1), 'strict' => true]; // Lokasi*
        }
        if (count($vendors) > 0) {
            // Allow typing a new vendor name freely (STYLE_INFORMATION)
            $validations['I'] = ['formula' => 'Referensi!$F$2:$F$'.(count($vendors) + 1), 'strict' => false]; // Nama Vendor
        }

        foreach ($validations as $col => $cfg) {
            for ($row = 2; $row <= 200; $row++) {
                $dv = $sheet->getCell("{$col}{$row}")->getDataValidation();
                $dv->setType(DataValidation::TYPE_LIST);
                $dv->setErrorStyle($cfg['strict'] ? DataValidation::STYLE_WARNING : DataValidation::STYLE_INFORMATION);
                $dv->setAllowBlank(true);
                $dv->setShowDropDown(true);
                $dv->setFormula1("={$cfg['formula']}");
            }
        }

        // One gray example row on row 2 marked "CONTOH" in column A (auto-skipped during import)
        $exampleStoreName = $stores->first()?->name ?? 'Head Office';
        $exampleRow = [
            'CONTOH - Budi Santoso',
            'budi.santoso@hip.co.id',
            '3171011708950001',
            '081234567890',
            $exampleStoreName,
            'Sales Associate',
            '15/01/2026',
            'Internal',
            '',
            5500000,
            '0001234567',
            'Jakarta',
            'Jl. Contoh No. 1',
            'Jakarta Selatan',
            '12310',
            'Full Time',
        ];
        foreach ($exampleRow as $idx => $val) {
            $colLetter = Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValueExplicit(
                "{$colLetter}2",
                (string) $val,
                is_int($val) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING
            );
        }
        $sheet->getStyle("A2:{$lastColLetter}2")->applyFromArray([
            'font' => ['italic' => true, 'color' => ['rgb' => '6B7280']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F3F4F6'],
            ],
        ]);

        // Concise Petunjuk sheet
        $guideSheet = $spreadsheet->createSheet();
        $guideSheet->setTitle('Petunjuk');
        $guideRows = [
            [config('company.name', 'PT Toys City').' — PANDUAN SINGKAT IMPORT DATA KARYAWAN'],
            ['1. Kolom header MERAH bertanda (*) wajib diisi. Kolom header ABU-ABU bersifat opsional. Jangan mengubah baris judul (baris 1).'],
            ['2. Baris ke-2 bertanda "CONTOH" adalah contoh pengisian dan otomatis dilewati sistem saat upload — tidak perlu dihapus.'],
            ['3. Tanggal Lahir dan Jenis Kelamin diisi OTOMATIS dari 16 digit NIK (digit ke-7 s.d. ke-12). Pastikan NIK valid 16 digit.'],
            ['4. Peran (Role) semua karyawan hasil import SELALU "Employee" demi keamanan. Jika butuh peran Manager/HR/Finance, ubah manual setelah import.'],
            ['5. Field otomatis lain: Lokasi Kerja mengikuti tipe Lokasi (Head Office = Kantor, Toko = Toko), Bank = BCA (Tabungan), Nama Pemilik Rekening = Nama Lengkap.'],
            ['6. Jenis Karyawan: pilih "Internal" (wajib isi Gaji Bulanan & No. Rekening BCA 10 digit) atau "Vendor" (wajib isi Nama Vendor; Gaji & Rekening boleh kosong).'],
            ['7. Format Tanggal Masuk: DD/MM/YYYY (contoh: 15/01/2026). Format YYYY-MM-DD juga tetap diterima.'],
            ['8. Kolom NIK, No. HP, No. Rekening BCA, dan Kode Pos sudah diformat sebagai Teks agar angka 0 di depan tidak hilang dan tidak berubah menjadi notasi ilmiah.'],
            ['9. Template tidak memiliki kolom password. Password sementara dibuat otomatis dan hanya dapat diunduh 1 kali setelah import berhasil.'],
        ];
        foreach ($guideRows as $i => $row) {
            $guideSheet->setCellValue('A'.($i + 1), $row[0]);
        }
        $guideSheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $guideSheet->getColumnDimension('A')->setWidth(120);

        $spreadsheet->setActiveSheetIndex(0);

        $writer = new Xlsx($spreadsheet);
        ob_start();
        $writer->save('php://output');

        return (string) ob_get_clean();
    }

    /**
     * Validate an uploaded .xlsx or .csv file, cache valid & invalid rows under a token,
     * and return full preview payload (including auto-filled fields & editable row state).
     */
    public function preview(UploadedFile $file, User $actor): array
    {
        $realPath = $file->getRealPath();
        if (! $realPath || ! is_readable($realPath)) {
            throw new \InvalidArgumentException('File yang diunggah tidak dapat dibaca.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = strtolower((string) $finfo->file($realPath));
        $allowedMimes = [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/zip',
            'application/octet-stream',
            'text/csv',
            'text/plain',
            'application/csv',
        ];
        if (! in_array($detectedMime, $allowedMimes, true)) {
            throw new \InvalidArgumentException('Format file tidak didukung. Unggah file Excel (.xlsx) atau CSV (.csv) yang valid.');
        }

        $spreadsheet = IOFactory::load($realPath);
        $sheet = $spreadsheet->getActiveSheet();
        $rawRows = $sheet->toArray(null, false, false, false);

        if (count($rawRows) < 2) {
            throw new \InvalidArgumentException('File harus memiliki baris judul kolom dan minimal satu baris data karyawan.');
        }

        $headers = array_map(
            static fn ($h) => preg_replace('/\s+/', ' ', strtolower(trim(rtrim(trim((string) $h), '*')))),
            $rawRows[0]
        );

        $dataRows = array_slice($rawRows, 1);
        $parsedRows = [];
        $skippedExampleCount = 0;

        foreach ($dataRows as $idx => $row) {
            $hasAny = false;
            foreach ($row as $cell) {
                if (trim((string) $cell) !== '') {
                    $hasAny = true;
                    break;
                }
            }
            if (! $hasAny) {
                continue;
            }

            // Auto-skip example row marked "CONTOH" in column A
            $colA = trim((string) ($row[0] ?? ''));
            if (preg_match('/^contoh(\b|\s|-|:)/i', $colA) === 1 || strcasecmp($colA, 'CONTOH') === 0) {
                $skippedExampleCount++;
                continue;
            }

            $assoc = ['row_number' => $idx + 2];
            foreach ($headers as $colIdx => $normalizedHeader) {
                if ($normalizedHeader === '' || $normalizedHeader === 'password') {
                    continue;
                }
                $canonicalKey = self::HEADER_MAP[$normalizedHeader] ?? $normalizedHeader;
                $rawVal = $row[$colIdx] ?? null;
                $assoc[$canonicalKey] = $this->sanitizeCellValue($canonicalKey, $rawVal);
            }
            $parsedRows[] = $assoc;
        }

        if (count($parsedRows) === 0) {
            throw new \InvalidArgumentException('Tidak ada baris data karyawan yang ditemukan di file yang diunggah.');
        }

        if (count($parsedRows) > self::MAX_ROWS) {
            throw new \InvalidArgumentException('Jumlah baris melebihi batas maksimal '.self::MAX_ROWS.' baris per import.');
        }

        return $this->validateRowsInternal($parsedRows, $actor, null, $skippedExampleCount);
    }

    /**
     * Re-validate edited rows from the interactive preview UI and update the cached token.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function validateRows(array $rows, User $actor, ?string $existingToken = null): array
    {
        if (count($rows) === 0) {
            throw new \InvalidArgumentException('Tidak ada baris data karyawan untuk divalidasi.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new \InvalidArgumentException('Jumlah baris melebihi batas maksimal '.self::MAX_ROWS.' baris per import.');
        }

        $normalized = [];
        foreach ($rows as $idx => $row) {
            if (! is_array($row)) {
                continue;
            }
            $entry = ['row_number' => isset($row['row_number']) ? (int) $row['row_number'] : ($idx + 2)];
            foreach ($row as $k => $v) {
                if (in_array($k, ['row_number', 'password', 'status', 'auto_filled', 'field_errors', 'reasons', 'warnings'], true)) {
                    continue;
                }
                if ($v !== null && ! is_scalar($v)) {
                    continue;
                }
                $cleanKey = self::HEADER_MAP[strtolower(trim((string) $k))] ?? strtolower(trim((string) $k));
                $entry[$cleanKey] = $this->sanitizeCellValue($cleanKey, $v);
            }
            $normalized[] = $entry;
        }

        return $this->validateRowsInternal($normalized, $actor, $existingToken, 0);
    }

    /**
     * Core validation & auto-fill engine shared by preview() and validateRows().
     *
     * @param  array<int, array<string, mixed>>  $parsedRows
     */
    private function validateRowsInternal(
        array $parsedRows,
        User $actor,
        ?string $existingToken = null,
        int $skippedExampleCount = 0
    ): array {
        $activeStores = Store::query()->where('is_active', true)->orderBy('name')->get();
        $storesByName = $activeStores->keyBy(fn (Store $s) => mb_strtolower(trim($s->name)));
        $storesByCode = $activeStores->keyBy(fn (Store $s) => strtoupper(trim($s->code)));
        $sampleStoreName = $activeStores->first()?->name ?? 'Toys City Pondok Indah Mall';

        $existingEmails = User::withTrashed()->pluck('email')->map(fn ($e) => strtolower(trim((string) $e)))->flip()->all();
        $existingNiks = EmployeeProfile::withTrashed()->pluck('identity_number')->map(fn ($v) => trim((string) $v))->flip()->all();
        $existingAccounts = BankInformation::pluck('account_number')->map(fn ($v) => trim((string) $v))->filter()->flip()->all();

        $allowedGenders = array_column(Gender::cases(), 'value');
        $allowedWorkLocs = array_column(WorkLocation::cases(), 'value');
        $allowedSkillLevels = array_column(SkillLevel::cases(), 'value');
        $allowedAccTypes = array_column(AccountType::cases(), 'value');

        $genderMap = [
            'laki-laki' => 'male', 'laki laki' => 'male', 'pria' => 'male', 'male' => 'male', 'l' => 'male',
            'perempuan' => 'female', 'wanita' => 'female', 'female' => 'female', 'p' => 'female',
        ];
        $workStatusMap = [
            'full time' => 'full_time', 'full-time' => 'full_time', 'full_time' => 'full_time', 'tetap' => 'full_time',
            'part time' => 'part_time', 'part-time' => 'part_time', 'part_time' => 'part_time', 'paruh waktu' => 'part_time',
            'kontrak' => 'contract', 'contract' => 'contract',
            'magang' => 'intern', 'intern' => 'intern',
        ];
        $workLocMap = [
            'kantor' => 'office', 'office' => 'office', 'head office' => 'office',
            'toko' => 'store', 'store' => 'store',
            'remote' => 'remote',
            'hybrid' => 'hybrid',
        ];
        $skillMap = [
            'pemula' => 'beginner', 'beginner' => 'beginner',
            'menengah' => 'intermediate', 'intermediate' => 'intermediate',
            'mahir' => 'advanced', 'advanced' => 'advanced',
            'ahli' => 'expert', 'expert' => 'expert',
        ];
        $accTypeMap = [
            'tabungan' => 'savings', 'savings' => 'savings', 'saving' => 'savings',
            'giro' => 'checking', 'checking' => 'checking', 'current' => 'checking',
        ];

        $maxBirthDate = now()->subYears(15)->toDateString();

        $seenEmails = [];
        $seenNiks = [];
        $seenAccounts = [];

        $validRows = [];
        $errorRows = [];
        $allRows = [];
        $globalWarnings = [];

        foreach ($parsedRows as $assoc) {
            $rowNumber = (int) ($assoc['row_number'] ?? 2);
            $reasons = [];
            $fieldErrors = [];
            $rowWarnings = [];

            $addError = static function (string $field, string $message) use (&$reasons, &$fieldErrors, $rowNumber, &$emailForLabel): void {
                $prefix = $emailForLabel !== '' ? "Baris {$rowNumber} ({$emailForLabel})" : "Baris {$rowNumber}";
                $reasons[] = "{$prefix}: {$message}";
                if (! isset($fieldErrors[$field])) {
                    $fieldErrors[$field] = $message;
                }
            };

            $name = trim((string) ($assoc['name'] ?? ''));
            $email = strtolower(trim((string) ($assoc['email'] ?? '')));
            $emailForLabel = $email;

            // Role is ALWAYS forced to 'employee'. If file explicitly specified another role, ignore & warn.
            $roleInputRaw = trim((string) ($assoc['role'] ?? ''));
            if ($roleInputRaw !== '' && strtolower($roleInputRaw) !== 'employee') {
                $warnMsg = "Baris {$rowNumber}: Nilai Peran '{$roleInputRaw}' diabaikan; peran otomatis diatur ke Employee.";
                $rowWarnings[] = $warnMsg;
                $globalWarnings[] = $warnMsg;
            }
            $role = 'employee';

            // NIK: strip spaces/dashes, detect scientific notation
            $nikRaw = trim((string) ($assoc['identity_number'] ?? ''));
            $nikHasSciNotation = $this->looksLikeScientificNotation($nikRaw);
            $nik = $nikHasSciNotation ? $nikRaw : preg_replace('/[\s\-]+/', '', $nikRaw);

            // Phone: strip spaces/dashes, detect scientific notation
            $phoneRaw = trim((string) ($assoc['phone'] ?? ''));
            $phoneHasSciNotation = $this->looksLikeScientificNotation($phoneRaw);
            $phoneClean = $phoneHasSciNotation ? $phoneRaw : preg_replace('/[\s\-]+/', '', $phoneRaw);
            $phone = $phoneHasSciNotation ? '' : PhoneNumberHelper::normalize($phoneClean);

            // Location
            $locationInput = trim((string) ($assoc['location'] ?? ($assoc['store_code'] ?? '')));
            $jobTitle = trim((string) ($assoc['job_title'] ?? ''));
            $startDateRaw = trim((string) ($assoc['start_date'] ?? ''));
            $startDate = $this->normalizeDate($startDateRaw);

            // Employment category (Internal vs Vendor) + optional Status Kerja (or legacy employment_type values)
            $empTypeInput = strtolower(trim((string) ($assoc['employment_type'] ?? '')));
            $workStatusInput = strtolower(trim((string) ($assoc['work_status'] ?? '')));
            $isVendor = false;
            $empType = null;

            if ($empTypeInput === '' || $empTypeInput === 'internal') {
                $isVendor = false;
                if ($workStatusInput === '') {
                    $empType = 'full_time';
                } elseif (isset($workStatusMap[$workStatusInput])) {
                    $empType = $workStatusMap[$workStatusInput];
                } else {
                    $empType = $workStatusInput; // will fail validation below
                }
            } elseif ($empTypeInput === 'vendor') {
                $isVendor = true;
                $empType = 'vendor';
            } elseif (isset($workStatusMap[$empTypeInput])) {
                // Backward compatibility with legacy template where Jenis Karyawan held Full Time / Kontrak / etc.
                $isVendor = false;
                $empType = $workStatusMap[$empTypeInput];
            } else {
                $empType = $empTypeInput; // invalid
            }

            $vendorName = trim((string) ($assoc['vendor_name'] ?? ''));

            // Salary: strip thousand separators / Rp prefix if any
            $salaryRaw = trim((string) ($assoc['monthly_salary'] ?? ''));
            $salaryClean = preg_replace('/^(rp\.?\s*)/i', '', $salaryRaw);
            $salaryClean = str_replace([',', ' '], '', (string) $salaryClean);
            if ($salaryClean !== '' && preg_match('/^\d{1,3}(\.\d{3})+$/', $salaryClean) === 1) {
                $salaryClean = str_replace('.', '', $salaryClean);
            }
            $salary = $salaryClean === '' ? null : (is_numeric($salaryClean) ? (float) $salaryClean : -1.0);

            // Bank Account (BCA only, 10 digits)
            $bankName = strtolower(trim((string) ($assoc['bank_name'] ?? '')));
            $accountRaw = trim((string) ($assoc['account_number'] ?? ''));
            $accountHasSciNotation = $this->looksLikeScientificNotation($accountRaw);
            $accountNumber = $accountHasSciNotation ? $accountRaw : preg_replace('/[\s\-]+/', '', $accountRaw);
            $accountHolder = trim((string) ($assoc['account_holder_name'] ?? ''));
            $accTypeRaw = strtolower(trim((string) ($assoc['account_type'] ?? '')));
            $accountType = $accTypeRaw === '' ? 'savings' : ($accTypeMap[$accTypeRaw] ?? $accTypeRaw);

            // Optional personal fields
            $pob = trim((string) ($assoc['place_of_birth'] ?? ''));
            $address = trim((string) ($assoc['address'] ?? ''));
            $city = trim((string) ($assoc['city'] ?? ''));
            $postalRaw = trim((string) ($assoc['postal_code'] ?? ''));
            $postalCode = preg_replace('/[\s\-]+/', '', $postalRaw);
            if ($postalCode !== '' && ! preg_match('/^\d{5}$/', $postalCode)) {
                $addError('postal_code', 'Kode pos harus terdiri dari 5 digit angka.');
            }

            // Optional legacy fields
            $skillRaw = strtolower(trim((string) ($assoc['skill_level'] ?? '')));
            $skillLevel = $skillRaw === '' ? null : ($skillMap[$skillRaw] ?? $skillRaw);
            $teamName = trim((string) ($assoc['team_name'] ?? ''));

            // Explicit DOB / Gender override (optional, for backward compatibility)
            $explicitDobRaw = trim((string) ($assoc['date_of_birth'] ?? ''));
            $explicitGenderRaw = strtolower(trim((string) ($assoc['gender'] ?? '')));

            // --- VALIDATIONS ---
            if ($name === '') {
                $addError('name', 'Nama Lengkap wajib diisi.');
            }

            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $addError('email', 'Format Email tidak valid.');
            } elseif (isset($existingEmails[$email])) {
                $addError('email', 'Email sudah terdaftar di sistem.');
            } elseif (isset($seenEmails[$email])) {
                $addError('email', 'Email duplikat di dalam file yang diunggah.');
            }

            // NIK validation + auto-derive DOB & Gender
            $dob = null;
            $gender = null;
            $dobAutoFilled = false;
            $genderAutoFilled = false;

            if ($nikHasSciNotation) {
                $addError('identity_number', 'Format NIK rusak (notasi ilmiah seperti 3.17E+15). Ubah format sel Excel ke Text (@) lalu ketik ulang 16 digit NIK.');
            } elseif ($nik === '') {
                $addError('identity_number', 'NIK wajib diisi (16 digit angka).');
            } elseif (preg_match('/^\d{16}$/', $nik) !== 1) {
                $addError('identity_number', 'NIK harus tepat 16 digit angka.');
            } elseif (isset($existingNiks[$nik])) {
                $addError('identity_number', 'NIK sudah terdaftar di sistem.');
            } elseif (isset($seenNiks[$nik])) {
                $addError('identity_number', 'NIK duplikat di dalam file yang diunggah.');
            } else {
                $parsedNik = $this->parseIndonesianNik($nik);
                if ($explicitDobRaw !== '') {
                    $dob = $this->normalizeDate($explicitDobRaw);
                    if ($dob === null) {
                        $addError('date_of_birth', 'Format Tanggal Lahir tidak valid (gunakan DD/MM/YYYY atau YYYY-MM-DD).');
                    } elseif ($dob > $maxBirthDate) {
                        $addError('date_of_birth', 'Usia karyawan minimal 15 tahun.');
                    }
                } elseif ($parsedNik['valid']) {
                    $dob = $parsedNik['date_of_birth'];
                    $dobAutoFilled = true;
                } else {
                    $addError('identity_number', $parsedNik['error']);
                }

                if ($explicitGenderRaw !== '') {
                    $gender = $genderMap[$explicitGenderRaw] ?? $explicitGenderRaw;
                    if (! in_array($gender, $allowedGenders, true)) {
                        $addError('gender', 'Jenis Kelamin tidak valid. Pilih Laki-laki atau Perempuan.');
                    }
                } elseif ($parsedNik['valid']) {
                    $gender = $parsedNik['gender'];
                    $genderAutoFilled = true;
                } elseif ($explicitDobRaw !== '' && ! $parsedNik['valid']) {
                    $addError('identity_number', $parsedNik['error']);
                }
            }

            // Phone validation
            if ($phoneHasSciNotation) {
                $addError('phone', 'Format No. HP rusak (notasi ilmiah). Ubah format sel Excel ke Text (@) lalu ketik ulang nomor HP.');
            } elseif ($phone === '' || preg_match(PhoneNumberHelper::INDONESIAN_MOBILE_REGEX, $phone) !== 1) {
                $addError('phone', 'No. HP harus berupa nomor seluler Indonesia yang valid (contoh: 081234567890).');
            }

            // Location validation
            /** @var Store|null $store */
            $store = null;
            if ($locationInput !== '') {
                $store = $storesByName[mb_strtolower($locationInput)]
                    ?? $storesByCode[strtoupper($locationInput)]
                    ?? null;
            }
            if (! $store) {
                $addError('location', "Lokasi '{$locationInput}' tidak ditemukan. Pilih lokasi aktif dari daftar, misalnya '{$sampleStoreName}'.");
            }

            // Auto-derive work_location from store type unless explicitly provided in legacy file
            $workLocInput = strtolower(trim((string) ($assoc['work_location'] ?? '')));
            if ($workLocInput !== '') {
                $workLoc = $workLocMap[$workLocInput] ?? $workLocInput;
                if (! in_array($workLoc, $allowedWorkLocs, true)) {
                    $addError('work_location', 'Lokasi Kerja tidak valid. Pilih Kantor, Toko, Remote, atau Hybrid.');
                }
            } else {
                $workLoc = ($store && $store->type === Store::TYPE_HEAD_OFFICE) ? 'office' : 'store';
            }

            if ($jobTitle === '') {
                $addError('job_title', 'Jabatan wajib diisi.');
            }

            if ($startDate === null) {
                $addError('start_date', 'Tanggal Masuk wajib diisi dengan format DD/MM/YYYY (contoh: 15/01/2026).');
            }

            // Validate employment type & status
            $validEmpTypes = array_column(EmploymentType::cases(), 'value');
            if ($empTypeInput === '') {
                $addError('employment_type', 'Jenis Karyawan wajib diisi (pilih Internal atau Vendor).');
            } elseif (! in_array($empType, $validEmpTypes, true)) {
                if ($empTypeInput === 'internal' && $workStatusInput !== '') {
                    $addError('work_status', 'Status Kerja tidak valid. Pilih Full Time, Part Time, Kontrak, atau Magang.');
                } else {
                    $addError('employment_type', 'Jenis Karyawan tidak valid. Pilih Internal atau Vendor.');
                }
            }

            // Conditional Vendor vs Internal rules
            if ($isVendor) {
                if ($vendorName === '') {
                    $addError('vendor_name', 'Nama Vendor wajib diisi untuk karyawan Vendor.');
                }
                if ($salary !== null && $salary < 0) {
                    $addError('monthly_salary', 'Gaji Bulanan harus berupa angka positif.');
                }
            } else {
                if ($salary === null || $salary <= 0) {
                    $addError('monthly_salary', 'Gaji Bulanan wajib diisi (> 0) untuk karyawan Internal.');
                }
            }

            // Bank account validation
            if ($bankName !== '' && $bankName !== BankName::BCA->value) {
                $addError('account_number', 'Hanya rekening bank BCA yang didukung.');
            }

            if ($accountHasSciNotation) {
                $addError('account_number', 'Format No. Rekening BCA rusak (notasi ilmiah). Ubah format sel Excel ke Text (@) lalu ketik ulang 10 digit.');
            } elseif (! $isVendor && $accountNumber === '') {
                $addError('account_number', 'No. Rekening BCA wajib diisi (10 digit angka) untuk karyawan Internal.');
            } elseif ($accountNumber !== '') {
                if (preg_match('/^\d{10}$/', $accountNumber) !== 1) {
                    $addError('account_number', 'No. Rekening BCA harus tepat 10 digit angka.');
                } elseif (isset($existingAccounts[$accountNumber])) {
                    $addError('account_number', 'No. Rekening BCA sudah terdaftar di sistem.');
                } elseif (isset($seenAccounts[$accountNumber])) {
                    $addError('account_number', 'No. Rekening BCA duplikat di dalam file yang diunggah.');
                }
            }

            if ($accountType !== '' && ! in_array($accountType, $allowedAccTypes, true)) {
                $addError('account_type', 'Tipe Rekening tidak valid. Pilih Tabungan atau Giro.');
            }

            if ($skillLevel !== null && ! in_array($skillLevel, $allowedSkillLevels, true)) {
                $addError('skill_level', 'Level Keahlian tidak valid. Pilih Pemula, Menengah, Mahir, atau Ahli.');
            }

            $isValid = empty($reasons);

            $editableRow = [
                'row_number' => $rowNumber,
                'status' => $isValid ? 'valid' : 'error',
                'name' => $name,
                'email' => $email,
                'identity_number' => $nik,
                'phone' => $phone ?: $phoneRaw,
                'location' => $store ? $store->name : $locationInput,
                'job_title' => $jobTitle,
                'start_date' => $startDate ? Carbon::parse($startDate)->format('d/m/Y') : $startDateRaw,
                'employment_type' => $isVendor ? 'Vendor' : ($empTypeInput === '' ? '' : 'Internal'),
                'vendor_name' => $vendorName,
                'monthly_salary' => $salary !== null && $salary >= 0 ? (string) ((int) $salary) : $salaryRaw,
                'account_number' => $accountNumber,
                'place_of_birth' => $pob,
                'address' => $address,
                'city' => $city,
                'postal_code' => $postalCode,
                'work_status' => $isVendor ? '' : $this->friendlyWorkStatus($empType ?: 'full_time'),
                'auto_filled' => [
                    'date_of_birth' => $dob,
                    'gender' => $gender,
                    'gender_label' => $gender === 'female' ? 'Perempuan' : ($gender === 'male' ? 'Laki-laki' : null),
                    'role' => 'Employee',
                    'work_location' => $workLoc === 'office' ? 'Kantor' : 'Toko',
                    'dob_from_nik' => $dobAutoFilled,
                    'gender_from_nik' => $genderAutoFilled,
                ],
                'field_errors' => $fieldErrors,
                'reasons' => $reasons,
                'warnings' => $rowWarnings,
            ];
            $allRows[] = $editableRow;

            if (! $isValid) {
                $errorRows[] = [
                    'row_number' => $rowNumber,
                    'name' => $name,
                    'email' => $email,
                    'identity_number' => $nik,
                    'phone' => $phone ?: $phoneRaw,
                    'location' => $locationInput,
                    'job_title' => $jobTitle,
                    'start_date' => $startDateRaw,
                    'employment_type' => $isVendor ? 'Vendor' : 'Internal',
                    'vendor_name' => $vendorName,
                    'monthly_salary' => $salaryRaw,
                    'account_number' => $accountNumber,
                    'reasons' => $reasons,
                    'field_errors' => $fieldErrors,
                ];
                continue;
            }

            $seenEmails[$email] = true;
            $seenNiks[$nik] = true;
            if ($accountNumber !== '') {
                $seenAccounts[$accountNumber] = true;
            }

            $validRows[] = [
                'row_number' => $rowNumber,
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'identity_number' => $nik,
                'phone' => $phone,
                'date_of_birth' => $dob,
                'gender' => $gender,
                'place_of_birth' => $pob,
                'address' => $address,
                'city' => $city,
                'postal_code' => $postalCode,
                'store_id' => $store->id,
                'store_code' => $store->code,
                'store_name' => $store->name,
                'job_title' => $jobTitle,
                'employment_type' => $empType,
                'work_location' => $workLoc,
                'start_date' => $startDate,
                'monthly_salary' => $isVendor ? 0 : (float) $salary,
                'skill_level' => $skillLevel,
                'bank_name' => $accountNumber !== '' ? BankName::BCA->value : null,
                'account_number' => $accountNumber ?: null,
                'account_holder_name' => $accountHolder !== '' ? $accountHolder : $name,
                'account_type' => $accountType ?: 'savings',
                'team_name' => $teamName ?: null,
                'vendor_name' => $isVendor ? $vendorName : null,
            ];
        }

        $token = ($existingToken && Str::isUuid($existingToken)) ? $existingToken : (string) Str::uuid();
        Cache::put($this->previewCacheKey($actor->id, $token), [
            'valid_rows' => $validRows,
            'error_rows' => $errorRows,
        ], now()->addMinutes(30));

        // Mask sensitive fields for legacy preview_rows response
        $maskedPreview = array_map(fn (array $r) => [
            'row_number' => $r['row_number'],
            'name' => $r['name'],
            'email' => $r['email'],
            'role' => $r['role'],
            'identity_number' => $this->maskValue($r['identity_number']),
            'phone' => $r['phone'],
            'date_of_birth' => $r['date_of_birth'],
            'gender' => $r['gender'],
            'store_code' => $r['store_code'],
            'store_name' => $r['store_name'],
            'job_title' => $r['job_title'],
            'employment_type' => $r['employment_type'],
            'work_location' => $r['work_location'],
            'start_date' => $r['start_date'],
            'account_number' => $r['account_number'] ? $this->maskValue($r['account_number']) : null,
        ], array_slice($validRows, 0, 100));

        return [
            'import_token' => $token,
            'summary' => [
                'total_rows' => count($parsedRows),
                'valid_count' => count($validRows),
                'invalid_count' => count($errorRows),
                'skipped_example_count' => $skippedExampleCount,
                'warnings_count' => count($globalWarnings),
            ],
            'warnings' => $globalWarnings,
            'rows' => $allRows,
            'preview_rows' => $maskedPreview,
            'errors' => $errorRows,
            'reference_options' => [
                'locations' => $activeStores->pluck('name')->values()->all(),
                'vendors' => $this->getExistingVendorNames(),
                'employment_types' => ['Internal', 'Vendor'],
                'work_statuses' => ['Full Time', 'Part Time', 'Kontrak', 'Magang'],
            ],
        ];
    }

    /**
     * Parse 16-digit Indonesian NIK (digits 7-12 = DDMMYY; DD > 40 => female & DD - 40).
     * Chooses century (19YY vs 20YY) so age is between 17 and 70 years.
     *
     * @return array{valid: bool, date_of_birth?: string, gender?: string, error?: string}
     */
    public function parseIndonesianNik(string $nik): array
    {
        if (preg_match('/^\d{16}$/', $nik) !== 1) {
            return ['valid' => false, 'error' => 'NIK harus tepat 16 digit angka.'];
        }

        $dd = (int) substr($nik, 6, 2);
        $mm = (int) substr($nik, 8, 2);
        $yy = (int) substr($nik, 10, 2);

        $gender = 'male';
        $day = $dd;
        if ($dd > 40) {
            $gender = 'female';
            $day = $dd - 40;
        }

        if ($mm < 1 || $mm > 12 || $day < 1 || $day > 31) {
            return [
                'valid' => false,
                'error' => 'NIK tidak valid: tanggal lahir pada digit ke-7 s.d. ke-12 tidak sah.',
            ];
        }

        $today = Carbon::now('Asia/Jakarta')->startOfDay();
        $chosenYear = null;

        foreach ([2000 + $yy, 1900 + $yy] as $candidateYear) {
            if (! checkdate($mm, $day, $candidateYear)) {
                continue;
            }
            $dob = Carbon::createFromDate($candidateYear, $mm, $day, 'Asia/Jakarta')->startOfDay();
            if ($dob->isFuture()) {
                continue;
            }
            $age = $dob->diffInYears($today);
            if ($age >= 17 && $age <= 70) {
                $chosenYear = $candidateYear;
                break;
            }
        }

        if ($chosenYear === null) {
            // Check whether date itself is impossible (e.g. 31 Feb) vs age out of range
            $anyValidCalendar = checkdate($mm, $day, 2000 + $yy) || checkdate($mm, $day, 1900 + $yy);
            if (! $anyValidCalendar) {
                return [
                    'valid' => false,
                    'error' => 'NIK tidak valid: tanggal lahir pada digit ke-7 s.d. ke-12 bukan tanggal kalender yang sah.',
                ];
            }

            return [
                'valid' => false,
                'error' => 'NIK tidak valid: usia hasil baca NIK harus antara 17 sampai 70 tahun.',
            ];
        }

        return [
            'valid' => true,
            'date_of_birth' => sprintf('%04d-%02d-%02d', $chosenYear, $mm, $day),
            'gender' => $gender,
        ];
    }

    /**
     * Persist validated rows in transactional batches with random temporary passwords
     * and must_change_password = true. Credentials can be downloaded ONCE via Cache::pull.
     */
    public function commit(string $token, User $actor, $request = null): array
    {
        $cached = Cache::get($this->previewCacheKey($actor->id, $token));
        if (! is_array($cached)) {
            throw new \InvalidArgumentException('Sesi import telah kedaluwarsa atau tidak ditemukan. Silakan unggah ulang file.');
        }

        $validRows = $cached['valid_rows'] ?? [];
        $errorRows = $cached['error_rows'] ?? [];

        if (empty($validRows)) {
            throw new \InvalidArgumentException('Tidak ada baris valid yang dapat diimport.');
        }

        $this->auditLogger->log('employee_import_started', $actor, $request, [
            'actor_id' => $actor->id,
            'valid_rows_count' => count($validRows),
            'invalid_rows_count' => count($errorRows),
        ], 200);

        $importedCount = 0;
        $runtimeErrors = [];
        $credentials = [];

        $teamsByStore = Team::query()->get()->groupBy('store_id');

        foreach (array_chunk($validRows, 50) as $chunk) {
            DB::transaction(function () use ($chunk, &$importedCount, &$runtimeErrors, &$credentials, $teamsByStore): void {
                foreach ($chunk as $row) {
                    if (User::withTrashed()->where('email', $row['email'])->exists()) {
                        $runtimeErrors[] = [
                            'row_number' => $row['row_number'],
                            'name' => $row['name'],
                            'email' => $row['email'],
                            'reasons' => ['Email sudah terdaftar saat proses simpan.'],
                        ];
                        continue;
                    }

                    $tempPassword = $this->generateTempPassword();

                    $user = User::create([
                        'name' => $row['name'],
                        'email' => $row['email'],
                        'password' => Hash::make($tempPassword),
                        'is_active' => true,
                        'must_change_password' => true,
                    ]);
                    $user->syncRoles(['employee']);

                    $code = $this->generateUniqueEmployeeCode();

                    $profile = EmployeeProfile::create([
                        'user_id' => $user->id,
                        'code' => $code,
                        'identity_number' => $row['identity_number'],
                        'phone' => $row['phone'],
                        'date_of_birth' => $row['date_of_birth'],
                        'gender' => $row['gender'],
                        'place_of_birth' => $row['place_of_birth'] ?? '',
                        'address' => $row['address'] ?? '',
                        'city' => $row['city'] ?? '',
                        'postal_code' => $row['postal_code'] ?? '',
                    ]);

                    JobInformation::create([
                        'employee_id' => $profile->id,
                        'store_id' => $row['store_id'],
                        'job_title' => $row['job_title'],
                        'years_experience' => 0,
                        'status' => 'active',
                        'employment_type' => $row['employment_type'],
                        'work_location' => $row['work_location'],
                        'start_date' => $row['start_date'],
                        'monthly_salary' => $row['monthly_salary'],
                        'skill_level' => $row['skill_level'],
                        'vendor_name' => $row['vendor_name'],
                    ]);

                    if (! empty($row['bank_name']) && ! empty($row['account_number'])) {
                        BankInformation::create([
                            'employee_id' => $profile->id,
                            'bank_name' => $row['bank_name'],
                            'account_number' => $row['account_number'],
                            'account_holder_name' => $row['account_holder_name'],
                            'account_type' => $row['account_type'],
                        ]);
                    }

                    if (! empty($row['team_name'])) {
                        $storeTeams = $teamsByStore->get($row['store_id']) ?? collect();
                        $matchedTeam = $storeTeams->first(
                            fn (Team $t) => strtolower(trim($t->name)) === strtolower(trim((string) $row['team_name']))
                        );
                        if ($matchedTeam) {
                            TeamMember::firstOrCreate([
                                'team_id' => $matchedTeam->id,
                                'employee_id' => $profile->id,
                            ], [
                                'joined_at' => now(),
                            ]);
                        }
                    }

                    $credentials[] = [
                        'code' => $code,
                        'name' => $row['name'],
                        'email' => $row['email'],
                        'role' => 'employee',
                        'temporary_password' => $tempPassword,
                    ];

                    $importedCount++;
                }
            });
        }

        // Remove preview cache so it cannot be re-committed
        Cache::forget($this->previewCacheKey($actor->id, $token));

        $credentialsToken = null;
        if (! empty($credentials)) {
            $credentialsToken = (string) Str::uuid();
            Cache::put(
                $this->credentialsCacheKey($actor->id, $credentialsToken),
                Crypt::encryptString(json_encode($credentials)),
                now()->addMinutes(15)
            );
        }

        $allErrors = array_merge($errorRows, $runtimeErrors);
        $errorToken = null;
        if (! empty($allErrors)) {
            $errorToken = (string) Str::uuid();
            Cache::put($this->errorsCacheKey($actor->id, $errorToken), $allErrors, now()->addMinutes(30));
        }

        $this->auditLogger->log('employee_import_completed', $actor, $request, [
            'actor_id' => $actor->id,
            'imported_count' => $importedCount,
            'failed_count' => count($allErrors),
        ], 200);

        return [
            'imported_count' => $importedCount,
            'failed_count' => count($allErrors),
            'credentials_token' => $credentialsToken,
            'error_token' => $errorToken,
            'errors' => $allErrors,
        ];
    }

    /**
     * One-time download of generated temporary passwords (CSV).
     * Immediately deletes the encrypted cache entry via Cache::pull.
     */
    public function pullCredentialsCsv(string $token, User $actor): ?string
    {
        $encrypted = Cache::pull($this->credentialsCacheKey($actor->id, $token));
        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }

        $rows = json_decode(Crypt::decryptString($encrypted), true);
        if (! is_array($rows)) {
            return null;
        }

        return $this->buildSafeCsv(
            ['employee_code', 'name', 'email', 'role', 'temporary_password'],
            array_map(fn (array $r) => [
                $r['code'] ?? '',
                $r['name'] ?? '',
                $r['email'] ?? '',
                $r['role'] ?? '',
                $r['temporary_password'] ?? '',
            ], $rows)
        );
    }

    /**
     * Download error report as Excel (.xlsx) from either a preview token or a post-commit error token.
     */
    public function getErrorsXlsx(string $token, User $actor): ?string
    {
        $errors = $this->resolveErrorsFromCache($token, $actor);
        if ($errors === null) {
            return null;
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Laporan Error Import');

        $headers = [
            'Baris',
            'Nama Lengkap',
            'Email',
            'NIK',
            'No. HP',
            'Lokasi',
            'Jabatan',
            'Pesan Error',
        ];
        foreach ($headers as $idx => $label) {
            $col = Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValue("{$col}1", $label);
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $sheet->getStyle('A1:H1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'B91C1C'],
            ],
        ]);
        $sheet->freezePane('A2');

        foreach ($errors as $i => $err) {
            $r = $i + 2;
            $vals = [
                (string) ($err['row_number'] ?? ''),
                (string) ($err['name'] ?? ''),
                (string) ($err['email'] ?? ''),
                (string) ($err['identity_number'] ?? ''),
                (string) ($err['phone'] ?? ''),
                (string) ($err['location'] ?? ''),
                (string) ($err['job_title'] ?? ''),
                implode('; ', $err['reasons'] ?? []),
            ];
            foreach ($vals as $cIdx => $v) {
                $col = Coordinate::stringFromColumnIndex($cIdx + 1);
                $safe = ($v !== '' && preg_match('/^[\t\r=+\-@]/', $v) === 1) ? "'".$v : $v;
                $sheet->setCellValueExplicit("{$col}{$r}", $safe, DataType::TYPE_STRING);
            }
        }

        $writer = new Xlsx($spreadsheet);
        ob_start();
        $writer->save('php://output');

        return (string) ob_get_clean();
    }

    /**
     * Download error report CSV (legacy fallback).
     */
    public function getErrorsCsv(string $token, User $actor): ?string
    {
        $errors = $this->resolveErrorsFromCache($token, $actor);
        if ($errors === null) {
            return null;
        }

        return $this->buildSafeCsv(
            ['row_number', 'name', 'email', 'errors'],
            array_map(fn (array $e) => [
                $e['row_number'] ?? '',
                $e['name'] ?? '',
                $e['email'] ?? '',
                implode('; ', $e['reasons'] ?? []),
            ], $errors)
        );
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function resolveErrorsFromCache(string $token, User $actor): ?array
    {
        $errors = Cache::get($this->errorsCacheKey($actor->id, $token));
        if (! is_array($errors)) {
            $preview = Cache::get($this->previewCacheKey($actor->id, $token));
            $errors = is_array($preview) ? ($preview['error_rows'] ?? null) : null;
        }

        if (! is_array($errors) || empty($errors)) {
            return null;
        }

        return $errors;
    }

    /**
     * @return array<int, string>
     */
    private function getExistingVendorNames(): array
    {
        return JobInformation::query()
            ->whereRaw("LOWER(employment_type) = 'vendor'")
            ->whereNotNull('vendor_name')
            ->where('vendor_name', '!=', '')
            ->distinct()
            ->orderBy('vendor_name')
            ->pluck('vendor_name')
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function friendlyWorkStatus(string $empType): string
    {
        return match ($empType) {
            'part_time' => 'Part Time',
            'contract' => 'Kontrak',
            'intern' => 'Magang',
            default => 'Full Time',
        };
    }

    private function looksLikeScientificNotation(string $val): bool
    {
        return $val !== '' && preg_match('/^\d+(\.\d+)?e[+-]?\d+$/i', str_replace(',', '.', $val)) === 1;
    }

    /**
     * Sanitize cell string and strip leading CSV/Excel formula triggers (=, +, -, @, tab, CR)
     * while preserving +62 phone numbers and scientific notation strings for clear error detection.
     */
    private function sanitizeCellValue(string $column, mixed $raw): string
    {
        if ($raw === null) {
            return '';
        }

        if (is_numeric($raw) && in_array($column, ['date_of_birth', 'start_date'], true)) {
            try {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $raw))->toDateString();
            } catch (\Throwable) {
                // fall through
            }
        }

        $val = trim((string) $raw);
        if ($val === '') {
            return '';
        }

        if ($column === 'phone') {
            if (str_starts_with($val, '+62')) {
                return $val;
            }
            if (preg_match('/^8\d{8,12}$/', $val) === 1) {
                return '0'.$val;
            }
        }

        // Neutralize formula injection prefixes on import
        while ($val !== '' && preg_match('/^[\t\r=+\-@]/', $val) === 1) {
            $val = ltrim(substr($val, 1));
        }

        return $val;
    }

    private function normalizeDate(string $val): ?string
    {
        $trimmed = trim($val);
        if ($trimmed === '') {
            return null;
        }

        // Support DD/MM/YYYY or DD-MM-YYYY first (Indonesian template format)
        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $trimmed, $m) === 1) {
            $d = (int) $m[1];
            $mo = (int) $m[2];
            $y = (int) $m[3];
            if (checkdate($mo, $d, $y)) {
                return sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }

            return null;
        }

        // Support YYYY-MM-DD
        if (preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})$/', $trimmed, $m) === 1) {
            $y = (int) $m[1];
            $mo = (int) $m[2];
            $d = (int) $m[3];
            if (checkdate($mo, $d, $y)) {
                return sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }

            return null;
        }

        try {
            return Carbon::parse($trimmed)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function maskValue(string $val): string
    {
        if (strlen($val) <= 4) {
            return str_repeat('*', strlen($val));
        }

        return str_repeat('*', strlen($val) - 4).substr($val, -4);
    }

    private function generateTempPassword(): string
    {
        return 'Tc'.Str::upper(Str::random(3)).Str::lower(Str::random(3)).random_int(1000, 9999);
    }

    private function generateUniqueEmployeeCode(): string
    {
        $prefix = 'EMP'.now()->format('Ym');
        do {
            $candidate = $prefix.str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT);
        } while (EmployeeProfile::withTrashed()->where('code', $candidate)->exists());

        return $candidate;
    }

    private function buildSafeCsv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            $safeRow = array_map(static function ($val) {
                $str = (string) $val;
                if ($str !== '' && preg_match('/^[\t\r=+\-@]/', $str) === 1) {
                    return "'".$str;
                }

                return $str;
            }, $row);
            fputcsv($handle, $safeRow);
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    private function previewCacheKey(int $userId, string $token): string
    {
        return "employee_import:preview:{$userId}:{$token}";
    }

    private function credentialsCacheKey(int $userId, string $token): string
    {
        return "employee_import:credentials:{$userId}:{$token}";
    }

    private function errorsCacheKey(int $userId, string $token): string
    {
        return "employee_import:errors:{$userId}:{$token}";
    }
}
