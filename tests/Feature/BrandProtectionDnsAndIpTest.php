<?php

namespace Tests\Feature;

use App\Jobs\RefreshDnsMonitorJob;
use App\Models\DnsMonitorSnapshot;
use App\Models\MonitoredDomain;
use App\Models\User;
use App\Services\DomainDnsService;
use App\Services\PublicDomainValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BrandProtectionDnsAndIpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.brand_protection' => true]);
    }

    protected function tearDown(): void
    {
        PublicDomainValidator::setDnsResolver(null);
        DomainDnsService::setRecordFetcher(null);
        parent::tearDown();
    }

    public function test_resolve_ip_allows_monitored_domain_and_subdomains_and_blocks_unlisted_or_internal_hosts(): void
    {
        $secRole = Role::firstOrCreate(['name' => 'security', 'guard_name' => 'sanctum']);
        $perm = Permission::firstOrCreate(['name' => 'cti.brand-protection.view', 'guard_name' => 'sanctum']);
        $secRole->givePermissionTo($perm);

        $secUser = User::factory()->create();
        $secUser->assignRole('security');

        MonitoredDomain::updateOrCreate(
            ['domain' => 'public.brand.com'],
            ['label' => 'Public Brand', 'is_primary' => false, 'is_active' => true]
        );

        PublicDomainValidator::setDnsResolver(function (string $domain): array {
            return match ($domain) {
                'public.brand.com', 'sub.public.brand.com' => ['93.184.216.34'],
                'unlisted.external.com' => ['93.184.216.34'],
                'metadata.public.brand.com' => ['169.254.169.254'],
                'private.public.brand.com' => ['10.0.0.5'],
                default => ['93.184.216.34'],
            };
        });

        DomainDnsService::setRecordFetcher(function (string $domain): array {
            return [
                'A' => [['type' => 'A', 'data' => '93.184.216.34', 'TTL' => 300]],
                'AAAA' => [],
                'MX' => [['type' => 'MX', 'data' => '10 mail.brand.com', 'TTL' => 300]],
                'NS' => [['type' => 'NS', 'data' => 'ns1.brand.com', 'TTL' => 3600]],
                'TXT' => [['type' => 'TXT', 'data' => 'v=spf1 ~all', 'TTL' => 300]],
            ];
        });

        // 1. Registered monitored domain & its subdomain resolve cleanly
        $this->actingAs($secUser, 'sanctum')
            ->getJson('/api/v1/cti/resolve-ip?domain=public.brand.com')
            ->assertStatus(200)
            ->assertJsonPath('data.ip', '93.184.216.34');

        $this->actingAs($secUser, 'sanctum')
            ->getJson('/api/v1/cti/resolve-ip?domain=sub.public.brand.com')
            ->assertStatus(200)
            ->assertJsonPath('data.ip', '93.184.216.34');

        // 2. Unlisted external domain rejected (422)
        $this->actingAs($secUser, 'sanctum')
            ->getJson('/api/v1/cti/resolve-ip?domain=unlisted.external.com')
            ->assertStatus(422);

        // 3. Internal hostnames & SSRF private/metadata targets rejected (422)
        foreach (['mysql', 'redis', 'meilisearch', 'localhost', '127.0.0.1', 'metadata.public.brand.com', 'private.public.brand.com'] as $blocked) {
            $this->actingAs($secUser, 'sanctum')
                ->getJson('/api/v1/cti/resolve-ip?domain='.urlencode($blocked))
                ->assertStatus(422);
        }
    }

    public function test_dns_endpoints_restrict_access_to_security_and_super_admin_only(): void
    {
        $empRole = Role::firstOrCreate(['name' => 'employee', 'guard_name' => 'sanctum']);
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'sanctum']);
        $perm = Permission::firstOrCreate(['name' => 'cti.brand-protection.view', 'guard_name' => 'sanctum']);
        // Even if admin had the permission, RoleMiddleware restricts strictly to super-admin|security
        $adminRole->givePermissionTo($perm);

        $employee = User::factory()->create();
        $employee->assignRole($empRole);

        $admin = User::factory()->create();
        $admin->assignRole($adminRole);

        foreach ([$employee, $admin] as $user) {
            $this->actingAs($user, 'sanctum')->getJson('/api/v1/cti/dns-monitor')->assertStatus(403);
            $this->actingAs($user, 'sanctum')->postJson('/api/v1/cti/dns-monitor/refresh')->assertStatus(403);
            $this->actingAs($user, 'sanctum')->getJson('/api/v1/cti/resolve-ip?domain=herointiputra.com')->assertStatus(403);
        }
    }

    public function test_dns_monitor_returns_cached_snapshot_queues_refresh_and_enforces_throttle(): void
    {
        Queue::fake();

        $secRole = Role::firstOrCreate(['name' => 'security', 'guard_name' => 'sanctum']);
        $perm = Permission::firstOrCreate(['name' => 'cti.brand-protection.view', 'guard_name' => 'sanctum']);
        $secRole->givePermissionTo($perm);

        $secUser = User::factory()->create();
        $secUser->assignRole('security');

        MonitoredDomain::updateOrCreate(
            ['domain' => 'herointiputra.com'],
            [
                'label' => 'Primary Brand',
                'is_primary' => true,
                'is_active' => true,
            ]
        );

        DnsMonitorSnapshot::create([
            'domain' => 'herointiputra.com',
            'resolved_ip' => '93.184.216.34',
            'records' => [
                'A' => [['type' => 'A', 'data' => '93.184.216.34', 'TTL' => 300]],
                'AAAA' => [],
                'MX' => [],
                'NS' => [],
                'TXT' => [],
            ],
            'status' => 'ready',
            'last_checked_at' => now()->subMinutes(5),
        ]);

        // 1. GET returns cached snapshot immediately without blocking
        $res = $this->actingAs($secUser, 'sanctum')
            ->getJson('/api/v1/cti/dns-monitor');

        $res->assertStatus(200);
        $items = collect($res->json('data') ?? []);
        $hip = $items->firstWhere('domain', 'herointiputra.com');
        $this->assertNotNull($hip);
        $this->assertSame('93.184.216.34', $hip['resolved_ip']);
        $this->assertSame('ready', $hip['status']);

        // 2. POST refresh allows 5 requests per minute and throttles the 6th with 429
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($secUser, 'sanctum')
                ->postJson('/api/v1/cti/dns-monitor/refresh')
                ->assertStatus(202);
        }

        Queue::assertPushed(RefreshDnsMonitorJob::class);

        $this->actingAs($secUser, 'sanctum')
            ->postJson('/api/v1/cti/dns-monitor/refresh')
            ->assertStatus(429);
    }
}
