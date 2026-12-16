<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\LeaveType;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\Store;
use App\Models\User;
use App\Services\LeaveBalanceService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class LeaveReviewPanelTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->storeA = Store::create([
            'code' => 'REV-A',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Review A',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'is_active' => true,
        ]);

        $this->storeB = Store::create([
            'code' => 'REV-B',
            'type' => Store::TYPE_STORE,
            'name' => 'Toys City Review B',
            'brand' => 'Toys City',
            'city' => 'Bogor',
            'is_active' => true,
        ]);
    }

    private function createStaff(string $name, string $email, string $role, Store $store): EmployeeProfile
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => $email,
            'is_active' => true,
        ]);
        $user->syncRoles([$role]);

        $profile = EmployeeProfile::create([
            'user_id' => $user->id,
            'code' => 'EMP-'.substr(md5($email), 0, 6),
            'identity_number' => '317103'.random_int(1000000000, 9999999999),
            'phone' => '0812'.random_int(10000000, 99999999),
            'date_of_birth' => '1994-01-01',
            'gender' => 'female',
            'place_of_birth' => 'Bekasi',
            'address' => 'Bekasi',
            'city' => 'Bekasi',
            'postal_code' => '17411',
        ]);

        JobInformation::create([
            'employee_id' => $profile->id,
            'store_id' => $store->id,
            'job_title' => $role === 'manager' ? 'Kepala Toko' : 'Kasir',
            'years_experience' => 2,
            'status' => JobStatus::ACTIVE->value,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'work_location' => 'store',
            'start_date' => '2024-01-01',
            'monthly_salary' => 5500000,
        ]);

        return $profile->load('user', 'jobInformation.store');
    }

    public function test_reject_requires_reason_saves_note_visible_to_employee_and_show_enforces_scope_and_balance(): void
    {
        $hr = $this->createStaff('HR Reviewer', 'hr-rev@example.com', 'hr', $this->storeA);
        $mgrA = $this->createStaff('Manager A', 'mgra-rev@example.com', 'manager', $this->storeA);
        $this->storeA->update(['head_user_id' => $mgrA->user_id]);
        $empA = $this->createStaff('Nadia Store A', 'empa-rev@example.com', 'employee', $this->storeA);
        $empB = $this->createStaff('Budi Store B', 'empb-rev@example.com', 'employee', $this->storeB);

        $leaveA = LeaveRequest::create([
            'employee_id' => $empA->id,
            'leave_type' => LeaveType::ANNUAL_LEAVE->value,
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(6)->toDateString(),
            'total_days' => 2,
            'reason' => 'Keperluan keluarga penting',
            'status' => LeaveRequest::STATUS_PENDING,
        ]);

        $leaveB = LeaveRequest::create([
            'employee_id' => $empB->id,
            'leave_type' => LeaveType::ANNUAL_LEAVE->value,
            'start_date' => now()->addDays(7)->toDateString(),
            'end_date' => now()->addDays(8)->toDateString(),
            'total_days' => 2,
            'reason' => 'Acara keluarga',
            'status' => LeaveRequest::STATUS_PENDING,
        ]);

        // 1. Scope check on GET /leave-requests/{id}
        Sanctum::actingAs($mgrA->user);
        $this->getJson("/api/v1/leave-requests/{$leaveB->id}")->assertStatus(403);

        Sanctum::actingAs($empB->user);
        $this->getJson("/api/v1/leave-requests/{$leaveA->id}")->assertStatus(403);

        // 2. Review panel detail matches LeaveBalanceService
        Sanctum::actingAs($hr->user);
        $detailRes = $this->getJson("/api/v1/leave-requests/{$leaveA->id}")->assertStatus(200);
        $expectedBalance = app(LeaveBalanceService::class)->getAnnualLeaveSummary($empA);
        $this->assertSame($expectedBalance['entitled'], $detailRes->json('data.employee_leave_balance.entitled'));
        $this->assertSame($expectedBalance['used'], $detailRes->json('data.employee_leave_balance.used'));
        $this->assertSame($expectedBalance['pending'], $detailRes->json('data.employee_leave_balance.pending'));
        $this->assertSame($expectedBalance['remaining'], $detailRes->json('data.employee_leave_balance.remaining'));

        // 3. Reject without reason or < 5 chars -> 422
        $this->postJson("/api/v1/leave-requests/reject/{$leaveA->id}", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $this->postJson("/api/v1/leave-requests/reject/{$leaveA->id}", ['reason' => 'No'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        // 4. Reject with valid reason -> 200, saved in DB, visible in employee's my-leave-requests & notification
        $rejectReason = 'Jadwal peak season akhir tahun sedang padat';
        $this->postJson("/api/v1/leave-requests/reject/{$leaveA->id}", ['reason' => $rejectReason])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.decision_note', $rejectReason)
            ->assertJsonPath('data.decided_by.name', 'HR Reviewer');

        Sanctum::actingAs($empA->user);
        $this->getJson('/api/v1/my-leave-requests')
            ->assertStatus(200)
            ->assertJsonPath('data.0.status', 'rejected')
            ->assertJsonPath('data.0.decision_note', $rejectReason);

        $notif = DB::table('notifications')
            ->where('notifiable_id', $empA->user_id)
            ->latest('created_at')
            ->first();
        $this->assertNotNull($notif);
        $this->assertStringContainsString($rejectReason, $notif->data);

        // 5. Approve with optional note
        Sanctum::actingAs($hr->user);
        $this->postJson("/api/v1/leave-requests/approve/{$leaveB->id}", ['note' => 'Disetujui, harap serah terima shift'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.decision_note', 'Disetujui, harap serah terima shift');
    }
}
