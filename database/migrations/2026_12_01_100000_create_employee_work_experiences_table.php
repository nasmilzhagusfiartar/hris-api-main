<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_work_experiences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employee_profiles')->cascadeOnDelete();
            $table->string('company_name');
            $table->string('position');
            $table->string('start_month_year', 7);
            $table->string('end_month_year', 7)->nullable();
            $table->text('job_description')->nullable();
            $table->string('reason_for_leaving', 500)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['employee_id', 'start_month_year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_work_experiences');
    }
};
