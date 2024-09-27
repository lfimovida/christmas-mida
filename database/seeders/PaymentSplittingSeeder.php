<?php

namespace Database\Seeders;

use App\Models\PaymentSplitting;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class PaymentSplittingSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $payment_splittings_list = collect(['Mensal', 'Trimestral', 'Semestral', 'Anual']);

        foreach ($payment_splittings_list as $index => $splitting) {
            PaymentSplitting::firstOrCreate([
                'name' => $splitting,
                'order' => $index
            ]);
        }
    }
}
