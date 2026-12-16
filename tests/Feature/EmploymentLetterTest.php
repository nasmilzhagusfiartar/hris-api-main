<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EmploymentLetterTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->store = Store::create([
            'code' => 'TC-SKK',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Mall Sentosa',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'is_active' => true,
        ]);
    }

    private function createEmployee(
        string $status = JobStatus::RESIGNED->value,
        string $employmentType = EmploymentType::FULL_TIME->value,
        ?string $endDate = '2026-11-30',
        bool $softDelete = false
    ): EmployeeProfile {
        $n = $this->seq++;
        $user = User::factory()->create([
            'name' => "Ex Staff {$n}",
            'email' => "skk-{$n}@example.com",
            'is_active' => $status === JobStatus::ACTIVE->value,
        ]);
        $user->syncRoles(['employee']);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => sprintf('EMP-SKK-%03d', $n),
            'identity_number' => sprintf('317104040490%04d', $n),
            'phone' => sprintf('08124000%04d', $n),
            'date_of_birth' => '1994-06-15',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Bekasi',
            'city' => 'Bekasi',
            'postal_code' => '17411',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $this->store->id,
            'job_title' => $employmentType === EmploymentType::VENDOR->value ? 'Sales Counter (Vendor)' : 'Kasir',
            'years_experience' => 2,
            'status' => $status,
            'employment_type' => $employmentType,
            'work_location' => 'store',
            'start_date' => '2024-01-10',
            'end_date' => $endDate,
            'monthly_salary' => $employmentType === EmploymentType::VENDOR->value ? 0 : 5500000,
        ]);

        if ($softDelete) {
            $profile->delete();
            $user->delete();
        }

        return $profile;
    }

    public function test_hr_and_admin_can_generate_sequential_letters_and_redownload_keeps_same_number(): void
    {
        $hr = User::factory()->create(['email' => 'hr-skk@example.com', 'is_active' => true]);
        $hr->syncRoles(['hr']);

        $admin = User::factory()->create(['email' => 'admin-skk@example.com', 'is_active' => true]);
        $admin->syncRoles(['admin']);

        $emp1 = $this->createEmployee(JobStatus::RESIGNED->value, EmploymentType::FULL_TIME->value, '2026-11-30');
        $emp2 = $this->createEmployee(JobStatus::RESIGNED->value, EmploymentType::FULL_TIME->value, '2026-12-01', true);

        // 1. HR generates letter for emp1
        Sanctum::actingAs($hr);
        $res1 = $this->postJson("/api/v1/employees/{$emp1->id}/employment-letter", [
            'signer_name' => 'Rina Kusuma',
            'signer_title' => 'HR Manager',
        ])->assertStatus(200);

        $num1 = $res1->json('data.letter_number');
        $this->assertMatchesRegularExpression('/^001\/SKK\/HRD-TC\/[IVX]+\/\d{4}$/', $num1);

        // Calling POST again returns the exact same letter number
        $res1Again = $this->postJson("/api/v1/employees/{$emp1->id}/employment-letter", [
            'signer_name' => 'Other Name',
            'signer_title' => 'Director',
        ])->assertStatus(200);
        $this->assertSame($num1, $res1Again->json('data.letter_number'));

        // Download returns valid PDF with expected filename and logs export audit
        $pdfRes = $this->get("/api/v1/employees/{$emp1->id}/employment-letter/download")
            ->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('Content-Type'));
        $this->assertStringContainsString('surat-keterangan-kerja_emp-skk-001_', (string) $pdfRes->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', (string) $pdfRes->getContent());

        $this->assertTrue(
            DB::table('audit_logs')
                ->where('event', 'employment_letter_downloaded')
                ->where('category', 'export')
                ->exists()
        );

        // 2. Admin generates letter for soft-deleted emp2 -> sequential number 002
        Sanctum::actingAs($admin);
        $res2 = $this->postJson("/api/v1/employees/{$emp2->id}/employment-letter")
            ->assertStatus(200);
        $num2 = $res2->json('data.letter_number');
        $this->assertMatchesRegularExpression('/^002\/SKK\/HRD-TC\/[IVX]+\/\d{4}$/', $num2);

        $pdfRes2 = $this->get("/api/v1/employees/{$emp2->id}/employment-letter/download")
            ->assertStatus(200);
        $this->assertStringStartsWith('%PDF-', (string) $pdfRes2->getContent());
    }

    public function test_non_hr_admin_roles_receive_403_and_ineligible_employees_receive_422(): void
    {
        $resigned = $this->createEmployee(JobStatus::RESIGNED->value, EmploymentType::FULL_TIME->value, '2026-11-30');
        $active = $this->createEmployee(JobStatus::ACTIVE->value, EmploymentType::FULL_TIME->value, null);
        $vendor = $this->createEmployee(JobStatus::RESIGNED->value, EmploymentType::VENDOR->value, '2026-11-30');
        $noEndDate = $this->createEmployee(JobStatus::RESIGNED->value, EmploymentType::FULL_TIME->value, null);

        foreach (['manager', 'finance', 'employee'] as $role) {
            $u = User::factory()->create(['email' => "{$role}-skk@example.com", 'is_active' => true]);
            $u->syncRoles([$role]);
            Sanctum::actingAs($u);

            $this->postJson("/api/v1/employees/{$resigned->id}/employment-letter")->assertStatus(403);
            $this->get("/api/v1/employees/{$resigned->id}/employment-letter/download")->assertStatus(403);
        }

        $hr = User::factory()->create(['email' => 'hr-skk-val@example.com', 'is_active' => true]);
        $hr->syncRoles(['hr']);
        Sanctum::actingAs($hr);

        $this->postJson("/api/v1/employees/{$active->id}/employment-letter")->assertStatus(422);
        $this->postJson("/api/v1/employees/{$vendor->id}/employment-letter")->assertStatus(422);
        $this->postJson("/api/v1/employees/{$noEndDate->id}/employment-letter")->assertStatus(422);
    }

    public function test_signer_validation_update_signer_and_title_case_formatting(): void
    {
        $hr = User::factory()->create(['email' => 'hr-signer@example.com', 'is_active' => true]);
        $hr->syncRoles(['hr']);
        Sanctum::actingAs($hr);

        $emp = $this->createEmployee(JobStatus::RESIGNED->value, EmploymentType::FULL_TIME->value, '2026-11-30');
        $emp->user->update(['name' => 'nurhayati']);

        // Identical signer_name and signer_title (case-insensitive) -> 422
        $this->postJson("/api/v1/employees/{$emp->id}/employment-letter", [
            'signer_name' => 'HR Manager',
            'signer_title' => 'hr manager',
        ])->assertStatus(422)->assertJsonValidationErrors(['signer_title']);

        // Valid creation
        $created = $this->postJson("/api/v1/employees/{$emp->id}/employment-letter", [
            'signer_name' => 'rina kartika',
            'signer_title' => 'HR Manager',
        ])->assertStatus(200);
        $letterNumber = $created->json('data.letter_number');
        $issuedAt = $created->json('data.issued_at');

        // Updating signer with identical name & title -> 422
        $this->putJson("/api/v1/employees/{$emp->id}/employment-letter/signer", [
            'signer_name' => 'HR Manager',
            'signer_title' => 'HR Manager',
        ])->assertStatus(422)->assertJsonValidationErrors(['signer_title']);

        // Valid signer update preserves letter_number and issued_at, logs update category
        $updated = $this->putJson("/api/v1/employees/{$emp->id}/employment-letter/signer", [
            'signer_name' => 'budi hartono',
            'signer_title' => 'Head of HR',
        ])->assertStatus(200);
        $this->assertSame($letterNumber, $updated->json('data.letter_number'));
        $this->assertSame($issuedAt, $updated->json('data.issued_at'));
        $this->assertSame('budi hartono', $updated->json('data.signer_name'));

        $this->assertTrue(
            DB::table('audit_logs')
                ->where('event', 'employment_letter_signer_updated')
                ->where('category', 'update')
                ->exists()
        );

        // Title Case helper formats all-lower / all-upper names without changing DB,
        // while preserving mixed-case names and acronyms.
        $this->assertSame('Nurhayati', \App\Services\EmploymentLetterService::formatTitleCase($emp->user->fresh()->name));
        $this->assertSame('Budi Santoso', \App\Services\EmploymentLetterService::formatTitleCase('BUDI SANTOSO'));
        $this->assertSame('Budi Hartono', \App\Services\EmploymentLetterService::formatTitleCase('budi hartono'));
        $this->assertSame('HRD PT Toys City', \App\Services\EmploymentLetterService::formatTitleCase('HRD PT Toys City'));
        $this->assertSame('McDonald', \App\Services\EmploymentLetterService::formatTitleCase('McDonald'));
        $this->assertSame('nurhayati', $emp->user->fresh()->name);
    }
}
