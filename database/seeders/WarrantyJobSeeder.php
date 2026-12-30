<?php

namespace Database\Seeders;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;
use Modules\Admin\Entities\WarrantyJob;

class WarrantyJobSeeder extends Seeder
{
    public function run(): void
    {
        if (Schema::hasTable('warranty_jobs') && !Schema::hasColumn('warranty_jobs', 'heading')) {
            Schema::table('warranty_jobs', function (Blueprint $table) {
                $table->string('heading')->nullable()->after('name');
            });
        }

        $items = [
            // Warranty Work
            ['heading' => 'Warranty Work', 'name' => 'Manufacturer warranties'],
            ['heading' => 'Warranty Work', 'name' => 'Third-party warranties'],
            ['heading' => 'Warranty Work', 'name' => 'Dealer warranties'],

            // Selected warranty providers
            ['heading' => 'Selected warranty providers', 'name' => 'RAC Warranty'],
            ['heading' => 'Selected warranty providers', 'name' => 'AA Warranty'],
            ['heading' => 'Selected warranty providers', 'name' => 'Warrantywise'],
            ['heading' => 'Selected warranty providers', 'name' => 'MotorEasy'],
            ['heading' => 'Selected warranty providers', 'name' => 'Warranty Direct'],
            ['heading' => 'Selected warranty providers', 'name' => 'Autoguard'],
            ['heading' => 'Selected warranty providers', 'name' => 'Car Care Plan'],
            ['heading' => 'Selected warranty providers', 'name' => 'Warranty First'],
            ['heading' => 'Selected warranty providers', 'name' => 'Warranty Solutions Group'],
            ['heading' => 'Selected warranty providers', 'name' => 'Opteven'],
            ['heading' => 'Selected warranty providers', 'name' => 'Handler Protect'],
            ['heading' => 'Selected warranty providers', 'name' => 'Other / Not Listed'],
        ];

        foreach ($items as $item) {
            WarrantyJob::updateOrCreate(
                ['name' => $item['name']],
                [
                    'heading' => $item['heading'],
                    'image' => '',
                ]
            );
        }
    }
}
