<?php

namespace Database\Seeders;

use App\Models\PolicyStatus;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class PolicyStatusSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $policy_statuses_list = collect(['Ativa', 'Cancelada']);

        foreach ($policy_statuses_list as $status) {
            PolicyStatus::firstOrCreate([
                'name' => $status,
            ]);
        }
    }
}
