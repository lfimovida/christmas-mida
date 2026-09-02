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
        // "Bankinter", não "Banco Inter" — são instituições diferentes, e a que
        // interessa é a que consta da divulgação legal e do registo de contactos
        // (ver a migração 2026_08_23_100300). "Novo Banco" entra por migração
        // própria (LF-267), a mesma que cria a sua ficha em bank_contacts.
        $options_list = collect(['BPI', 'CGD', 'Santander Totta', 'UCI', 'Bankinter', 'Crédito Agrícola', 'Eurobic/Abanca', 'Novo Banco']);

        foreach ($options_list as $option) {
            Bank::firstOrCreate([
                'name' => $option,
            ]);
        }
    }
}
