<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BreakGlassSuperAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        config(['mfa.enabled' => false]);
    }

    public function test_deactivated_account_cannot_login_and_tokens_are_revoked(): void
    {
        $user = User::factory()->create([
            'email' => 'redundant-admin@example.com',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $user->syncRoles(['admin']);
        $token = $user->createToken('web');

        $this->artisan('account:deactivate', ['--emails' => 'redundant-admin@example.com'])
            ->assertExitCode(0);

        $this->assertFalse((bool) $user->fresh()->is_active);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertTrue(DB::table('audit_logs')->where('event', 'account_deactivated')->exists());

        $this->postJson('/api/v1/login', [
            'email' => 'redundant-admin@example.com',
            'password' => 'Secret123!',
        ])->assertStatus(403);
    }

    public function test_break_glass_command_toggles_super_admin_status_revokes_tokens_and_logs_audit(): void
    {
        $superAdmin = User::factory()->create([
            'email' => 'superadmin@gmail.com',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);
        $superAdmin->syncRoles(['super-admin']);
        $token = $superAdmin->createToken('maintenance');

        // Missing or conflicting flags -> non-zero exit code
        $this->artisan('account:superadmin')->assertExitCode(1);
        $this->artisan('account:superadmin', ['--enable' => true, '--disable' => true])->assertExitCode(1);

        // Disable -> is_active false, token revoked, cannot login
        $this->artisan('account:superadmin', ['--disable' => true])->assertExitCode(0);
        $this->assertFalse((bool) $superAdmin->fresh()->is_active);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertTrue(DB::table('audit_logs')->where('event', 'account_deactivated')->exists());

        $this->postJson('/api/v1/login', [
            'email' => 'superadmin@gmail.com',
            'password' => 'Secret123!',
        ])->assertStatus(403);

        // Enable -> is_active true, can login again
        $this->artisan('account:superadmin', ['--enable' => true])->assertExitCode(0);
        $this->assertTrue((bool) $superAdmin->fresh()->is_active);
        $this->assertTrue(DB::table('audit_logs')->where('event', 'account_reactivated')->exists());

        $this->postJson('/api/v1/login', [
            'email' => 'superadmin@gmail.com',
            'password' => 'Secret123!',
        ])->assertOk();
    }
}
