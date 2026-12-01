<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\TelescopeServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\Telescope;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TelescopeSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_telescope_returns_404_when_app_env_is_production(): void
    {
        $originalEnv = $this->app->environment();
        $this->app->detectEnvironment(fn () => 'production');

        try {
            $response = $this->get('/telescope');
            $response->assertStatus(404);

            $apiResponse = $this->get('/telescope/requests');
            $apiResponse->assertStatus(404);
        } finally {
            $this->app->detectEnvironment(fn () => $originalEnv);
        }
    }

    public function test_view_telescope_gate_allows_only_super_admin_in_local_environment(): void
    {
        $superAdminRole = Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'sanctum']);
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'sanctum']);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole($superAdminRole);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole($adminRole);

        $provider = new TelescopeServiceProvider($this->app);
        $provider->register();
        $reflection = new \ReflectionMethod($provider, 'gate');
        $reflection->setAccessible(true);
        $reflection->invoke($provider);

        $originalEnv = $this->app->environment();

        try {
            // In production: even super-admin is denied
            $this->app->detectEnvironment(fn () => 'production');
            $this->assertFalse(Gate::forUser($superAdmin)->allows('viewTelescope'));
            $this->assertFalse(Gate::forUser($admin)->allows('viewTelescope'));

            // In local: only super-admin is allowed
            $this->app->detectEnvironment(fn () => 'local');
            $this->assertTrue(Gate::forUser($superAdmin)->allows('viewTelescope'));
            $this->assertFalse(Gate::forUser($admin)->allows('viewTelescope'));
        } finally {
            $this->app->detectEnvironment(fn () => $originalEnv);
        }

        // Verify sensitive parameters and headers are hidden
        foreach (TelescopeServiceProvider::HIDDEN_REQUEST_PARAMETERS as $param) {
            $this->assertContains($param, Telescope::$hiddenRequestParameters);
        }
        foreach (TelescopeServiceProvider::HIDDEN_REQUEST_HEADERS as $header) {
            $this->assertContains($header, Telescope::$hiddenRequestHeaders);
        }
    }
}
