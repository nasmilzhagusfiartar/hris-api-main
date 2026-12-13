<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\ProfileChangeRequest;
use App\Models\ProfileChangeRequestAttachment;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ChangeRequestRetentionAndFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeRequestWithAttachment(EmployeeProfile $profile, User $user, string $status, int $daysAgo, string $fileName): array
    {
        $ts = now()->subDays($daysAgo);
        $req = ProfileChangeRequest::create([
            'employee_profile_id' => $profile->id,
            'requested_by' => $user->id,
            'section' => 'personal_identity',
            'payload' => ['city' => 'Bandung'],
            'changes' => [['field' => 'city', 'label' => 'City', 'old_value' => 'Jakarta', 'new_value' => 'Bandung']],
            'status' => $status,
            'reviewed_at' => $status === ProfileChangeRequest::STATUS_PENDING ? null : $ts,
        ]);
        $req->forceFill(['created_at' => $ts, 'updated_at' => $ts])->save();

        $path = "profile-change-requests/{$req->id}/{$fileName}";
        Storage::disk('local')->put($path, 'dummy-file-content');

        $att = ProfileChangeRequestAttachment::create([
            'profile_change_request_id' => $req->id,
            'original_name' => $fileName,
            'stored_path' => $path,
            'disk' => 'local',
            'mime_type' => 'application/pdf',
            'size_bytes' => 18,
        ]);

        return [$req, $att, $path];
    }

    public function test_default_index_returns_only_pending_and_retention_prunes_only_old_finalized_attachments(): void
    {
        Storage::fake('local');

        $hr = User::factory()->create(['email' => 'hr-pcr-ret@example.com']);
        $hr->syncRoles(['hr']);

        $empUser = User::factory()->create(['email' => 'emp-pcr-ret@example.com']);
        $empUser->syncRoles(['employee']);
        $profile = EmployeeProfile::create([
            'user_id' => $empUser->id,
            'code' => 'EMP-PCR-01',
            'identity_number' => '3171999900001111',
            'phone' => '081299991111',
            'date_of_birth' => '1994-01-01',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '10110',
        ]);

        [$oldApproved, $attOldApproved, $pathOldApproved] = $this->makeRequestWithAttachment($profile, $empUser, 'approved', 100, 'old-approved.pdf');
        [$oldRejected, $attOldRejected, $pathOldRejected] = $this->makeRequestWithAttachment($profile, $empUser, 'rejected', 120, 'old-rejected.pdf');
        [$oldCancelled, $attOldCancelled, $pathOldCancelled] = $this->makeRequestWithAttachment($profile, $empUser, 'cancelled', 95, 'old-cancelled.pdf');
        [$recentApproved, $attRecentApproved, $pathRecentApproved] = $this->makeRequestWithAttachment($profile, $empUser, 'approved', 30, 'recent-approved.pdf');
        [$oldPending, $attOldPending, $pathOldPending] = $this->makeRequestWithAttachment($profile, $empUser, 'pending', 150, 'old-pending.pdf');

        // Default index returns only pending
        Sanctum::actingAs($hr);
        $defaultRes = $this->getJson('/api/v1/profile-change-requests')->assertOk();
        $defaultIds = collect($defaultRes->json('data.data'))->pluck('id')->all();
        $this->assertSame([$oldPending->id], $defaultIds);

        // status=all returns all 5
        $allRes = $this->getJson('/api/v1/profile-change-requests?status=all')->assertOk();
        $this->assertCount(5, $allRes->json('data.data'));

        // Run retention command
        $this->artisan('profile-change-requests:prune-attachments')->assertExitCode(0);

        // Old finalized files are removed and marked file_deleted_at, request records remain intact
        Storage::disk('local')->assertMissing($pathOldApproved);
        Storage::disk('local')->assertMissing($pathOldRejected);
        Storage::disk('local')->assertMissing($pathOldCancelled);
        $this->assertNotNull($attOldApproved->fresh()->file_deleted_at);
        $this->assertNotNull($attOldRejected->fresh()->file_deleted_at);
        $this->assertNotNull($attOldCancelled->fresh()->file_deleted_at);
        $this->assertDatabaseHas('profile_change_requests', ['id' => $oldApproved->id]);

        // Recent finalized and pending (even if > 90 days) are untouched
        Storage::disk('local')->assertExists($pathRecentApproved);
        Storage::disk('local')->assertExists($pathOldPending);
        $this->assertNull($attRecentApproved->fresh()->file_deleted_at);
        $this->assertNull($attOldPending->fresh()->file_deleted_at);

        // Detail endpoint marks removed attachment and download returns 410
        $detail = $this->getJson("/api/v1/profile-change-requests/{$oldApproved->id}")->assertOk();
        $this->assertTrue($detail->json('data.attachments.0.is_removed'));
        $this->assertNull($detail->json('data.attachments.0.download_url'));

        $this->getJson("/api/v1/profile-change-requests/{$oldApproved->id}/attachments/{$attOldApproved->id}")
            ->assertStatus(410);
    }
}
