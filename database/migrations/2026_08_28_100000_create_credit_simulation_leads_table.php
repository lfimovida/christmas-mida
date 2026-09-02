<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// LF-264 — leads do simulador de crédito público (/simular-credito).
//
// Tabela própria, deliberadamente separada dos processos: o simulador é
// auto-contido (não escreve em proposals nem em mapas de simulação). A ponte
// "guardar como processo" ficou explicitamente fora de âmbito — quando vier,
// estes leads são a matéria-prima.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_simulation_leads', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('phone');
            // Consentimentos persistidos (ao contrário do formulário de
            // financiamento, que só os valida no browser): prova de RGPD.
            $table->boolean('data_consent')->default(false);
            $table->boolean('privacy_consent')->default(false);
            $table->boolean('marketing_consent')->default(false);
            // Inputs da simulação — contexto do lead para o follow-up comercial.
            $table->decimal('loan_amount', 12, 2);
            $table->decimal('acquisition_value', 12, 2)->nullable();
            $table->unsignedSmallInteger('term_years');
            $table->date('birth_date_1');
            $table->date('birth_date_2')->nullable();
            $table->timestamps();
            $table->index('email');
            // Dedupe (M-7): a mesma pessoa a submeter duas vezes seguidas é
            // procurada por email + telefone dentro de uma janela de minutos.
            $table->index(['email', 'phone', 'created_at'], 'csl_dedupe_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_simulation_leads');
    }
};
