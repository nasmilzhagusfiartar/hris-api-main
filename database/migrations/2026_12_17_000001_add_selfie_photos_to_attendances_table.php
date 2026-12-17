<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            if (! Schema::hasColumn('attendances', 'check_in_photo')) {
                $table->string('check_in_photo', 255)->nullable()->after('check_in_long');
            }
            if (! Schema::hasColumn('attendances', 'check_out_photo')) {
                $table->string('check_out_photo', 255)->nullable()->after('check_out_long');
            }
            if (! Schema::hasColumn('attendances', 'photo_purged_at')) {
                $table->timestamp('photo_purged_at')->nullable()->after('notes');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            foreach (['check_in_photo', 'check_out_photo', 'photo_purged_at'] as $col) {
                if (Schema::hasColumn('attendances', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
