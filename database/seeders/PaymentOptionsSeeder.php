<?php

namespace Database\Seeders;

use App\Models\PaymentOptions;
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
            PaymentOptions::firstOrCreate([
                'name' => $option,
            ]);
        }
    }
}
