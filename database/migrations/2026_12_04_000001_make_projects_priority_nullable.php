<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('projects') && Schema::hasColumn('projects', 'priority')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->string('priority')->nullable()->default(null)->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('projects') && Schema::hasColumn('projects', 'priority')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->string('priority')->nullable()->default('medium')->change();
            });
        }
    }
};
