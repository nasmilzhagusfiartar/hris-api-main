<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Storage;

class StorageUrlHelper
{
    /**
     * Resolve a stored image path into a public URL only if it points to a valid image filename.
     * Prevents folder paths or Lucide icon tokens (e.g. "store", "wallet") from becoming "/storage/store".
     */
    public static function imageUrl(?string $path): ?string
    {
        if (! is_string($path)) {
            return null;
        }

        $trimmed = trim($path);
        if ($trimmed === '' || str_ends_with($trimmed, '/')) {
            return null;
        }

        if (str_contains($trimmed, '/storage/')) {
            $trimmed = ltrim(substr($trimmed, strpos($trimmed, '/storage/') + 9), '/');
        }

        $trimmed = ltrim($trimmed, '/');
        $trimmed = preg_replace('#^(?:public/|storage/)+#i', '', $trimmed) ?? $trimmed;
        if ($trimmed === '') {
            return null;
        }

        // Allow jpg, jpeg, png, webp, avif for display (svg and gif remain disallowed)
        if (! preg_match('/\.(jpg|jpeg|png|webp|avif)$/i', $trimmed)) {
            return null;
        }

        return Storage::disk('public')->url($trimmed);
    }
}
