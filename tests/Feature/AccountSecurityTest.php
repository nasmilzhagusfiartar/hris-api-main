<?php

namespace Tests\Feature;

use App\Models\BankInformation;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Store $headOffice;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->headOffice = Store::firstOrCreate(
            ['code' => 'HO-SEC'],
            [
                'name' => 'Head Office',
                'brand' => 'HIP',
                'city' => 'Jakarta',
                'type' => Store::TYPE_HEAD_OFFICE,
                'is_active' => true,
            ]
        );
    }

    private function makeUserWithRole(string $role, bool $withMfa = true, bool $withProfile = false): User
    {
        $n = $this->seq++;
        $user = User::factory()->create([
            'name' => ucfirst($role)." User {$n}",
            'email' => "{$role}-sec-{$n}@example.com",
            'password' => Hash::make('InitPass123'),
            'is_active' => true,
        ]);
        $user->syncRoles([$role]);

        if ($withMfa) {
            $user->forceFill([
                'mfa_secret' => 'JBSWY3DPEHPK3PXP',
                'mfa_enabled_at' => now(),
                'mfa_recovery_codes' => [Hash::make('ABCD-1234')],
            ])->save();
        }

        if ($withProfile) {
            $profile = EmployeeProfile::create([
                'user_id' => $user->id,
                'code' => 'EMP-SEC-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
                'identity_number' => '317100000000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
                'phone' => '08120000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
                'date_of_birth' => '1994-05-01',
                'gender' => 'male',
                'place_of_birth' => 'Jakarta',
                'address' => 'Jl. Security',
                'city' => 'Jakarta',
                'postal_code' => '10110',
            ]);

            JobInformation::create([
                'employee_id' => $profile->id,
                'job_title' => 'Staff',
                'store_id' => $this->headOffice->id,
                'years_experience' => 2,
                'status' => 'active',
                'employment_type' => 'full_time',
                'work_location' => 'office',
                'start_date' => '2024-01-01',
                'monthly_salary' => 7500000,
                'skill_level' => 'intermediate',
            ]);

            BankInformation::create([
                'employee_id' => $profile->id,
                'bank_name' => 'bca',
                'account_number' => '123456'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
                'account_holder_name' => $user->name,
            ]);
        }

        return $user->fresh(['roles', 'employeeProfile.jobInformation']);
    }

    public function test_lock_revokes_tokens_blocks_login_preserves_hr_and_payroll_and_logs_audit(): void
    {
        $security = $this->makeUserWithRole('security');
        $target = $this->makeUserWithRole('employee', true, true);

        // Create payroll record for target
        $payroll = Payroll::create([
            'salary_month' => now()->startOfMonth()->toDateString(),
            'status' => 'draft',
            'total_employees' => 1,
            'total_amount' => 7500000,
        ]);
        $payrollDetail = PayrollDetail::create([
            'payroll_id' => $payroll->id,
            'employee_id' => $target->employeeProfile->id,
            'original_salary' => 7500000,
            'final_salary' => 7500000,
            'attended_days' => 20,
            'sick_days' => 0,
            'absent_days' => 0,
            'notes' => 'Normal',
        ]);

        // Target has active tokens
        $t1 = $target->createToken('web');
        $t2 = $target->createToken('mobile');

        Sanctum::actingAs($security);

        // List excludes sensitive HR/payroll data
        $listRes = $this->getJson('/api/v1/account-security/users')->assertStatus(200);
        $firstRow = collect($listRes->json('data.data'))->firstWhere('id', $target->id);
        $this->assertNotNull($firstRow);
        $this->assertArrayNotHasKey('identity_number', $firstRow);
        $this->assertArrayNotHasKey('monthly_salary', $firstRow);
        $this->assertArrayNotHasKey('account_number', $firstRow);

        // Reason < 10 chars -> 422
        $this->postJson("/api/v1/account-security/users/{$target->id}/lock", [
            'reason' => 'short',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        // Valid lock -> 200
        $this->postJson("/api/v1/account-security/users/{$target->id}/lock", [
            'reason' => 'Suspected credential compromise from phishing alert',
        ])->assertStatus(200)
            ->assertJsonPath('data.is_locked', true);

        // All target tokens revoked
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $t1->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $t2->accessToken->id]);

        // HR employment status, is_active, and payroll remain untouched
        $target->refresh();
        $this->assertTrue($target->is_active);
        $this->assertSame('active', $target->employeeProfile->jobInformation->fresh()->status);
        $this->assertEquals(7500000, (int) $payrollDetail->fresh()->final_salary);

        // Audit log account_locked recorded
        $this->assertTrue(DB::table('audit_logs')->where('event', 'account_locked')->exists());

        // Target login is blocked with exact message and audit log login_blocked_locked_account
        $this->postJson('/api/v1/login', [
            'email' => $target->email,
            'password' => 'InitPass123',
        ])->assertStatus(403)
            ->assertJsonPath('message', 'Your account has been locked. Please contact IT Security.');

        $this->assertTrue(DB::table('audit_logs')->where('event', 'login_blocked_locked_account')->exists());
    }

    public function test_unlock_with_must_change_password_and_reset_mfa_enforces_password_change(): void
    {
        $security = $this->makeUserWithRole('security');
        $target = $this->makeUserWithRole('employee', true, true);

        // Lock first
        Sanctum::actingAs($security);
        $this->postJson("/api/v1/account-security/users/{$target->id}/lock", [
            'reason' => 'Device stolen during store exhibition event',
        ])->assertStatus(200);

        // Unlock with require_password_change + reset_mfa
        $this->postJson("/api/v1/account-security/users/{$target->id}/unlock", [
            'require_password_change' => true,
            'reset_mfa' => true,
            'reason' => 'Verified identity with employee',
        ])->assertStatus(200)
            ->assertJsonPath('data.is_locked', false)
            ->assertJsonPath('data.must_change_password', true)
            ->assertJsonPath('data.mfa_enabled', false);

        $target->refresh();
        $this->assertFalse($target->isLocked());
        $this->assertTrue($target->must_change_password);
        $this->assertNull($target->mfa_secret);
        $this->assertNull($target->mfa_enabled_at);
        $this->assertNull($target->mfa_recovery_codes);

        // Audit logs & in-app notification created
        $this->assertTrue(DB::table('audit_logs')->where('event', 'account_unlocked')->exists());
        $this->assertTrue(DB::table('audit_logs')->where('event', 'mfa_reset_by_admin')->exists());
        $this->assertGreaterThanOrEqual(1, $target->notifications()->count());

        // Login succeeds (MFA was reset) and returns must_change_password = true
        $loginRes = $this->postJson('/api/v1/login', [
            'email' => $target->email,
            'password' => 'InitPass123',
        ])->assertStatus(200)
            ->assertJsonPath('data.must_change_password', true);

        $token = $loginRes->json('data.token');
        app('auth')->forgetGuards();

        // Accessing other protected endpoints is blocked (403) until password is changed
        $this->withToken($token)->getJson('/api/v1/my-profile')->assertStatus(403);
        $this->withToken($token)->getJson('/api/v1/projects')->assertStatus(403);

        // Changing password succeeds and clears must_change_password
        $this->withToken($token)->postJson('/api/v1/settings/change-password', [
            'current_password' => 'InitPass123',
            'new_password' => 'RecoveredPass789',
            'new_password_confirmation' => 'RecoveredPass789',
        ])->assertStatus(200);

        $this->assertFalse($target->fresh()->must_change_password);

        // Now protected endpoints succeed
        $this->withToken($token)->getJson('/api/v1/my-profile')->assertStatus(200);
    }

    public function test_actor_target_permission_matrix_and_self_lock_prevention(): void
    {
        $unauthorizedRoles = ['employee', 'manager', 'hr', 'finance'];
        $sampleTarget = $this->makeUserWithRole('employee');

        // Unauthorized roles get 403 on all account-security endpoints
        foreach ($unauthorizedRoles as $role) {
            $actor = $this->makeUserWithRole($role);
            Sanctum::actingAs($actor);
            $this->getJson('/api/v1/account-security/users')->assertStatus(403);
            $this->postJson("/api/v1/account-security/users/{$sampleTarget->id}/lock", [
                'reason' => 'Unauthorized attempt test reason',
            ])->assertStatus(403);
            $this->postJson("/api/v1/account-security/users/{$sampleTarget->id}/reset-mfa")->assertStatus(403);
        }

        $security = $this->makeUserWithRole('security');
        $superAdmin = $this->makeUserWithRole('super-admin');

        // Self-lock -> 422 for security and super-admin
        foreach ([$security, $superAdmin] as $actor) {
            Sanctum::actingAs($actor);
            $this->postJson("/api/v1/account-security/users/{$actor->id}/lock", [
                'reason' => 'Self lock should always be rejected',
            ])->assertStatus(422);
        }

        // Security CANNOT lock/unlock/reset-mfa Super Admin -> 403
        $targetSuperAdmin = $this->makeUserWithRole('super-admin');

        Sanctum::actingAs($security);
        $this->postJson("/api/v1/account-security/users/{$targetSuperAdmin->id}/lock", [
            'reason' => 'Attempt to lock privileged account',
        ])->assertStatus(403);
        $this->postJson("/api/v1/account-security/users/{$targetSuperAdmin->id}/reset-mfa")
            ->assertStatus(403);

        // Security CAN lock, unlock, and reset MFA for non-super-admin roles (employee, manager, hr, finance, security)
        $nonPrivilegedRoles = ['employee', 'manager', 'hr', 'finance', 'security'];
        Sanctum::actingAs($security);
        foreach ($nonPrivilegedRoles as $targetRole) {
            $target = $this->makeUserWithRole($targetRole);

            // Standalone Reset MFA -> 200
            $this->postJson("/api/v1/account-security/users/{$target->id}/reset-mfa", [
                'reason' => 'Lost phone',
            ])->assertStatus(200);
            $this->assertNull($target->fresh()->mfa_secret);

            // Lock -> 200
            $this->postJson("/api/v1/account-security/users/{$target->id}/lock", [
                'reason' => 'Incident response test lock reason',
            ])->assertStatus(200);

            // Unlock -> 200
            $this->postJson("/api/v1/account-security/users/{$target->id}/unlock", [
                'require_password_change' => false,
            ])->assertStatus(200);
        }

        // Super Admin CAN lock, unlock, and reset MFA for ALL other roles including another Super Admin
        Sanctum::actingAs($superAdmin);
        $this->postJson("/api/v1/account-security/users/{$targetSuperAdmin->id}/reset-mfa", [
            'reason' => 'Super admin emergency reset',
        ])->assertStatus(200);
        $this->assertNull($targetSuperAdmin->fresh()->mfa_secret);

        $this->postJson("/api/v1/account-security/users/{$targetSuperAdmin->id}/lock", [
            'reason' => 'Super admin incident lock test',
        ])->assertStatus(200);

        $this->postJson("/api/v1/account-security/users/{$targetSuperAdmin->id}/unlock", [
            'require_password_change' => false,
        ])->assertStatus(200);
    }

    public function test_account_security_hides_deleted_employees_inactive_by_default_and_hidden_roles(): void
    {
        $admin = $this->makeUserWithRole('admin');
        $superAdmin = $this->makeUserWithRole('super-admin');
        $security = $this->makeUserWithRole('security');
        $activeEmp = $this->makeUserWithRole('employee', false, true);
        $deletedEmp = $this->makeUserWithRole('employee', false, true);
        $inactiveEmp = $this->makeUserWithRole('employee', false, false);
        $inactiveEmp->forceFill(['is_active' => false])->save();

        // Delete employee -> soft-deletes employeeProfile & user
        Sanctum::actingAs($admin);
        $this->deleteJson("/api/v1/employees/{$deletedEmp->employeeProfile->id}")
            ->assertOk();

        $this->assertSoftDeleted('users', ['id' => $deletedEmp->id]);

        // Deleted employee cannot login
        $this->postJson('/api/v1/login', [
            'email' => $deletedEmp->email,
            'password' => 'InitPass123',
        ])->assertStatus(401);

        // Default list: shows active employee & admin, hides deleted employee, inactive user, super-admin, security
        $defaultRes = $this->getJson('/api/v1/account-security/users?row_per_page=100')->assertOk();
        $defaultEmails = collect($defaultRes->json('data.data'))->pluck('email')->all();

        $this->assertContains($activeEmp->email, $defaultEmails);
        $this->assertNotContains($deletedEmp->email, $defaultEmails);
        $this->assertNotContains($inactiveEmp->email, $defaultEmails);
        $this->assertNotContains($superAdmin->email, $defaultEmails);
        $this->assertNotContains($security->email, $defaultEmails);

        // Inactive filter: shows inactive user, still hides deleted employee, active employee, super-admin, security
        $inactiveRes = $this->getJson('/api/v1/account-security/users?status=inactive&row_per_page=100')->assertOk();
        $inactiveEmails = collect($inactiveRes->json('data.data'))->pluck('email')->all();

        $this->assertContains($inactiveEmp->email, $inactiveEmails);
        $this->assertNotContains($deletedEmp->email, $inactiveEmails);
        $this->assertNotContains($activeEmp->email, $inactiveEmails);
        $this->assertNotContains($superAdmin->email, $inactiveEmails);
        $this->assertNotContains($security->email, $inactiveEmails);

        // Even super-admin cannot see super-admin or security in Account Security list
        Sanctum::actingAs($superAdmin);
        $saRes = $this->getJson('/api/v1/account-security/users?row_per_page=100')->assertOk();
        $saEmails = collect($saRes->json('data.data'))->pluck('email')->all();
        $this->assertNotContains($superAdmin->email, $saEmails);
        $this->assertNotContains($security->email, $saEmails);
    }
}
