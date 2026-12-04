<?php

namespace Tests\Feature;

use App\Models\EmployeeProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EmployeeProfilePhotoUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->hr = User::factory()->create(['is_active' => true]);
        $this->hr->syncRoles(['hr']);
    }

    public function test_hr_can_upload_jpg_and_png_profile_photos_on_create_and_edit_without_losing_photo(): void
    {
        Storage::fake('public');

        $jpgFile = UploadedFile::fake()->image('avatar.jpg', 200, 200);

        $createRes = $this->actingAs($this->hr, 'sanctum')->post('/api/v1/employees', [
            'name' => 'Foto Karyawan',
            'email' => 'foto.karyawan@example.com',
            'password' => 'Password123!',
            'roles' => ['employee'],
            'profile_photo' => $jpgFile,
            'identity_number' => '3174091122334455',
            'phone' => '081234567890',
            'date_of_birth' => '1995-05-15',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Sudirman No. 1',
            'city' => 'Jakarta',
            'postal_code' => '10220',
            'job_title' => 'Kasir',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'store',
            'start_date' => '2026-01-10',
            'monthly_salary' => 6000000,
            'bank_name' => 'bca',
            'account_number' => '7788990011',
            'account_holder_name' => 'Foto Karyawan',
            'educations' => [
                [
                    'level' => 's1',
                    'institution' => 'UI',
                    'start_year' => 2013,
                    'end_year' => 2017,
                    'is_highest' => true,
                ],
            ],
            'emergency_contacts' => [
                [
                    'full_name' => 'Keluarga Foto',
                    'relationship' => 'Parent',
                    'phone' => '081299998888',
                ],
            ],
        ], ['Accept' => 'application/json']);

        $createRes->assertStatus(201);
        $empId = $createRes->json('data.id');
        $photoUrl = $createRes->json('data.user.profile_photo');

        $this->assertNotNull($photoUrl);
        $this->assertStringContainsString('/storage/users/', $photoUrl);
        $this->assertMatchesRegularExpression('/\.jpg$/i', $photoUrl);

        $emp = EmployeeProfile::with('user')->findOrFail($empId);
        $storedJpgPath = $emp->user->profile_photo;
        $this->assertStringStartsWith('users/', $storedJpgPath);
        Storage::disk('public')->assertExists($storedJpgPath);

        // Update WITHOUT uploading a new photo -> existing photo must be preserved!
        $noPhotoUpd = $this->actingAs($this->hr, 'sanctum')->putJson("/api/v1/employees/{$empId}", [
            'phone' => '081299990001',
            'profile_photo' => null,
        ]);
        $noPhotoUpd->assertOk();
        $emp->refresh();
        $this->assertSame($storedJpgPath, $emp->user->profile_photo);

        // Update WITH a new PNG photo -> old JPG deleted, new PNG saved & returned
        $pngFile = UploadedFile::fake()->image('avatar-new.png', 200, 200);
        $pngUpd = $this->actingAs($this->hr, 'sanctum')->post("/api/v1/employees/{$empId}", [
            '_method' => 'PUT',
            'profile_photo' => $pngFile,
        ], ['Accept' => 'application/json']);

        $pngUpd->assertOk();
        $newPhotoUrl = $pngUpd->json('data.user.profile_photo');
        $this->assertNotNull($newPhotoUrl);
        $this->assertMatchesRegularExpression('/\.png$/i', $newPhotoUrl);

        $emp->refresh();
        $storedPngPath = $emp->user->profile_photo;
        $this->assertNotSame($storedJpgPath, $storedPngPath);
        Storage::disk('public')->assertMissing($storedJpgPath);
        Storage::disk('public')->assertExists($storedPngPath);
    }
}
