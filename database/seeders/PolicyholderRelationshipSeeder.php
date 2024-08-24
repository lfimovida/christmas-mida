<?php

namespace Database\Seeders;

use App\Models\PolicyholderRelationship;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class PolicyholderRelationshipSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $relationship_list = collect(['Tomador', 'Conjuge', 'Filho', 'Outro', 'Nenhum']);

        foreach ($relationship_list as $relationship) {
            PolicyholderRelationship::firstOrCreate([
                'name' => $relationship,
            ]);
        }
    }
}
