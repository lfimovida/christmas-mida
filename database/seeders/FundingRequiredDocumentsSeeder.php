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
            // LF-1142: este É o produto do Novo Banco (ver App\Support\
            // BankEligibility). O conjunto de 6 documentos que o #209 tinha
            // criado para o «Crédito ao Consumo» era uma cópia desta lista e
            // pertence, afinal, aqui.
            'Crédito Pessoal' => $base,

            // Cliente já tem um crédito noutro banco; transfere para o L&F.
            // Precisa da escritura do imóvel para analisar a hipoteca atual.
            'Transferência' => array_merge($baseTransferencia, [
                // Documentação do imóvel — opcional (não bloqueia a submissão nem
                // conta como documento em falta; o cliente pode na mesma carregá-la).
                ['title' => 'Escritura do imóvel', 'subtitle' => 'Documento necessário para análise do imóvel e crédito atual.', 'is_per_holder' => false, 'is_required' => false],
            ]),

            // Financiamento a 100% do valor do imóvel (com garantia pública).
            // Exige certidões da Autoridade Tributária e Segurança Social.
            'Financiamento a 100%' => array_merge($base, [
                ['title' => 'Certidão Predial Negativa – AT',                 'subtitle' => 'Documento emitido pela Autoridade Tributária.',           'is_per_holder' => true],
                ['title' => 'Certidão de Não Dívida – AT e Segurança Social', 'subtitle' => 'Necessária para validação da situação contributiva.',     'is_per_holder' => true],
                ['title' => 'Certidão de Domicílio Fiscal – AT',              'subtitle' => 'Documento disponível no Portal das Finanças.',            'is_per_holder' => true],
            ]),

            // Compra de um imóvel novo (ainda não em nome do cliente).
            // Apenas a base 6 — os documentos do imóvel (CPCV, Caderneta
            // Predial, Certidão Permanente) deixaram de ser pedidos a pedido
            // do cliente, em nenhum tipo de financiamento.
            'Nova Aquisição' => $base,

            // TODO (L&F) — «Crédito ao Consumo» é o produto EMPRESARIAL
            // (LF-1142) e ainda NÃO tem conjunto de documentos próprio: cai no
            // fallback genérico (a lista do Crédito Pessoal, ver
            // DocumentUploadController / FundingDocumentRequestService).
            // O conjunto que o #209 lhe tinha dado era a base 6 do produto do
            // Novo Banco e foi removido por engano de rotulagem, não por
            // decisão de produto. Assim que a L&F definir a lista de um crédito
            // empresarial (documentação da empresa: certidão permanente, IES,
            // balancetes, …), acrescentar aqui a entrada
            // 'Crédito ao Consumo' => [...] e uma migração a semeá-la.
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
        // O pedido do CC reconhece-se pela chave (kind), não pelo título: um
        // CC renomeado em admin não é «título fora da lista» e não se apaga
        // (apagá-lo tirava os CCs carregados nele da regra de identidade).
        FundingRequiredDocument::whereNotIn('title', $validTitles)->whereNull('kind')->delete();

        foreach ($docsByType as $type => $docs) {
            foreach ($docs as $index => $doc) {
                // O CC do tipo, onde quer que o título já esteja.
                $ccSlot = $doc['title'] === FundingRequiredDocument::CC_TITLE
                    ? FundingRequiredDocument::forType($type)->ccSlot()->first()
                    : null;

                FundingRequiredDocument::updateOrCreate(
                    $ccSlot ? ['id' => $ccSlot->id] : [
                        'financing_type' => $type,
                        'title'          => $doc['title'],
                    ],
                    [
                        'order'         => $index + 1,
                        'subtitle'      => $doc['subtitle'],
                        'is_required'   => $doc['is_required'] ?? true,
                        'is_per_holder' => $doc['is_per_holder'],
                    ]
                );
            }
        }
    }
}
