<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BrandProtectionFeatureFlagTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_brand_protection_endpoints_return_404_when_flag_is_disabled_while_email_breach_stays_active(): void
    {
        config(['features.brand_protection' => false]);

        $superAdmin = User::factory()->create(['email' => 'sa-flag@example.com']);
        $superAdmin->syncRoles(['super-admin']);

        Sanctum::actingAs($superAdmin);

        // Brand Protection endpoints must return 404
        $this->getJson('/api/v1/cti/brand-scans/latest')->assertStatus(404);
        $this->postJson('/api/v1/cti/brand-scans', ['domain' => 'example.com'])->assertStatus(404);
        $this->getJson('/api/v1/cti/dns-monitor')->assertStatus(404);
        $this->postJson('/api/v1/cti/dns-monitor/refresh')->assertStatus(404);
        $this->getJson('/api/v1/cti/resolve-ip?domain=example.com')->assertStatus(404);
        $this->getJson('/api/v1/cti/monitored-domains')->assertStatus(404);
        $this->getJson('/api/v1/cti/monitored-domains/options')->assertStatus(404);

        // Core security endpoints MUST remain active
        $this->getJson('/api/v1/cti/breach-checks/all/paginated')->assertOk();
        $this->getJson('/api/v1/cti/audit-logs')->assertOk();
        $this->getJson('/api/v1/account-security/users')->assertOk();
    }

    public function test_brand_protection_endpoints_are_accessible_when_flag_is_enabled(): void
    {
        config(['features.brand_protection' => true]);

        $superAdmin = User::factory()->create(['email' => 'sa-flag-on@example.com']);
        $superAdmin->syncRoles(['super-admin']);

        Sanctum::actingAs($superAdmin);

        $this->getJson('/api/v1/cti/brand-scans/latest')->assertOk();
        $this->getJson('/api/v1/cti/dns-monitor')->assertOk();
        $this->getJson('/api/v1/cti/monitored-domains')->assertOk();
    }
}
