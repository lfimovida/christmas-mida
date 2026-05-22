<?php

namespace Database\Seeders;

use App\Models\FundingRequiredDocument;
use Illuminate\Database\Seeder;

class FundingRequiredDocumentsSeeder extends Seeder
{
    public function run(): void
    {
        $financingTypes = [
            'Financiamento a 100%',
            'Nova Aquisição',
            'Transferência',
            'Crédito Pessoal',
        ];

        // v1: same checklist for all financing types. The schema supports
        // differentiation per type — refine via PR or admin UI later.
        $docs = [
            ['title' => 'Cartão de Cidadão',                       'subtitle' => 'Atualizado e legível.',                    'is_per_holder' => true],
            ['title' => 'Declaração de IRS + Nota de Liquidação',  'subtitle' => 'Disponível no Portal das Finanças.',       'is_per_holder' => true],
            ['title' => 'Mapa de Responsabilidades',               'subtitle' => 'No portal do Banco de Portugal.',          'is_per_holder' => true],
            ['title' => 'Recibos de vencimento',                   'subtitle' => 'Últimos 3 meses.',                          'is_per_holder' => true],
            ['title' => 'Declaração de efetividade',               'subtitle' => 'Emitida pela entidade empregadora.',        'is_per_holder' => true],
            ['title' => 'Extratos bancários',                      'subtitle' => 'Últimos 3 meses.',                          'is_per_holder' => true],
        ];

        foreach ($financingTypes as $type) {
            foreach ($docs as $index => $doc) {
                FundingRequiredDocument::updateOrCreate(
                    [
                        'financing_type' => $type,
                        'title'          => $doc['title'],
                    ],
                    [
                        'order'         => $index + 1,
                        'subtitle'      => $doc['subtitle'],
                        'is_required'   => true,
                        'is_per_holder' => $doc['is_per_holder'],
                    ]
                );
            }
        }
    }
}
