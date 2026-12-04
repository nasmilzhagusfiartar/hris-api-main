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

    protected function tearDown(): void
    {
        PublicDomainValidator::setDnsResolver(null);
        DomainDnsService::setRecordFetcher(null);
        parent::tearDown();
    }

    public function test_resolve_ip_returns_public_ip_and_blocks_ssrf_private_or_metadata_ips(): void
    {
        $secRole = Role::firstOrCreate(['name' => 'security', 'guard_name' => 'sanctum']);
        $perm = Permission::firstOrCreate(['name' => 'cti.brand-protection.view', 'guard_name' => 'sanctum']);
        $secRole->givePermissionTo($perm);

        $secUser = User::factory()->create();
        $secUser->assignRole('security');

        // Mock DNS resolver: public.brand.com -> public IP, internal.brand.com -> AWS metadata 169.254.169.254
        PublicDomainValidator::setDnsResolver(function (string $domain): array {
            return match ($domain) {
                'public.brand.com', 'sub.public.brand.com' => ['93.184.216.34'],
                'metadata.brand.com' => ['169.254.169.254'],
                'private.brand.com' => ['10.0.0.5'],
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

        // 1. Public domain & subdomain resolve cleanly
        $okRes = $this->actingAs($secUser, 'sanctum')
            ->getJson('/api/v1/cti/resolve-ip?domain=sub.public.brand.com');
        $okRes->assertStatus(200)
            ->assertJsonPath('data.ip', '93.184.216.34');

        // 2. Private IP & metadata IP domains rejected (anti-SSRF 422)
        $this->actingAs($secUser, 'sanctum')
            ->getJson('/api/v1/cti/resolve-ip?domain=metadata.brand.com')
            ->assertStatus(422);

        $this->actingAs($secUser, 'sanctum')
            ->getJson('/api/v1/cti/resolve-ip?domain=private.brand.com')
            ->assertStatus(422);

        $this->actingAs($secUser, 'sanctum')
            ->getJson('/api/v1/cti/resolve-ip?domain=127.0.0.1')
            ->assertStatus(422);
    }

    public function test_dns_monitor_returns_cached_snapshot_immediately_and_queues_refresh(): void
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

        // 2. POST refresh marks status='checking' and dispatches queued job
        $refreshRes = $this->actingAs($secUser, 'sanctum')
            ->postJson('/api/v1/cti/dns-monitor/refresh');

        $refreshRes->assertStatus(202)
            ->assertJsonPath('data.status', 'checking');

        Queue::assertPushed(RefreshDnsMonitorJob::class);

        $this->assertSame('checking', DnsMonitorSnapshot::where('domain', 'herointiputra.com')->value('status'));
    }
}
