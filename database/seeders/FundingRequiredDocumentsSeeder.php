<?php

namespace Database\Seeders;

use App\Models\FundingRequiredDocument;
use Illuminate\Database\Seeder;

class FundingRequiredDocumentsSeeder extends Seeder
{
    public function run(): void
    {
        // Person-related documents (one per holder).
        $base = [
            ['title' => 'Cartão de Cidadão',                       'subtitle' => 'Atualizado e legível.',                              'is_per_holder' => true],
            ['title' => 'Declaração de IRS + Nota de Liquidação',  'subtitle' => 'Disponível no Portal das Finanças.',                  'is_per_holder' => true],
            ['title' => 'Mapa de Responsabilidades do Banco de Portugal', 'subtitle' => 'No portal do Banco de Portugal.',              'is_per_holder' => true],
            ['title' => 'Recibos de vencimento',                   'subtitle' => 'Últimos 3 meses.',                                    'is_per_holder' => true],
            ['title' => 'Declaração de efetividade',               'subtitle' => 'Emitida pela entidade patronal.',                     'is_per_holder' => true],
            ['title' => 'Extratos bancários',                      'subtitle' => 'Últimos 3 meses.',                                    'is_per_holder' => true],
        ];

        // For Transferência, the "Mapa de Responsabilidades" subtitle gains an
        // extra sentence flagging that it's needed to analyse the existing
        // credit being transferred.
        $baseTransferencia = $base;
        $baseTransferencia[2]['subtitle'] = 'No portal do Banco de Portugal. Necessário para análise do crédito atual.';

        $docsByType = [
            // Empréstimo sem garantia real — apenas a base 6.
            'Crédito Pessoal' => $base,

            // Cliente já tem um crédito noutro banco; transfere para o L&F.
            // Precisa da escritura do imóvel para analisar a hipoteca atual.
            'Transferência' => array_merge($baseTransferencia, [
                ['title' => 'Escritura do imóvel', 'subtitle' => 'Documento necessário para análise do imóvel e crédito atual.', 'is_per_holder' => false],
            ]),

            // Financiamento a 100% do valor do imóvel (com garantia pública).
            // Exige certidões da Autoridade Tributária e Segurança Social.
            'Financiamento a 100%' => array_merge($base, [
                ['title' => 'Certidão Predial Negativa – AT',                 'subtitle' => 'Documento emitido pela Autoridade Tributária.',           'is_per_holder' => true],
                ['title' => 'Certidão de Não Dívida – AT e Segurança Social', 'subtitle' => 'Necessária para validação da situação contributiva.',     'is_per_holder' => true],
                ['title' => 'Certidão de Domicílio Fiscal – AT',              'subtitle' => 'Documento disponível no Portal das Finanças.',            'is_per_holder' => true],
            ]),

            // Compra de um imóvel novo (ainda não em nome do cliente).
            // Pede docs do imóvel a adquirir.
            'Nova Aquisição' => array_merge($base, [
                ['title' => 'CPCV (Contrato Promessa de Compra e Venda)', 'subtitle' => 'Prova que o imóvel está em processo de aquisição.',           'is_per_holder' => false],
                ['title' => 'Caderneta Predial Urbana',                   'subtitle' => 'Documento fiscal do imóvel, disponível no Portal das Finanças.', 'is_per_holder' => false],
                ['title' => 'Certidão Permanente do Registo Predial',     'subtitle' => 'Documento legal do imóvel, disponível em irn.justica.gov.pt.', 'is_per_holder' => false],
            ]),
        ];

        // Clean up rows whose title is no longer part of any list (e.g., the
        // old "Mapa de Responsabilidades" without the "do Banco de Portugal"
        // suffix from the first seed). Any Document.funding_required_document_id
        // FK pointing here will be set to null (migration uses nullOnDelete),
        // which is acceptable at this stage — the upload files remain on disk
        // and the staff can re-link manually if needed.
        $validTitles = collect($docsByType)
            ->flatten(1)
            ->pluck('title')
            ->unique()
            ->values()
            ->all();
        FundingRequiredDocument::whereNotIn('title', $validTitles)->delete();

        foreach ($docsByType as $type => $docs) {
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
