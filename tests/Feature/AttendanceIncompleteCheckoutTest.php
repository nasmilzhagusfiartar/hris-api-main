<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AttendanceIncompleteCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_checkin_after_nine_is_present_and_incomplete_checkouts_respects_date_and_store_scope(): void
    {
        // Freeze time to 10:30 on a mid-month day so yesterday is strictly in the same month
        $now = Carbon::create(2026, 12, 15, 10, 30, 0);
        Carbon::setTestNow($now);

        try {
            $hr = User::factory()->create(['is_active' => true]);
            $hr->syncRoles(['hr']);

            $mgrA = User::factory()->create(['is_active' => true]);
            $mgrA->syncRoles(['manager']);

            $storeA = Store::create([
                'code' => 'STR-IC-A',
                'name' => 'Store A',
                'brand' => 'HIP',
                'type' => Store::TYPE_STORE,
                'city' => 'Jakarta',
                'head_user_id' => $mgrA->id,
                'is_active' => true,
            ]);

            $storeB = Store::create([
                'code' => 'STR-IC-B',
                'name' => 'Store B',
                'brand' => 'HIP',
                'type' => Store::TYPE_STORE,
                'city' => 'Bandung',
                'is_active' => true,
            ]);

            $makeEmp = function (Store $store, int $seq) {
                $u = User::factory()->create(['is_active' => true]);
                $u->syncRoles(['employee']);
                $emp = EmployeeProfile::create([
                    'user_id' => $u->id,
                    'code' => 'EMP-IC-000'.$seq,
                    'identity_number' => '317100000000770'.$seq,
                    'phone' => '08127770000'.$seq,
                    'date_of_birth' => '1994-01-01',
                    'gender' => 'male',
                    'place_of_birth' => 'Jakarta',
                    'address' => 'Jl. Shift',
                    'city' => 'Jakarta',
                    'postal_code' => '10110',
                ]);
                JobInformation::create([
                    'employee_id' => $emp->id,
                    'job_title' => 'Staff',
                    'store_id' => $store->id,
                    'years_experience' => 2,
                    'status' => 'active',
                    'employment_type' => 'full_time',
                    'work_location' => 'store',
                    'start_date' => '2024-01-01',
                    'monthly_salary' => 5000000,
                    'skill_level' => 'intermediate',
                ]);

                return [$u, $emp];
            };

            [$empAUser, $empA] = $makeEmp($storeA, 1);
            [, $empB] = $makeEmp($storeB, 2);

            // 1. Employee A checks in at 10:30 today -> status is 'present', NOT late, and NOT counted in incomplete_checkouts (today)
            \Illuminate\Support\Facades\Storage::fake('local');
            Sanctum::actingAs($empAUser);
            $checkInRes = $this->post('/api/v1/attendances/check-in', [
                'check_in_lat' => -6.2,
                'check_in_long' => 106.8,
                'photo' => \Illuminate\Http\UploadedFile::fake()->image('selfie.jpg', 320, 240),
            ], ['Accept' => 'application/json'])->assertStatus(201);
            $this->assertSame('present', $checkInRes->json('data.status'));

            // 2. Yesterday: Store A has 1 incomplete checkout, Store B has 1 incomplete checkout
            $yesterday = $now->copy()->subDay()->toDateString();
            Attendance::create([
                'employee_id' => $empA->id,
                'date' => $yesterday,
                'check_in' => "{$yesterday} 10:00:00",
                'check_out' => null,
                'status' => 'present',
            ]);
            Attendance::create([
                'employee_id' => $empB->id,
                'date' => $yesterday,
                'check_in' => "{$yesterday} 11:00:00",
                'check_out' => null,
                'status' => 'present',
            ]);

            // 3. Complete checkout from 2 days ago MUST NOT be counted
            $twoDaysAgo = $now->copy()->subDays(2)->toDateString();
            Attendance::create([
                'employee_id' => $empA->id,
                'date' => $twoDaysAgo,
                'check_in' => "{$twoDaysAgo} 10:00:00",
                'check_out' => "{$twoDaysAgo} 18:00:00",
                'status' => 'present',
            ]);

            // HR sees all stores: incomplete_checkouts = 2, no late_today key
            Sanctum::actingAs($hr);
            $hrStats = $this->getJson('/api/v1/attendances/statistics')->assertStatus(200);
            $this->assertSame(2, $hrStats->json('data.incomplete_checkouts'));
            $this->assertArrayNotHasKey('late_today', $hrStats->json('data'));

            // Filter incomplete_checkout=1 returns 2 records for HR
            $hrList = $this->getJson('/api/v1/attendances?incomplete_checkout=1')->assertStatus(200);
            $this->assertCount(2, $hrList->json('data'));

            // Store Head (Manager A) only sees Store A: incomplete_checkouts = 1
            Sanctum::actingAs($mgrA);
            $mgrStats = $this->getJson('/api/v1/attendances/statistics')->assertStatus(200);
            $this->assertSame(1, $mgrStats->json('data.incomplete_checkouts'));

            $mgrList = $this->getJson('/api/v1/attendances?incomplete_checkout=1')->assertStatus(200);
            $this->assertCount(1, $mgrList->json('data'));
        } finally {
            Carbon::setTestNow();
        }
    }
}
