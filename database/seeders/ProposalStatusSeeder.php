<?php

namespace Database\Seeders;

use App\Models\ProposalStatus;
use Illuminate\Database\Seeder;

class ProposalStatusSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $statuses_list = collect(['Aprovada', 'Pendente de Validação', 'Pendente de Aceitação', 'Pendente por Motivos Genéricos', 'Pendente de Elementos', 'Pendente por Motivos Médicos ', 'Recusada']);

        foreach ($statuses_list as $status) {
            ProposalStatus::firstOrCreate([
                'name' => $status,
            ]);
        }
    }
}
