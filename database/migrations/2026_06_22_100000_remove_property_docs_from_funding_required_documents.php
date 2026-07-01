<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Documentos do imóvel que deixam de ser pedidos em qualquer tipo de
     * financiamento (pedido do cliente). Até agora só existiam na "Nova
     * Aquisição". A FK documents.funding_required_document_id é nullOnDelete,
     * pelo que ficheiros já carregados não são apagados — apenas perdem a
     * ligação à linha removida.
     */
    private array $titles = [
        'CPCV (Contrato Promessa de Compra e Venda)',
        'Caderneta Predial Urbana',
        'Certidão Permanente do Registo Predial',
    ];

    public function up(): void
    {
        DB::table('funding_required_documents')
            ->whereIn('title', $this->titles)
            ->delete();
    }

    public function down(): void
    {
        // Reposição apenas para "Nova Aquisição", a seguir aos 6 documentos base.
        $rows = [
            ['title' => 'CPCV (Contrato Promessa de Compra e Venda)', 'subtitle' => 'Prova que o imóvel está em processo de aquisição.',           'order' => 7],
            ['title' => 'Caderneta Predial Urbana',                   'subtitle' => 'Documento fiscal do imóvel, disponível no Portal das Finanças.', 'order' => 8],
            ['title' => 'Certidão Permanente do Registo Predial',     'subtitle' => 'Documento legal do imóvel, disponível em irn.justica.gov.pt.', 'order' => 9],
        ];

        foreach ($rows as $row) {
            DB::table('funding_required_documents')->updateOrInsert(
                ['financing_type' => 'Nova Aquisição', 'title' => $row['title']],
                [
                    'subtitle'      => $row['subtitle'],
                    'order'         => $row['order'],
                    'is_required'   => true,
                    'is_per_holder' => false,
                    'updated_at'    => now(),
                    'created_at'    => now(),
                ]
            );
        }
    }
};
