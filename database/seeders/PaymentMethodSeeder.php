<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Admin\Entities\PaymentMethod;

class PaymentMethodSeeder extends Seeder
{
    public function run(): void
    {
        $items = [
            'Cash',
            'Debit Card',
            'Credit Card',
            'Bank Transfer',
            'Apple Pay',
            'Google Pay',
            'Cheque',
            'Other / Not Listed',
        ];

        foreach ($items as $name) {
            PaymentMethod::firstOrCreate(['name' => $name]);
        }
    }
}
