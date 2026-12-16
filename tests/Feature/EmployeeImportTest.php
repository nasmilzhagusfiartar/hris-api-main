<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EmployeeImportTest extends TestCase
{
    use RefreshDatabase;

    private Store $hoStore;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->hoStore = Store::create([
            'code' => 'HO-IMP',
            'name' => 'Head Office',
            'brand' => 'TC',
            'city' => 'Jakarta',
            'type' => Store::TYPE_HEAD_OFFICE,
            'is_active' => true,
        ]);
    }

    public function test_template_download_excludes_password_column_and_contains_reference_sheet(): void
    {
        $hr = User::factory()->create(['email' => 'hr-tpl@example.com']);
        $hr->syncRoles(['hr']);

        Sanctum::actingAs($hr);

        $res = $this->get('/api/v1/employees/import/template')->assertOk();

        $tmpPath = tempnam(sys_get_temp_dir(), 'tpl_');
        file_put_contents($tmpPath, $res->getContent());

        try {
            $spreadsheet = IOFactory::load($tmpPath);
            $this->assertNotNull($spreadsheet->getSheetByName('Data Karyawan'));
            $this->assertNotNull($spreadsheet->getSheetByName('Referensi'));
            $this->assertNotNull($spreadsheet->getSheetByName('Petunjuk'));

            $sheet = $spreadsheet->getSheetByName('Data Karyawan');
            $headers = $sheet->toArray()[0];
            $this->assertContains('Nama Lengkap*', $headers);
            $this->assertContains('Email*', $headers);
            $this->assertContains('NIK*', $headers);
            $this->assertContains('Lokasi*', $headers);
            $this->assertNotContains('Peran', $headers);
            $this->assertNotContains('Tanggal Lahir', $headers);
            $this->assertNotContains('Jenis Kelamin', $headers);
            $this->assertNotContains('Lokasi Kerja', $headers);
            $this->assertNotContains('Level Keahlian', $headers);
            $this->assertNotContains('store_code', $headers);
            $this->assertNotContains('password', $headers);

            // Text format '@' applied on NIK (C), No. HP (D), No. Rekening BCA (K), Kode Pos (O)
            foreach (['C2', 'D2', 'K2', 'O2', 'C1001'] as $cellRef) {
                $this->assertSame('@', $sheet->getStyle($cellRef)->getNumberFormat()->getFormatCode());
            }

            // Row 2 is CONTOH example row
            $this->assertStringStartsWith('CONTOH', (string) $sheet->getCell('A2')->getValue());
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_preview_and_commit_valid_invalid_duplicates_formula_escape_and_one_time_passwords(): void
    {
        $hr = User::factory()->create(['email' => 'hr-imp@example.com']);
        $hr->syncRoles(['hr']);

        Sanctum::actingAs($hr);

        $header = implode(',', [
            'name', 'email', 'role', 'identity_number', 'phone', 'date_of_birth', 'gender',
            'place_of_birth', 'address', 'city', 'postal_code', 'store_code', 'job_title',
            'employment_type', 'work_location', 'start_date', 'monthly_salary', 'skill_level',
            'bank_name', 'account_number', 'account_holder_name', 'account_type', 'team_name', 'vendor_name',
        ]);

        // Row 2: Valid employee with formula-injection attempt in name (=Alice) -> stripped to Alice
        $rowValid = '=Alice Import,alice.import@example.com,employee,3171015005950001,081234567801,1995-05-10,female,Jakarta,Jl. Melati 1,Jakarta,10110,HO-IMP,Staff,full_time,office,2025-01-15,6500000,intermediate,bca,9900112233,Alice Import,savings,,';
        // Row 3: Duplicate email inside file -> rejected
        $rowDupEmail = 'Bob Dup,alice.import@example.com,employee,3171011003940002,081234567802,1994-03-10,male,Jakarta,Jl. Melati 2,Jakarta,10110,HO-IMP,Staff,full_time,office,2025-01-15,6500000,intermediate,bca,9900112234,Bob Dup,savings,,';
        // Row 4: Invalid phone & unknown store -> rejected
        $rowInvalid = 'Charlie Bad,charlie.bad@example.com,employee,3171011003940003,12345,1994-03-10,male,Jakarta,Jl. Melati 3,Jakarta,10110,UNKNOWN,Staff,full_time,office,2025-01-15,6500000,intermediate,bca,9900112235,Charlie Bad,savings,,';

        $csvContent = implode("\n", [$header, $rowValid, $rowDupEmail, $rowInvalid]);
        $file = UploadedFile::fake()->createWithContent('employees.csv', $csvContent);

        // Preview
        $previewRes = $this->postJson('/api/v1/employees/import/preview', [
            'file' => $file,
        ])->assertOk()
            ->assertJsonPath('data.summary.total_rows', 3)
            ->assertJsonPath('data.summary.valid_count', 1)
            ->assertJsonPath('data.summary.invalid_count', 2);

        // Formula prefix stripped & NIK masked in preview
        $this->assertSame('Alice Import', $previewRes->json('data.preview_rows.0.name'));
        $this->assertStringStartsWith('****', $previewRes->json('data.preview_rows.0.identity_number'));

        $importToken = $previewRes->json('data.import_token');

        // Error XLSX downloadable with friendly Indonesian messages (no technical column names)
        $errorXlsx = $this->get("/api/v1/employees/import/{$importToken}/errors")
            ->assertOk();
        $errTmp = tempnam(sys_get_temp_dir(), 'err_');
        file_put_contents($errTmp, $errorXlsx->getContent());
        try {
            $errSheet = IOFactory::load($errTmp)->getActiveSheet();
            $errText = json_encode($errSheet->toArray());
            $this->assertStringContainsString('Email duplikat di dalam file', (string) $errText);
            $this->assertStringContainsString("Lokasi 'UNKNOWN' tidak ditemukan", (string) $errText);
            $this->assertStringNotContainsString('store_code', (string) $errText);
        } finally {
            @unlink($errTmp);
        }

        // Commit valid rows
        $commitRes = $this->postJson('/api/v1/employees/import/commit', [
            'import_token' => $importToken,
        ])->assertOk()
            ->assertJsonPath('data.imported_count', 1)
            ->assertJsonPath('data.failed_count', 2);

        // Valid employee saved with must_change_password = true, invalid rows NOT saved
        $alice = User::where('email', 'alice.import@example.com')->first();
        $this->assertNotNull($alice);
        $this->assertSame('Alice Import', $alice->name);
        $this->assertTrue((bool) $alice->must_change_password);
        $this->assertNull(User::where('email', 'charlie.bad@example.com')->first());

        // Audit logs recorded
        $this->assertTrue(DB::table('audit_logs')->where('event', 'employee_import_started')->exists());
        $this->assertTrue(DB::table('audit_logs')->where('event', 'employee_import_completed')->exists());

        // One-time temporary password download works ONCE, second attempt returns 404
        $credToken = $commitRes->json('data.credentials_token');
        $this->assertNotEmpty($credToken);

        $this->get("/api/v1/employees/import/{$credToken}/credentials")
            ->assertOk()
            ->assertSee('alice.import@example.com');

        $this->get("/api/v1/employees/import/{$credToken}/credentials")
            ->assertStatus(404);
    }

    public function test_preview_accepts_friendly_indonesian_headers_location_name_and_readable_labels(): void
    {
        $hr = User::factory()->create(['email' => 'hr-id@example.com']);
        $hr->syncRoles(['hr']);
        Sanctum::actingAs($hr);

        $header = implode(',', [
            'Nama Lengkap', 'Email', 'Peran', 'NIK', 'No. HP', 'Tanggal Lahir', 'Jenis Kelamin',
            'Tempat Lahir', 'Alamat', 'Kota', 'Kode Pos', 'Lokasi', 'Jabatan',
            'Jenis Karyawan', 'Lokasi Kerja', 'Tanggal Masuk', 'Gaji Bulanan', 'Level Keahlian',
            'No. Rekening BCA', 'Nama Pemilik Rekening', 'Tipe Rekening', 'Nama Vendor',
        ]);
        $row = 'Siti Rahma,siti.rahma@hip.co.id,Employee,3171000011119999,081234569999,1996-04-12,Perempuan,Jakarta,Jl. Sudirman 10,Jakarta,10220,head office,HR Staff,Full Time,Kantor,2026-01-10,6000000,Menengah,1234567890,Siti Rahma,Tabungan,';

        $file = UploadedFile::fake()->createWithContent('karyawan.csv', $header."\n".$row);

        $res = $this->postJson('/api/v1/employees/import/preview', ['file' => $file])
            ->assertOk()
            ->assertJsonPath('data.summary.valid_count', 1)
            ->assertJsonPath('data.summary.invalid_count', 0)
            ->assertJsonPath('data.preview_rows.0.store_name', 'Head Office')
            ->assertJsonPath('data.preview_rows.0.employment_type', 'full_time');

        $this->assertNotEmpty($res->json('data.import_token'));
    }

    public function test_minimal_template_derives_dob_gender_from_nik_skips_contoh_forces_employee_role_and_handles_vendor_and_sci_notation(): void
    {
        $store = Store::create([
            'code' => 'TC-PIM',
            'name' => 'Toys City Pondok Indah Mall',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        $hr = User::factory()->create(['email' => 'hr-min@hip.co.id']);
        $hr->syncRoles(['hr']);
        Sanctum::actingAs($hr);

        $header = implode(',', [
            'Nama Lengkap*', 'Email*', 'NIK*', 'No. HP*', 'Lokasi*', 'Jabatan*',
            'Tanggal Masuk*', 'Jenis Karyawan*', 'Nama Vendor', 'Gaji Bulanan', 'No. Rekening BCA',
            'Tempat Lahir', 'Alamat', 'Kota', 'Kode Pos', 'Status Kerja', 'Peran',
        ]);

        // Row 2: CONTOH row -> must be auto-skipped
        $rowContoh = 'CONTOH - Budi,contoh@hip.co.id,3171011708950001,081234567890,Head Office,Staff,15/01/2026,Internal,,5500000,0001234567,,,,,,';
        // Row 3: Male Internal at Head Office (NIK DDMMYY = 170895 -> 1995-08-17, male) + Peran=admin (ignored with warning)
        $rowMale = 'Budi Santoso,budi.min@hip.co.id,3171011708950001,0812-3456-7891,Head Office,HR Staff,15/01/2026,Internal,,6000000,0001112223,,,,,,admin';
        // Row 4: Female Vendor at Store (NIK DDMMYY = 520496 -> 12+40=52 -> 1996-04-12, female; blank salary & account allowed)
        $rowFemaleVendor = 'Sari Dewi,sari.vendor@hip.co.id,3171015204960002,081234567892,Toys City Pondok Indah Mall,SPG,20/02/2026,Vendor,MAP,,,,,,,,';
        // Row 5: Invalid NIK (31 Feb) + scientific notation phone
        $rowBadNik = 'Salah NIK,salah.nik@hip.co.id,3171013102950003,3.17E+15,Head Office,Staff,15/01/2026,Internal,,5000000,0001112224,,,,,,';
        // Row 6: Scientific notation NIK
        $rowSciNik = 'Sci NIK,sci.nik@hip.co.id,3.17E+15,081234567894,Head Office,Staff,15/01/2026,Internal,,5000000,0001112225,,,,,,';

        $csv = implode("\n", [$header, $rowContoh, $rowMale, $rowFemaleVendor, $rowBadNik, $rowSciNik]);
        $file = UploadedFile::fake()->createWithContent('minimal.csv', $csv);

        $res = $this->postJson('/api/v1/employees/import/preview', ['file' => $file])
            ->assertOk()
            ->assertJsonPath('data.summary.skipped_example_count', 1)
            ->assertJsonPath('data.summary.total_rows', 4)
            ->assertJsonPath('data.summary.valid_count', 2)
            ->assertJsonPath('data.summary.invalid_count', 2);

        // Verify warning for ignored role=admin
        $this->assertGreaterThanOrEqual(1, $res->json('data.summary.warnings_count'));

        // Verify Male Internal auto-filled fields
        $maleRow = $res->json('data.rows.0');
        $this->assertSame('valid', $maleRow['status']);
        $this->assertSame('1995-08-17', $maleRow['auto_filled']['date_of_birth']);
        $this->assertSame('male', $maleRow['auto_filled']['gender']);
        $this->assertSame('Employee', $maleRow['auto_filled']['role']);
        $this->assertSame('Kantor', $maleRow['auto_filled']['work_location']);

        // Verify Female Vendor auto-filled fields
        $femaleRow = $res->json('data.rows.1');
        $this->assertSame('valid', $femaleRow['status']);
        $this->assertSame('1996-04-12', $femaleRow['auto_filled']['date_of_birth']);
        $this->assertSame('female', $femaleRow['auto_filled']['gender']);
        $this->assertSame('Toko', $femaleRow['auto_filled']['work_location']);

        // Verify invalid NIK & scientific notation errors
        $badNikRow = $res->json('data.rows.2');
        $this->assertSame('error', $badNikRow['status']);
        $this->assertArrayHasKey('identity_number', $badNikRow['field_errors']);
        $this->assertArrayHasKey('phone', $badNikRow['field_errors']);

        $sciNikRow = $res->json('data.rows.3');
        $this->assertSame('error', $sciNikRow['status']);
        $this->assertStringContainsString('notasi ilmiah', $sciNikRow['field_errors']['identity_number']);

        // Commit valid rows only
        $token = $res->json('data.import_token');
        $this->postJson('/api/v1/employees/import/commit', ['import_token' => $token])
            ->assertOk()
            ->assertJsonPath('data.imported_count', 2)
            ->assertJsonPath('data.failed_count', 2);

        $enumVal = static fn ($v) => $v instanceof \BackedEnum ? $v->value : (string) $v;

        $budi = User::where('email', 'budi.min@hip.co.id')->first();
        $this->assertNotNull($budi);
        $this->assertTrue($budi->hasRole('employee'));
        $this->assertFalse($budi->hasRole('admin'));
        $this->assertSame('1995-08-17', $budi->employeeProfile->date_of_birth->toDateString());
        $this->assertSame('male', $enumVal($budi->employeeProfile->gender));
        $this->assertSame('office', $enumVal($budi->employeeProfile->jobInformation->work_location));
        $this->assertSame('Budi Santoso', $budi->employeeProfile->bankInformation->account_holder_name);
        $this->assertSame('savings', $enumVal($budi->employeeProfile->bankInformation->account_type));

        $sari = User::where('email', 'sari.vendor@hip.co.id')->first();
        $this->assertNotNull($sari);
        $this->assertSame('1996-04-12', $sari->employeeProfile->date_of_birth->toDateString());
        $this->assertSame('female', $enumVal($sari->employeeProfile->gender));
        $this->assertSame('store', $enumVal($sari->employeeProfile->jobInformation->work_location));
        $this->assertSame('vendor', $enumVal($sari->employeeProfile->jobInformation->employment_type));
        $this->assertSame('MAP', $sari->employeeProfile->jobInformation->vendor_name);
        $this->assertNull($sari->employeeProfile->bankInformation);
    }

    public function test_inline_revalidate_fixes_error_row_and_commits_updated_token(): void
    {
        $hr = User::factory()->create(['email' => 'hr-reval@hip.co.id']);
        $hr->syncRoles(['hr']);
        Sanctum::actingAs($hr);

        $header = implode(',', [
            'Nama Lengkap*', 'Email*', 'NIK*', 'No. HP*', 'Lokasi*', 'Jabatan*',
            'Tanggal Masuk*', 'Jenis Karyawan*', 'Nama Vendor', 'Gaji Bulanan', 'No. Rekening BCA',
        ]);
        // Row 2 has invalid phone & wrong location
        $rowErr = 'Rina Fix,rina.fix@hip.co.id,3171015506970001,12345,LOKASI_SALAH,Cashier,10/03/2026,Internal,,5200000,1122334455';
        $file = UploadedFile::fake()->createWithContent('fix.csv', $header."\n".$rowErr);

        $preview = $this->postJson('/api/v1/employees/import/preview', ['file' => $file])
            ->assertOk()
            ->assertJsonPath('data.summary.valid_count', 0)
            ->assertJsonPath('data.summary.invalid_count', 1);

        $token = $preview->json('data.import_token');
        $rows = $preview->json('data.rows');
        $rows[0]['phone'] = '081299887766';
        $rows[0]['location'] = 'Head Office';

        // Re-validate inline edits using same import_token
        $reval = $this->postJson('/api/v1/employees/import/validate-rows', [
            'import_token' => $token,
            'rows' => $rows,
        ])->assertOk()
            ->assertJsonPath('data.import_token', $token)
            ->assertJsonPath('data.summary.valid_count', 1)
            ->assertJsonPath('data.summary.invalid_count', 0)
            ->assertJsonPath('data.rows.0.status', 'valid')
            ->assertJsonPath('data.rows.0.auto_filled.date_of_birth', '1997-06-15')
            ->assertJsonPath('data.rows.0.auto_filled.gender', 'female');

        // Commit updated token
        $this->postJson('/api/v1/employees/import/commit', ['import_token' => $reval->json('data.import_token')])
            ->assertOk()
            ->assertJsonPath('data.imported_count', 1)
            ->assertJsonPath('data.failed_count', 0);

        $rina = User::where('email', 'rina.fix@hip.co.id')->first();
        $this->assertNotNull($rina);
        $this->assertTrue((bool) $rina->must_change_password);
    }

    public function test_unauthorized_roles_receive_403_on_employee_import(): void
    {
        foreach (['employee', 'manager', 'finance', 'security'] as $role) {
            $user = User::factory()->create(['email' => "no-imp-{$role}@example.com"]);
            $user->syncRoles([$role]);

            app('auth')->forgetGuards();
            Sanctum::actingAs($user);

            $this->get('/api/v1/employees/import/template')->assertStatus(403);
            $this->postJson('/api/v1/employees/import/preview', [])->assertStatus(403);
        }
    }
}
