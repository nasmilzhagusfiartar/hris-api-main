<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\EmployeeProfile;
use App\Models\JobInformation;
use App\Models\Store;
use App\Models\User;
use App\Services\AttendancePhotoService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceSelfiePhotoTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private User $admin;

    private User $hr;

    private User $managerA;

    private User $managerB;

    private User $empA;

    private EmployeeProfile $profileA;

    private User $empB;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake(AttendancePhotoService::DISK);

        $this->seed(PermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['email' => 'admin-selfie@hip.co.id', 'is_active' => true]);
        $this->admin->assignRole('admin');

        $this->hr = User::factory()->create(['email' => 'hr-selfie@hip.co.id', 'is_active' => true]);
        $this->hr->assignRole('hr');

        $this->managerA = User::factory()->create(['email' => 'mgr-a-selfie@hip.co.id', 'is_active' => true]);
        $this->managerA->assignRole('manager');

        $this->managerB = User::factory()->create(['email' => 'mgr-b-selfie@hip.co.id', 'is_active' => true]);
        $this->managerB->assignRole('manager');

        $this->storeA = Store::create([
            'code' => 'SA-01',
            'name' => 'Toys City Store A',
            'brand' => 'Toys City',
            'city' => 'Jakarta',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
            'head_user_id' => $this->managerA->id,
        ]);
        $this->storeB = Store::create([
            'code' => 'SB-02',
            'name' => 'Toys City Store B',
            'brand' => 'Toys City',
            'city' => 'Bekasi',
            'type' => Store::TYPE_STORE,
            'is_active' => true,
            'head_user_id' => $this->managerB->id,
        ]);

        [$this->empA, $this->profileA] = $this->createEmployee('emp-a-selfie@hip.co.id', $this->storeA, '3171011708950031');
        [$this->empB] = $this->createEmployee('emp-b-selfie@hip.co.id', $this->storeB, '3171011808950032');
    }

    private function createEmployee(string $email, Store $store, string $nik): array
    {
        $u = User::factory()->create(['email' => $email, 'is_active' => true]);
        $u->assignRole('employee');
        $p = EmployeeProfile::create([
            'user_id' => $u->id,
            'code' => 'EMP'.random_int(10000, 99999),
            'identity_number' => $nik,
            'phone' => '0812'.random_int(10000000, 99999999),
            'date_of_birth' => '1995-08-17',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Test',
            'city' => 'Jakarta',
            'postal_code' => '12345',
        ]);
        JobInformation::create([
            'employee_id' => $p->id,
            'store_id' => $store->id,
            'job_title' => 'Sales Associate',
            'years_experience' => 1,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2025-01-01',
            'monthly_salary' => 5000000,
        ]);

        return [$u, $p];
    }

    /**
     * Build a JPEG UploadedFile that contains an artificial EXIF APP1 segment (e.g. camera GPS tag).
     */
    private function makeJpegWithExif(int $width = 1200, int $height = 900): UploadedFile
    {
        $img = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($img, 45, 90, 140);
        imagefill($img, 0, 0, $bg);
        ob_start();
        imagejpeg($img, null, 85);
        $jpeg = (string) ob_get_clean();
        imagedestroy($img);

        // Inject synthetic APP1 EXIF marker right after SOI (FF D8)
        $exifPayload = "Exif\0\0FAKE_CAMERA_GPS_EXIF_DATA";
        $app1Len = strlen($exifPayload) + 2;
        $app1 = "\xFF\xE1".pack('n', $app1Len).$exifPayload;
        $jpegWithExif = substr($jpeg, 0, 2).$app1.substr($jpeg, 2);

        $tmp = tempnam(sys_get_temp_dir(), 'selfie_exif_').'.jpg';
        file_put_contents($tmp, $jpegWithExif);

        return new UploadedFile($tmp, 'selfie.jpg', 'image/jpeg', null, true);
    }

    public function test_check_in_and_check_out_without_photo_return_422(): void
    {
        Sanctum::actingAs($this->empA);

        $this->postJson('/api/v1/attendances/check-in', [
            'check_in_lat' => -6.2,
            'check_in_long' => 106.8,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        // Create check-in so we can test check-out without photo
        Attendance::create([
            'employee_id' => $this->profileA->id,
            'date' => now()->toDateString(),
            'check_in' => now(),
            'status' => 'present',
        ]);

        $this->postJson('/api/v1/attendances/check-out', [
            'check_out_lat' => -6.2,
            'check_out_long' => 106.8,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);
    }

    public function test_check_in_and_out_store_reencoded_exif_stripped_jpeg_on_private_disk_and_enforce_photo_authorization(): void
    {
        Sanctum::actingAs($this->empA);

        $inFile = $this->makeJpegWithExif(1200, 900);
        $inRes = $this->post('/api/v1/attendances/check-in', [
            'check_in_lat' => -6.2654,
            'check_in_long' => 106.7832,
            'photo' => $inFile,
        ], ['Accept' => 'application/json'])
            ->assertStatus(201)
            ->assertJsonPath('data.has_check_in_photo', true)
            ->assertJsonPath('data.has_check_out_photo', false);

        $attendanceId = $inRes->json('data.id');
        $attendance = Attendance::findOrFail($attendanceId);

        // Stored on private local disk under attendances/YYYY/MM/uuid.jpg
        $this->assertMatchesRegularExpression('#^attendances/\d{4}/\d{2}/[a-f0-9\-]+\.jpg$#', $attendance->check_in_photo);
        Storage::disk(AttendancePhotoService::DISK)->assertExists($attendance->check_in_photo);

        // Re-encoded JPEG: width <= 640px and EXIF stripped
        $storedBytes = Storage::disk(AttendancePhotoService::DISK)->get($attendance->check_in_photo);
        $this->assertStringNotContainsString('FAKE_CAMERA_GPS_EXIF_DATA', $storedBytes);
        $dims = getimagesizefromstring($storedBytes);
        $this->assertNotFalse($dims);
        $this->assertLessThanOrEqual(640, $dims[0]);
        $this->assertSame('image/jpeg', $dims['mime']);

        // Check-out with photo
        $outRes = $this->post('/api/v1/attendances/check-out', [
            'check_out_lat' => -6.2655,
            'check_out_long' => 106.7833,
            'photo' => UploadedFile::fake()->image('out.png', 800, 600),
        ], ['Accept' => 'application/json'])
            ->assertStatus(200)
            ->assertJsonPath('data.has_check_out_photo', true);

        $attendance->refresh();
        Storage::disk(AttendancePhotoService::DISK)->assertExists($attendance->check_out_photo);

        // --- AUTHORIZATION MATRIX ---
        // 1. Owner can view own photo (200, Cache-Control: no-store, NO attendance_photo_viewed audit log)
        $ownerRes = $this->get("/api/v1/attendances/{$attendanceId}/photo/in")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', (string) $ownerRes->headers->get('Cache-Control'));
        $this->assertSame(0, DB::table('audit_logs')->where('event', 'attendance_photo_viewed')->count());

        // 2. Same-store Manager can view (200 + audit log attendance_photo_viewed)
        Sanctum::actingAs($this->managerA);
        $this->get("/api/v1/attendances/{$attendanceId}/photo/in")->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'attendance_photo_viewed')->where('user_id', $this->managerA->id)->count());

        // 3. HR & Admin can view (200 + audit log)
        Sanctum::actingAs($this->hr);
        $this->get("/api/v1/attendances/{$attendanceId}/photo/out")->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'attendance_photo_viewed')->where('user_id', $this->hr->id)->count());

        Sanctum::actingAs($this->admin);
        $this->get("/api/v1/attendances/{$attendanceId}/photo/in")->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'attendance_photo_viewed')->where('user_id', $this->admin->id)->count());

        // 4. Other-store Manager -> 403 + access_denied audit log
        Sanctum::actingAs($this->managerB);
        $this->getJson("/api/v1/attendances/{$attendanceId}/photo/in")->assertStatus(403);
        $this->assertTrue(
            DB::table('audit_logs')->where('event', 'access_denied')->where('user_id', $this->managerB->id)->exists()
        );

        // 5. Another Employee -> 403 + access_denied audit log
        Sanctum::actingAs($this->empB);
        $this->getJson("/api/v1/attendances/{$attendanceId}/photo/in")->assertStatus(403);
        $this->assertTrue(
            DB::table('audit_logs')->where('event', 'access_denied')->where('user_id', $this->empB->id)->exists()
        );
    }

    public function test_prune_command_deletes_old_photos_sets_purged_at_and_preserves_attendance_and_recent_photos(): void
    {
        $oldPath = 'attendances/2026/01/old-selfie.jpg';
        $recentPath = 'attendances/2026/12/recent-selfie.jpg';
        Storage::disk(AttendancePhotoService::DISK)->put($oldPath, 'old-jpeg-bytes');
        Storage::disk(AttendancePhotoService::DISK)->put($recentPath, 'recent-jpeg-bytes');

        $oldAtt = Attendance::create([
            'employee_id' => $this->profileA->id,
            'date' => now('Asia/Jakarta')->subDays(95)->toDateString(),
            'check_in' => now('Asia/Jakarta')->subDays(95),
            'check_in_lat' => -6.2,
            'check_in_long' => 106.8,
            'check_in_photo' => $oldPath,
            'status' => 'present',
        ]);

        $recentAtt = Attendance::create([
            'employee_id' => $this->profileA->id,
            'date' => now('Asia/Jakarta')->subDays(10)->toDateString(),
            'check_in' => now('Asia/Jakarta')->subDays(10),
            'check_in_lat' => -6.2,
            'check_in_long' => 106.8,
            'check_in_photo' => $recentPath,
            'status' => 'present',
        ]);

        $this->artisan('attendances:prune-photos')->assertExitCode(0);

        $oldAtt->refresh();
        $recentAtt->refresh();

        // Old photo deleted, path cleared, photo_purged_at set, attendance data intact
        Storage::disk(AttendancePhotoService::DISK)->assertMissing($oldPath);
        $this->assertNull($oldAtt->check_in_photo);
        $this->assertNotNull($oldAtt->photo_purged_at);
        $this->assertNotNull($oldAtt->check_in);
        $this->assertEquals(-6.2, (float) $oldAtt->check_in_lat);

        // Recent photo untouched
        Storage::disk(AttendancePhotoService::DISK)->assertExists($recentPath);
        $this->assertSame($recentPath, $recentAtt->check_in_photo);
        $this->assertNull($recentAtt->photo_purged_at);
    }

    public function test_legacy_attendance_without_photo_still_renders_normally(): void
    {
        $legacy = Attendance::create([
            'employee_id' => $this->profileA->id,
            'date' => now()->subDay()->toDateString(),
            'check_in' => now()->subDay(),
            'status' => 'present',
        ]);

        Sanctum::actingAs($this->empA);
        $this->getJson('/api/v1/my-attendances')
            ->assertOk()
            ->assertJsonPath('data.0.id', $legacy->id)
            ->assertJsonPath('data.0.has_check_in_photo', false)
            ->assertJsonPath('data.0.has_check_out_photo', false)
            ->assertJsonPath('data.0.photo_purged_at', null);
    }
}
