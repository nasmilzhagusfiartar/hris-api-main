<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            if (! Schema::hasColumn('projects', 'actual_cost')) {
                $table->decimal('actual_cost', 15, 2)->nullable()->after('budget');
            }
            if (! Schema::hasColumn('projects', 'target_sales')) {
                $table->decimal('target_sales', 15, 2)->nullable()->after('actual_cost');
            }
            if (! Schema::hasColumn('projects', 'actual_sales')) {
                $table->decimal('actual_sales', 15, 2)->nullable()->after('target_sales');
            }
            if (! Schema::hasColumn('projects', 'cost_notes')) {
                $table->text('cost_notes')->nullable()->after('actual_sales');
            }
            if (! Schema::hasColumn('projects', 'cancellation_reason')) {
                $table->text('cancellation_reason')->nullable()->after('cost_notes');
            }
            if (! Schema::hasColumn('projects', 'started_at')) {
                $table->timestamp('started_at')->nullable()->after('cancellation_reason');
            }
            if (! Schema::hasColumn('projects', 'completed_at')) {
                $table->timestamp('completed_at')->nullable()->after('started_at');
            }
            if (! Schema::hasColumn('projects', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable()->after('completed_at');
            }
        });

        Schema::table('project_tasks', function (Blueprint $table) {
            if (! Schema::hasColumn('project_tasks', 'review_note')) {
                $table->text('review_note')->nullable()->after('due_date');
            }
        });
    }

    public function down(): void
    {
        // Additive migration — keep columns intact on rollback unless explicitly needed
    }
};
