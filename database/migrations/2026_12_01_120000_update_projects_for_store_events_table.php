<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->after('id')->constrained('stores')->nullOnDelete();
            $table->string('venue', 255)->nullable()->after('type');

            $table->index(['store_id', 'status']);
            $table->index(['store_id', 'start_date']);
        });

        // 1. Move legacy projects without store_id to Head Office
        if (Schema::hasTable('stores')) {
            $headOfficeId = DB::table('stores')
                ->where('type', 'head_office')
                ->value('id');

            if ($headOfficeId) {
                DB::table('projects')
                    ->whereNull('store_id')
                    ->update(['store_id' => $headOfficeId]);
            }
        }

        // 2. Map legacy statuses to retail event/project statuses
        DB::table('projects')->whereIn('status', ['draft', 'planning'])->update(['status' => 'planned']);
        DB::table('projects')->whereIn('status', ['active', 'on_hold'])->update(['status' => 'ongoing']);

        // 3. Map legacy software project types to 'other'
        $retailTypes = [
            'event_exhibition',
            'bazaar',
            'promo_campaign',
            'stock_opname',
            'store_opening',
            'renovation',
            'other',
        ];
        DB::table('projects')
            ->where(function ($q) use ($retailTypes) {
                $q->whereNull('type')->orWhereNotIn('type', $retailTypes);
            })
            ->update(['type' => 'other']);
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'status']);
            $table->dropIndex(['store_id', 'start_date']);
            $table->dropConstrainedForeignId('store_id');
            $table->dropColumn('venue');
        });
    }
};
