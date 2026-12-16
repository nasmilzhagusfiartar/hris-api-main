<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('leave_requests')) {
            Schema::table('leave_requests', function (Blueprint $table) {
                if (! Schema::hasColumn('leave_requests', 'decision_note')) {
                    $table->text('decision_note')->nullable()->after('approved_by');
                }
                if (! Schema::hasColumn('leave_requests', 'decided_by')) {
                    $table->foreignId('decided_by')->nullable()->after('decision_note')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('leave_requests', 'decided_at')) {
                    $table->timestamp('decided_at')->nullable()->after('decided_by');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('leave_requests')) {
            Schema::table('leave_requests', function (Blueprint $table) {
                if (Schema::hasColumn('leave_requests', 'decided_by')) {
                    $table->dropConstrainedForeignId('decided_by');
                }
                if (Schema::hasColumn('leave_requests', 'decided_at')) {
                    $table->dropColumn('decided_at');
                }
                if (Schema::hasColumn('leave_requests', 'decision_note')) {
                    $table->dropColumn('decision_note');
                }
            });
        }
    }
};
