<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('projects')
            ->where('type', 'bazaar')
            ->update(['type' => 'event_exhibition']);
    }

    public function down(): void
    {
        // Data migration — non-destructive
    }
};
