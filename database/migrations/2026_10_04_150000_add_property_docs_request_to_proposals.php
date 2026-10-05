<?php

use App\Models\FundingRequiredDocument;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1460 — pedido ao cliente dos documentos do imóvel para a avaliação
 * bancária, quando ele escolhe o banco.
 *
 * É um SEGUNDO pedido, ao lado do pedido de documentos da análise: colunas
 * próprias em `proposals`, para nunca tocar no ciclo `docs_*` (submissão,
 * aprovação, janela de 30 dias, cancelamento automático) nem na etapa.
 *
 *  - property_docs_requested_at: último envio do pedido (também a âncora do
 *    lembrete dos 30 dias); null = nunca pedido, e é isso que torna a escolha
 *    do banco idempotente (um pedido por processo, salvo reenvio).
 *  - property_docs_request_send_failed: o email não saiu (como o docs_*).
 *  - property_docs_submitted_at: o cliente carregou em «Enviar à gestora».
 *  - property_valuation_requested_at/_by: «Avaliação pedida em <data>», marcado
 *    pela gestora dentro de «Banco Selecionado» (sem etapa nova — Q2).
 *
 * A lista dos documentos vive em `funding_required_documents` (kind 'imovel',
 * financing_type '*'): semeada aqui e não só no seeder, porque produção migra
 * sem correr seeders. Só numa lista vazia — o que a L&F editar em
 * Administração → Documentos Exigidos nunca é reposto por um deploy.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'property_docs_requested_at',
        'property_docs_request_send_failed',
        'property_docs_submitted_at',
        'property_valuation_requested_at',
        'property_valuation_requested_by',
    ];

    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            if (! Schema::hasColumn('proposals', 'property_docs_requested_at')) {
                $table->timestamp('property_docs_requested_at')->nullable();
            }
            if (! Schema::hasColumn('proposals', 'property_docs_request_send_failed')) {
                $table->boolean('property_docs_request_send_failed')->default(false);
            }
            if (! Schema::hasColumn('proposals', 'property_docs_submitted_at')) {
                $table->timestamp('property_docs_submitted_at')->nullable();
            }
            if (! Schema::hasColumn('proposals', 'property_valuation_requested_at')) {
                $table->timestamp('property_valuation_requested_at')->nullable();
            }
            if (! Schema::hasColumn('proposals', 'property_valuation_requested_by')) {
                // Sem FK: `proposals` é MyISAM em dev (dump de produção).
                $table->unsignedBigInteger('property_valuation_requested_by')->nullable();
            }
        });

        if (Schema::hasTable('funding_required_documents')
            && Schema::hasColumn('funding_required_documents', 'kind')
            && ! DB::table('funding_required_documents')->where('kind', FundingRequiredDocument::KIND_PROPERTY)->exists()) {
            $now = now();
            DB::table('funding_required_documents')->insert(
                collect(FundingRequiredDocument::PROPERTY_INITIAL_LIST)
                    ->values()
                    ->map(fn (array $doc, int $i) => [
                        'financing_type' => FundingRequiredDocument::PROPERTY_LIST_TYPE,
                        'order' => $i + 1,
                        'title' => $doc['title'],
                        'kind' => FundingRequiredDocument::KIND_PROPERTY,
                        'subtitle' => $doc['subtitle'],
                        'is_required' => $doc['is_required'],
                        // Do imóvel, não de uma pessoa: um ficheiro por processo.
                        'is_per_holder' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])
                    ->all()
            );
        }
    }

    public function down(): void
    {
        // As linhas da lista só saem se ninguém tiver carregado nada para elas
        // (a FK de documents é nullOnDelete: apagá-las deixava ficheiros órfãos).
        if (Schema::hasTable('funding_required_documents') && Schema::hasColumn('funding_required_documents', 'kind')) {
            $ids = DB::table('funding_required_documents')->where('kind', FundingRequiredDocument::KIND_PROPERTY)->pluck('id');
            if (! DB::table('documents')->whereIn('funding_required_document_id', $ids)->exists()) {
                DB::table('funding_required_documents')->whereIn('id', $ids)->delete();
            }
        }

        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('proposals', $column)) {
                Schema::table('proposals', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
