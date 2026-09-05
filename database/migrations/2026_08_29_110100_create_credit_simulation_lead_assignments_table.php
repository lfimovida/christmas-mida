<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1131 — histórico de atribuições de uma lead do simulador.
 *
 * Atribuir uma lead é dar acesso a dados pessoais de alguém a mais uma pessoa.
 * Uma atribuição sem rasto não se consegue auditar ("quem é que pôs esta lead
 * nas mãos deste consultor, e quando?"), por isso segue o mesmo espírito da
 * tabela de apagamentos deste PR e do ProposalStatusHistory usado na atribuição
 * de Gestor(a) de Crédito (LF-148): QUEM mudou O QUÊ, DE QUEM PARA QUEM, QUANDO.
 *
 * O que NÃO guarda: os dados pessoais da lead. Guardar aqui o nome ou o email
 * faria com que apagar a lead (direito ao esquecimento) deixasse o contacto
 * escrito noutra tabela — exatamente o que a auditoria de apagamento evita.
 * Por isso a linha sobrevive ao apagamento da lead sem reter PII do titular.
 *
 * Os nomes dos utilizadores são desnormalizados (mesmo critério do
 * deleted_by_name): o registo tem de continuar legível depois de uma conta
 * interna ser removida — as FKs são todas nullOnDelete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_simulation_lead_assignments', function (Blueprint $table) {
            $table->id();
            // Sem FK para a lead: quando ela é apagada, a linha de auditoria
            // fica (não tem PII do titular) — como em credit_simulation_lead_deletions.
            $table->unsignedBigInteger('lead_id');
            $table->foreignId('from_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_user_name')->nullable();
            $table->foreignId('to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('to_user_name')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('assigned_by_name')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index('lead_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_simulation_lead_assignments');
    }
};
