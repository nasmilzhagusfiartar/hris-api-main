<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->string('npwp', 25)->nullable()->after('identity_number');
            $table->string('bpjs_health_number', 30)->nullable()->after('npwp');
            $table->string('bpjs_employment_number', 30)->nullable()->after('bpjs_health_number');
            $table->string('marital_status', 20)->nullable()->after('gender');
            $table->unsignedTinyInteger('number_of_dependents')->default(0)->after('marital_status');
            $table->string('tax_status', 10)->nullable()->after('number_of_dependents');
            $table->text('domicile_address')->nullable()->after('address');
            $table->string('nationality', 100)->default('Indonesia')->after('postal_code');
            $table->string('religion', 50)->nullable()->after('nationality');
            $table->string('blood_type', 5)->nullable()->after('religion');
        });
    }

    public function down(): void
    {
        Schema::table('employee_profiles', function (Blueprint $table) {
            $table->dropColumn([
                'npwp',
                'bpjs_health_number',
                'bpjs_employment_number',
                'marital_status',
                'number_of_dependents',
                'tax_status',
                'domicile_address',
                'nationality',
                'religion',
                'blood_type',
            ]);
        });
    }
};
