<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1131 — registo de apagamentos de leads do simulador de crédito.
 *
 * Apagar uma lead é o que serve o direito ao esquecimento (RGPD art.º 17), e um
 * apagamento sem rasto não se consegue provar nem auditar. Esta tabela guarda
 * QUEM apagou O QUÊ e QUANDO — mesmo espírito de commission_setting_audits e
 * role_history.
 *
 * O que NÃO guarda: os dados pessoais da lead. Um "registo de apagamento" que
 * reescrevesse nome, email e telefone noutra tabela seria um apagamento a
 * fingir. Fica o id da lead, o email MASCARADO (m****a@example.com — chega para
 * cruzar com o pedido da pessoa sem reter o contacto) e as datas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_simulation_lead_deletions', function (Blueprint $table) {
            $table->id();
            // Sem FK: a linha original desaparece, o id fica como referência.
            $table->unsignedBigInteger('lead_id');
            $table->string('lead_email_masked')->nullable();
            $table->timestamp('lead_created_at')->nullable();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('deleted_by_name')->nullable();
            $table->string('reason')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index('lead_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_simulation_lead_deletions');
    }
};
