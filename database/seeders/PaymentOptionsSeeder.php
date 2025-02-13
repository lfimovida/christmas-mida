<?php

namespace Database\Seeders;

use App\Models\PaymentOption;
use Illuminate\Database\Seeder;

class PaymentOptionsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $payment_options_list = collect([
            ['name' => 'Débito Directo', 'rv_code' => 68 ],
            ['name' => 'Multibanco', 'rv_code' => 77]
        ]);

        foreach ($payment_options_list as $option) {
            PaymentOption::updateOrCreate(
                ['name' => $option['name'] ],
                ['rv_code' => $option['rv_code']]
            );
        }
    }
}
