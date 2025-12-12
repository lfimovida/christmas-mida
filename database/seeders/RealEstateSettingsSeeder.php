<?php

namespace Database\Seeders;

use App\Models\RealEstateSetting;
use Illuminate\Database\Seeder;

class RealEstateSettingsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        RealEstateSetting::firstOrCreate(
            ['id' => 1],
            [
                'is_simplified_mode' => true,
                'hero_text' => 'O Grupo L&F é o teu aliado',
            ]
        );
    }
}
