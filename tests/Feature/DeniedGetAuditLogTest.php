<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeniedGetAuditLogTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $empA;

    private User $empB;

    private Payroll $payroll;

    private PayrollDetail $payslipB;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $store = Store::create([
            'code' => 'HO-AUD',
            'name' => 'Head Office',
            'brand' => 'PT Toys City',
            'city' => 'Bekasi',
            'type' => Store::TYPE_HEAD_OFFICE,
            'is_active' => true,
        ]);

        $this->admin = User::factory()->create(['email' => 'admin-denied@hip.co.id', 'is_active' => true]);
        $this->admin->assignRole('admin');

        $this->empA = User::factory()->create(['email' => 'emp-a@hip.co.id', 'is_active' => true]);
        $this->empA->assignRole('employee');
        $profileA = EmployeeProfile::create([
            'user_id' => $this->empA->id,
            'code' => 'EMPA001',
            'identity_number' => '3171011708950011',
            'phone' => '081200001111',
            'date_of_birth' => '1995-08-17',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. A',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $profileA->id,
            'store_id' => $store->id,
            'job_title' => 'Staff',
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2025-01-01',
            'monthly_salary' => 5000000,
        ]);

        $this->empB = User::factory()->create(['email' => 'emp-b@hip.co.id', 'is_active' => true]);
        $this->empB->assignRole('employee');
        $profileB = EmployeeProfile::create([
            'user_id' => $this->empB->id,
            'code' => 'EMPB001',
            'identity_number' => '3171011808950022',
            'phone' => '081200002222',
            'date_of_birth' => '1995-08-18',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. B',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $profileB->id,
            'store_id' => $store->id,
            'job_title' => 'Staff',
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2025-01-01',
            'monthly_salary' => 5500000,
        ]);

        $this->payroll = Payroll::create([
            'salary_month' => '2026-11-01',
            'status' => 'paid',
            'created_by' => $this->admin->id,
        ]);
        $this->payslipB = PayrollDetail::create([
            'payroll_id' => $this->payroll->id,
            'employee_id' => $profileB->id,
            'original_salary' => 5500000,
            'final_salary' => 5500000,
            'attended_days' => 22,
            'sick_days' => 0,
            'absent_days' => 0,
        ]);
    }

    public function test_employee_denied_get_on_payroll_is_logged_and_filterable(): void
    {
        Sanctum::actingAs($this->empA);

        $this->getJson("/api/v1/payrolls/{$this->payroll->id}")
            ->assertStatus(403);

        $log = DB::table('audit_logs')
            ->where('event', 'access_denied')
            ->where('response_status', 403)
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('auth', $log->category);
        $this->assertSame('GET', $log->method);
        $this->assertSame($this->empA->id, (int) $log->user_id);
        $this->assertStringContainsString("/api/v1/payrolls/{$this->payroll->id}", $log->uri);

        // Admin can view & filter it via Audit Log API
        Sanctum::actingAs($this->admin);
        $res = $this->getJson('/api/v1/cti/audit-logs?category=auth&code=403')
            ->assertOk();

        $this->assertCount(1, $res->json('data.data'));
        $this->assertSame('Access denied', $res->json('data.data.0.activity.label'));
        $this->assertSame(403, $res->json('data.data.0.request.status_code'));
    }

    public function test_unauthenticated_get_with_invalid_token_logs_401_with_null_user_and_ip(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])
            ->withHeaders(['Authorization' => 'Bearer invalid-token-xyz'])
            ->getJson('/api/v1/me')
            ->assertStatus(401);

        $log = DB::table('audit_logs')
            ->where('event', 'access_denied')
            ->where('response_status', 401)
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('auth', $log->category);
        $this->assertNull($log->user_id);
        $content = json_decode((string) $log->content, true);
        $this->assertSame('10.20.30.40', $content['ip_address'] ?? null);
    }

    public function test_successful_get_and_404_get_are_not_logged(): void
    {
        Sanctum::actingAs($this->empA);

        $this->getJson('/api/v1/me')->assertOk();
        $this->getJson('/api/v1/nonexistent-endpoint-xyz')->assertStatus(404);

        $this->assertSame(0, DB::table('audit_logs')->where('method', 'GET')->count());
    }

    public function test_repeated_denied_get_within_5_minutes_is_logged_once(): void
    {
        Sanctum::actingAs($this->empA);

        $this->getJson("/api/v1/payrolls/{$this->payroll->id}")->assertStatus(403);
        $this->getJson("/api/v1/payrolls/{$this->payroll->id}")->assertStatus(403);
        $this->getJson("/api/v1/payrolls/{$this->payroll->id}")->assertStatus(403);

        $this->assertSame(
            1,
            DB::table('audit_logs')
                ->where('event', 'access_denied')
                ->where('user_id', $this->empA->id)
                ->where('response_status', 403)
                ->count()
        );
    }

    public function test_sensitive_query_string_parameters_are_stripped_from_logged_uri(): void
    {
        $this->withHeaders(['Authorization' => 'Bearer bad-token'])
            ->getJson('/api/v1/me?token=supersecret123&password=myPass99&signature=hmac_abc&page=2')
            ->assertStatus(401);

        $log = DB::table('audit_logs')->where('event', 'access_denied')->first();
        $this->assertNotNull($log);
        $this->assertStringNotContainsString('supersecret123', $log->uri);
        $this->assertStringNotContainsString('myPass99', $log->uri);
        $this->assertStringNotContainsString('hmac_abc', $log->uri);
        $this->assertStringNotContainsString('token=', $log->uri);
        $this->assertStringNotContainsString('password=', $log->uri);
        $this->assertStringNotContainsString('signature=', $log->uri);
        $this->assertStringContainsString('page=2', $log->uri);
        $this->assertStringNotContainsString('supersecret123', (string) $log->content);
    }

    public function test_scoped_404_idor_on_other_payslip_show_is_logged_without_changing_404_response(): void
    {
        Sanctum::actingAs($this->empA);

        $this->getJson("/api/v1/my-payslips/{$this->payslipB->id}")
            ->assertStatus(404);

        $log = DB::table('audit_logs')
            ->where('event', 'access_denied')
            ->where('response_status', 404)
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('auth', $log->category);
        $this->assertSame('GET', $log->method);
        $this->assertSame($this->empA->id, (int) $log->user_id);
        $this->assertStringContainsString("/api/v1/my-payslips/{$this->payslipB->id}", $log->uri);

        $content = json_decode((string) $log->content, true);
        $this->assertSame('resource belongs to another user', $content['mfa_meta']['detail'] ?? null);
        // Must not leak victim email or salary in audit metadata
        $this->assertStringNotContainsString('emp-b@hip.co.id', (string) $log->content);
        $this->assertStringNotContainsString('5500000', (string) $log->content);
    }

    public function test_nonexistent_payslip_id_returns_404_and_is_not_logged(): void
    {
        Sanctum::actingAs($this->empA);

        $this->getJson('/api/v1/my-payslips/999999')->assertStatus(404);
        $this->get("/api/v1/my-payslips/999999/download")->assertStatus(404);

        $this->assertSame(0, DB::table('audit_logs')->where('event', 'access_denied')->count());
    }

    public function test_scoped_404_idor_on_other_payslip_download_is_logged_and_deduplicated(): void
    {
        Sanctum::actingAs($this->empA);

        $this->get("/api/v1/my-payslips/{$this->payslipB->id}/download")->assertStatus(404);
        $this->get("/api/v1/my-payslips/{$this->payslipB->id}/download")->assertStatus(404);

        $logs = DB::table('audit_logs')
            ->where('event', 'access_denied')
            ->where('response_status', 404)
            ->where('uri', 'like', "%/my-payslips/{$this->payslipB->id}/download%")
            ->get();

        $this->assertCount(1, $logs);
        $content = json_decode((string) $logs[0]->content, true);
        $this->assertSame('resource belongs to another user', $content['mfa_meta']['detail'] ?? null);
    }

    public function test_scoped_404_idor_on_other_notification_is_logged_while_missing_id_is_not(): void
    {
        $notifId = (string) \Illuminate\Support\Str::uuid();
        DB::table('notifications')->insert([
            'id' => $notifId,
            'type' => 'App\\Notifications\\TestNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $this->empB->id,
            'data' => json_encode(['message' => 'Private B']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->empA);

        // Non-existent notification -> 404, not logged
        $missingId = (string) \Illuminate\Support\Str::uuid();
        $this->patchJson("/api/v1/notifications/{$missingId}/read")->assertStatus(404);
        $this->assertSame(0, DB::table('audit_logs')->where('event', 'access_denied')->count());

        // Another user's notification -> 404, logged once (dedup on repeat)
        $this->patchJson("/api/v1/notifications/{$notifId}/read")->assertStatus(404);
        $this->patchJson("/api/v1/notifications/{$notifId}/read")->assertStatus(404);

        $logs = DB::table('audit_logs')
            ->where('event', 'access_denied')
            ->where('response_status', 404)
            ->get();

        $this->assertCount(1, $logs);
        $this->assertSame('auth', $logs[0]->category);
        $this->assertSame($this->empA->id, (int) $logs[0]->user_id);
        $content = json_decode((string) $logs[0]->content, true);
        $this->assertSame('resource belongs to another user', $content['mfa_meta']['detail'] ?? null);
    }
}
