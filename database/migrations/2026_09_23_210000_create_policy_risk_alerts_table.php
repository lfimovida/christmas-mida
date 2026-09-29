<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-100307 — registo de idempotência do aviso «apólice em risco».
     *
     * Uma linha por (apólice, consultor avisado) enquanto a apólice continuar
     * num relatório de risco da Real Vida (atraso, em anulação, recibo anulado).
     * Quando a apólice sai de todos esses relatórios a linha é apagada, e só
     * assim um novo aviso volta a ser possível — se ela voltar a entrar.
     *
     * Chave pelo número da apólice tal como a Real Vida o escreve, e não pelo
     * policy_id: o snapshot é por número, e o número é o que se mantém entre
     * sincronizações.
     */
    public function up(): void
    {
        if (Schema::hasTable('policy_risk_alerts')) {
            return;
        }

        Schema::create('policy_risk_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('policy_number', 191);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('report', 32);                   // relatório em que entrou
            $table->unsignedBigInteger('rvs_sync_id')->nullable();
            $table->timestamp('notified_at');
            $table->timestamps();

            $table->unique(['policy_number', 'user_id'], 'policy_risk_alerts_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_risk_alerts');
    }
};
