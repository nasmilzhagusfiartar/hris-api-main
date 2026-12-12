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
use Spatie\Permission\Models\Role;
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

    public function test_migration_moves_all_admin_users_to_super_admin_revokes_tokens_and_logs_audit(): void
    {
        $legacyAdmin = User::factory()->create([
            'name' => 'Legacy Admin',
            'email' => 'legacy-admin@example.com',
            'password' => Hash::make('Secret123!'),
        ]);
        $legacyAdmin->syncRoles(['admin']);
        $token = $legacyAdmin->createToken('web-session');

        $this->assertSame(1, User::role('admin', 'sanctum')->count());

        $migrated = app(RoleMigrationService::class)->migrateAdminToSuperAdmin();

        $this->assertCount(1, $migrated);
        $this->assertSame('legacy-admin@example.com', $migrated[0]['email']);
        $this->assertSame(0, User::role('admin', 'sanctum')->count());

        $legacyAdmin->refresh();
        $this->assertTrue($legacyAdmin->hasRole('super-admin'));
        $this->assertFalse($legacyAdmin->hasRole('admin'));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);

        $this->assertTrue(
            DB::table('audit_logs')
                ->where('event', 'role_migrated_admin_to_super_admin')
                ->where('content', 'like', '%legacy-admin@example.com%')
                ->exists()
        );
    }

    public function test_roles_api_excludes_admin_and_assigning_admin_returns_422(): void
    {
        $superAdmin = User::factory()->create(['email' => 'sa-merge@example.com']);
        $superAdmin->syncRoles(['super-admin']);

        $store = Store::create([
            'code' => 'HO-MRG',
            'name' => 'Head Office',
            'brand' => 'HIP',
            'city' => 'Jakarta',
            'type' => Store::TYPE_HEAD_OFFICE,
            'is_active' => true,
        ]);

        Sanctum::actingAs($superAdmin);

        // /api/v1/roles and paginated endpoint must not contain 'admin'
        $listRes = $this->getJson('/api/v1/roles')->assertOk();
        $roleNames = collect($listRes->json('data'))->pluck('name')->all();
        $this->assertNotContains('admin', $roleNames);
        $this->assertContains('super-admin', $roleNames);

        $paginatedRes = $this->getJson('/api/v1/roles/all/paginated')->assertOk();
        $paginatedNames = collect($paginatedRes->json('data.data'))->pluck('name')->all();
        $this->assertNotContains('admin', $paginatedNames);

        // Direct show of legacy admin role ID returns 404
        $adminRole = Role::where('name', 'admin')->where('guard_name', 'sanctum')->firstOrFail();
        $this->getJson("/api/v1/roles/{$adminRole->id}")->assertStatus(404);

        // Assigning 'admin' on employee create returns 422
        $this->postJson('/api/v1/employees', [
            'name' => 'Attempt Admin',
            'email' => 'attempt-admin@example.com',
            'password' => 'Secret123!',
            'roles' => ['admin'],
            'identity_number' => '3171999988887777',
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

        // Assigning 'admin' on employee update returns 422
        $targetUser = User::factory()->create(['email' => 'emp-target@example.com']);
        $targetUser->syncRoles(['employee']);
        $profile = EmployeeProfile::create([
            'user_id' => $targetUser->id,
            'code' => 'EMP-MRG-001',
            'identity_number' => '3171000011112222',
            'phone' => '081299998888',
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
            'roles' => ['admin'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['roles.0']);
    }

    public function test_super_admin_retains_all_merged_admin_capabilities(): void
    {
        config(['features.brand_protection' => true]);

        $superAdmin = User::factory()->create(['email' => 'sa-caps@example.com']);
        $superAdmin->syncRoles(['super-admin']);

        Sanctum::actingAs($superAdmin);

        // Payroll
        $this->getJson('/api/v1/payrolls/statistics')->assertOk();
        // Account security (lock/unlock/reset MFA)
        $this->getJson('/api/v1/account-security/users')->assertOk();
        // Audit log export / view
        $this->getJson('/api/v1/cti/audit-logs')->assertOk();
        // Profile change request review
        $this->getJson('/api/v1/profile-change-requests')->assertOk();
        // Brand protection & email breach check-any history
        $this->getJson('/api/v1/cti/brand-scans/latest')->assertOk();
        $this->getJson('/api/v1/cti/breach-checks/all/paginated')->assertOk();
        // DNS monitor & monitored domains
        $this->getJson('/api/v1/cti/dns-monitor')->assertOk();
        $this->getJson('/api/v1/cti/monitored-domains')->assertOk();
    }

    public function test_security_cannot_lock_or_reset_mfa_of_super_admin(): void
    {
        $security = User::factory()->create(['email' => 'sec-guard@example.com']);
        $security->syncRoles(['security']);

        $superAdmin = User::factory()->create(['email' => 'sa-protected@example.com']);
        $superAdmin->syncRoles(['super-admin']);

        Sanctum::actingAs($security);

        $this->postJson("/api/v1/account-security/users/{$superAdmin->id}/lock", [
            'reason' => 'Unauthorized attempt against super admin',
        ])->assertStatus(403);

        $this->postJson("/api/v1/account-security/users/{$superAdmin->id}/reset-mfa")
            ->assertStatus(403);
    }

    public function test_super_admin_without_mfa_can_login_and_access_menus_when_not_enforced(): void
    {
        config([
            'mfa.enabled' => true,
            'mfa.enforce_roles' => ['security'],
        ]);

        $superAdmin = User::factory()->create([
            'email' => 'sa-optional-mfa@example.com',
            'password' => Hash::make('Secret123!'),
        ]);
        $superAdmin->syncRoles(['super-admin']);

        $loginRes = $this->postJson('/api/v1/login', [
            'email' => 'sa-optional-mfa@example.com',
            'password' => 'Secret123!',
        ])->assertOk()
            ->assertJsonPath('data.mfa_enabled', false)
            ->assertJsonPath('data.mfa_setup_required', false);

        $token = $loginRes->json('data.token');
        $this->assertNotEmpty($token);

        app('auth')->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/roles')->assertOk();
        $this->withToken($token)->getJson('/api/v1/settings')->assertOk();
    }
}
