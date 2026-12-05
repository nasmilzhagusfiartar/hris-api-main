<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_members', function (Blueprint $table) {
            if (! Schema::hasColumn('project_members', 'duty')) {
                $table->string('duty', 100)->nullable()->after('role');
            }
        });
    }

    public function down(): void
    {
        // Additive migration — keep columns intact
    }
};
