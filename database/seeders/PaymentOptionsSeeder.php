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
        $payment_options_list = collect(['Débito Directo', 'Multibanco']);

        foreach ($payment_options_list as $option) {
            PaymentOption::firstOrCreate([
                'name' => $option,
            ]);
        }
    }
}
