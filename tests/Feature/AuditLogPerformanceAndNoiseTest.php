<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuditLogPerformanceAndNoiseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_clock_in_out_logout_and_notification_read_do_not_create_audit_logs(): void
    {
        $store = Store::create([
            'code' => 'NOISE-1',
            'name' => 'Noise Store',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ]);

        $emp = User::factory()->create(['email' => 'emp-noise@example.com']);
        $emp->syncRoles(['employee']);
        $profile = EmployeeProfile::create([
            'user_id' => $emp->id,
            'code' => 'EMP-NS-01',
            'identity_number' => '3171888800001111',
            'phone' => '081288881111',
            'date_of_birth' => '1995-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Noise',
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
            'work_location' => 'store',
            'start_date' => '2025-01-01',
            'monthly_salary' => 5000000,
            'skill_level' => 'intermediate',
        ]);

        Sanctum::actingAs($emp);
        $beforeCount = DB::table('audit_logs')->count();

        // Clock in & clock out
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->post('/api/v1/attendances/check-in', [
            'check_in_lat' => -6.2,
            'check_in_long' => 106.8,
            'photo' => \Illuminate\Http\UploadedFile::fake()->image('in.jpg', 320, 240),
        ], ['Accept' => 'application/json'])->assertStatus(201);
        $this->post('/api/v1/attendances/check-out', [
            'check_out_lat' => -6.2,
            'check_out_long' => 106.8,
            'photo' => \Illuminate\Http\UploadedFile::fake()->image('out.jpg', 320, 240),
        ], ['Accept' => 'application/json'])->assertOk();

        // Mark all notifications read
        $this->patchJson('/api/v1/notifications/read-all')->assertOk();

        // Logout
        $this->postJson('/api/v1/logout')->assertOk();

        $this->assertSame($beforeCount, DB::table('audit_logs')->count());

        // Failed login still creates an audit log
        $this->postJson('/api/v1/login', [
            'email' => 'emp-noise@example.com',
            'password' => 'wrong-password-123',
        ])->assertStatus(401);

        $this->assertGreaterThan($beforeCount, DB::table('audit_logs')->where('event', 'failed_login')->count());
        $afterFailedCount = DB::table('audit_logs')->count();

        // Update by admin still creates an audit log
        $admin = User::factory()->create(['email' => 'admin-noise@example.com']);
        $admin->syncRoles(['admin']);
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/stores/{$store->id}", [
            'code' => $store->code,
            'name' => 'Noise Store Updated',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
        ])->assertOk();

        $this->assertGreaterThan($afterFailedCount, DB::table('audit_logs')->count());
    }

    public function test_default_query_returns_last_7_days_and_range_over_90_days_returns_422(): void
    {
        $admin = User::factory()->create(['email' => 'admin-range@example.com']);
        $admin->syncRoles(['admin']);

        $recentUuid = (string) Str::uuid();
        $oldUuid = (string) Str::uuid();

        DB::table('audit_logs')->insert([
            [
                'uuid' => $recentUuid,
                'type' => 'request',
                'event' => 'login',
                'category' => 'auth',
                'user_id' => $admin->id,
                'method' => 'POST',
                'uri' => '/api/v1/login',
                'response_status' => 200,
                'content' => json_encode(['uri' => '/api/v1/login', 'method' => 'POST', 'response_status' => 200]),
                'created_at' => now('UTC')->subDays(2)->format('Y-m-d H:i:s'),
            ],
            [
                'uuid' => $oldUuid,
                'type' => 'request',
                'event' => 'login',
                'category' => 'auth',
                'user_id' => $admin->id,
                'method' => 'POST',
                'uri' => '/api/v1/login',
                'response_status' => 200,
                'content' => json_encode(['uri' => '/api/v1/login', 'method' => 'POST', 'response_status' => 200]),
                'created_at' => now('UTC')->subDays(20)->format('Y-m-d H:i:s'),
            ],
        ]);

        Sanctum::actingAs($admin);

        // Default (no date params) -> only last 7 days
        $defaultRes = $this->getJson('/api/v1/cti/audit-logs')->assertOk();
        $ids = collect($defaultRes->json('data.data'))->pluck('id')->all();
        $this->assertContains($recentUuid, $ids);
        $this->assertNotContains($oldUuid, $ids);

        // Date range > 90 days -> 422 on both index and export
        $start = now()->subDays(120)->toDateString();
        $end = now()->toDateString();
        $this->getJson("/api/v1/cti/audit-logs?start_date={$start}&end_date={$end}")
            ->assertStatus(422);
        $this->getJson("/api/v1/cti/audit-logs/export?format=xlsx&start_date={$start}&end_date={$end}")
            ->assertStatus(422);
    }
}
