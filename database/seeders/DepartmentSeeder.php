<?php

namespace Database\Seeders;

use App\Models\Department;
use Illuminate\Database\Seeder;

class DepartmentSeeder extends Seeder
{
    public function run(): void
    {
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

        foreach ($defaults as $dept) {
            Department::withTrashed()->firstOrCreate(
                ['code' => $dept['code']],
                [
                    'name' => $dept['name'],
                    'is_active' => true,
                    'sort_order' => $dept['sort_order'],
                ]
            );
        }
    }
}
