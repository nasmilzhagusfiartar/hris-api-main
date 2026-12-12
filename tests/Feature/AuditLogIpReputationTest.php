<?php

namespace Tests\Feature;

use App\Helpers\IpReputationHelper;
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

class AuditLogIpReputationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_ip_reputation_helper_returns_encoded_links_for_public_ips_and_null_for_private_ips(): void
    {
        // Public IPv4
        $ipv4Links = IpReputationHelper::linksFor('8.8.8.8');
        $this->assertSame('https://www.abuseipdb.com/check/8.8.8.8', $ipv4Links['abuseipdb']);
        $this->assertSame('https://www.virustotal.com/gui/ip-address/8.8.8.8', $ipv4Links['virustotal']);

        // Public IPv6 (colons must be URL-encoded)
        $ipv6Links = IpReputationHelper::linksFor('2001:4860:4860::8888');
        $this->assertSame('https://www.abuseipdb.com/check/2001%3A4860%3A4860%3A%3A8888', $ipv6Links['abuseipdb']);
        $this->assertSame('https://www.virustotal.com/gui/ip-address/2001%3A4860%3A4860%3A%3A8888', $ipv6Links['virustotal']);

        // Private / loopback / local IPs must return null
        foreach (['10.0.0.1', '172.16.5.4', '172.31.255.254', '192.168.1.100', '127.0.0.1', '::1', 'not-an-ip', ''] as $privateIp) {
            $this->assertNull(
                IpReputationHelper::linksFor($privateIp),
                "Expected null reputation links for private/invalid IP '{$privateIp}'."
            );
        }
    }

    public function test_audit_log_endpoint_includes_ip_reputation_links_only_for_public_ips(): void
    {
        $superAdmin = User::factory()->create(['email' => 'sa-ip-rep@example.com']);
        $superAdmin->syncRoles(['super-admin']);

        DB::table('audit_logs')->insert([
            [
                'uuid' => (string) Str::uuid(),
                'user_id' => $superAdmin->id,
                'event' => 'login',
                'method' => 'POST',
                'uri' => '/api/v1/login',
                'response_status' => 200,
                'content' => json_encode([
                    'method' => 'POST',
                    'uri' => '/api/v1/login',
                    'response_status' => 200,
                    'ip_address' => '1.1.1.1',
                    'headers' => ['user-agent' => 'PHPUnit'],
                    'user' => ['id' => $superAdmin->id, 'name' => $superAdmin->name, 'email' => $superAdmin->email],
                ]),
                'created_at' => now(),
            ],
            [
                'uuid' => (string) Str::uuid(),
                'user_id' => $superAdmin->id,
                'event' => 'login',
                'method' => 'POST',
                'uri' => '/api/v1/login',
                'response_status' => 200,
                'content' => json_encode([
                    'method' => 'POST',
                    'uri' => '/api/v1/login',
                    'response_status' => 200,
                    'ip_address' => '192.168.1.50',
                    'headers' => ['user-agent' => 'PHPUnit'],
                    'user' => ['id' => $superAdmin->id, 'name' => $superAdmin->name, 'email' => $superAdmin->email],
                ]),
                'created_at' => now()->subMinute(),
            ],
        ]);

        Sanctum::actingAs($superAdmin);

        $res = $this->getJson('/api/v1/cti/audit-logs')->assertOk();
        $items = collect($res->json('data.data'));

        $publicRow = $items->firstWhere('ip_address', '1.1.1.1');
        $privateRow = $items->firstWhere('ip_address', '192.168.1.50');

        $this->assertNotNull($publicRow);
        $this->assertSame('https://www.abuseipdb.com/check/1.1.1.1', $publicRow['ip_reputation_links']['abuseipdb']);
        $this->assertSame('https://www.virustotal.com/gui/ip-address/1.1.1.1', $publicRow['ip_reputation_links']['virustotal']);

        $this->assertNotNull($privateRow);
        $this->assertNull($privateRow['ip_reputation_links']);
    }
}
