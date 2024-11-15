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
        $statuses_list = collect(['Aprovadas', 'Pendentes de Validação', 'Pendentes de Aceitação', 'Pendentes por Motivos Genéricos', 'Pendentes de Elementos', 'Pendentes por Motivos Médicos ', 'Recusadas']);

        foreach ($statuses_list as $status) {
            ProposalStatus::firstOrCreate([
                'name' => $status,
            ]);
        }
    }
}
