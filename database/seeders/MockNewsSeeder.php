<?php

namespace Database\Seeders;

use App\Models\News;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class MockNewsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $genericUrl = "https://www.facebook.com/groups/570707111381801/";
        $mockNews = [
            ['title' => 'Notícia 1', 'url' => $genericUrl],
            ['title' => 'Notícia 2', 'url' => $genericUrl],
            ['title' => 'Notícia 3', 'url' => $genericUrl],
            ['title' => 'Notícia 4', 'url' => $genericUrl],
            ['title' => 'Notícia 5', 'url' => $genericUrl],
        ];

        foreach ($mockNews as $news) {
            News::firstOrCreate(
                $news
            );
        }
    }
}
