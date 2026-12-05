<?php

namespace Tests\Feature;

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

class ChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_change_password_validation_errors_session_revocation_and_audit_log(): void
    {
        $oldPassword = 'OldPassword123';
        $newPassword = 'NewPassword456';

        $user = User::factory()->create([
            'password' => Hash::make($oldPassword),
            'is_active' => true,
        ]);
        $user->syncRoles(['employee']);

        // Create two real Sanctum tokens: one current session, one other device session
        $currentToken = $user->createToken('current-device');
        $otherToken = $user->createToken('other-device');

        // 1. Confirmation mismatch -> 422
        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/settings/change-password', [
                'current_password' => $oldPassword,
                'new_password' => $newPassword,
                'new_password_confirmation' => 'DifferentPass789',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['new_password']);

        // 2. Wrong current password -> 422
        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/settings/change-password', [
                'current_password' => 'WrongPassword999',
                'new_password' => $newPassword,
                'new_password_confirmation' => $newPassword,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);

        // 3. Weak password (no uppercase/number) -> 422
        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/settings/change-password', [
                'current_password' => $oldPassword,
                'new_password' => 'weakpass',
                'new_password_confirmation' => 'weakpass',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['new_password']);

        // 4. New password same as current -> 422
        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/settings/change-password', [
                'current_password' => $oldPassword,
                'new_password' => $oldPassword,
                'new_password_confirmation' => $oldPassword,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['new_password']);

        // 5. Success -> 200, other tokens revoked, current token kept, audit log recorded without plaintext password
        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/settings/change-password', [
                'current_password' => $oldPassword,
                'new_password' => $newPassword,
                'new_password_confirmation' => $newPassword,
            ])
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertTrue(Hash::check($newPassword, $user->fresh()->password));
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $currentToken->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherToken->accessToken->id]);

        $auditRow = DB::table('audit_logs')->where('event', 'password_changed')->latest('id')->first();
        $this->assertNotNull($auditRow);
        $serialized = json_encode($auditRow);
        $this->assertStringNotContainsString($oldPassword, (string) $serialized);
        $this->assertStringNotContainsString($newPassword, (string) $serialized);
    }

    public function test_change_password_works_for_all_roles_including_pending_mfa_enrollment(): void
    {
        $roles = ['employee', 'manager', 'hr', 'finance', 'security', 'admin', 'super-admin'];

        foreach ($roles as $role) {
            $oldPwd = 'StartPass123';
            $newPwd = 'UpdatedPass456';

            $user = User::factory()->create([
                'email' => "cp-{$role}@example.com",
                'password' => Hash::make($oldPwd),
                'is_active' => true,
            ]);
            $user->syncRoles([$role]);

            // Note: admin/super-admin/security/hr/finance/manager without MFA enabled have mfa_setup_required=true
            Sanctum::actingAs($user);

            // Confirm mismatch -> 422
            $this->postJson('/api/v1/settings/change-password', [
                'current_password' => $oldPwd,
                'new_password' => $newPwd,
                'new_password_confirmation' => 'MismatchPass789',
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['new_password']);

            // Wrong current password -> 422
            $this->postJson('/api/v1/settings/change-password', [
                'current_password' => 'WrongCurrent999',
                'new_password' => $newPwd,
                'new_password_confirmation' => $newPwd,
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['current_password']);

            // Valid change -> 200
            $this->postJson('/api/v1/settings/change-password', [
                'current_password' => $oldPwd,
                'new_password' => $newPwd,
                'new_password_confirmation' => $newPwd,
            ])->assertStatus(200);

            $this->assertTrue(Hash::check($newPwd, $user->fresh()->password));
        }
    }
}
