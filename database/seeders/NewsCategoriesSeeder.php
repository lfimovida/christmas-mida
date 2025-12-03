<?php

namespace Database\Seeders;

use App\Models\NewsCategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class NewsCategoriesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $categories = [
            [
                'name' => 'Geral',
                'slug' => 'geral',
                'description' => 'Notícias gerais da empresa',
            ],
            [
                'name' => 'Campanhas',
                'slug' => 'campanhas',
                'description' => 'Campanhas e promoções',
            ],
            [
                'name' => 'Eventos',
                'slug' => 'eventos',
                'description' => 'Eventos e atividades',
            ],
            [
                'name' => 'Produtos',
                'slug' => 'produtos',
                'description' => 'Novos produtos e serviços',
            ],
        ];

        foreach ($categories as $category) {
            NewsCategory::firstOrCreate(
                ['slug' => $category['slug']],
                $category
            );
        }
    }
}
