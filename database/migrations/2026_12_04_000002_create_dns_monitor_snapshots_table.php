<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dns_monitor_snapshots')) {
            Schema::create('dns_monitor_snapshots', function (Blueprint $table) {
                $table->id();
                $table->string('domain', 255)->unique();
                $table->string('resolved_ip', 64)->nullable();
                $table->json('records')->nullable();
                $table->string('status', 20)->default('idle')->index();
                $table->string('error_message', 500)->nullable();
                $table->timestamp('last_checked_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dns_monitor_snapshots');
    }
};
