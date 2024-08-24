<?php

namespace Database\Seeders;

use App\Models\ConsultantType;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class ConsultantTypeSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        ConsultantType::firstOrCreate(['name' => 'Ligado']);
        ConsultantType::firstOrCreate(['name' => 'Exclusivo']);
    }
}
