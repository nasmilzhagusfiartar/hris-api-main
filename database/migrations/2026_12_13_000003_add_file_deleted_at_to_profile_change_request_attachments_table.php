<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('profile_change_request_attachments', 'file_deleted_at')) {
            Schema::table('profile_change_request_attachments', function (Blueprint $table) {
                $table->timestamp('file_deleted_at')->nullable()->after('size_bytes');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('profile_change_request_attachments', 'file_deleted_at')) {
            Schema::table('profile_change_request_attachments', function (Blueprint $table) {
                $table->dropColumn('file_deleted_at');
            });
        }
    }
};
