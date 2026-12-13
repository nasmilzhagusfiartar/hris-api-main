<?php

namespace App\Console\Commands;

use App\Models\ProfileChangeRequest;
use App\Models\ProfileChangeRequestAttachment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PruneChangeRequestAttachments extends Command
{
    protected $signature = 'profile-change-requests:prune-attachments
        {--days= : Override retention days from config}';

    protected $description = 'Remove attachment files for finalized profile change requests older than retention period';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?: config('app.change_request_attachment_retention_days', 90));
        if ($days < 1) {
            $days = 90;
        }

        $cutoff = now()->subDays($days);
        $finalStatuses = [
            ProfileChangeRequest::STATUS_APPROVED,
            ProfileChangeRequest::STATUS_REJECTED,
            ProfileChangeRequest::STATUS_CANCELLED,
        ];

        $attachments = ProfileChangeRequestAttachment::query()
            ->whereNull('file_deleted_at')
            ->whereHas('changeRequest', function ($q) use ($finalStatuses, $cutoff) {
                $q->whereIn('status', $finalStatuses)
                    ->whereRaw('COALESCE(reviewed_at, updated_at) < ?', [$cutoff->format('Y-m-d H:i:s')]);
            })
            ->get();

        $deletedCount = 0;

        foreach ($attachments as $att) {
            $disk = Storage::disk($att->disk ?: 'local');
            if ($att->stored_path && $disk->exists($att->stored_path)) {
                $disk->delete($att->stored_path);
            }

            $att->forceFill(['file_deleted_at' => now()])->save();
            $deletedCount++;
        }

        Log::info('Pruned expired profile change request attachments', [
            'deleted_files' => $deletedCount,
            'retention_days' => $days,
            'cutoff' => $cutoff->toIso8601String(),
        ]);

        $this->info("Pruned {$deletedCount} attachment file(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
