<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Admin\Entities\AccreditationScheme;

class AccreditationSchemeSeeder extends Seeder
{
    public function run(): void
    {
        $items = [
            'The Motor Ombudsman',
            'Trust My Garage',
            'AA Approved Garage',
            'RAC Approved Garage',
            'Good Garage Scheme',
            'Bosch Car Service',
            'Eurorepar Car Service',
            'Unipart Car Care Centre',
            'IGA',
            'IAAF',
            'RMI',
            'Other / Not Listed',
        ];

        foreach ($items as $name) {
            AccreditationScheme::updateOrCreate(
                ['name' => $name],
                ['image' => '']
            );
        }
    }
}
