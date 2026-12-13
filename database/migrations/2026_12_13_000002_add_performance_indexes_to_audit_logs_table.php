<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table) {
            if (! Schema::hasIndex('audit_logs', 'audit_logs_created_at_idx')) {
                $table->index('created_at', 'audit_logs_created_at_idx');
            }
            if (Schema::hasColumn('audit_logs', 'category') && ! Schema::hasIndex('audit_logs', 'audit_logs_category_created_idx')) {
                $table->index(['category', 'created_at'], 'audit_logs_category_created_idx');
            }
            if (Schema::hasColumn('audit_logs', 'user_id') && ! Schema::hasIndex('audit_logs', 'audit_logs_user_created_idx')) {
                $table->index(['user_id', 'created_at'], 'audit_logs_user_created_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        Schema::table('audit_logs', function (Blueprint $table) {
            if (Schema::hasIndex('audit_logs', 'audit_logs_created_at_idx')) {
                $table->dropIndex('audit_logs_created_at_idx');
            }
            if (Schema::hasIndex('audit_logs', 'audit_logs_category_created_idx')) {
                $table->dropIndex('audit_logs_category_created_idx');
            }
            if (Schema::hasIndex('audit_logs', 'audit_logs_user_created_idx')) {
                $table->dropIndex('audit_logs_user_created_idx');
            }
        });
    }
};
