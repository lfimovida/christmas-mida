<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1404 — o histórico das simulações de crédito feitas pela equipa no
 * simulador interno (/simulador-credito).
 *
 * Até aqui o simulador interno não guardava nada: só as simulações de seguros
 * (`simulations.user_id`) tinham histórico. Esta tabela guarda o RESUMO de
 * cada simulação — quem a fez, quando, o tipo de financiamento, o montante, o
 * valor do imóvel, o prazo e o número de titulares — e nada do cliente: sem
 * rendimentos, sem datas de nascimento, sem nome nem contacto (o rendimento
 * nem sequer chega a sair do pedido, LF-100235). Por isso não há o que
 * expurgar numa retirada de consentimento; o inventário RGPD classifica-a.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('internal_credit_simulations')) {
            Schema::create('internal_credit_simulations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('financing_type', 32);
                $table->decimal('loan_amount', 12, 2);
                $table->decimal('acquisition_value', 12, 2)->nullable();
                $table->unsignedSmallInteger('term_years');
                $table->unsignedTinyInteger('holders')->default(1);
                $table->timestamps();

                $table->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('internal_credit_simulations');
    }
};
