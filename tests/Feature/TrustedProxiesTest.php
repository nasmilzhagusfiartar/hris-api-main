<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TrustedProxiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        TrustProxies::at([]);
    }

    protected function tearDown(): void
    {
        TrustProxies::at([]);
        parent::tearDown();
    }

    public function test_x_forwarded_for_is_ignored_when_no_trusted_proxy_is_configured(): void
    {
        TrustProxies::at([]);

        $admin = User::factory()->create([
            'email' => 'admin-proxy-untrusted@hip.co.id',
            'is_active' => true,
        ]);
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.45'])
            ->getJson('/api/v1/cti/audit-logs');

        $response->assertStatus(200);
        $this->assertSame('127.0.0.1', $response->json('data.current_session.ip_address'));
    }

    public function test_x_forwarded_for_is_trusted_when_request_comes_from_configured_proxy(): void
    {
        TrustProxies::at(['127.0.0.1']);

        $admin = User::factory()->create([
            'email' => 'admin-proxy-trusted@hip.co.id',
            'is_active' => true,
        ]);
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.45'])
            ->getJson('/api/v1/cti/audit-logs');

        $response->assertStatus(200);
        $this->assertSame('203.0.113.45', $response->json('data.current_session.ip_address'));

        // Also verify audit log recording uses resolved client IP
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.77'])
            ->postJson('/api/v1/login', [
                'email' => 'nonexistent@hip.co.id',
                'password' => 'wrong-pass',
            ]);

        $latest = DB::table('audit_logs')->orderByDesc('sequence')->first();
        $content = json_decode((string) $latest->content, true);
        $this->assertSame('198.51.100.77', $content['ip_address'] ?? null);
    }
}
