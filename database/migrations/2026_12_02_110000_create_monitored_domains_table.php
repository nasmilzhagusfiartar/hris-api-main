<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('monitored_domains')) {
            Schema::create('monitored_domains', function (Blueprint $table) {
                $table->id();
                $table->string('domain', 255)->unique();
                $table->string('label', 150);
                $table->boolean('is_primary')->default(false);
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        $now = now();
        $defaults = [
            [
                'domain' => 'herointiputra.com',
                'label' => 'PT Hero Intiputra',
                'is_primary' => true,
                'is_active' => true,
                'notes' => 'Primary corporate domain',
            ],
            [
                'domain' => 'hip.co.id',
                'label' => 'PT Hero Intiputra (ID)',
                'is_primary' => false,
                'is_active' => true,
                'notes' => 'Indonesian corporate domain',
            ],
            [
                'domain' => 'toyscity.id',
                'label' => 'Toys City',
                'is_primary' => false,
                'is_active' => true,
                'notes' => 'Toys City retail brand domain',
            ],
        ];

        foreach ($defaults as $item) {
            $exists = DB::table('monitored_domains')
                ->where('domain', $item['domain'])
                ->exists();

            if (! $exists) {
                DB::table('monitored_domains')->insert(array_merge($item, [
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('monitored_domains');
    }
};
