<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Admin\Entities\VehicleSpecialist;

class VehicleSpecialistSeeder extends Seeder
{
    public function run(): void
    {
        $items = [
            'Classic Cars',
            'Electric Vehicles (EV)',
            'Hybrid / PHEV',
            'Performance / Sports Cars',
            '4x4 / Off-road',
            'Commercial Vehicles / Vans',
            'Motorhomes / Campervans',
            'Luxury / Prestige',
        ];

        foreach ($items as $name) {
            VehicleSpecialist::updateOrCreate(
                ['name' => $name],
                ['image' => '']
            );
        }
    }
}
