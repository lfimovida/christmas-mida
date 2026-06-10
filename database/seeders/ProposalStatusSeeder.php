<?php

namespace Database\Seeders;

use App\Models\BusinessSector;
use App\Models\ProposalStatus;
use Illuminate\Database\Seeder;

class ProposalStatusSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $options = collect([
            'Seguros' => [
                ['name' => 'Aprovada', 'slug' => 'insurance-approved'],
                ['name' => 'Pendente de Validação', 'slug' => 'insurance-pending-validation'],
                ['name' => 'Pendente de Aceitação', 'slug' => 'insurance-pending-acceptance'],
                ['name' => 'Pendente de Pagamento', 'slug' => 'insurance-pending-payment'],
                ['name' => 'Pendente por Motivos Genéricos', 'slug' => 'insurance-pending-generic'],
                ['name' => 'Pendente de Elementos', 'slug' => 'insurance-pending-elements'],
                ['name' => 'Pendente por Motivos Médicos', 'slug' => 'insurance-pending-medica'],
                ['name' => 'Recusada', 'slug' => 'insurance-refused'],
                ['name' => 'Cancelada', 'slug' => 'insurance-cancelled'],
            ],
            'Financiamentos' => [
                ['name' => 'Pendente de Validação', 'slug' => 'funding-pending-validation'],
                ['name' => 'Pendente de Documentos', 'slug' => 'funding-pending-documentation'],
                ['name' => 'Pendente de Aceitação', 'slug' => 'funding-pending-acceptance'],
                ['name' => 'Pendente de Aprovação', 'slug' => 'funding-pending-approval'],
                ['name' => 'Pendente de Avaliação', 'slug' => 'funding-pending-evaluation'],
                ['name' => 'Pendente de Assinatura de Documentação', 'slug' => 'funding-pending-document-signing'],
                ['name' => 'Escritura Pedente', 'slug' => 'funding-pending-deed'],
                ['name' => 'Escriturado', 'slug' => 'funding-deeded'],
                ['name' => 'Descontinuado', 'slug' => 'funding-discontinued'],
                ['name' => 'Recusada (RGPD não aceite)', 'slug' => 'funding-rgpd-rejected'],

            ],
        ]);

        foreach ($options as $type => $statuses) {
            $business_sector = BusinessSector::where('name', $type)->first();

            if ($business_sector) {
                $business_sector_id = $business_sector->id;

                foreach ($statuses as $status) {
                    ProposalStatus::firstOrCreate(
                        [
                            'name' => $status['name'],
                            'business_sector_id' => $business_sector_id,
                        ],
                        [
                            'slug' => $status['slug']
                        ]
                    );
                }
            }
        }
    }
}
