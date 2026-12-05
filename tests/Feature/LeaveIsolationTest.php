<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class LeaveIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeEmployee(string $name, string $email, string $code, string $nik): array
    {
        $user = User::factory()->create(['name' => $name, 'email' => $email, 'is_active' => true]);
        $user->syncRoles(['employee']);
        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => $code,
            'identity_number' => $nik,
            'phone' => '081200001111',
            'date_of_birth' => '1995-01-01',
            'gender' => 'female',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);
        JobInformation::create([
            'employee_id' => $profile->id,
            'job_title' => 'Kasir',
            'years_experience' => 1,
            'skill_level' => 'intermediate',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => now()->subMonths(18)->toDateString(),
            'monthly_salary' => 5000000,
        ]);

        return [$user, $profile];
    }

    public function test_employee_b_cannot_see_employee_a_leaves_can_submit_own_leave_and_idor_is_blocked(): void
    {
        [$ita, $itaProfile] = $this->makeEmployee('Ita', 'ita@example.com', 'EMP-ITA', '3174010000000001');
        [$deki, $dekiProfile] = $this->makeEmployee('Deki', 'deki@example.com', 'EMP-DEKI', '3174010000000002');

        $start = now()->addDays(5)->toDateString();
        $end = now()->addDays(6)->toDateString();

        // 1. Ita submits leave request
        $itaCreate = $this->actingAs($ita, 'sanctum')->postJson('/api/v1/leave-requests', [
            'leave_type' => 'annual_leave',
            'start_date' => $start,
            'end_date' => $end,
            'reason' => 'Ita family vacation',
            'status' => 'approved', // attempted privilege escalation must be forced to pending
        ]);
        $itaCreate->assertStatus(201)
            ->assertJsonPath('data.status', 'pending');
        $itaLeaveId = $itaCreate->json('data.id');

        // 2. Deki checks My Leave Requests -> must be empty (NEVER sees Ita's leave)
        $dekiList = $this->actingAs($deki, 'sanctum')->getJson('/api/v1/my-leave-requests');
        $dekiList->assertOk();
        $this->assertCount(0, $dekiList->json('data') ?? []);

        // 3. Deki CAN submit own leave on the exact same dates (not blocked by Ita's pending leave)
        // Even if payload tries to spoof employee_id of Ita, backend binds strictly to Deki
        $dekiCreate = $this->actingAs($deki, 'sanctum')->postJson('/api/v1/leave-requests', [
            'employee_id' => $itaProfile->id,
            'leave_type' => 'annual_leave',
            'start_date' => $start,
            'end_date' => $end,
            'reason' => 'Deki personal leave',
        ]);
        $dekiCreate->assertStatus(201);
        $dekiLeave = LeaveRequest::findOrFail($dekiCreate->json('data.id'));
        $this->assertSame((int) $dekiProfile->id, (int) $dekiLeave->employee_id);

        // 4. Deki checks My Leave Requests -> sees ONLY Deki's own leave
        $dekiListAfter = $this->actingAs($deki, 'sanctum')->getJson('/api/v1/my-leave-requests');
        $dekiListAfter->assertOk();
        $this->assertCount(1, $dekiListAfter->json('data') ?? []);
        $this->assertSame('Deki personal leave', $dekiListAfter->json('data.0.reason'));

        // 5. Deki trying to access Ita's leave via ID (IDOR) -> rejected with 403
        $this->actingAs($deki, 'sanctum')
            ->getJson("/api/v1/leave-requests/{$itaLeaveId}")
            ->assertStatus(403);
    }
}
