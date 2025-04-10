<?php

namespace Database\Seeders;

use App\Models\Bank;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class BankSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $options_list = collect(['BPI', 'CGD', 'Santander Totta', 'UCI', 'Banco Inter', 'Crédito Agrícola', 'Eurobic/Abanca']);

        foreach ($options_list as $option) {
            Bank::firstOrCreate([
                'name' => $option,
            ]);
        }
    }
}
