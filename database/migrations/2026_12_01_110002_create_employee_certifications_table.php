<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_certifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employee_profiles')->cascadeOnDelete();
            $table->string('name');
            $table->string('issuer');
            $table->date('issued_date');
            $table->date('expiry_date')->nullable();
            $table->string('certificate_number', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['employee_id', 'expiry_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_certifications');
    }
};
