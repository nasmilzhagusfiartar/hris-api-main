<?php

namespace Tests\Feature;

use App\Helpers\PhoneNumberHelper;
use App\Models\EmployeeProfile;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IndonesianPhoneFormatTest extends TestCase
{
    use RefreshDatabase;

    public function test_phone_helper_normalizes_indonesian_formats(): void
    {
        $this->assertSame('+6281234567890', PhoneNumberHelper::normalize('081234567890'));
        $this->assertSame('+6281234567890', PhoneNumberHelper::normalize('6281234567890'));
        $this->assertSame('+6281234567890', PhoneNumberHelper::normalize('+6281234567890'));
        $this->assertSame('+6281234567890', PhoneNumberHelper::normalize('+62 812-3456-7890'));
        $this->assertSame('+6281234567890', PhoneNumberHelper::normalize('81234567890'));
        $this->assertMatchesRegularExpression(PhoneNumberHelper::INDONESIAN_MOBILE_REGEX, '+6281234567890');
        $this->assertDoesNotMatchRegularExpression(PhoneNumberHelper::INDONESIAN_MOBILE_REGEX, '+15551234567');
        $this->assertDoesNotMatchRegularExpression(PhoneNumberHelper::INDONESIAN_MOBILE_REGEX, '+6281234');
    }

    public function test_employee_store_normalizes_valid_phones_and_rejects_invalid_phones(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'sanctum']);
        $createPerm = Permission::firstOrCreate(['name' => 'employee-create', 'guard_name' => 'sanctum']);
        $adminRole->givePermissionTo($createPerm);

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $ho = Store::create([
            'name' => 'Head Office',
            'code' => 'HO01',
            'brand' => 'HIP',
            'type' => Store::TYPE_HEAD_OFFICE,
            'city' => 'Jakarta',
            'is_active' => true,
        ]);

        $basePayload = [
            'name' => 'Budi Santoso',
            'email' => 'budi.phone@test.local',
            'password' => 'Password123!',
            'roles' => ['employee'],
            'identity_number' => '3171000000009999',
            'phone' => '0812-3456-7890',
            'date_of_birth' => '1995-05-10',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Sudirman No. 1',
            'city' => 'Jakarta',
            'postal_code' => '10220',
            'job_title' => 'Staff',
            'store_id' => $ho->id,
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2025-01-01',
            'monthly_salary' => 6000000,
            'skill_level' => 'intermediate',
            'bank_name' => 'bca',
            'account_number' => '1234567890',
            'account_holder_name' => 'Budi Santoso',
            'educations' => [[
                'level' => 's1',
                'institution' => 'UI',
                'major' => 'CS',
                'start_year' => 2013,
                'end_year' => 2017,
                'is_highest' => true,
            ]],
            'emergency_contacts' => [[
                'full_name' => 'Siti Santoso',
                'relationship' => 'Spouse',
                'phone' => '6281398765432',
            ]],
        ];

        // 1. Invalid phone rejected with 422
        $invalidRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/employees', array_merge($basePayload, ['phone' => '+1 555 123 4567']));

        $invalidRes->assertStatus(422)
            ->assertJsonValidationErrors(['phone']);

        // 2. Valid Indonesian formats normalized to +628... on save
        $validRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/employees', $basePayload);

        $validRes->assertStatus(201);

        $employee = EmployeeProfile::with('emergencyContacts')
            ->where('identity_number', '3171000000009999')
            ->firstOrFail();

        $this->assertSame('+6281234567890', $employee->phone);
        $this->assertSame('+6281398765432', $employee->emergencyContacts->first()->phone);
    }
}
