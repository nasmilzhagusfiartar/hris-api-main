<?php

namespace Tests\Feature;

use App\Helpers\AuditCategoryHelper;
use App\Models\BreachCheck;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuditStrictCategoryAndBreachRetentionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_strict_category_filter_separates_create_from_update_and_approve_events(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        $now = now('UTC')->format('Y-m-d H:i:s');

        // Insert a CREATE event
        DB::table('audit_logs')->insert([
            'uuid' => (string) Str::uuid(),
            'type' => 'request',
            'event' => 'project_created',
            'category' => AuditCategoryHelper::resolve('project_created', 'POST', '/api/v1/projects'),
            'user_id' => $admin->id,
            'method' => 'POST',
            'uri' => '/api/v1/projects',
            'response_status' => 201,
            'content' => json_encode([
                'method' => 'POST',
                'uri' => '/api/v1/projects',
                'response_status' => 201,
                'mfa_event' => 'project_created',
                'user' => ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email],
            ]),
            'created_at' => $now,
        ]);

        // Insert an APPROVE event (POST method, must be classified as update, NOT create)
        DB::table('audit_logs')->insert([
            'uuid' => (string) Str::uuid(),
            'type' => 'request',
            'event' => 'leave_request_approved',
            'category' => AuditCategoryHelper::resolve('leave_request_approved', 'POST', '/api/v1/leave-requests/approve/1'),
            'user_id' => $admin->id,
            'method' => 'POST',
            'uri' => '/api/v1/leave-requests/approve/1',
            'response_status' => 200,
            'content' => json_encode([
                'method' => 'POST',
                'uri' => '/api/v1/leave-requests/approve/1',
                'response_status' => 200,
                'mfa_event' => 'leave_request_approved',
                'user' => ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email],
            ]),
            'created_at' => $now,
        ]);

        // Verify helper classifies approve/reject URI as update even without event name
        $this->assertSame('update', AuditCategoryHelper::resolve(null, 'POST', '/api/v1/leave-requests/approve/5'));
        $this->assertSame('update', AuditCategoryHelper::resolve(null, 'POST', '/api/v1/leave-requests/reject/5'));

        Sanctum::actingAs($admin);

        // Filter create must ONLY return project_created, NOT leave_request_approved
        $createRes = $this->getJson('/api/v1/cti/audit-logs?activity_type=create');
        $createRes->assertStatus(200);
        $createUris = collect($createRes->json('data.data'))->pluck('request.uri')->all();
        $this->assertContains('/api/v1/projects', $createUris);
        $this->assertNotContains('/api/v1/leave-requests/approve/1', $createUris);

        // Filter update must ONLY return leave_request_approved, NOT project_created
        $updateRes = $this->getJson('/api/v1/cti/audit-logs?activity_type=update');
        $updateRes->assertStatus(200);
        $updateUris = collect($updateRes->json('data.data'))->pluck('request.uri')->all();
        $this->assertContains('/api/v1/leave-requests/approve/1', $updateUris);
        $this->assertNotContains('/api/v1/projects', $updateUris);
    }

    public function test_breach_checks_prune_deletes_only_records_older_than_retention_days(): void
    {
        config(['audit.breach_check_retention_days' => 90]);

        $old = BreachCheck::create([
            'email' => 'old@hip.co.id',
            'is_breached' => true,
            'breaches' => ['Adobe'],
            'checked_at' => now()->subDays(95),
        ]);

        $recent = BreachCheck::create([
            'email' => 'recent@hip.co.id',
            'is_breached' => false,
            'breaches' => [],
            'checked_at' => now()->subDays(10),
        ]);

        $this->artisan('breach-checks:prune')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('breach_checks', ['id' => $old->id]);
        $this->assertDatabaseHas('breach_checks', ['id' => $recent->id]);

        // Paginated endpoint returns retention_days
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $res = $this->getJson('/api/v1/cti/breach-checks/all/paginated');
        $res->assertStatus(200)
            ->assertJsonPath('data.retention_days', 90);
    }
}
