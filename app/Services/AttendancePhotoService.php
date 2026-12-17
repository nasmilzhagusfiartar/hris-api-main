<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AttendancePhotoService
{
    public const DISK = 'local';

    public const MAX_WIDTH = 640;

    public const JPEG_QUALITY = 70;

    /**
     * Re-encode an uploaded selfie photo into a stripped, resized JPEG (max 640px wide, quality 70)
     * using GD and save it on the private local disk under attendances/{Y}/{m}/{uuid}.jpg.
     * Re-encoding via GD strips all EXIF/GPS/camera metadata automatically.
     */
    public function store(UploadedFile $file): string
    {
        $realPath = $file->getRealPath();
        if (! $realPath || ! is_readable($realPath)) {
            throw new \InvalidArgumentException('Uploaded photo cannot be read.');
        }

        $rawBytes = @file_get_contents($realPath);
        if ($rawBytes === false || $rawBytes === '') {
            throw new \InvalidArgumentException('Uploaded photo is empty or unreadable.');
        }

        $source = @imagecreatefromstring($rawBytes);
        if (! $source) {
            throw new \InvalidArgumentException('Uploaded file is not a valid image.');
        }

        try {
            $srcWidth = imagesx($source);
            $srcHeight = imagesy($source);

            if ($srcWidth < 1 || $srcHeight < 1) {
                throw new \InvalidArgumentException('Invalid image dimensions.');
            }

            if ($srcWidth > self::MAX_WIDTH) {
                $dstWidth = self::MAX_WIDTH;
                $dstHeight = max(1, (int) round(($srcHeight / $srcWidth) * self::MAX_WIDTH));
            } else {
                $dstWidth = $srcWidth;
                $dstHeight = $srcHeight;
            }

            $canvas = imagecreatetruecolor($dstWidth, $dstHeight);
            // Fill white background in case source PNG/WebP has transparency
            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $white);
            imagecopyresampled($canvas, $source, 0, 0, 0, 0, $dstWidth, $dstHeight, $srcWidth, $srcHeight);

            ob_start();
            imagejpeg($canvas, null, self::JPEG_QUALITY);
            $jpegBytes = (string) ob_get_clean();

            imagedestroy($canvas);

            if ($jpegBytes === '') {
                throw new \RuntimeException('Failed to encode selfie photo.');
            }

            $now = now('Asia/Jakarta');
            $relativePath = sprintf(
                'attendances/%s/%s/%s.jpg',
                $now->format('Y'),
                $now->format('m'),
                (string) Str::uuid()
            );

            Storage::disk(self::DISK)->put($relativePath, $jpegBytes);

            return $relativePath;
        } finally {
            imagedestroy($source);
        }
    }

    public function delete(?string $relativePath): bool
    {
        if (! $relativePath) {
            return false;
        }

        $disk = Storage::disk(self::DISK);
        if ($disk->exists($relativePath)) {
            return $disk->delete($relativePath);
        }

        return false;
    }

    public function exists(?string $relativePath): bool
    {
        if (! $relativePath) {
            return false;
        }

        return Storage::disk(self::DISK)->exists($relativePath);
    }

    public function get(?string $relativePath): ?string
    {
        if (! $relativePath) {
            return null;
        }

        $disk = Storage::disk(self::DISK);
        if (! $disk->exists($relativePath)) {
            return null;
        }

        return $disk->get($relativePath);
    }

    /**
     * Determine whether the given user is authorized to view selfie photos for an attendance record:
     * owner, HR, Admin, Super-Admin, or Manager of the employee's assigned store.
     */
    public static function canViewPhoto(?User $actor, Attendance $attendance): bool
    {
        if (! $actor) {
            return false;
        }

        if ($actor->employeeProfile && (int) $attendance->employee_id === (int) $actor->employeeProfile->id) {
            return true;
        }

        if ($actor->hasAnyRole(['super-admin', 'admin', 'hr'])) {
            return true;
        }

        if ($actor->hasRole('manager')) {
            $attendance->loadMissing('employee.jobInformation');
            $storeId = $attendance->employee?->jobInformation?->store_id;
            if ($storeId !== null) {
                return in_array((int) $storeId, $actor->managedStoreIds(), true);
            }
        }

        return false;
    }
}
