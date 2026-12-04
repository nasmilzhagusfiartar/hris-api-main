<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

class SafeProfileAttachmentFile implements ValidationRule
{
    private const ALLOWED_MIMES = [
        'image/jpeg',
        'image/png',
        'application/pdf',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail("The {$attribute} must be a valid JPG, PNG, or PDF file.");

            return;
        }

        $realPath = $value->getRealPath();
        if (! $realPath || ! is_readable($realPath)) {
            $fail("The {$attribute} could not be read.");

            return;
        }

        // 1. Inspect actual bytes via finfo (ignore client-supplied extension/MIME)
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = strtolower((string) $finfo->file($realPath));

        if (! in_array($detectedMime, self::ALLOWED_MIMES, true)) {
            $fail("The {$attribute} must be a genuine JPG, PNG, or PDF file.");

            return;
        }

        // 2. Inspect raw magic bytes
        $handle = @fopen($realPath, 'rb');
        if ($handle === false) {
            $fail("The {$attribute} could not be read.");

            return;
        }
        $header = (string) fread($handle, 16);
        fclose($handle);

        if ($detectedMime === 'application/pdf') {
            if (! str_starts_with($header, '%PDF-')) {
                $fail("The {$attribute} is not a valid PDF document.");

                return;
            }

            return;
        }

        if ($detectedMime === 'image/jpeg') {
            if (! str_starts_with($header, "\xFF\xD8\xFF")) {
                $fail("The {$attribute} is not a valid JPEG image.");

                return;
            }
        } elseif ($detectedMime === 'image/png') {
            if (! str_starts_with($header, "\x89PNG\r\n\x1A\n")) {
                $fail("The {$attribute} is not a valid PNG image.");

                return;
            }
        }

        // 3. Verify raster image dimensions
        $imageInfo = @getimagesize($realPath);
        if ($imageInfo === false || empty($imageInfo[0]) || empty($imageInfo[1])) {
            $fail("The {$attribute} is not a valid image file.");

            return;
        }

        $imageMime = strtolower((string) ($imageInfo['mime'] ?? ''));
        if (! in_array($imageMime, ['image/jpeg', 'image/png'], true)) {
            $fail("The {$attribute} must be a genuine JPG or PNG image.");
        }
    }
}
