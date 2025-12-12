<?php

namespace Database\Seeders;

use App\Models\RealEstateStatistic;
use Illuminate\Database\Seeder;

class RealEstateStatisticsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $statistics = [
            [
                'image_path' => 'img/house/house-2.png',
                'text' => '+8 anos no mercado',
                'order' => 1,
                'is_active' => true,
            ],
            [
                'image_path' => 'img/house/house-3.png',
                'text' => '+400 pessoas rede L&F',
                'order' => 2,
                'is_active' => true,
            ],
            [
                'image_path' => null,
                'text' => 'Casas em todo o país',
                'order' => 3,
                'is_active' => true,
            ],
        ];

        foreach ($statistics as $statistic) {
            RealEstateStatistic::create($statistic);
        }
    }
}
