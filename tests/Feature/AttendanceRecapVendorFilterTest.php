<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AttendanceRecapVendorFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_attendance_recap_supports_vendor_filter_in_title_filename_and_rows(): void
    {
        $store = Store::firstOrCreate(['code' => '01'], [
            'name' => 'Toys City PIM',
            'type' => 'store',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $hr = User::factory()->create(['is_active' => true]);
        $hr->assignRole('hr');

        $uInternal = User::factory()->create(['name' => 'Internal Staff', 'is_active' => true]);
        $uInternal->assignRole('employee');
        $empInternal = EmployeeProfile::factory()->create(['user_id' => $uInternal->id, 'code' => 'INT01']);
        JobInformation::create([
            'employee_id' => $empInternal->id,
            'store_id' => $store->id,
            'job_title' => 'Cashier',
            'years_experience' => 1,
            'work_location' => 'office',
            'monthly_salary' => 4500000,
            'employment_type' => 'full_time',
            'status' => 'active',
            'start_date' => now()->subMonths(6)->toDateString(),
        ]);

        $uMap = User::factory()->create(['name' => 'MAP Promotor', 'is_active' => true]);
        $uMap->assignRole('employee');
        $empMap = EmployeeProfile::factory()->create(['user_id' => $uMap->id, 'code' => 'VND01']);
        JobInformation::create([
            'employee_id' => $empMap->id,
            'store_id' => $store->id,
            'job_title' => 'SPG',
            'years_experience' => 1,
            'work_location' => 'office',
            'monthly_salary' => 0,
            'employment_type' => 'vendor',
            'vendor_name' => 'MAP',
            'status' => 'active',
            'start_date' => now()->subMonths(6)->toDateString(),
        ]);

        $uEmway = User::factory()->create(['name' => 'Emway Promotor', 'is_active' => true]);
        $uEmway->assignRole('employee');
        $empEmway = EmployeeProfile::factory()->create(['user_id' => $uEmway->id, 'code' => 'VND02']);
        JobInformation::create([
            'employee_id' => $empEmway->id,
            'store_id' => $store->id,
            'job_title' => 'SPG',
            'years_experience' => 1,
            'work_location' => 'office',
            'monthly_salary' => 0,
            'employment_type' => 'vendor',
            'vendor_name' => 'Emway',
            'status' => 'active',
            'start_date' => now()->subMonths(6)->toDateString(),
        ]);

        Sanctum::actingAs($hr);

        // 1. Options vendors returns distinct vendor names
        $vendorsRes = $this->getJson('/api/v1/options/vendors')->assertStatus(200);
        $this->assertEquals(['Emway', 'MAP'], $vendorsRes->json('data'));

        // 2. Excel export filtered to Vendor MAP
        $start = now()->subDays(7)->toDateString();
        $end = now()->toDateString();
        $xlsxRes = $this->get("/api/v1/reports/attendance/export?format=xlsx&start_date={$start}&end_date={$end}&employment_type=vendor&vendor_name=MAP");
        $xlsxRes->assertStatus(200);
        $this->assertStringContainsString('rekap-absensi_vendor-map_', (string) $xlsxRes->headers->get('Content-Disposition'));

        $spreadsheet = IOFactory::load($xlsxRes->baseResponse->getFile()->getPathname());
        $sheet = $spreadsheet->getActiveSheet();
        $this->assertSame('REKAP ABSENSI KARYAWAN VENDOR MAP', $sheet->getCell('A3')->getValue());
        $this->assertSame('MAP Promotor', $sheet->getCell('C9')->getValue());
        // Row 10 should be TOTAL (only 1 employee: MAP Promotor)
        $this->assertSame('TOTAL', $sheet->getCell('A10')->getValue());

        // 3. PDF export filtered to Vendor MAP
        $pdfRes = $this->get("/api/v1/reports/attendance/export?format=pdf&start_date={$start}&end_date={$end}&employment_type=vendor&vendor_name=MAP");
        $pdfRes->assertStatus(200);
        $this->assertStringContainsString('rekap-absensi_vendor-map_', (string) $pdfRes->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', (string) $pdfRes->getContent());

        // 4. Internal-only Excel excludes vendors
        $intRes = $this->get("/api/v1/reports/attendance/export?format=xlsx&start_date={$start}&end_date={$end}&employment_type=internal");
        $intRes->assertStatus(200);
        $this->assertStringContainsString('rekap-absensi_internal_', (string) $intRes->headers->get('Content-Disposition'));
        $intSheet = IOFactory::load($intRes->baseResponse->getFile()->getPathname())->getActiveSheet();
        $this->assertSame('REKAP ABSENSI KARYAWAN INTERNAL', $intSheet->getCell('A3')->getValue());
        $this->assertSame('Internal Staff', $intSheet->getCell('C9')->getValue());
        $this->assertSame('TOTAL', $intSheet->getCell('A10')->getValue());
    }
}
