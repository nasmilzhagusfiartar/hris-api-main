<?php

namespace Tests\Feature;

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

class AuditLogCategoryAndRetentionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_crud_and_failed_login_record_categories_and_category_filter_works(): void
    {
        $admin = User::factory()->create(['email' => 'admin-audit-cat@example.com']);
        $admin->syncRoles(['admin']);

        // 1. Failed login -> category = auth
        $this->postJson('/api/v1/login', [
            'email' => 'admin-audit-cat@example.com',
            'password' => 'WrongPassword999',
        ])->assertStatus(401);

        $this->assertTrue(
            DB::table('audit_logs')
                ->where('event', 'failed_login')
                ->where('category', 'auth')
                ->exists()
        );

        // 2. Create, Update, Delete Store -> categories = create, update, delete
        Sanctum::actingAs($admin);

        $storeId = $this->postJson('/api/v1/stores', [
            'code' => 'AUD-STR',
            'name' => 'Audit Store',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
        ])->assertStatus(201)->json('data.id');

        $this->putJson("/api/v1/stores/{$storeId}", [
            'code' => 'AUD-STR',
            'name' => 'Audit Store Updated',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
        ])->assertOk();

        $this->deleteJson("/api/v1/stores/{$storeId}")->assertOk();

        $this->assertTrue(DB::table('audit_logs')->where('category', 'create')->exists());
        $this->assertTrue(DB::table('audit_logs')->where('category', 'update')->exists());
        $this->assertTrue(DB::table('audit_logs')->where('category', 'delete')->exists());

        // 3. Filter endpoint by simplified categories
        foreach (['auth', 'create', 'update', 'delete'] as $cat) {
            $res = $this->getJson("/api/v1/cti/audit-logs?activity_type={$cat}")->assertOk();
            $items = $res->json('data.data');
            $this->assertNotEmpty($items, "Expected non-empty results for category '{$cat}'.");
            foreach ($items as $item) {
                $this->assertSame($cat, $item['category']);
            }
        }
    }

    public function test_prune_command_deletes_logs_older_than_365_days_and_keeps_recent_ones(): void
    {
        config(['audit.retention_days' => 365]);

        $oldUuid = (string) Str::uuid();
        $recentUuid = (string) Str::uuid();

        DB::table('audit_logs')->insert([
            [
                'uuid' => $oldUuid,
                'type' => 'request',
                'event' => 'login',
                'category' => 'auth',
                'method' => 'POST',
                'uri' => '/api/v1/login',
                'response_status' => 200,
                'content' => json_encode(['uri' => '/api/v1/login', 'method' => 'POST']),
                'created_at' => now('UTC')->subDays(370)->format('Y-m-d H:i:s'),
            ],
            [
                'uuid' => $recentUuid,
                'type' => 'request',
                'event' => 'login',
                'category' => 'auth',
                'method' => 'POST',
                'uri' => '/api/v1/login',
                'response_status' => 200,
                'content' => json_encode(['uri' => '/api/v1/login', 'method' => 'POST']),
                'created_at' => now('UTC')->subDays(10)->format('Y-m-d H:i:s'),
            ],
        ]);

        $this->artisan('audit-logs:prune')->assertExitCode(0);

        $this->assertDatabaseMissing('audit_logs', ['uuid' => $oldUuid]);
        $this->assertDatabaseHas('audit_logs', ['uuid' => $recentUuid]);
    }
}
