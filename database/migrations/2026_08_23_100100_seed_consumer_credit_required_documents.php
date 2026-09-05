<?php

use App\Models\FundingRequiredDocument;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * LF-267 — give "Crédito ao Consumo" its own required-document set.
 *
 * Why a migration and not just the seeder: FundingRequiredDocumentsSeeder does
 * not run on the deploy path, so without this the new financing type has no doc
 * rows and DocumentUploadController / FundingDocumentRequestService fall into the
 * "no financing_type" fallback and silently serve the CRÉDITO PESSOAL list.
 *
 * This migration is deliberately additive: it only updateOrCreates the rows for
 * this one type. It does NOT reproduce the seeder's whereNotIn(...)->delete()
 * cleanup, which nulls Document FKs and must not run unattended on deploy.
 *
 * The set is the base 6 (same as Crédito Pessoal — consumer credit is unsecured).
 * FLAGGED for L&F confirmation; adjust here + in the seeder if the real set differs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('funding_required_documents')) {
            return;
        }

        $base = [
            ['title' => 'Cartão de Cidadão',                              'subtitle' => 'Atualizado e legível.',                      'is_per_holder' => true],
            ['title' => 'Declaração de IRS + Nota de Liquidação',         'subtitle' => 'Disponível no Portal das Finanças.',         'is_per_holder' => true],
            ['title' => 'Mapa de Responsabilidades do Banco de Portugal', 'subtitle' => 'No portal do Banco de Portugal.',            'is_per_holder' => true],
            ['title' => 'Recibos de vencimento',                          'subtitle' => 'Últimos 3 meses.',                           'is_per_holder' => true],
            ['title' => 'Declaração de efetividade',                      'subtitle' => 'Emitida pela entidade patronal.',            'is_per_holder' => true],
            ['title' => 'Extratos bancários',                             'subtitle' => 'Últimos 3 meses.',                           'is_per_holder' => true],
        ];

        foreach ($base as $index => $doc) {
            FundingRequiredDocument::updateOrCreate(
                [
                    'financing_type' => 'Crédito ao Consumo',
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

    public function down(): void
    {
        if (!Schema::hasTable('funding_required_documents')) {
            return;
        }

        FundingRequiredDocument::where('financing_type', 'Crédito ao Consumo')->delete();
    }
};
