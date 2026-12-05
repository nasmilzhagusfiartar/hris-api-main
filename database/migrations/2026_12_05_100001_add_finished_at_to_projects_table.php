<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('projects', 'finished_at')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->timestamp('finished_at')->nullable()->after('completed_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('projects', 'finished_at')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->dropColumn('finished_at');
            });
        }
    }
};
