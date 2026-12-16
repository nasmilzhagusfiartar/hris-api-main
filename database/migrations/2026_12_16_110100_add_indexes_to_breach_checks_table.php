<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('breach_checks')) {
            return;
        }

        Schema::table('breach_checks', function (Blueprint $table) {
            if (! Schema::hasIndex('breach_checks', ['checked_at'])) {
                $table->index('checked_at', 'breach_checks_checked_at_index');
            }
            if (! Schema::hasIndex('breach_checks', ['created_at'])) {
                $table->index('created_at', 'breach_checks_created_at_index');
            }
            if (! Schema::hasIndex('breach_checks', ['email'])) {
                $table->index('email', 'breach_checks_email_index');
            }
        });
    }

    public function down(): void
    {
        // Additive index migration
    }
};
