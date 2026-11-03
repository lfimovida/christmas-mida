<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1393 (revisão #822, MED-B) — a comissão foi gravada SEM pagamento
 * («recebe comissões» desligado nesse mês). Marcado na geração, nunca
 * deduzido do interruptor de hoje: é o que decide se uma devolução posterior
 * devolve algo que foi pago. As comissões que já existem foram geradas com
 * pagamento (o interruptor não existia): default false.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('commissions', 'payout_off')) {
            Schema::table('commissions', function (Blueprint $table) {
                $table->boolean('payout_off')->default(false);
            });
        }
    }

    public function down(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            $table->dropColumn('payout_off');
        });
    }
};
