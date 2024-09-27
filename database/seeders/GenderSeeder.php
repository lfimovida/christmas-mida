<?php

namespace Database\Seeders;

use App\Models\Gender;
use Illuminate\Database\Seeder;

class GenderSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $options_list = collect(['Masculino', 'Feminino', 'Outro']);

        foreach ($options_list as $option) {
            Gender::firstOrCreate([
                'name' => $option,
            ]);
        }
    }
}
