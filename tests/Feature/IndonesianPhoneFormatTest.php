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

    public function test_phone_helper_normalizes_indonesian_formats_to_local_08(): void
    {
        $this->assertSame('081234567890', PhoneNumberHelper::normalize('+6281234567890'));
        $this->assertSame('081234567890', PhoneNumberHelper::normalize('6281234567890'));
        $this->assertSame('081234567890', PhoneNumberHelper::normalize('081234567890'));
        $this->assertSame('081234567890', PhoneNumberHelper::normalize('0812-3456-7890'));
        $this->assertSame('081234567890', PhoneNumberHelper::normalize('+62 812-3456-7890'));
        $this->assertSame('081234567890', PhoneNumberHelper::normalize('81234567890'));
        $this->assertSame('081234567890', PhoneNumberHelper::formatForDisplay('+6281234567890'));

        $this->assertMatchesRegularExpression(PhoneNumberHelper::INDONESIAN_MOBILE_REGEX, '081234567890');
        $this->assertDoesNotMatchRegularExpression(PhoneNumberHelper::INDONESIAN_MOBILE_REGEX, '12345');
        $this->assertDoesNotMatchRegularExpression(PhoneNumberHelper::INDONESIAN_MOBILE_REGEX, '23554435623');
        $this->assertDoesNotMatchRegularExpression(PhoneNumberHelper::INDONESIAN_MOBILE_REGEX, '+15551234567');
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
            'phone' => '+6281234567890',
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

        // 1. Invalid phones rejected with 422
        foreach (['12345', '23554435623', '+1 555 123 4567'] as $badPhone) {
            $this->actingAs($admin, 'sanctum')
                ->postJson('/api/v1/employees', array_merge($basePayload, ['phone' => $badPhone]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['phone']);
        }

        // 2. Valid Indonesian formats normalized to 08... on save
        $validRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/employees', $basePayload);

        $validRes->assertStatus(201);

        $employee = EmployeeProfile::with('emergencyContacts')
            ->where('identity_number', '3171000000009999')
            ->firstOrFail();

        $this->assertSame('081234567890', $employee->phone);
        $this->assertSame('081398765432', $employee->emergencyContacts->first()->phone);
    }

    public function test_store_phone_and_family_member_phone_normalize_and_validate(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'sanctum']);
        foreach (['store-create', 'store-edit', 'employee-create'] as $perm) {
            $p = Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
            $adminRole->givePermissionTo($p);
        }

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        // 1. Store create with invalid phone -> 422
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/stores', [
                'name' => 'Toys City Invalid Phone',
                'brand' => 'Toys City',
                'city' => 'Jakarta',
                'phone' => '23554435623',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone']);

        // 2. Store create with 0812-8888-9999 -> normalized to 081288889999
        $storeRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/stores', [
                'name' => 'Toys City Valid Phone',
                'brand' => 'Toys City',
                'city' => 'Jakarta',
                'phone' => '0812-8888-9999',
            ]);
        $storeRes->assertStatus(201)
            ->assertJsonPath('data.phone', '081288889999');

        $storeId = $storeRes->json('data.id');

        // 3. Store update with 6281577776666 -> normalized to 081577776666
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/stores/{$storeId}", [
                'phone' => '6281577776666',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.phone', '081577776666');

        // 4. Employee create with invalid family member phone -> 422
        $payload = [
            'name' => 'Andi Keluarga',
            'email' => 'andi.fam@test.local',
            'password' => 'Password123!',
            'roles' => ['employee'],
            'identity_number' => '3171000000008888',
            'phone' => '081211112222',
            'date_of_birth' => '1993-03-15',
            'gender' => 'male',
            'place_of_birth' => 'Bandung',
            'address' => 'Jl. Asia Afrika 1',
            'city' => 'Bandung',
            'postal_code' => '40111',
            'job_title' => 'Staff',
            'store_id' => $storeId,
            'years_experience' => 2,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2025-01-01',
            'monthly_salary' => 5500000,
            'bank_name' => 'bca',
            'account_number' => '9876543210',
            'account_holder_name' => 'Andi Keluarga',
            'educations' => [[
                'level' => 's1',
                'institution' => 'ITB',
                'major' => 'IF',
                'start_year' => 2011,
                'end_year' => 2015,
                'is_highest' => true,
            ]],
            'emergency_contacts' => [[
                'full_name' => 'Dewi Keluarga',
                'relationship' => 'Spouse',
                'phone' => '081344445555',
            ]],
            'family_members' => [[
                'name' => 'Dewi Keluarga',
                'relationship' => 'spouse',
                'phone' => '12345',
                'is_dependent' => true,
            ]],
        ];

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/employees', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['family_members.0.phone']);

        // 5. Employee create with valid +62819-7777-8888 family member phone -> normalized to 081977778888
        $payload['family_members'][0]['phone'] = '+62819-7777-8888';
        $empRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/employees', $payload);

        $empRes->assertStatus(201);
        $emp = EmployeeProfile::with('familyMembers')
            ->where('identity_number', '3171000000008888')
            ->firstOrFail();

        $this->assertSame('081977778888', $emp->familyMembers->first()->phone);
    }
}
