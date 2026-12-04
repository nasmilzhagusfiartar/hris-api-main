<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stores') && ! Schema::hasColumn('stores', 'phone')) {
            Schema::table('stores', function (Blueprint $table) {
                $table->string('phone', 20)->nullable()->after('address');
            });
        }

        if (Schema::hasTable('employee_family_members') && ! Schema::hasColumn('employee_family_members', 'phone')) {
            Schema::table('employee_family_members', function (Blueprint $table) {
                $table->string('phone', 20)->nullable()->after('occupation');
            });
        }
    }

    public function down(): void
    {
        // Additive migration: do not drop columns on rollback
    }
};
