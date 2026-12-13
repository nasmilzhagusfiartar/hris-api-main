<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FiveRoleSeederAlignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_creates_only_five_active_roles_with_inactive_break_glass_super_admin_and_is_idempotent(): void
    {
        $this->seed(DatabaseSeeder::class);

        // No user holds the hidden 'security' role
        $this->assertSame(0, User::role('security', 'sanctum')->count());

        // Super-admin exists for break-glass but is INACTIVE by default
        $superAdmin = User::where('email', 'superadmin@gmail.com')->first();
        $this->assertNotNull($superAdmin);
        $this->assertTrue($superAdmin->hasRole('super-admin'));
        $this->assertFalse((bool) $superAdmin->is_active);

        // Active users only have the 5 visible roles
        $activeUsers = User::where('is_active', true)->with('roles')->get();
        $this->assertGreaterThanOrEqual(5, $activeUsers->count());
        $allowedActiveRoles = ['employee', 'manager', 'hr', 'finance', 'admin'];
        foreach ($activeUsers as $u) {
            foreach ($u->getRoleNames() as $roleName) {
                $this->assertContains($roleName, $allowedActiveRoles, "Unexpected active role '{$roleName}' on {$u->email}");
            }
        }

        // Deactivate an account manually, re-run DatabaseSeeder -> status & roles must not be overwritten
        $hrUser = User::where('email', 'hr@gmail.com')->firstOrFail();
        $hrUser->forceFill(['is_active' => false])->save();

        $this->seed(DatabaseSeeder::class);

        $this->assertFalse((bool) $hrUser->fresh()->is_active);
        $this->assertFalse((bool) $superAdmin->fresh()->is_active);
        $this->assertSame(0, User::role('security', 'sanctum')->count());
    }
}
