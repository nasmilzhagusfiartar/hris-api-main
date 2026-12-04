<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('profile_change_requests')) {
            Schema::create('profile_change_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_profile_id')
                    ->constrained('employee_profiles')
                    ->cascadeOnDelete();
                $table->foreignId('requested_by')
                    ->constrained('users')
                    ->cascadeOnDelete();
                $table->string('section', 64)->index();
                $table->json('changes');
                $table->json('payload')->nullable();
                $table->text('employee_note')->nullable();
                $table->string('status', 20)->default('pending')->index();
                $table->foreignId('reviewed_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->text('review_note')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();

                $table->index(['employee_profile_id', 'section', 'status'], 'pcr_emp_section_status_idx');
            });
        }

        if (! Schema::hasTable('profile_change_request_attachments')) {
            Schema::create('profile_change_request_attachments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('profile_change_request_id')
                    ->constrained('profile_change_requests', 'id', 'pcr_attachments_req_fk')
                    ->cascadeOnDelete();
                $table->string('original_name', 255);
                $table->string('stored_path', 500);
                $table->string('disk', 32)->default('local');
                $table->string('mime_type', 100);
                $table->unsignedInteger('size_bytes')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_change_request_attachments');
        Schema::dropIfExists('profile_change_requests');
    }
};
