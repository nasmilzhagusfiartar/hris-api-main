<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use App\Services\MfaAuditLogger;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuditLogPersistenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_audit_events_are_persisted_and_readable_when_telescope_is_disabled(): void
    {
        config(['telescope.enabled' => false]);

        $security = User::factory()->create(['is_active' => true]);
        $security->syncRoles(['security']);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->syncRoles(['admin']);

        // 1. MfaAuditLogger records directly to permanent audit_logs
        app(MfaAuditLogger::class)->log('mfa_enabled', $security, null, ['method' => 'totp'], 200);

        // 2. Store delete cascade records to permanent audit_logs
        $store = Store::create([
            'name' => 'Audit Cascade Store',
            'code' => 'AUD-01',
            'type' => Store::TYPE_STORE,
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'is_active' => true,
        ]);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/stores/{$store->id}")->assertOk();

        // Verify both events exist in permanent audit_logs table
        $this->assertTrue(DB::table('audit_logs')->where('event', 'mfa_enabled')->exists());
        $this->assertTrue(DB::table('audit_logs')->where('event', 'store_deleted')->exists());

        // Verify Audit Log API endpoint returns them even with TELESCOPE_ENABLED=false
        $res = $this->actingAs($security, 'sanctum')->getJson('/api/v1/cti/audit-logs?row_per_page=20');
        $res->assertOk();
        $this->assertGreaterThanOrEqual(2, count($res->json('data.data') ?? []));

        // Filter specifically by store_deleted
        $filtered = $this->actingAs($security, 'sanctum')->getJson('/api/v1/cti/audit-logs?activity_type=store_deleted');
        $filtered->assertOk();
        $this->assertCount(1, $filtered->json('data.data') ?? []);
    }
}
