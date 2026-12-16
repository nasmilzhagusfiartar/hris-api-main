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
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class EmployeeImportService
{
    public const MAX_ROWS = 1000;

    /**
     * Ordered friendly Indonesian template headers (deliberately NO password column).
     *
     * @var array<int, string>
     */
    public const TEMPLATE_HEADERS = [
        'Nama Lengkap',
        'Email',
        'Peran',
        'NIK',
        'No. HP',
        'Tanggal Lahir',
        'Jenis Kelamin',
        'Tempat Lahir',
        'Alamat',
        'Kota',
        'Kode Pos',
        'Lokasi',
        'Jabatan',
        'Jenis Karyawan',
        'Lokasi Kerja',
        'Tanggal Masuk',
        'Gaji Bulanan',
        'Level Keahlian',
        'No. Rekening BCA',
        'Nama Pemilik Rekening',
        'Tipe Rekening',
        'Nama Vendor',
    ];

    /**
     * Map both friendly Indonesian headers and legacy technical headers to canonical keys.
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

    public const COLUMNS = [
        'name',
        'email',
        'role',
        'identity_number',
        'phone',
        'date_of_birth',
        'gender',
        'place_of_birth',
        'address',
        'city',
        'postal_code',
        'store_code',
        'job_title',
        'employment_type',
        'work_location',
        'start_date',
        'monthly_salary',
        'skill_level',
        'account_number',
        'account_holder_name',
        'account_type',
        'vendor_name',
    ];

    public function __construct(
        private MfaAuditLogger $auditLogger
    ) {}

    /**
     * Build the .xlsx import template binary with Data Karyawan + Referensi + Petunjuk sheets and dropdown validations.
     */
    public function generateTemplateBinary(): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Data Karyawan');

        // Header row (NO password column) styled with Toys City red header + freeze pane
        foreach (self::TEMPLATE_HEADERS as $idx => $colLabel) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValue("{$colLetter}1", $colLabel);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }
        $lastColLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count(self::TEMPLATE_HEADERS));
        $sheet->getStyle("A1:{$lastColLetter}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'B91C1C'],
            ],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->freezePane('A2');

        // Referensi Sheet (friendly labels for dropdowns)
        $refSheet = $spreadsheet->createSheet();
        $refSheet->setTitle('Referensi');

        $stores = Store::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'type']);
        $vendors = JobInformation::query()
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

        $refSheet->setCellValue('A1', 'Lokasi Aktif');
        $refSheet->setCellValue('B1', 'Tipe Lokasi');
        $refSheet->setCellValue('D1', 'Peran');
        $refSheet->setCellValue('E1', 'Jenis Kelamin');
        $refSheet->setCellValue('F1', 'Jenis Karyawan');
        $refSheet->setCellValue('G1', 'Lokasi Kerja');
        $refSheet->setCellValue('H1', 'Level Keahlian');
        $refSheet->setCellValue('I1', 'Tipe Rekening');
        $refSheet->setCellValue('J1', 'Nama Vendor');

        foreach ($stores as $i => $s) {
            $r = $i + 2;
            $refSheet->setCellValue("A{$r}", $s->name);
            $refSheet->setCellValue("B{$r}", $s->type === Store::TYPE_HEAD_OFFICE ? 'Head Office' : 'Toko');
        }

        $friendlyLists = [
            'D' => ['Employee', 'Manager', 'HR', 'Finance'],
            'E' => ['Laki-laki', 'Perempuan'],
            'F' => ['Full Time', 'Part Time', 'Kontrak', 'Magang', 'Vendor'],
            'G' => ['Kantor', 'Toko', 'Remote', 'Hybrid'],
            'H' => ['Pemula', 'Menengah', 'Mahir', 'Ahli'],
            'I' => ['Tabungan', 'Giro'],
        ];

        foreach ($friendlyLists as $col => $values) {
            foreach ($values as $i => $val) {
                $refSheet->setCellValue($col.($i + 2), $val);
            }
        }

        foreach ($vendors as $i => $vendorName) {
            $refSheet->setCellValue('J'.($i + 2), $vendorName);
        }

        foreach (['A', 'B', 'D', 'E', 'F', 'G', 'H', 'I', 'J'] as $col) {
            $refSheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Apply Excel list validations on rows 2..200 of Data Karyawan sheet
        $validations = [
            'C' => 'Referensi!$D$2:$D$'.(count($friendlyLists['D']) + 1), // Peran
            'G' => 'Referensi!$E$2:$E$'.(count($friendlyLists['E']) + 1), // Jenis Kelamin
            'N' => 'Referensi!$F$2:$F$'.(count($friendlyLists['F']) + 1), // Jenis Karyawan
            'O' => 'Referensi!$G$2:$G$'.(count($friendlyLists['G']) + 1), // Lokasi Kerja
            'R' => 'Referensi!$H$2:$H$'.(count($friendlyLists['H']) + 1), // Level Keahlian
            'U' => 'Referensi!$I$2:$I$'.(count($friendlyLists['I']) + 1), // Tipe Rekening
        ];

        if ($stores->count() > 0) {
            $validations['L'] = 'Referensi!$A$2:$A$'.($stores->count() + 1); // Lokasi (Nama Lokasi)
        }
        if (count($vendors) > 0) {
            $validations['V'] = 'Referensi!$J$2:$J$'.(count($vendors) + 1); // Nama Vendor
        }

        foreach ($validations as $col => $formula) {
            for ($row = 2; $row <= 200; $row++) {
                $dv = $sheet->getCell("{$col}{$row}")->getDataValidation();
                $dv->setType(DataValidation::TYPE_LIST);
                $dv->setErrorStyle(DataValidation::STYLE_INFORMATION);
                $dv->setAllowBlank(true);
                $dv->setShowDropDown(true);
                $dv->setFormula1("={$formula}");
            }
        }

        // Example row on row 2 (using readable store name & Indonesian labels)
        $exampleStoreName = $stores->first()?->name ?? 'Head Office';
        $exampleRow = [
            'Contoh Karyawan',
            'contoh.karyawan@hip.co.id',
            'Employee',
            '9901010101900099',
            '081200009999',
            '1995-08-17',
            'Laki-laki',
            'Bekasi',
            'Jl. Contoh No. 1, Bekasi',
            'Bekasi',
            '17411',
            $exampleStoreName,
            'Kasir',
            'Full Time',
            'Toko',
            '2026-01-15',
            5500000,
            'Menengah',
            '0001234567',
            'Contoh Karyawan',
            'Tabungan',
            '',
        ];
        foreach ($exampleRow as $idx => $val) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValueExplicit(
                "{$colLetter}2",
                (string) $val,
                is_int($val) ? \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC : \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
            );
        }

        // Petunjuk (Indonesian instructions sheet)
        $guideSheet = $spreadsheet->createSheet();
        $guideSheet->setTitle('Petunjuk');
        $guideRows = [
            [config('company.name', 'PT Toys City').' — PANDUAN IMPORT DATA KARYAWAN'],
            ['1. Isi data karyawan mulai baris ke-2 pada sheet "Data Karyawan" (hapus atau timpa baris contoh terlebih dahulu). Jangan mengubah judul kolom di baris 1.'],
            ['2. Template ini tidak menyertakan kolom password. Sistem akan membuat password sementara otomatis setelah import berhasil.'],
            ['3. Pilih nilai dari dropdown yang tersedia pada kolom Peran, Jenis Kelamin, Lokasi, Jenis Karyawan, Lokasi Kerja, Level Keahlian, Tipe Rekening, dan Nama Vendor.'],
            ['4. Kolom Lokasi diisi NAMA lokasi aktif sesuai daftar di sheet "Referensi" (contoh: "Toys City Pondok Indah Mall" atau "Head Office").'],
            ['5. Format Tanggal Lahir dan Tanggal Masuk wajib YYYY-MM-DD (contoh: 1995-08-17 atau 2026-01-15).'],
            ['6. Kolom Gaji Bulanan diisi angka saja tanpa titik, koma, atau simbol "Rp" (contoh: 5500000). Untuk karyawan Vendor boleh dikosongkan.'],
            ['7. Bank karyawan otomatis menggunakan BCA. No. Rekening BCA wajib tepat 10 digit angka (contoh: 0001234567).'],
            ['8. Untuk karyawan Vendor, pilih Jenis Karyawan = "Vendor" dan isi kolom Nama Vendor (contoh: MAP, Emway).'],
        ];
        foreach ($guideRows as $i => $row) {
            $r = $i + 1;
            $guideSheet->setCellValue("A{$r}", $row[0]);
        }
        $guideSheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $guideSheet->getColumnDimension('A')->setWidth(115);

        $spreadsheet->setActiveSheetIndex(0);

        $writer = new Xlsx($spreadsheet);
        ob_start();
        $writer->save('php://output');

        return (string) ob_get_clean();
    }

    /**
     * Validate an uploaded .xlsx or .csv file, cache valid & invalid rows under a token,
     * and return masked preview + error details.
     */
    public function preview(UploadedFile $file, User $actor): array
    {
        $realPath = $file->getRealPath();
        if (! $realPath || ! is_readable($realPath)) {
            throw new \InvalidArgumentException('Uploaded file cannot be read.');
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
            throw new \InvalidArgumentException('Unsupported file content. Please upload a valid .xlsx or .csv file.');
        }

        $spreadsheet = IOFactory::load($realPath);
        $sheet = $spreadsheet->getActiveSheet();
        $rawRows = $sheet->toArray(null, false, false, false);

        if (count($rawRows) < 2) {
            throw new \InvalidArgumentException('File must contain a header row and at least one employee row.');
        }

        $headers = array_map(
            static fn ($h) => strtolower(trim((string) $h)),
            $rawRows[0]
        );

        $dataRows = array_slice($rawRows, 1);
        // Filter completely empty rows
        $nonEmptyRows = [];
        foreach ($dataRows as $idx => $row) {
            $hasAny = false;
            foreach ($row as $cell) {
                if (trim((string) $cell) !== '') {
                    $hasAny = true;
                    break;
                }
            }
            if ($hasAny) {
                $nonEmptyRows[] = ['row_number' => $idx + 2, 'values' => $row];
            }
        }

        if (count($nonEmptyRows) === 0) {
            throw new \InvalidArgumentException('No employee rows found in the uploaded file.');
        }

        if (count($nonEmptyRows) > self::MAX_ROWS) {
            throw new \InvalidArgumentException('Maximum '.self::MAX_ROWS.' rows per import exceeded.');
        }

        // Lookup maps for validation (match active stores by name case-insensitively, plus legacy code fallback)
        $activeStores = Store::query()->where('is_active', true)->orderBy('name')->get();
        $storesByName = $activeStores->keyBy(fn (Store $s) => mb_strtolower(trim($s->name)));
        $storesByCode = $activeStores->keyBy(fn (Store $s) => strtoupper(trim($s->code)));
        $sampleStoreName = $activeStores->first()?->name ?? 'Toys City Pondok Indah Mall';

        $existingEmails = User::withTrashed()->pluck('email')->map(fn ($e) => strtolower(trim((string) $e)))->flip()->all();
        $existingNiks = EmployeeProfile::withTrashed()->pluck('identity_number')->map(fn ($v) => trim((string) $v))->flip()->all();
        $existingAccounts = BankInformation::pluck('account_number')->map(fn ($v) => trim((string) $v))->filter()->flip()->all();

        $allowedRoles = ['employee', 'manager', 'hr', 'finance'];
        $allowedGenders = array_column(Gender::cases(), 'value');
        $allowedEmpTypes = array_column(EmploymentType::cases(), 'value');
        $allowedWorkLocs = array_column(WorkLocation::cases(), 'value');
        $allowedSkillLevels = array_column(SkillLevel::cases(), 'value');
        $allowedAccTypes = array_column(AccountType::cases(), 'value');

        $genderMap = [
            'laki-laki' => 'male', 'laki laki' => 'male', 'pria' => 'male', 'male' => 'male', 'l' => 'male',
            'perempuan' => 'female', 'wanita' => 'female', 'female' => 'female', 'p' => 'female',
        ];
        $empTypeMap = [
            'full time' => 'full_time', 'full-time' => 'full_time', 'full_time' => 'full_time', 'tetap' => 'full_time',
            'part time' => 'part_time', 'part-time' => 'part_time', 'part_time' => 'part_time', 'paruh waktu' => 'part_time',
            'kontrak' => 'contract', 'contract' => 'contract',
            'magang' => 'intern', 'intern' => 'intern',
            'vendor' => 'vendor',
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

        foreach ($nonEmptyRows as $entry) {
            $rowNumber = $entry['row_number'];
            $assoc = [];
            foreach ($headers as $colIdx => $rawColName) {
                $normalizedHeader = preg_replace('/\s+/', ' ', strtolower(trim((string) $rawColName)));
                if ($normalizedHeader === '' || $normalizedHeader === 'password') {
                    continue;
                }
                $canonicalKey = self::HEADER_MAP[$normalizedHeader] ?? $normalizedHeader;
                $rawVal = $entry['values'][$colIdx] ?? null;
                $assoc[$canonicalKey] = $this->sanitizeCellValue($canonicalKey, $rawVal);
            }

            $reasons = [];

            $name = $assoc['name'] ?? '';
            $email = strtolower($assoc['email'] ?? '');
            $rowLabel = $email !== '' ? "Baris {$rowNumber} ({$email})" : "Baris {$rowNumber}";

            $roleRaw = strtolower(trim($assoc['role'] ?? 'employee'));
            $role = $roleRaw === '' ? 'employee' : $roleRaw;
            $nik = $assoc['identity_number'] ?? '';
            $phone = PhoneNumberHelper::normalize($assoc['phone'] ?? '');
            $dob = $this->normalizeDate($assoc['date_of_birth'] ?? '');
            $genderRaw = strtolower(trim($assoc['gender'] ?? ''));
            $gender = $genderMap[$genderRaw] ?? $genderRaw;
            $pob = $assoc['place_of_birth'] ?? '';
            $address = $assoc['address'] ?? '';
            $city = $assoc['city'] ?? '';
            $postalCode = $assoc['postal_code'] ?? '';
            $locationInput = trim((string) ($assoc['location'] ?? ($assoc['store_code'] ?? '')));
            $jobTitle = $assoc['job_title'] ?? '';
            $empTypeRaw = strtolower(trim($assoc['employment_type'] ?? 'full_time'));
            $empType = $empTypeMap[$empTypeRaw] ?? $empTypeRaw;
            $workLocRaw = strtolower(trim($assoc['work_location'] ?? 'office'));
            $workLoc = $workLocMap[$workLocRaw] ?? $workLocRaw;
            $startDate = $this->normalizeDate($assoc['start_date'] ?? '');
            $salaryRaw = $assoc['monthly_salary'] ?? '';
            $salary = $salaryRaw === '' ? 0 : (is_numeric($salaryRaw) ? (float) $salaryRaw : -1);
            $skillRaw = strtolower(trim($assoc['skill_level'] ?? 'intermediate'));
            $skillLevel = $skillMap[$skillRaw] ?? $skillRaw;
            $bankName = strtolower(trim($assoc['bank_name'] ?? ''));
            $accountNumber = $assoc['account_number'] ?? '';
            $accountHolder = $assoc['account_holder_name'] ?? $name;
            $accTypeRaw = strtolower(trim($assoc['account_type'] ?? 'savings'));
            $accountType = $accTypeMap[$accTypeRaw] ?? $accTypeRaw;
            $teamName = $assoc['team_name'] ?? '';
            $vendorName = $assoc['vendor_name'] ?? '';

            if ($name === '') {
                $reasons[] = "{$rowLabel}: Nama Lengkap wajib diisi.";
            }
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $reasons[] = "{$rowLabel}: Alamat Email tidak valid.";
            } elseif (isset($existingEmails[$email])) {
                $reasons[] = "{$rowLabel}: Email sudah terdaftar di sistem.";
            } elseif (isset($seenEmails[$email])) {
                $reasons[] = "{$rowLabel}: Email duplikat di dalam file yang diunggah.";
            }

            if ($role === 'admin' || $role === 'super-admin' || ! in_array($role, $allowedRoles, true)) {
                $reasons[] = "{$rowLabel}: Peran '{$role}' tidak diizinkan untuk import. Pilih Employee, Manager, HR, atau Finance.";
            }

            if ($nik === '' || strlen($nik) > 20) {
                $reasons[] = "{$rowLabel}: NIK wajib diisi (maksimal 20 karakter).";
            } elseif (isset($existingNiks[$nik])) {
                $reasons[] = "{$rowLabel}: NIK sudah terdaftar di sistem.";
            } elseif (isset($seenNiks[$nik])) {
                $reasons[] = "{$rowLabel}: NIK duplikat di dalam file yang diunggah.";
            }

            if ($phone === '' || preg_match(PhoneNumberHelper::INDONESIAN_MOBILE_REGEX, $phone) !== 1) {
                $reasons[] = "{$rowLabel}: No. HP harus berupa nomor seluler Indonesia yang valid (contoh: 081234567890).";
            }

            if ($dob === null) {
                $reasons[] = "{$rowLabel}: Tanggal Lahir wajib diisi dengan format YYYY-MM-DD (contoh: 1995-08-17).";
            } elseif ($dob > $maxBirthDate) {
                $reasons[] = "{$rowLabel}: Usia karyawan minimal 15 tahun.";
            }

            if (! in_array($gender, $allowedGenders, true)) {
                $reasons[] = "{$rowLabel}: Jenis Kelamin tidak valid. Pilih Laki-laki atau Perempuan.";
            }

            if ($pob === '') {
                $reasons[] = "{$rowLabel}: Tempat Lahir wajib diisi.";
            }
            if ($address === '') {
                $reasons[] = "{$rowLabel}: Alamat wajib diisi.";
            }
            if ($city === '') {
                $reasons[] = "{$rowLabel}: Kota wajib diisi.";
            }
            if ($postalCode === '') {
                $reasons[] = "{$rowLabel}: Kode Pos wajib diisi.";
            }

            /** @var Store|null $store */
            $store = null;
            if ($locationInput !== '') {
                $store = $storesByName[mb_strtolower($locationInput)]
                    ?? $storesByCode[strtoupper($locationInput)]
                    ?? null;
            }
            if (! $store) {
                $reasons[] = "{$rowLabel}: Lokasi '{$locationInput}' tidak ditemukan. Pilih lokasi dari daftar, misalnya '{$sampleStoreName}'.";
            } elseif (in_array($role, ['hr', 'finance'], true) && $store->type !== Store::TYPE_HEAD_OFFICE) {
                $reasons[] = "{$rowLabel}: Peran HR dan Finance hanya dapat ditempatkan di lokasi Head Office.";
            }

            if ($jobTitle === '') {
                $reasons[] = "{$rowLabel}: Jabatan wajib diisi.";
            }
            if (! in_array($empType, $allowedEmpTypes, true)) {
                $reasons[] = "{$rowLabel}: Jenis Karyawan tidak valid. Pilih Full Time, Part Time, Kontrak, Magang, atau Vendor.";
            }
            if (! in_array($workLoc, $allowedWorkLocs, true)) {
                $reasons[] = "{$rowLabel}: Lokasi Kerja tidak valid. Pilih Kantor, Toko, Remote, atau Hybrid.";
            }
            if ($startDate === null) {
                $reasons[] = "{$rowLabel}: Tanggal Masuk wajib diisi dengan format YYYY-MM-DD (contoh: 2026-01-15).";
            }
            if ($salary < 0) {
                $reasons[] = "{$rowLabel}: Gaji Bulanan harus berupa angka positif tanpa simbol mata uang.";
            }
            if ($skillLevel !== '' && ! in_array($skillLevel, $allowedSkillLevels, true)) {
                $reasons[] = "{$rowLabel}: Level Keahlian tidak valid. Pilih Pemula, Menengah, Mahir, atau Ahli.";
            }
            if ($bankName !== '' && $bankName !== BankName::BCA->value) {
                $reasons[] = "{$rowLabel}: Hanya rekening bank BCA yang didukung.";
            }
            if ($accountNumber !== '') {
                if (! preg_match('/^\d{10}$/', $accountNumber)) {
                    $reasons[] = "{$rowLabel}: No. Rekening BCA harus tepat 10 digit angka.";
                } elseif (isset($existingAccounts[$accountNumber])) {
                    $reasons[] = "{$rowLabel}: No. Rekening BCA sudah terdaftar di sistem.";
                } elseif (isset($seenAccounts[$accountNumber])) {
                    $reasons[] = "{$rowLabel}: No. Rekening BCA duplikat di dalam file yang diunggah.";
                }
            }
            if ($accountType !== '' && ! in_array($accountType, $allowedAccTypes, true)) {
                $reasons[] = "{$rowLabel}: Tipe Rekening tidak valid. Pilih Tabungan atau Giro.";
            }

            if (! empty($reasons)) {
                $errorRows[] = [
                    'row_number' => $rowNumber,
                    'name' => $name,
                    'email' => $email,
                    'reasons' => $reasons,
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
                'monthly_salary' => $empType === 'vendor' ? 0 : $salary,
                'skill_level' => $skillLevel ?: 'intermediate',
                'bank_name' => $accountNumber !== '' ? BankName::BCA->value : null,
                'account_number' => $accountNumber ?: null,
                'account_holder_name' => $accountHolder ?: $name,
                'account_type' => $accountType ?: 'savings',
                'team_name' => $teamName ?: null,
                'vendor_name' => $empType === 'vendor' ? ($vendorName ?: null) : null,
            ];
        }

        $token = (string) Str::uuid();
        Cache::put($this->previewCacheKey($actor->id, $token), [
            'valid_rows' => $validRows,
            'error_rows' => $errorRows,
        ], now()->addMinutes(30));

        // Mask sensitive fields for preview response
        $maskedPreview = array_map(fn (array $r) => [
            'row_number' => $r['row_number'],
            'name' => $r['name'],
            'email' => $r['email'],
            'role' => $r['role'],
            'identity_number' => $this->maskValue($r['identity_number']),
            'phone' => $r['phone'],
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
                'total_rows' => count($nonEmptyRows),
                'valid_count' => count($validRows),
                'invalid_count' => count($errorRows),
            ],
            'preview_rows' => $maskedPreview,
            'errors' => $errorRows,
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
            throw new \InvalidArgumentException('Import session expired or not found. Please upload the file again.');
        }

        $validRows = $cached['valid_rows'] ?? [];
        $errorRows = $cached['error_rows'] ?? [];

        if (empty($validRows)) {
            throw new \InvalidArgumentException('No valid rows available to import.');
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
                            'reasons' => ['Email already exists at commit time.'],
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
                    $user->syncRoles([$row['role']]);

                    $code = $this->generateUniqueEmployeeCode();

                    $profile = EmployeeProfile::create([
                        'user_id' => $user->id,
                        'code' => $code,
                        'identity_number' => $row['identity_number'],
                        'phone' => $row['phone'],
                        'date_of_birth' => $row['date_of_birth'],
                        'gender' => $row['gender'],
                        'place_of_birth' => $row['place_of_birth'],
                        'address' => $row['address'],
                        'city' => $row['city'],
                        'postal_code' => $row['postal_code'],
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
                        'role' => $row['role'],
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
     * Download error report CSV from either a preview token or a post-commit error token.
     */
    public function getErrorsCsv(string $token, User $actor): ?string
    {
        $errors = Cache::get($this->errorsCacheKey($actor->id, $token));
        if (! is_array($errors)) {
            $preview = Cache::get($this->previewCacheKey($actor->id, $token));
            $errors = is_array($preview) ? ($preview['error_rows'] ?? null) : null;
        }

        if (! is_array($errors) || empty($errors)) {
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
     * Sanitize cell string and strip leading CSV/Excel formula triggers (=, +, -, @, tab, CR)
     * while preserving +62 phone numbers so PhoneNumberHelper can normalize them.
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
        if ($val === '') {
            return null;
        }
        try {
            return Carbon::parse($val)->toDateString();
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
