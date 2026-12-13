<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class LoginLockoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->withoutMiddleware(ThrottleRequests::class);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        config([
            'mfa.enabled' => false,
            'auth.login_lockout.max_attempts' => 5,
            'auth.login_lockout.decay_minutes' => 15,
            'auth.login_lockout.lockout_minutes' => 15,
        ]);
    }

    public function test_five_failed_logins_lock_account_for_15_minutes_and_unlock_after_expiry(): void
    {
        $user = User::factory()->create([
            'email' => 'lockout-user@example.com',
            'password' => Hash::make('CorrectPass123!'),
            'is_active' => true,
        ]);
        $user->syncRoles(['admin']);

        // First 4 failed attempts -> 401
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/v1/login', [
                'email' => 'lockout-user@example.com',
                'password' => 'WrongPass999',
            ])->assertStatus(401);
        }

        // 5th failed attempt triggers temporary lockout -> 429
        $this->postJson('/api/v1/login', [
            'email' => 'lockout-user@example.com',
            'password' => 'WrongPass999',
        ])->assertStatus(429)
            ->assertJsonPath('message', 'Too many failed login attempts. Please try again in 15 minutes.');

        $this->assertTrue(
            DB::table('audit_logs')
                ->where('event', 'account_temporarily_locked')
                ->exists()
        );

        // 6th attempt EVEN WITH CORRECT PASSWORD must be rejected while locked
        $this->postJson('/api/v1/login', [
            'email' => 'lockout-user@example.com',
            'password' => 'CorrectPass123!',
        ])->assertStatus(429)
            ->assertJsonPath('data.locked', true);

        // After 16 minutes (time travel), user can login again
        $this->travel(16)->minutes();

        $this->postJson('/api/v1/login', [
            'email' => 'lockout-user@example.com',
            'password' => 'CorrectPass123!',
        ])->assertOk()
            ->assertJsonPath('data.email', 'lockout-user@example.com');
    }

    public function test_unregistered_email_receives_identical_lockout_response_without_enumeration(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/v1/login', [
                'email' => 'nobody-here@example.com',
                'password' => 'WrongPass999',
            ])->assertStatus(401);
        }

        $this->postJson('/api/v1/login', [
            'email' => 'nobody-here@example.com',
            'password' => 'WrongPass999',
        ])->assertStatus(429)
            ->assertJsonPath('message', 'Too many failed login attempts. Please try again in 15 minutes.');

        $this->postJson('/api/v1/login', [
            'email' => 'nobody-here@example.com',
            'password' => 'Anything123!',
        ])->assertStatus(429)
            ->assertJsonPath('data.locked', true);
    }
}
