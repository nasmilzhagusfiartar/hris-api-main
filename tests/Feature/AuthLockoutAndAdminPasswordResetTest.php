<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthLockoutAndAdminPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_login_lockout_returns_retry_after_and_successful_login_records_last_login(): void
    {
        $user = User::factory()->create([
            'email' => 'lock.test@hip.co.id',
            'password' => Hash::make('CorrectPass123!'),
            'is_active' => true,
        ]);
        $user->assignRole('employee');

        // Trigger 5 failed attempts (config default = 5)
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/login', [
                'email' => 'lock.test@hip.co.id',
                'password' => 'WrongPass123!',
            ])->assertStatus(401);
        }

        $lockedRes = $this->postJson('/api/v1/login', [
            'email' => 'lock.test@hip.co.id',
            'password' => 'WrongPass123!',
        ]);
        $lockedRes->assertStatus(429);
        $this->assertGreaterThan(0, (int) $lockedRes->json('data.retry_after'));
        $this->assertNotNull($lockedRes->headers->get('Retry-After'));

        // Subsequent attempt while locked also returns 429 with retry_after (body or Retry-After header)
        $stillLocked = $this->postJson('/api/v1/login', [
            'email' => 'lock.test@hip.co.id',
            'password' => 'CorrectPass123!',
        ]);
        $stillLocked->assertStatus(429);
        $retryAfterSec = (int) ($stillLocked->json('data.retry_after') ?: $stillLocked->headers->get('Retry-After'));
        $this->assertGreaterThan(0, $retryAfterSec);
    }

    public function test_successful_login_records_last_login_and_account_security_uses_users_columns(): void
    {
        $okUser = User::factory()->create([
            'email' => 'ok.user@hip.co.id',
            'password' => Hash::make('CorrectPass123!'),
            'is_active' => true,
            'last_login_at' => null,
            'last_login_ip' => null,
        ]);
        $okUser->assignRole('employee');

        $this->postJson('/api/v1/login', [
            'email' => 'ok.user@hip.co.id',
            'password' => 'CorrectPass123!',
        ])->assertStatus(200);

        $okUser->refresh();
        $this->assertNotNull($okUser->last_login_at);
        $this->assertNotEmpty($okUser->last_login_ip);

        // Account Security list returns last_login_at and last_login_ip from users table
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $listRes = $this->getJson('/api/v1/account-security/users?search=ok.user@hip.co.id');
        $listRes->assertStatus(200);
        $item = $listRes->json('data.data.0');
        $this->assertNotNull($item['last_login_at']);
        $this->assertSame($okUser->last_login_ip, $item['last_login_ip']);
    }

    public function test_admin_can_reset_password_revokes_tokens_logs_without_secret_and_blocks_self_or_hidden_roles(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $target = User::factory()->create([
            'email' => 'target.emp@hip.co.id',
            'password' => Hash::make('OldPassword123!'),
            'is_active' => true,
            'must_change_password' => false,
        ]);
        $target->assignRole('employee');
        $target->createToken('existing_session');
        $this->assertSame(1, $target->tokens()->count());

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole('super-admin');

        Sanctum::actingAs($admin);

        // Cannot reset own password
        $this->postJson("/api/v1/account-security/users/{$admin->id}/reset-password")
            ->assertStatus(422);

        // Cannot reset hidden role super-admin
        $this->postJson("/api/v1/account-security/users/{$superAdmin->id}/reset-password")
            ->assertStatus(403);

        // Reset target employee password
        $res = $this->postJson("/api/v1/account-security/users/{$target->id}/reset-password");
        $res->assertStatus(200);
        $tempPassword = (string) $res->json('data.temporary_password');
        $this->assertGreaterThanOrEqual(12, strlen($tempPassword));

        $target->refresh();
        $this->assertTrue((bool) $target->must_change_password);
        $this->assertTrue(Hash::check($tempPassword, $target->password));
        $this->assertSame(0, $target->tokens()->count());

        // Audit log recorded WITHOUT storing password
        $log = DB::table('audit_logs')
            ->where('event', 'password_reset_by_admin')
            ->where('user_id', $admin->id)
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('auth', $log->category);
        $this->assertStringNotContainsString($tempPassword, (string) $log->content);

        // Non-admin role cannot call reset-password
        $hr = User::factory()->create(['is_active' => true]);
        $hr->assignRole('hr');
        Sanctum::actingAs($hr);
        $this->postJson("/api/v1/account-security/users/{$target->id}/reset-password")
            ->assertStatus(403);
    }
}
