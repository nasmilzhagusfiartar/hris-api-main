<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuditLogRedactionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_login_password_change_mfa_and_employee_update_never_leak_secrets_in_audit_logs(): void
    {
        $rawPassword = 'SuperSecretLoginPass#99';
        $newPassword = 'BrandNewPassword#88';
        $rawOtp = '654321';
        $rawMfaToken = 'mfa-secret-token-xyz-123';
        $rawRecoveryCode = 'RECOV-9988-7766';
        $rawNik = '3174091234567890';
        $rawNpwp = '3174091234567890';
        $rawBpjsHealth = '0001234567890';
        $rawBpjsEmp = '1900123456789';
        $rawAccount = '12345678901234';

        $hr = User::factory()->create([
            'email' => 'hr.redact@example.com',
            'password' => Hash::make($rawPassword),
            'is_active' => true,
        ]);
        $hr->syncRoles(['hr']);

        // 1. Login request
        $this->withHeaders([
            'Authorization' => 'Bearer secret-bearer-header-token',
            'Cookie' => 'session=secret-cookie-value',
        ])->postJson('/api/v1/login', [
            'email' => 'hr.redact@example.com',
            'password' => $rawPassword,
        ])->assertOk();

        // 2. Password change via profile update (PUT /api/v1/me)
        $this->actingAs($hr, 'sanctum')->putJson('/api/v1/me', [
            'name' => 'HR Redact Updated',
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])->assertOk();

        // 3. MFA verification attempt (with OTP, mfa_token, recovery_code)
        $this->postJson('/api/v1/login/mfa-verify', [
            'mfa_token' => $rawMfaToken,
            'code' => $rawOtp,
            'recovery_code' => $rawRecoveryCode,
        ]);

        // 4. Employee update with NIK, NPWP, BPJS, account_number & password
        $empUser = User::factory()->create(['is_active' => true]);
        $empUser->syncRoles(['employee']);
        $empProfile = EmployeeProfile::create([
            'user_id' => $empUser->id,
            'code' => 'EMP-RED-01',
            'identity_number' => '3174000000000001',
            'phone' => '081200000001',
            'date_of_birth' => '1995-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);

        $this->actingAs($hr, 'sanctum')->putJson("/api/v1/employees/{$empProfile->id}", [
            'phone' => '081200009999',
            'password' => 'EmpSecretPass#77',
            'identity_number' => $rawNik,
            'npwp' => $rawNpwp,
            'bpjs_health_number' => $rawBpjsHealth,
            'bpjs_employment_number' => $rawBpjsEmp,
            'account_number' => $rawAccount,
        ]);

        $allContents = DB::table('audit_logs')->pluck('content')->implode("\n");
        $this->assertNotEmpty($allContents);

        // Secrets & headers must NEVER appear in plain text
        foreach ([
            $rawPassword,
            $newPassword,
            'EmpSecretPass#77',
            $rawOtp,
            $rawMfaToken,
            $rawRecoveryCode,
            'secret-bearer-header-token',
            'secret-cookie-value',
            $rawNik,
            $rawBpjsHealth,
            $rawBpjsEmp,
            $rawAccount,
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $allContents, "Audit log leaked sensitive value: {$forbidden}");
        }

        // Verify [REDACTED] marker is present for sensitive fields
        $this->assertStringContainsString('[REDACTED]', $allContents);

        // Verify routine GET requests are NOT recorded by RecordAuditLog middleware
        $countBeforeGet = DB::table('audit_logs')->count();
        $this->actingAs($hr, 'sanctum')->getJson('/api/v1/employees/all/paginated?row_per_page=10')->assertOk();
        $this->assertSame($countBeforeGet, DB::table('audit_logs')->count());
    }
}
