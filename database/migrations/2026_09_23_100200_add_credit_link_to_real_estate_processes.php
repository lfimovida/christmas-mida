<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ligação à análise de crédito — LF-100244 (F5), ecrãs 55 e 56 do XD.
 *
 * Resposta da Margarida (09/09, Q7): ao mudar a etapa para «Processo em
 * Análise de Crédito», mostra-se o que um consultor vê numa análise de
 * crédito e **o trabalho passa para a Gestora de Crédito, como se abrisse um
 * processo de crédito novo**.
 *
 * Duas vias, que são os dois ecrãs:
 *
 *  - **dentro da empresa** (`credit_mode = interna`): abre-se um processo de
 *    crédito de verdade — uma `proposals` do sector 2, com Gestora atribuída
 *    pelas regras que já existem (LF-148) — e guarda-se o id aqui. Isto é uma
 *    LIGAÇÃO, não uma cópia: o módulo de Financiamentos continua a ser o dono
 *    da análise, e este campo é a porta.
 *  - **fora da empresa** (`credit_mode = externa`): não há processo nosso; há
 *    o documento «Crédito Aprovado» que o comprador traz do banco dele.
 *
 * A coluna fica do lado do imobiliário (e não `proposals.real_estate_process_id`)
 * pela mesma razão que `leads.proposal_id` ficou do lado da lead: quem aponta
 * é quem depende, e o crédito não pode passar a conhecer o imobiliário.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('real_estate_processes', function (Blueprint $table) {
            if (! Schema::hasColumn('real_estate_processes', 'credit_mode')) {
                $table->string('credit_mode', 20)->nullable()->after('auto_advance_enabled');
            }
            if (! Schema::hasColumn('real_estate_processes', 'credit_proposal_id')) {
                $table->unsignedBigInteger('credit_proposal_id')->nullable()->after('credit_mode');
            }
            if (! Schema::hasColumn('real_estate_processes', 'credit_offer_id')) {
                $table->unsignedBigInteger('credit_offer_id')->nullable()->after('credit_proposal_id');
            }
            if (! Schema::hasColumn('real_estate_processes', 'credit_handoff_at')) {
                $table->timestamp('credit_handoff_at')->nullable()->after('credit_offer_id');
            }
            if (! Schema::hasColumn('real_estate_processes', 'credit_handoff_by')) {
                $table->unsignedBigInteger('credit_handoff_by')->nullable()->after('credit_handoff_at');
            }
            if (! Schema::hasColumn('real_estate_processes', 'credit_approval_document_id')) {
                $table->unsignedBigInteger('credit_approval_document_id')->nullable()->after('credit_handoff_by');
            }
            if (! Schema::hasColumn('real_estate_processes', 'credit_approval_registered_at')) {
                $table->timestamp('credit_approval_registered_at')->nullable()->after('credit_approval_document_id');
            }
            if (! Schema::hasColumn('real_estate_processes', 'credit_approval_registered_by')) {
                $table->unsignedBigInteger('credit_approval_registered_by')->nullable()->after('credit_approval_registered_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('real_estate_processes', function (Blueprint $table) {
            foreach ([
                'credit_mode', 'credit_proposal_id', 'credit_offer_id',
                'credit_handoff_at', 'credit_handoff_by',
                'credit_approval_document_id', 'credit_approval_registered_at',
                'credit_approval_registered_by',
            ] as $column) {
                if (Schema::hasColumn('real_estate_processes', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
