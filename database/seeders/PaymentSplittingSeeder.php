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
        $payment_splittings_list = collect([
            ['name' => 'Mensal', 'rv_code' => 77],
            ['name' => 'Trimestral', 'rv_code' => 84],
            ['name' => 'Semestral', 'rv_code' => 83],
            ['name' => 'Anual', 'rv_code' => 65]
        ]);

        foreach ($payment_splittings_list as $index => $splitting) {
            PaymentSplitting::updateOrCreate(
                ['name' => $splitting['name']],
                ['order' => $index, 'rv_code' => $splitting['rv_code']]
            );
        }
    }
}
