<?php

namespace Database\Seeders;

use App\Models\ProposalStatuses;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class ProposalStatusesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $proposal_statuses_list = collect(['Aceite', 'Cancelado', 'Draft', 'Pendente de Aceitação', 'Pendente de Análise Médica', 'Pendente de elementos', 'Recusado']);

        foreach ($proposal_statuses_list as $status) {
            ProposalStatuses::firstOrCreate([
                'name' => $status,
            ]);
        }
    }
}
