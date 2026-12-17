<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Services\AttendancePhotoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneAttendancePhotosCommand extends Command
{
    protected $signature = 'attendances:prune-photos {--days= : Override retention days}';

    protected $description = 'Delete attendance selfie photos older than the configured retention period while preserving attendance records.';

    public function handle(AttendancePhotoService $photoService): int
    {
        $days = $this->option('days') !== null && $this->option('days') !== ''
            ? max(1, (int) $this->option('days'))
            : max(1, (int) config('app.attendance_photo_retention_days', 90));

        $cutoffDate = now('Asia/Jakarta')->subDays($days)->toDateString();

        $attendances = Attendance::withTrashed()
            ->whereDate('date', '<', $cutoffDate)
            ->where(function ($q) {
                $q->whereNotNull('check_in_photo')
                    ->orWhereNotNull('check_out_photo');
            })
            ->get();

        $filesDeleted = 0;
        $recordsUpdated = 0;

        foreach ($attendances as $attendance) {
            if ($attendance->check_in_photo && $photoService->delete($attendance->check_in_photo)) {
                $filesDeleted++;
            }
            if ($attendance->check_out_photo && $photoService->delete($attendance->check_out_photo)) {
                $filesDeleted++;
            }

            $attendance->check_in_photo = null;
            $attendance->check_out_photo = null;
            $attendance->photo_purged_at = now();
            $attendance->save();
            $recordsUpdated++;
        }

        Log::info('Attendance selfie photos pruned', [
            'retention_days' => $days,
            'cutoff_date' => $cutoffDate,
            'files_deleted' => $filesDeleted,
            'records_updated' => $recordsUpdated,
        ]);

        $this->info("Pruned {$filesDeleted} photo file(s) across {$recordsUpdated} attendance record(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
