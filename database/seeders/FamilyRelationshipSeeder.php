<?php

namespace Database\Seeders;

use App\Models\FamilyRelationship;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class FamilyRelationshipSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $relationships_list = collect([
            ['name' => 'Tomador', 'rv_code' => 1],
            ['name' => 'Conjuge', 'rv_code' => 2],
            ['name' => 'Filho', 'rv_code' => 3],
            ['name' => 'Outro', 'rv_code' => 4],
            ['name' => 'Nenhum', 'rv_code' => 5],
        ]);

        foreach ($relationships_list as $relationship) {
            FamilyRelationship::updateOrCreate(
                ['name' => $relationship['name']],
                ['rv_code' => $relationship['rv_code']]
            );
        }
    }
}
