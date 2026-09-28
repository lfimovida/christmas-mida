<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quem confirmou a checklist de documentos do imóvel, e quando — LF-100242.
 *
 * O aviso «lista inicial, a confirmar pelo Francisco» só podia calar-se
 * comparando a lista com a que semeámos, e isso responde à pergunta errada:
 * «é igual à nossa sugestão?» e não «a L&F já a confirmou?». Se o Francisco
 * responder *«são esses seis, exactamente»*, a lista continua igual à nossa
 * sugestão e o aviso continuaria a dizer que ninguém a confirmou — a única
 * forma de o calar seria estragar a lista.
 *
 * Uma linha por confirmação (a mais recente é a que vale), para ficar o rasto
 * de quem confirmou e quando.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('property_checklist_confirmations')) {
            Schema::create('property_checklist_confirmations', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('confirmed_by')->nullable()
                    ->constrained('users', 'id', 'prop_checklist_conf_user_fk')->nullOnDelete();
                $table->timestamp('confirmed_at');
                // O que foi confirmado, por extenso, tal como estava nesse dia:
                // a lista pode mudar depois, e o rasto continua a dizer ao que
                // a confirmação se referia.
                $table->text('confirmed_titles')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('property_checklist_confirmations');
    }
};
