<?php

namespace Database\Seeders;

use App\Models\BusinessSector;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class BusinessSectorSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        BusinessSector::firstOrCreate(['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['name' => 'Financiamentos', 'slug' => 'fundings']);
    }
}
