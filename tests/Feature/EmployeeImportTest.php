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
            $this->assertNotNull($spreadsheet->getSheetByName('Employees'));
            $this->assertNotNull($spreadsheet->getSheetByName('Reference'));

            $headers = $spreadsheet->getSheetByName('Employees')->toArray()[0];
            $this->assertContains('name', $headers);
            $this->assertContains('email', $headers);
            $this->assertNotContains('password', $headers);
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
        $rowValid = '=Alice Import,alice.import@example.com,employee,3171000011110001,081234567801,1995-05-10,female,Jakarta,Jl. Melati 1,Jakarta,10110,HO-IMP,Staff,full_time,office,2025-01-15,6500000,intermediate,bca,9900112233,Alice Import,savings,,';
        // Row 3: Duplicate email inside file -> rejected
        $rowDupEmail = 'Bob Dup,alice.import@example.com,employee,3171000011110002,081234567802,1994-03-10,male,Jakarta,Jl. Melati 2,Jakarta,10110,HO-IMP,Staff,full_time,office,2025-01-15,6500000,intermediate,bca,9900112234,Bob Dup,savings,,';
        // Row 4: Invalid phone & unknown store -> rejected
        $rowInvalid = 'Charlie Bad,charlie.bad@example.com,employee,3171000011110003,12345,1994-03-10,male,Jakarta,Jl. Melati 3,Jakarta,10110,UNKNOWN,Staff,full_time,office,2025-01-15,6500000,intermediate,bca,9900112235,Charlie Bad,savings,,';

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

        // Error CSV downloadable
        $this->get("/api/v1/employees/import/{$importToken}/errors")
            ->assertOk()
            ->assertSee('Duplicate email in uploaded file');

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
