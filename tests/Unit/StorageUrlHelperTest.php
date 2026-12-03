<?php

namespace Tests\Unit;

use App\Helpers\StorageUrlHelper;
use Tests\TestCase;

class StorageUrlHelperTest extends TestCase
{
    public function test_allows_avif_and_standard_image_extensions(): void
    {
        $avifUrl = StorageUrlHelper::imageUrl('profile-pictures/male/3.avif');
        $this->assertNotNull($avifUrl);
        $this->assertStringEndsWith('/storage/profile-pictures/male/3.avif', $avifUrl);

        foreach (['avatars/a.jpg', 'avatars/b.jpeg', 'avatars/c.png', 'avatars/d.webp'] as $path) {
            $url = StorageUrlHelper::imageUrl($path);
            $this->assertNotNull($url, "Expected non-null URL for {$path}");
            $this->assertStringEndsWith('/storage/'.$path, $url);
        }
    }

    public function test_rejects_svg_gif_folders_and_bare_icon_tokens(): void
    {
        $invalidPaths = [
            null,
            '',
            '   ',
            'store',
            'wallet',
            'profile-pictures/',
            'icons/logo.svg',
            'avatars/anim.gif',
            '/storage/store',
        ];

        foreach ($invalidPaths as $path) {
            $this->assertNull(
                StorageUrlHelper::imageUrl($path),
                'Expected null for invalid path: '.var_export($path, true)
            );
        }
    }
}
