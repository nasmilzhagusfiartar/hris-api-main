<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileDirectEditHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function createEmployee(): array
    {
        $store = Store::create([
            'name' => 'Store Prof',
            'code' => 'PRF-01',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('employee');

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP-PRF',
            'identity_number' => '3174123400000001',
            'phone' => '081212340001',
            'date_of_birth' => '1994-04-04',
            'gender' => 'male',
            'hobby' => 'Reading',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $store->id,
            'job_title' => 'Kasir',
            'years_experience' => 2,
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 5000000,
            'status' => 'active',
            'skill_level' => 'intermediate',
        ]);

        return [$user, $profile];
    }

    public function test_employee_can_directly_edit_history_sections_and_cannot_submit_change_request_for_them(): void
    {
        [$user, $profile] = $this->createEmployee();
        Sanctum::actingAs($user);

        // 1. Direct edit family_members, educations, work_experiences, certifications -> 200 & audit log
        $this->putJson('/api/v1/my-profile', [
            'family_members' => [
                [
                    'name' => 'Siti Aminah',
                    'relationship' => 'spouse',
                    'date_of_birth' => '1995-02-02',
                    'occupation' => 'Designer',
                    'phone' => '081234567890',
                    'is_dependent' => true,
                ],
            ],
            'educations' => [
                [
                    'level' => 's1',
                    'institution' => 'Universitas Indonesia',
                    'major' => 'Manajemen',
                    'start_year' => 2013,
                    'end_year' => 2017,
                    'gpa' => 3.6,
                    'is_highest' => true,
                ],
            ],
            'work_experiences' => [
                [
                    'company_name' => 'PT Retail Maju',
                    'position' => 'Staff',
                    'start_month_year' => '2018-01',
                    'end_month_year' => '2023-12',
                    'job_description' => 'Sales',
                ],
            ],
            'certifications' => [
                [
                    'name' => 'Customer Service Excellence',
                    'issuer' => 'BNSP',
                    'issued_date' => '2022-05-10',
                    'certificate_number' => 'CERT-001',
                ],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('employee_family_members', ['employee_id' => $profile->id, 'name' => 'Siti Aminah']);
        $this->assertDatabaseHas('employee_educations', ['employee_id' => $profile->id, 'institution' => 'Universitas Indonesia']);
        $this->assertDatabaseHas('employee_work_experiences', ['employee_id' => $profile->id, 'company_name' => 'PT Retail Maju']);
        $this->assertDatabaseHas('employee_certifications', ['employee_id' => $profile->id, 'name' => 'Customer Service Excellence']);
        $this->assertTrue(DB::table('audit_logs')->where('event', 'profile_direct_updated')->exists());

        // 2. Direct edit of identity/tax/bank fields still rejected -> 422
        $this->putJson('/api/v1/my-profile', [
            'identity_number' => '3174999999999999',
        ])->assertStatus(422);

        // 3. Change request for history sections rejected -> 422
        foreach (['family_members', 'educations', 'work_experiences', 'certifications'] as $section) {
            $this->postJson('/api/v1/my-profile/change-requests', [
                'section' => $section,
                'payload' => [$section => []],
            ])->assertStatus(422);
        }

        // 4. Change request for personal_identity still works -> 201
        $this->postJson('/api/v1/my-profile/change-requests', [
            'section' => 'personal_identity',
            'payload' => ['place_of_birth' => 'Bandung'],
        ])->assertStatus(201);
    }
}
