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
     * Ordered template columns (deliberately NO password column).
     *
     * @var array<int, string>
     */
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
     * Build the .xlsx import template binary with Employees + Reference sheets and dropdown validations.
     */
    public function generateTemplateBinary(): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Employees');

        // Header row (NO password column) styled with Toys City red header + freeze pane
        foreach (self::COLUMNS as $idx => $colName) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValue("{$colLetter}1", $colName);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }
        $lastColLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count(self::COLUMNS));
        $sheet->getStyle("A1:{$lastColLetter}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'B91C1C'],
            ],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->freezePane('A2');

        // Reference Sheet
        $refSheet = $spreadsheet->createSheet();
        $refSheet->setTitle('Reference');

        $stores = Store::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'type']);
        $teams = Team::query()->with('store:id,code')->orderBy('name')->get(['id', 'name', 'store_id']);

        $refSheet->setCellValue('A1', 'store_code');
        $refSheet->setCellValue('B1', 'store_name');
        $refSheet->setCellValue('C1', 'store_type');
        $refSheet->setCellValue('E1', 'team_store_code');
        $refSheet->setCellValue('F1', 'team_name');
        $refSheet->setCellValue('H1', 'roles');
        $refSheet->setCellValue('I1', 'gender');
        $refSheet->setCellValue('J1', 'employment_type');
        $refSheet->setCellValue('K1', 'work_location');
        $refSheet->setCellValue('L1', 'skill_level');
        $refSheet->setCellValue('M1', 'account_type');

        foreach ($stores as $i => $s) {
            $r = $i + 2;
            $refSheet->setCellValue("A{$r}", $s->code);
            $refSheet->setCellValue("B{$r}", $s->name);
            $refSheet->setCellValue("C{$r}", $s->type);
        }

        foreach ($teams as $i => $t) {
            $r = $i + 2;
            $refSheet->setCellValue("E{$r}", $t->store?->code ?? '');
            $refSheet->setCellValue("F{$r}", $t->name);
        }

        $enumLists = [
            'H' => ['employee', 'manager', 'hr', 'finance'],
            'I' => array_column(Gender::cases(), 'value'),
            'J' => array_column(EmploymentType::cases(), 'value'),
            'K' => array_column(WorkLocation::cases(), 'value'),
            'L' => array_column(SkillLevel::cases(), 'value'),
            'M' => array_column(AccountType::cases(), 'value'),
        ];

        foreach ($enumLists as $col => $values) {
            foreach ($values as $i => $val) {
                $refSheet->setCellValue($col.($i + 2), $val);
            }
        }

        // Apply Excel list validations on rows 2..200 of Employees sheet
        $validations = [
            'C' => 'Reference!$H$2:$H$5', // role
            'G' => 'Reference!$I$2:$I$'.(count($enumLists['I']) + 1), // gender
            'N' => 'Reference!$J$2:$J$'.(count($enumLists['J']) + 1), // employment_type
            'O' => 'Reference!$K$2:$K$'.(count($enumLists['K']) + 1), // work_location
            'R' => 'Reference!$L$2:$L$'.(count($enumLists['L']) + 1), // skill_level
            'U' => 'Reference!$M$2:$M$'.(count($enumLists['M']) + 1), // account_type
        ];

        if ($stores->count() > 0) {
            $validations['L'] = 'Reference!$A$2:$A$'.($stores->count() + 1); // store_code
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

        // Example row on row 2 (using 10-digit BCA account number)
        $exampleStoreCode = $stores->first()?->code ?? '01';
        $exampleRow = [
            'Contoh Karyawan',
            'contoh.karyawan@hip.co.id',
            'employee',
            '9901010101900099',
            '081200009999',
            '1995-08-17',
            'male',
            'Bekasi',
            'Jl. Contoh No. 1, Bekasi',
            'Bekasi',
            '17411',
            $exampleStoreCode,
            'Kasir',
            'full_time',
            'store',
            '2026-01-15',
            5500000,
            'intermediate',
            '0001234567',
            'Contoh Karyawan',
            'savings',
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
            ['1. Isi data karyawan mulai baris ke-2 pada sheet "Employees" (hapus/ganti baris contoh terlebih dahulu). Jangan mengubah nama kolom di baris 1.'],
            ['2. Template ini SENGAJA tidak menyertakan kolom password. Sistem akan membuat password sementara secara otomatis setelah import berhasil.'],
            ['3. Gunakan nilai referensi yang valid dari sheet "Reference" (role, store_code, gender, employment_type, work_location, skill_level, account_type).'],
            ['4. Format tanggal wajib YYYY-MM-DD (contoh: 1995-08-17 atau 2026-01-15).'],
            ['5. Kolom monthly_salary diisi angka saja tanpa titik/koma atau simbol "Rp" (contoh: 5500000).'],
            ['6. Bank karyawan otomatis menggunakan BCA. Kolom account_number wajib 10 digit angka (contoh: 0001234567).'],
            ['7. Karyawan bertipe "vendor" tetap dapat diimport; vendor dikecualikan dari payroll tetapi tetap memiliki hak cuti yang sama.'],
        ];
        foreach ($guideRows as $i => $row) {
            $r = $i + 1;
            $guideSheet->setCellValue("A{$r}", $row[0]);
        }
        $guideSheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $guideSheet->getColumnDimension('A')->setWidth(110);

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

        // Lookup maps for validation
        $storesByCode = Store::query()
            ->where('is_active', true)
            ->get()
            ->keyBy(fn (Store $s) => strtoupper(trim($s->code)));

        $existingEmails = User::withTrashed()->pluck('email')->map(fn ($e) => strtolower(trim((string) $e)))->flip()->all();
        $existingNiks = EmployeeProfile::withTrashed()->pluck('identity_number')->map(fn ($v) => trim((string) $v))->flip()->all();
        $existingAccounts = BankInformation::pluck('account_number')->map(fn ($v) => trim((string) $v))->filter()->flip()->all();

        $allowedRoles = ['employee', 'manager', 'hr', 'finance'];
        $allowedGenders = array_column(Gender::cases(), 'value');
        $allowedEmpTypes = array_column(EmploymentType::cases(), 'value');
        $allowedWorkLocs = array_column(WorkLocation::cases(), 'value');
        $allowedSkillLevels = array_column(SkillLevel::cases(), 'value');
        $allowedBanks = array_column(BankName::cases(), 'value');
        $allowedAccTypes = array_column(AccountType::cases(), 'value');

        $maxBirthDate = now()->subYears(15)->toDateString();

        $seenEmails = [];
        $seenNiks = [];
        $seenAccounts = [];

        $validRows = [];
        $errorRows = [];

        foreach ($nonEmptyRows as $entry) {
            $rowNumber = $entry['row_number'];
            $assoc = [];
            foreach ($headers as $colIdx => $colName) {
                if ($colName === '' || $colName === 'password') {
                    continue;
                }
                $rawVal = $entry['values'][$colIdx] ?? null;
                $assoc[$colName] = $this->sanitizeCellValue($colName, $rawVal);
            }

            $reasons = [];

            $name = $assoc['name'] ?? '';
            $email = strtolower($assoc['email'] ?? '');
            $role = strtolower($assoc['role'] ?? 'employee');
            $nik = $assoc['identity_number'] ?? '';
            $phone = PhoneNumberHelper::normalize($assoc['phone'] ?? '');
            $dob = $this->normalizeDate($assoc['date_of_birth'] ?? '');
            $gender = strtolower($assoc['gender'] ?? '');
            $pob = $assoc['place_of_birth'] ?? '';
            $address = $assoc['address'] ?? '';
            $city = $assoc['city'] ?? '';
            $postalCode = $assoc['postal_code'] ?? '';
            $storeCode = strtoupper($assoc['store_code'] ?? '');
            $jobTitle = $assoc['job_title'] ?? '';
            $empType = strtolower($assoc['employment_type'] ?? 'full_time');
            $workLoc = strtolower($assoc['work_location'] ?? 'office');
            $startDate = $this->normalizeDate($assoc['start_date'] ?? '');
            $salaryRaw = $assoc['monthly_salary'] ?? '';
            $salary = $salaryRaw === '' ? 0 : (is_numeric($salaryRaw) ? (float) $salaryRaw : -1);
            $skillLevel = strtolower($assoc['skill_level'] ?? 'intermediate');
            $bankName = strtolower($assoc['bank_name'] ?? '');
            $accountNumber = $assoc['account_number'] ?? '';
            $accountHolder = $assoc['account_holder_name'] ?? $name;
            $accountType = strtolower($assoc['account_type'] ?? 'savings');
            $teamName = $assoc['team_name'] ?? '';
            $vendorName = $assoc['vendor_name'] ?? '';

            if ($name === '') {
                $reasons[] = 'Name is required.';
            }
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $reasons[] = 'Valid email is required.';
            } elseif (isset($existingEmails[$email])) {
                $reasons[] = 'Email already exists in system.';
            } elseif (isset($seenEmails[$email])) {
                $reasons[] = 'Duplicate email in uploaded file.';
            }

            if ($role === 'admin' || $role === 'super-admin' || ! in_array($role, $allowedRoles, true)) {
                $reasons[] = "Role '{$role}' is not allowed for import.";
            }

            if ($nik === '' || strlen($nik) > 20) {
                $reasons[] = 'Identity number (NIK) is required (max 20 chars).';
            } elseif (isset($existingNiks[$nik])) {
                $reasons[] = 'Identity number (NIK) already exists in system.';
            } elseif (isset($seenNiks[$nik])) {
                $reasons[] = 'Duplicate identity number (NIK) in uploaded file.';
            }

            if ($phone === '' || preg_match(PhoneNumberHelper::INDONESIAN_MOBILE_REGEX, $phone) !== 1) {
                $reasons[] = 'Phone must be a valid Indonesian mobile number (08xxxxxxxxxx).';
            }

            if ($dob === null) {
                $reasons[] = 'Valid date_of_birth (YYYY-MM-DD) is required.';
            } elseif ($dob > $maxBirthDate) {
                $reasons[] = 'Employee must be at least 15 years old.';
            }

            if (! in_array($gender, $allowedGenders, true)) {
                $reasons[] = 'Gender must be one of: '.implode(', ', $allowedGenders).'.';
            }

            if ($pob === '') {
                $reasons[] = 'place_of_birth is required.';
            }
            if ($address === '') {
                $reasons[] = 'address is required.';
            }
            if ($city === '') {
                $reasons[] = 'city is required.';
            }
            if ($postalCode === '') {
                $reasons[] = 'postal_code is required.';
            }

            /** @var Store|null $store */
            $store = $storeCode !== '' ? ($storesByCode[$storeCode] ?? null) : null;
            if (! $store) {
                $reasons[] = "Active location store_code '{$storeCode}' not found.";
            } elseif (in_array($role, ['hr', 'finance'], true) && $store->type !== Store::TYPE_HEAD_OFFICE) {
                $reasons[] = 'HR and Finance roles can only be assigned to Head Office locations.';
            }

            if ($jobTitle === '') {
                $reasons[] = 'job_title is required.';
            }
            if (! in_array($empType, $allowedEmpTypes, true)) {
                $reasons[] = 'employment_type must be one of: '.implode(', ', $allowedEmpTypes).'.';
            }
            if (! in_array($workLoc, $allowedWorkLocs, true)) {
                $reasons[] = 'work_location must be one of: '.implode(', ', $allowedWorkLocs).'.';
            }
            if ($startDate === null) {
                $reasons[] = 'Valid start_date (YYYY-MM-DD) is required.';
            }
            if ($salary < 0) {
                $reasons[] = 'monthly_salary must be a non-negative number.';
            }
            if ($skillLevel !== '' && ! in_array($skillLevel, $allowedSkillLevels, true)) {
                $reasons[] = 'skill_level must be one of: '.implode(', ', $allowedSkillLevels).'.';
            }
            if ($bankName !== '' && $bankName !== BankName::BCA->value) {
                $reasons[] = 'Only BCA bank accounts are supported.';
            }
            if ($accountNumber !== '') {
                if (! preg_match('/^\d{10}$/', $accountNumber)) {
                    $reasons[] = 'BCA account_number must be exactly 10 numeric digits.';
                } elseif (isset($existingAccounts[$accountNumber])) {
                    $reasons[] = 'Bank account_number already exists in system.';
                } elseif (isset($seenAccounts[$accountNumber])) {
                    $reasons[] = 'Duplicate bank account_number in uploaded file.';
                }
            }
            if ($accountType !== '' && ! in_array($accountType, $allowedAccTypes, true)) {
                $reasons[] = 'account_type must be one of: '.implode(', ', $allowedAccTypes).'.';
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
