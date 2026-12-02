<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('departments')) {
            Schema::create('departments', function (Blueprint $table) {
                $table->id();
                $table->string('code', 50)->unique();
                $table->string('name', 120)->unique();
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasColumn('job_information', 'department_id')) {
            Schema::table('job_information', function (Blueprint $table) {
                $table->foreignId('department_id')
                    ->nullable()
                    ->after('department')
                    ->constrained('departments')
                    ->nullOnDelete();
            });
        }

        // Seed 11 default departments idempotently
        $defaults = [
            ['code' => 'MANAGEMENT', 'name' => 'Management', 'sort_order' => 1],
            ['code' => 'SALES', 'name' => 'Sales', 'sort_order' => 2],
            ['code' => 'CASHIER', 'name' => 'Cashier', 'sort_order' => 3],
            ['code' => 'WAREHOUSE', 'name' => 'Warehouse & Logistics', 'sort_order' => 4],
            ['code' => 'ECOMMERCE', 'name' => 'E-Commerce', 'sort_order' => 5],
            ['code' => 'MARKETING', 'name' => 'Marketing', 'sort_order' => 6],
            ['code' => 'FINANCE', 'name' => 'Finance & Accounting', 'sort_order' => 7],
            ['code' => 'HR', 'name' => 'Human Resources', 'sort_order' => 8],
            ['code' => 'IT', 'name' => 'IT', 'sort_order' => 9],
            ['code' => 'GA', 'name' => 'General Affairs', 'sort_order' => 10],
            ['code' => 'PURCHASING', 'name' => 'Purchasing', 'sort_order' => 11],
        ];

        $now = now();
        foreach ($defaults as $dept) {
            $exists = DB::table('departments')->where('code', $dept['code'])->exists();
            if (! $exists) {
                DB::table('departments')->insert([
                    'code' => $dept['code'],
                    'name' => $dept['name'],
                    'description' => null,
                    'is_active' => true,
                    'sort_order' => $dept['sort_order'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // Map legacy job_information.department enum values to department_id
        $codeByLegacy = [
            'store_operations' => 'MANAGEMENT',
            'management' => 'MANAGEMENT',
            'sales' => 'SALES',
            'cashier' => 'CASHIER',
            'warehouse_logistics' => 'WAREHOUSE',
            'warehouse' => 'WAREHOUSE',
            'ecommerce' => 'ECOMMERCE',
            'e_commerce' => 'ECOMMERCE',
            'marketing' => 'MARKETING',
            'finance_accounting' => 'FINANCE',
            'finance' => 'FINANCE',
            'human_resources' => 'HR',
            'hr' => 'HR',
            'it' => 'IT',
            'general_affairs' => 'GA',
            'ga' => 'GA',
            'purchasing' => 'PURCHASING',
        ];

        $deptIdsByCode = DB::table('departments')->pluck('id', 'code')->all();

        $rows = DB::table('job_information')
            ->whereNull('department_id')
            ->whereNotNull('department')
            ->select('id', 'department')
            ->get();

        foreach ($rows as $row) {
            $legacy = strtolower(trim((string) $row->department));
            $targetCode = $codeByLegacy[$legacy] ?? null;
            if ($targetCode && isset($deptIdsByCode[$targetCode])) {
                DB::table('job_information')
                    ->where('id', $row->id)
                    ->update(['department_id' => $deptIdsByCode[$targetCode]]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('job_information', 'department_id')) {
            Schema::table('job_information', function (Blueprint $table) {
                $table->dropConstrainedForeignId('department_id');
            });
        }
        Schema::dropIfExists('departments');
    }
};
