<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WeeklyAttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_weekly_attendance_endpoints_return_404(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('employee');
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/my-attendances/weekly')->assertStatus(404);
        $this->getJson('/api/v1/attendances/weekly')->assertStatus(404);
    }
}
