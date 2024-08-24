<?php

namespace Database\Seeders;

use App\Models\PolicyStatuses;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class PolicyStatusesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $policy_statuses_list = collect(['Em Vigor', 'Tudo', 'Canceladas', 'Pendentes']);

        foreach ($policy_statuses_list as $status) {
            PolicyStatuses::firstOrCreate([
                'name' => $status,
            ]);
        }
    }
}
