<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProfilePhotoUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_valid_photo_upload_saves_file_returns_url_and_logs_audit(): void
    {
        $user = User::factory()->create(['email' => 'photo-valid@example.com']);
        $user->syncRoles(['employee']);

        Sanctum::actingAs($user);

        $file = UploadedFile::fake()->image('avatar.png', 400, 400);

        $res = $this->postJson('/api/v1/my-profile/photo', [
            'photo' => $file,
        ])->assertOk()
            ->assertJsonPath('success', true);

        $url = $res->json('data.profile_photo');
        $this->assertNotEmpty($url);
        $this->assertStringContainsString('/storage/users/', $url);

        $user->refresh();
        $this->assertNotNull($user->profile_photo);
        $this->assertStringStartsWith('users/', $user->profile_photo);
        Storage::disk('public')->assertExists($user->profile_photo);

        $this->assertTrue(
            DB::table('audit_logs')
                ->where('event', 'profile_photo_updated')
                ->where('user_id', $user->id)
                ->exists()
        );
    }

    public function test_non_image_file_renamed_to_jpg_returns_422(): void
    {
        $user = User::factory()->create([
            'email' => 'photo-fake@example.com',
            'profile_photo' => null,
        ]);
        $user->syncRoles(['employee']);

        Sanctum::actingAs($user);

        $fakePhpAsJpg = UploadedFile::fake()->createWithContent(
            'malicious.jpg',
            '<?php echo "pwned"; ?>'
        );

        $this->postJson('/api/v1/my-profile/photo', [
            'photo' => $fakePhpAsJpg,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        $this->assertNull($user->fresh()->profile_photo);
    }

    public function test_file_larger_than_2mb_returns_422(): void
    {
        $user = User::factory()->create([
            'email' => 'photo-big@example.com',
            'profile_photo' => null,
        ]);
        $user->syncRoles(['employee']);

        Sanctum::actingAs($user);

        $oversized = UploadedFile::fake()->image('huge.jpg', 1000, 1000)->size(2500);

        $this->postJson('/api/v1/my-profile/photo', [
            'photo' => $oversized,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        $this->assertNull($user->fresh()->profile_photo);
    }

    public function test_replacing_and_deleting_photo_removes_old_file_and_logs_audit(): void
    {
        $user = User::factory()->create(['email' => 'photo-replace@example.com']);
        $user->syncRoles(['employee']);

        Sanctum::actingAs($user);

        // First upload
        $this->postJson('/api/v1/my-profile/photo', [
            'photo' => UploadedFile::fake()->image('first.jpg', 300, 300),
        ])->assertOk();

        $firstPath = $user->fresh()->profile_photo;
        $this->assertNotNull($firstPath);
        Storage::disk('public')->assertExists($firstPath);

        // Replace with second upload
        $this->postJson('/api/v1/my-profile/photo', [
            'photo' => UploadedFile::fake()->image('second.png', 300, 300),
        ])->assertOk();

        $secondPath = $user->fresh()->profile_photo;
        $this->assertNotNull($secondPath);
        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);

        // Delete photo
        $this->deleteJson('/api/v1/my-profile/photo')
            ->assertOk()
            ->assertJsonPath('data.profile_photo', null);

        $this->assertNull($user->fresh()->profile_photo);
        Storage::disk('public')->assertMissing($secondPath);

        $this->assertTrue(
            DB::table('audit_logs')
                ->where('event', 'profile_photo_removed')
                ->where('user_id', $user->id)
                ->exists()
        );
    }

    public function test_user_cannot_modify_another_users_photo_even_if_user_id_is_sent(): void
    {
        $actor = User::factory()->create(['email' => 'actor-photo@example.com']);
        $actor->syncRoles(['employee']);

        $victim = User::factory()->create([
            'email' => 'victim-photo@example.com',
            'profile_photo' => 'users/victim-original.jpg',
        ]);
        $victim->syncRoles(['employee']);
        Storage::disk('public')->put('users/victim-original.jpg', 'victim-bytes');

        Sanctum::actingAs($actor);

        $this->postJson('/api/v1/my-profile/photo', [
            'user_id' => $victim->id,
            'photo' => UploadedFile::fake()->image('actor.jpg', 200, 200),
        ])->assertOk();

        // Victim remains completely untouched
        $this->assertSame('users/victim-original.jpg', $victim->fresh()->profile_photo);
        Storage::disk('public')->assertExists('users/victim-original.jpg');

        // Only actor was updated
        $this->assertNotNull($actor->fresh()->profile_photo);
    }

    public function test_all_active_roles_can_upload_and_remove_own_profile_photo(): void
    {
        $roles = ['employee', 'manager', 'hr', 'finance', 'security', 'super-admin'];

        foreach ($roles as $role) {
            $user = User::factory()->create(['email' => "photo-{$role}@example.com"]);
            $user->syncRoles([$role]);

            Sanctum::actingAs($user);

            $this->postJson('/api/v1/my-profile/photo', [
                'photo' => UploadedFile::fake()->image("{$role}.webp", 250, 250),
            ])->assertOk()
                ->assertJsonPath('success', true);

            $path = $user->fresh()->profile_photo;
            $this->assertNotNull($path, "Expected photo upload to succeed for role '{$role}'.");
            Storage::disk('public')->assertExists($path);

            $this->deleteJson('/api/v1/my-profile/photo')
                ->assertOk()
                ->assertJsonPath('data.profile_photo', null);

            $this->assertNull($user->fresh()->profile_photo);
            Storage::disk('public')->assertMissing($path);
        }
    }
}
