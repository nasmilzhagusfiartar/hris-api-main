<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\User;
use App\Services\UserAccountLifecycleService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SoftDeleteAccountAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_soft_deleted_user_cannot_login_is_hidden_from_lists_and_audit_log_keeps_name_with_deleted_flag(): void
    {
        $admin = User::factory()->create(['email' => 'admin-sd@example.com']);
        $admin->syncRoles(['admin']);

        $target = User::factory()->create([
            'name' => 'Milzha Redundant',
            'email' => 'milzha-sd@example.com',
            'password' => bcrypt('SecretPass123!'),
            'is_active' => true,
        ]);
        $target->syncRoles(['admin']);

        $profile = EmployeeProfile::create([
            'user_id' => $target->id,
            'code' => 'EMP-SD-01',
            'identity_number' => '3171777700001111',
            'phone' => '081277771111',
            'date_of_birth' => '1992-05-05',
            'gender' => 'female',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);

        // Create an existing Sanctum token and a historical audit log row for $target
        $target->createToken('existing-session');
        $oldLogUuid = (string) Str::uuid();
        DB::table('audit_logs')->insert([
            'uuid' => $oldLogUuid,
            'type' => 'request',
            'event' => 'login',
            'category' => 'auth',
            'user_id' => $target->id,
            'method' => 'POST',
            'uri' => '/api/v1/login',
            'response_status' => 200,
            'content' => json_encode([
                'uri' => '/api/v1/login',
                'method' => 'POST',
                'response_status' => 200,
                'user' => ['id' => $target->id, 'name' => $target->name, 'email' => $target->email],
            ]),
            'created_at' => now('UTC')->subDay()->format('Y-m-d H:i:s'),
        ]);

        // Soft-delete via application service
        $result = app(UserAccountLifecycleService::class)->softDeleteAccount($target, 'Redundant account cleanup');
        $this->assertTrue($result);

        // User and employee profile are soft-deleted, tokens revoked, audit log recorded
        $this->assertSoftDeleted('users', ['id' => $target->id]);
        $this->assertSoftDeleted('employee_profiles', ['id' => $profile->id]);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $target->id)->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'account_deleted']);

        // Soft-deleted user cannot login
        $this->postJson('/api/v1/login', [
            'email' => 'milzha-sd@example.com',
            'password' => 'SecretPass123!',
        ])->assertStatus(401);

        // Soft-deleted user does not appear in Employee list or Account Security
        Sanctum::actingAs($admin);

        $empRes = $this->getJson('/api/v1/employees')->assertOk();
        $empEmails = collect($empRes->json('data'))->pluck('user.email')->all();
        $this->assertNotContains('milzha-sd@example.com', $empEmails);

        $secRes = $this->getJson('/api/v1/account-security/users')->assertOk();
        $secEmails = collect($secRes->json('data.data'))->pluck('email')->all();
        $this->assertNotContains('milzha-sd@example.com', $secEmails);

        // Historical audit log still displays user name & email with is_deleted = true
        $auditRes = $this->getJson('/api/v1/cti/audit-logs?search=Milzha')->assertOk();
        $matching = collect($auditRes->json('data.data'))->firstWhere('id', $oldLogUuid);
        $this->assertNotNull($matching);
        $this->assertSame('Milzha Redundant', $matching['user']['name']);
        $this->assertSame('milzha-sd@example.com', $matching['user']['email']);
        $this->assertTrue($matching['user']['is_deleted']);
    }

    public function test_super_admin_account_cannot_be_soft_deleted_by_lifecycle_service(): void
    {
        $sa = User::factory()->create(['email' => 'sa-protect@example.com', 'is_active' => false]);
        $sa->syncRoles(['super-admin']);

        $result = app(UserAccountLifecycleService::class)->softDeleteAccount($sa, 'Should be refused');
        $this->assertFalse($result);
        $this->assertNull($sa->fresh()->deleted_at);
    }
}
