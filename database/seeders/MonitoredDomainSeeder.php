<?php

namespace Database\Seeders;

use App\Models\MonitoredDomain;
use Illuminate\Database\Seeder;

class MonitoredDomainSeeder extends Seeder
{
    public function run(): void
    {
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
            MonitoredDomain::withTrashed()->firstOrCreate(
                ['domain' => $item['domain']],
                $item
            );
        }
    }
}
