<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MfaSelfServiceAllRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_can_enable_regenerate_and_disable_mfa_with_audit_logs_and_no_secret_leak(): void
    {
        config()->set('mfa.enabled', true);
        config()->set('mfa.enforce_roles', ['super-admin', 'admin', 'security']);

        Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'sanctum']);

        $employee = User::factory()->create([
            'password' => Hash::make('MySecretPass123!'),
        ]);
        $employee->assignRole('employee');

        // 1. Setup MFA
        $setupRes = $this->actingAs($employee, 'sanctum')->postJson('/api/v1/mfa/setup');
        $setupRes->assertStatus(200);
        $secret = $setupRes->json('data.secret');
        $this->assertNotEmpty($secret);

        // 2. Enable MFA with valid TOTP
        $g2fa = new Google2FA;
        $totp = $g2fa->getCurrentOtp($secret);

        $enableRes = $this->actingAs($employee, 'sanctum')
            ->postJson('/api/v1/mfa/enable', ['code' => $totp]);
        $enableRes->assertStatus(200);
        $codes = $enableRes->json('data.recovery_codes');
        $this->assertCount(8, $codes);

        // 3. Regenerate recovery codes
        $regenRes = $this->actingAs($employee, 'sanctum')
            ->postJson('/api/v1/mfa/recovery-codes/regenerate', [
                'password' => 'MySecretPass123!',
                'code' => $g2fa->getCurrentOtp($secret),
            ]);
        $regenRes->assertStatus(200);
        $newCodes = $regenRes->json('data.recovery_codes');
        $this->assertCount(8, $newCodes);

        // 4. Disable MFA (allowed for non-enforced employee role)
        $disableRes = $this->actingAs($employee, 'sanctum')
            ->postJson('/api/v1/mfa/disable', [
                'password' => 'MySecretPass123!',
                'code' => $g2fa->getCurrentOtp($secret),
            ]);
        $disableRes->assertStatus(200);
        $this->assertFalse($employee->fresh()->hasMfaEnabled());

        // 5. Verify audit_logs recorded all 3 events without storing secret or recovery codes
        $events = DB::table('audit_logs')
            ->where('user_id', $employee->id)
            ->pluck('event')
            ->all();

        $this->assertContains('mfa_enabled', $events);
        $this->assertContains('recovery_codes_regenerated', $events);
        $this->assertContains('mfa_disabled', $events);

        $allContents = DB::table('audit_logs')
            ->where('user_id', $employee->id)
            ->pluck('content')
            ->implode(' ');
        $this->assertStringNotContainsString($secret, $allContents);
        $this->assertStringNotContainsString($codes[0], $allContents);
        $this->assertStringNotContainsString($newCodes[0], $allContents);
    }

    public function test_enforced_role_cannot_disable_mfa(): void
    {
        config()->set('mfa.enabled', true);
        config()->set('mfa.enforce_roles', ['super-admin', 'admin', 'security']);

        Role::firstOrCreate(['name' => 'security', 'guard_name' => 'sanctum']);

        $secUser = User::factory()->create([
            'password' => Hash::make('SecPass123!'),
        ]);
        $secUser->assignRole('security');

        $setupRes = $this->actingAs($secUser, 'sanctum')->postJson('/api/v1/mfa/setup');
        $setupRes->assertStatus(200);
        $secret = $setupRes->json('data.secret');

        $g2fa = new Google2FA;
        $this->actingAs($secUser, 'sanctum')
            ->postJson('/api/v1/mfa/enable', ['code' => $g2fa->getCurrentOtp($secret)])
            ->assertStatus(200);

        $disableRes = $this->actingAs($secUser, 'sanctum')
            ->postJson('/api/v1/mfa/disable', [
                'password' => 'SecPass123!',
                'code' => $g2fa->getCurrentOtp($secret),
            ]);
        $disableRes->assertStatus(403);
        $this->assertTrue($secUser->fresh()->hasMfaEnabled());
    }
}
