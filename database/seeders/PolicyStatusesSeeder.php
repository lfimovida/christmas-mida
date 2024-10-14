<?php

namespace Database\Seeders;

use App\Models\PolicyStatus;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class PolicyStatusesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $policy_statuses_list = collect(['Aprovadas', 'Canceladas', 'Pendente de Aceitação', 'Pendente de Análise Médica', 'Pendente de elementos', 'Recusadas']);

        foreach ($policy_statuses_list as $status) {
            PolicyStatus::firstOrCreate([
                'name' => $status,
            ]);
        }
    }
}
