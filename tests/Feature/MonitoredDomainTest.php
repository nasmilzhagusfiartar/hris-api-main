<?php

namespace Tests\Feature;

use App\Jobs\RunBrandScanJob;
use App\Models\BrandScan;
use App\Models\MonitoredDomain;
use App\Models\User;
use App\Services\PublicDomainValidator;
use Database\Seeders\MonitoredDomainSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonitoredDomainTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.brand_protection' => true]);

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->seed(MonitoredDomainSeeder::class);

        // Deterministic DNS resolver for tests
        PublicDomainValidator::setDnsResolver(function (string $domain): array {
            if ($domain === 'private-target.com') {
                return ['10.0.0.5'];
            }
            if ($domain === 'loopback-target.com') {
                return ['127.0.0.1'];
            }
            if ($domain === 'ipv6-private.com') {
                return ['fc00::1'];
            }

            return ['93.184.216.34'];
        });
    }

    protected function tearDown(): void
    {
        PublicDomainValidator::setDnsResolver(null);
        parent::tearDown();
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_role_permissions_for_monitored_domains_crud(): void
    {
        $superAdmin = $this->makeUser('super-admin');
        $security = $this->makeUser('security');
        $admin = $this->makeUser('admin');
        $hr = $this->makeUser('hr');
        $finance = $this->makeUser('finance');
        $manager = $this->makeUser('manager');
        $employee = $this->makeUser('employee');

        $existing = MonitoredDomain::where('domain', 'herointiputra.com')->firstOrFail();

        // Admin, HR, Finance, Manager, Employee ALL get 403 on list, detail, and CRUD
        foreach ([$admin, $hr, $finance, $manager, $employee] as $blocked) {
            Sanctum::actingAs($blocked);
            $roleName = $blocked->getRoleNames()->join(',');
            $this->assertSame(
                403,
                $this->getJson('/api/v1/cti/monitored-domains')->status(),
                "Role {$roleName} should get 403 on GET list (perms: ".$blocked->getAllPermissions()->pluck('name')->filter(fn ($p) => str_contains($p, 'cti'))->join(',').')'
            );
            $this->getJson("/api/v1/cti/monitored-domains/{$existing->id}")->assertStatus(403);
            $this->postJson('/api/v1/cti/monitored-domains', [
                'domain' => 'newbrand.id',
                'label' => 'New Brand',
            ])->assertStatus(403);
            $this->putJson("/api/v1/cti/monitored-domains/{$existing->id}", [
                'domain' => 'herointiputra.com',
                'label' => 'Hacked',
            ])->assertStatus(403);
            $this->patchJson("/api/v1/cti/monitored-domains/{$existing->id}/toggle-active")->assertStatus(403);
            $this->deleteJson("/api/v1/cti/monitored-domains/{$existing->id}")->assertStatus(403);
        }

        // Options endpoint: 200 for admin, security, super-admin; 403 for hr, finance, manager, employee
        foreach ([$admin, $security, $superAdmin] as $canViewOptions) {
            Sanctum::actingAs($canViewOptions);
            $this->getJson('/api/v1/cti/monitored-domains/options')
                ->assertStatus(200)
                ->assertJsonCount(3, 'data')
                ->assertJsonStructure(['data' => [['id', 'domain']]]);
        }

        foreach ([$hr, $finance, $manager, $employee] as $cannotViewOptions) {
            Sanctum::actingAs($cannotViewOptions);
            $this->getJson('/api/v1/cti/monitored-domains/options')->assertStatus(403);
        }

        // Super Admin can access list & detail
        Sanctum::actingAs($superAdmin);
        $this->getJson('/api/v1/cti/monitored-domains')->assertStatus(200)->assertJsonCount(3, 'data');
        $this->getJson("/api/v1/cti/monitored-domains/{$existing->id}")->assertStatus(200);

        // Security can full CRUD
        Sanctum::actingAs($security);
        $this->getJson('/api/v1/cti/monitored-domains')->assertStatus(200)->assertJsonCount(3, 'data');
        $this->getJson("/api/v1/cti/monitored-domains/{$existing->id}")->assertStatus(200);

        $createRes = $this->postJson('/api/v1/cti/monitored-domains', [
            'domain' => 'NewBrand.ID',
            'label' => 'New Brand Store',
            'notes' => 'Brand baru',
        ]);
        $createRes->assertStatus(201)
            ->assertJsonPath('data.domain', 'newbrand.id')
            ->assertJsonPath('data.label', 'New Brand Store');

        $domainId = $createRes->json('data.id');

        // Update
        $this->putJson("/api/v1/cti/monitored-domains/{$domainId}", [
            'domain' => 'newbrand.id',
            'label' => 'New Brand Updated',
            'is_active' => true,
        ])->assertStatus(200)
            ->assertJsonPath('data.label', 'New Brand Updated');

        // Toggle deactivate
        $this->patchJson("/api/v1/cti/monitored-domains/{$domainId}/toggle-active")
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', false);

        // Delete preserves scan history
        BrandScan::create([
            'domain' => 'newbrand.id',
            'status' => 'completed',
            'total_found' => 2,
        ]);

        $this->deleteJson("/api/v1/cti/monitored-domains/{$domainId}")
            ->assertStatus(200);

        $this->assertSoftDeleted('monitored_domains', ['id' => $domainId]);
        $this->assertDatabaseHas('brand_scans', ['domain' => 'newbrand.id', 'status' => 'completed']);
    }

    public function test_strict_domain_validation_rejects_ssrf_and_invalid_formats(): void
    {
        $security = $this->makeUser('security');
        Sanctum::actingAs($security);

        $invalidInputs = [
            '192.168.1.1',
            '127.0.0.1',
            '::1',
            'localhost',
            'api.localhost',
            'printer.local',
            'db.internal',
            'router.lan',
            'https://example.com',
            'example.com/path',
            'example.com:8080',
            'bad domain.com',
            '*.example.com',
            'notadomain',
            'private-target.com',
            'loopback-target.com',
            'ipv6-private.com',
        ];

        foreach ($invalidInputs as $bad) {
            $this->postJson('/api/v1/cti/monitored-domains', [
                'domain' => $bad,
                'label' => 'Invalid Test',
            ])->assertStatus(422, "Expected 422 for invalid domain: {$bad}");
        }
    }

    public function test_max_active_domains_limit_and_running_scan_delete_protection(): void
    {
        $security = $this->makeUser('security');
        Sanctum::actingAs($security);

        // Already 3 seeded active domains; add 17 more to reach 20
        for ($i = 1; $i <= 17; $i++) {
            MonitoredDomain::create([
                'domain' => "brand{$i}.co.id",
                'label' => "Brand {$i}",
                'is_active' => true,
            ]);
        }

        // 21st active domain must fail with 422
        $this->postJson('/api/v1/cti/monitored-domains', [
            'domain' => 'overflow21.co.id',
            'label' => 'Overflow Brand',
        ])->assertStatus(422);

        // Domain with running scan cannot be deleted (409)
        $primary = MonitoredDomain::where('domain', 'herointiputra.com')->firstOrFail();
        BrandScan::create([
            'domain' => 'herointiputra.com',
            'status' => 'running',
        ]);

        $this->deleteJson("/api/v1/cti/monitored-domains/{$primary->id}")
            ->assertStatus(409);
    }

    public function test_scheduled_brand_scan_command_uses_active_domains_from_database(): void
    {
        Queue::fake();

        MonitoredDomain::where('domain', 'toyscity.id')->update(['is_active' => false]);
        MonitoredDomain::create([
            'domain' => 'custombrand.id',
            'label' => 'Custom Brand',
            'is_active' => true,
        ]);

        Artisan::call('brand-scans:run-scheduled');

        $this->assertDatabaseHas('brand_scans', ['domain' => 'herointiputra.com']);
        $this->assertDatabaseHas('brand_scans', ['domain' => 'hip.co.id']);
        $this->assertDatabaseHas('brand_scans', ['domain' => 'custombrand.id']);
        $this->assertDatabaseMissing('brand_scans', ['domain' => 'toyscity.id']);
        Queue::assertPushed(RunBrandScanJob::class, 3);
    }
}
