<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeWorkExperienceTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();

        $hrRole = Role::firstOrCreate(['name' => 'hr', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'sanctum']);

        foreach (['employee-list', 'employee-create', 'employee-edit', 'employee-export', 'profile-view'] as $perm) {
            $p = Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
            $hrRole->givePermissionTo($p);
        }

        $this->hr = User::factory()->create(['name' => 'HR Manager', 'is_active' => true]);
        $this->hr->assignRole($hrRole);
    }

    public function test_can_create_and_update_employee_without_skill_level_and_with_work_experiences_and_tenure(): void
    {
        Sanctum::actingAs($this->hr);

        $createRes = $this->postJson('/api/v1/employees', [
            'name' => 'Sari Dewi',
            'email' => 'sari.dewi@example.com',
            'password' => 'password123',
            'roles' => ['employee'],
            'identity_number' => '3174019988776655',
            'phone' => '081234567890',
            'date_of_birth' => '1996-04-12',
            'gender' => 'female',
            'hobby' => 'Reading',
            'place_of_birth' => 'Bandung',
            'address' => 'Jl. Braga No. 5',
            'city' => 'Bandung',
            'postal_code' => '40111',
            'job_title' => 'Store Supervisor',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => now()->subYears(2)->subMonths(3)->format('Y-m-d'),
            'monthly_salary' => 7500000,
            'bank_name' => 'bca',
            'account_number' => '9876543210',
            'account_holder_name' => 'Sari Dewi',
            'educations' => [
                [
                    'level' => 's1',
                    'institution' => 'UNPAD',
                    'major' => 'Economics',
                    'start_year' => 2014,
                    'end_year' => 2018,
                    'gpa' => 3.6,
                    'is_highest' => true,
                ],
            ],
            'work_experiences' => [
                [
                    'company_name' => 'PT Retail Nusantara',
                    'position' => 'Senior Cashier',
                    'start_month_year' => '2019-01',
                    'end_month_year' => '2022-06',
                    'job_description' => 'Managed store POS and daily reconciliation',
                    'reason_for_leaving' => 'Career growth',
                ],
            ],
            'emergency_contacts' => [
                [
                    'full_name' => 'Andi Wijaya',
                    'relationship' => 'Sibling',
                    'phone' => '081299887766',
                ],
            ],
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.hobby', 'Reading')
            ->assertJsonPath('data.job_information.tenure_at_hip', '2 years 3 months')
            ->assertJsonPath('data.work_experiences.0.company_name', 'PT Retail Nusantara')
            ->assertJsonPath('data.work_experiences.0.position', 'Senior Cashier');

        $employeeId = $createRes->json('data.id');

        // Update with a second work experience
        $updateRes = $this->putJson("/api/v1/employees/{$employeeId}", [
            'work_experiences' => [
                [
                    'company_name' => 'PT Retail Nusantara',
                    'position' => 'Senior Cashier',
                    'start_month_year' => '2019-01',
                    'end_month_year' => '2022-06',
                ],
                [
                    'company_name' => 'CV Maju Jaya',
                    'position' => 'Assistant Manager',
                    'start_month_year' => '2022-07',
                    'end_month_year' => null,
                    'job_description' => 'Leading floor team',
                ],
            ],
        ]);

        $updateRes->assertStatus(200)
            ->assertJsonCount(2, 'data.work_experiences');
    }

    public function test_work_experience_date_validation_rules_and_clear_messages(): void
    {
        Sanctum::actingAs($this->hr);

        $basePayload = [
            'name' => 'Budi Santoso',
            'email' => 'budi.workexp@example.com',
            'password' => 'password123',
            'roles' => ['employee'],
            'identity_number' => '3174011122334455',
            'phone' => '081234567891',
            'date_of_birth' => '1995-05-10',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Sudirman No. 1',
            'city' => 'Jakarta',
            'postal_code' => '10220',
            'job_title' => 'Kasir',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2025-01-10',
            'monthly_salary' => 6000000,
            'bank_name' => 'bca',
            'account_number' => '9988776655',
            'account_holder_name' => 'Budi Santoso',
            'educations' => [
                [
                    'level' => 's1',
                    'institution' => 'UI',
                    'start_year' => 2013,
                    'end_year' => 2017,
                    'is_highest' => true,
                ],
            ],
            'emergency_contacts' => [
                [
                    'full_name' => 'Siti',
                    'relationship' => 'Parent',
                    'phone' => '081299001122',
                ],
            ],
        ];

        // 1. Invalid format (non YYYY-MM) rejected with clear message
        $badFormat = $this->postJson('/api/v1/employees', array_merge($basePayload, [
            'work_experiences' => [
                [
                    'company_name' => 'PT A',
                    'position' => 'Staff',
                    'start_month_year' => 'Jan 2020',
                    'end_month_year' => '2021/05',
                ],
            ],
        ]));
        $badFormat->assertStatus(422)
            ->assertJsonValidationErrors([
                'work_experiences.0.start_month_year',
                'work_experiences.0.end_month_year',
            ]);
        $this->assertStringContainsString(
            'Start month & year format is invalid',
            implode(' ', $badFormat->json('errors')['work_experiences.0.start_month_year'] ?? [])
        );

        // 2. End before Start rejected with clear message
        $endBeforeStart = $this->postJson('/api/v1/employees', array_merge($basePayload, [
            'work_experiences' => [
                [
                    'company_name' => 'PT A',
                    'position' => 'Staff',
                    'start_month_year' => '2023-06',
                    'end_month_year' => '2023-01',
                ],
            ],
        ]));
        $endBeforeStart->assertStatus(422)
            ->assertJsonValidationErrors(['work_experiences.0.end_month_year']);
        $this->assertStringContainsString(
            'End month & year must be after or equal to the start date',
            implode(' ', $endBeforeStart->json('errors')['work_experiences.0.end_month_year'] ?? [])
        );

        // 3. Future month rejected for both Start and End
        $futureYm = now()->addMonth()->format('Y-m');
        $futureRes = $this->postJson('/api/v1/employees', array_merge($basePayload, [
            'work_experiences' => [
                [
                    'company_name' => 'PT Future',
                    'position' => 'Staff',
                    'start_month_year' => $futureYm,
                    'end_month_year' => $futureYm,
                ],
            ],
        ]));
        $futureRes->assertStatus(422)
            ->assertJsonValidationErrors([
                'work_experiences.0.start_month_year',
                'work_experiences.0.end_month_year',
            ]);

        // 4. Valid YYYY-MM accepted
        $validRes = $this->postJson('/api/v1/employees', array_merge($basePayload, [
            'work_experiences' => [
                [
                    'company_name' => 'PT Valid',
                    'position' => 'Staff',
                    'start_month_year' => '2020-01',
                    'end_month_year' => '2023-06',
                ],
            ],
        ]));
        $validRes->assertStatus(201);
        $empId = $validRes->json('data.id');

        // 5. Update also rejects end before start & future dates
        $updBad = $this->putJson("/api/v1/employees/{$empId}", [
            'work_experiences' => [
                [
                    'company_name' => 'PT Valid',
                    'position' => 'Staff',
                    'start_month_year' => '2022-08',
                    'end_month_year' => '2022-03',
                ],
            ],
        ]);
        $updBad->assertStatus(422)
            ->assertJsonValidationErrors(['work_experiences.0.end_month_year']);
    }
}
