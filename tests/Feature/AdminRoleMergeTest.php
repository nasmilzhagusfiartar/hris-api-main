<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use App\Services\RoleMigrationService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminRoleMergeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_five_role_migration_moves_specified_accounts_to_admin_revokes_tokens_and_logs_audit(): void
    {
        $secUser = User::factory()->create([
            'name' => 'Security Officer',
            'email' => 'security@gmail.com',
            'password' => Hash::make('Secret123!'),
        ]);
        $secUser->syncRoles(['security']);
        $secToken = $secUser->createToken('web');

        $hiddenSa = User::factory()->create([
            'name' => 'Hidden Super Admin',
            'email' => 'superadmin@gmail.com',
        ]);
        $hiddenSa->syncRoles(['super-admin']);

        $migrated = app(RoleMigrationService::class)->migrateUsersToAdmin(['security@gmail.com']);

        $this->assertCount(1, $migrated);
        $this->assertTrue($secUser->fresh()->hasRole('admin'));
        $this->assertFalse($secUser->fresh()->hasRole('security'));
        $this->assertTrue($hiddenSa->fresh()->hasRole('super-admin'));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $secToken->accessToken->id]);

        $this->assertTrue(
            DB::table('audit_logs')
                ->where('event', 'role_migrated_to_admin')
                ->where('content', 'like', '%security@gmail.com%')
                ->exists()
        );
    }

    public function test_roles_api_hides_super_admin_and_security_and_assigning_them_returns_422(): void
    {
        $superAdmin = User::factory()->create(['email' => 'sa-5role@example.com']);
        $superAdmin->syncRoles(['super-admin']);

        $store = Store::create([
            'code' => 'HO-5R',
            'name' => 'Head Office',
            'brand' => 'TC',
            'city' => 'Jakarta',
            'type' => Store::TYPE_HEAD_OFFICE,
            'is_active' => true,
        ]);

        Sanctum::actingAs($superAdmin);

        $listRes = $this->getJson('/api/v1/roles')->assertOk();
        $roleNames = collect($listRes->json('data'))->pluck('name')->all();
        $this->assertContains('admin', $roleNames);
        $this->assertNotContains('super-admin', $roleNames);
        $this->assertNotContains('security', $roleNames);

        // Assigning hidden roles via API returns 422
        foreach (['super-admin', 'security'] as $hiddenRole) {
            $this->postJson('/api/v1/employees', [
                'name' => 'Attempt Hidden',
                'email' => "attempt-{$hiddenRole}@example.com",
                'password' => 'Secret123!',
                'roles' => [$hiddenRole],
                'identity_number' => '317199998888777'.($hiddenRole === 'security' ? '1' : '2'),
                'phone' => '081234567890',
                'date_of_birth' => '1995-01-01',
                'gender' => 'male',
                'place_of_birth' => 'Jakarta',
                'address' => 'Jl. Sudirman',
                'city' => 'Jakarta',
                'postal_code' => '10110',
                'store_id' => $store->id,
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['roles.0']);
        }

        // Update employee to hidden role also returns 422
        $targetUser = User::factory()->create(['email' => 'emp-5r@example.com']);
        $targetUser->syncRoles(['employee']);
        $profile = EmployeeProfile::create([
            'user_id' => $targetUser->id,
            'code' => 'EMP-5R-001',
            'identity_number' => '3171000011112229',
            'phone' => '081299998881',
            'date_of_birth' => '1995-05-05',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);
        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $store->id,
            'job_title' => 'Staff',
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2024-01-01',
            'monthly_salary' => 6000000,
            'skill_level' => 'beginner',
        ]);

        $this->putJson("/api/v1/employees/{$profile->id}", [
            'roles' => ['security'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['roles.0']);
    }

    public function test_admin_has_explicit_operational_and_security_permissions_but_403_on_rbac(): void
    {
        $admin = User::factory()->create(['email' => 'admin-caps@example.com']);
        $admin->syncRoles(['admin']);

        $otherAdmin = User::factory()->create(['email' => 'other-admin@example.com']);
        $otherAdmin->syncRoles(['admin']);

        $hiddenSuperAdmin = User::factory()->create(['email' => 'hidden-sa@example.com']);
        $hiddenSuperAdmin->syncRoles(['super-admin']);

        Sanctum::actingAs($admin);

        // Operational & Security endpoints succeed via explicit permissions
        $this->getJson('/api/v1/payrolls/statistics')->assertOk();
        $this->getJson('/api/v1/account-security/users')->assertOk();
        $this->getJson('/api/v1/cti/audit-logs')->assertOk();
        $this->getJson('/api/v1/profile-change-requests')->assertOk();
        $this->getJson('/api/v1/cti/breach-checks/all/paginated')->assertOk();

        // RBAC management remains 403 for admin
        $this->getJson('/api/v1/roles')->assertStatus(403);
        $this->getJson('/api/v1/permissions')->assertStatus(403);

        // Admin cannot self-lock or self-reset MFA -> 422
        $this->postJson("/api/v1/account-security/users/{$admin->id}/lock", [
            'reason' => 'Self lock should fail cleanly',
        ])->assertStatus(422);
        $this->postJson("/api/v1/account-security/users/{$admin->id}/reset-mfa")
            ->assertStatus(422);

        // Admin CAN lock & reset MFA of another admin
        $this->postJson("/api/v1/account-security/users/{$otherAdmin->id}/reset-mfa")
            ->assertOk();
        $this->postJson("/api/v1/account-security/users/{$otherAdmin->id}/lock", [
            'reason' => 'Suspicious session detected on another admin',
        ])->assertOk();

        // Admin CANNOT lock or reset MFA of hidden super-admin -> 403
        $this->postJson("/api/v1/account-security/users/{$hiddenSuperAdmin->id}/lock", [
            'reason' => 'Attempt against hidden super-admin',
        ])->assertStatus(403);
        $this->postJson("/api/v1/account-security/users/{$hiddenSuperAdmin->id}/reset-mfa")
            ->assertStatus(403);
    }

    public function test_admin_without_mfa_can_login_when_mfa_is_optional(): void
    {
        config([
            'mfa.enabled' => true,
            'mfa.enforce_roles' => [],
        ]);

        $admin = User::factory()->create([
            'email' => 'admin-opt-mfa@example.com',
            'password' => Hash::make('Secret123!'),
        ]);
        $admin->syncRoles(['admin']);

        $loginRes = $this->postJson('/api/v1/login', [
            'email' => 'admin-opt-mfa@example.com',
            'password' => 'Secret123!',
        ])->assertOk()
            ->assertJsonPath('data.mfa_enabled', false)
            ->assertJsonPath('data.mfa_setup_required', false);

        $token = $loginRes->json('data.token');
        app('auth')->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/cti/audit-logs')->assertOk();
    }
}
