<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('job_information') && Schema::hasColumn('job_information', 'skill_level')) {
            Schema::table('job_information', function (Blueprint $table) {
                $table->string('skill_level')->nullable()->default(null)->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('job_information') && Schema::hasColumn('job_information', 'skill_level')) {
            Schema::table('job_information', function (Blueprint $table) {
                $table->string('skill_level')->nullable()->change();
            });
        }
    }
};
