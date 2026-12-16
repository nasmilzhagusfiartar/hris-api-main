<?php

use App\Enums\AccountType;
use App\Enums\ProjectStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('projects') && Schema::hasColumn('projects', 'status')) {
            DB::table('projects')
                ->where('status', 'planned')
                ->update(['status' => ProjectStatus::UPCOMING->value]);

            DB::table('projects')
                ->where('status', 'completed')
                ->update(['status' => ProjectStatus::FINISHED->value]);
        }

        if (Schema::hasTable('bank_information') && Schema::hasColumn('bank_information', 'account_type')) {
            DB::table('bank_information')
                ->where('account_type', 'saving')
                ->update(['account_type' => AccountType::SAVINGS->value]);
        }
    }

    public function down(): void
    {
        // Data normalization is intentionally one-way and non-destructive.
    }
};
