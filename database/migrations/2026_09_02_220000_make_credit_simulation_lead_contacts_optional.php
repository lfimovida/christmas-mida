<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// LF-100171 — o simulador público deixa de exigir os dados do cliente ANTES
// dos resultados (decisão do Francisco, 02/09). A lead passa a nascer só no
// passo opcional de contacto, com PELO MENOS um contacto (email ou telefone):
// o nome e o outro contacto podem faltar. As duas flags novas dizem o que a
// pessoa pediu nesse passo — receber a simulação por email e/ou ser
// contactada por um gestor de crédito — que é a razão de a lead existir.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_simulation_leads', function (Blueprint $table) {
            $table->string('name')->nullable()->change();
            $table->string('email')->nullable()->change();
            $table->string('phone')->nullable()->change();
        });

        Schema::table('credit_simulation_leads', function (Blueprint $table) {
            if (! Schema::hasColumn('credit_simulation_leads', 'request_email')) {
                $table->boolean('request_email')->default(false)->after('marketing_consent');
            }
            if (! Schema::hasColumn('credit_simulation_leads', 'request_call')) {
                $table->boolean('request_call')->default(false)->after('request_email');
            }
        });
    }

    public function down(): void
    {
        Schema::table('credit_simulation_leads', function (Blueprint $table) {
            if (Schema::hasColumn('credit_simulation_leads', 'request_call')) {
                $table->dropColumn('request_call');
            }
            if (Schema::hasColumn('credit_simulation_leads', 'request_email')) {
                $table->dropColumn('request_email');
            }
        });

        // A nulabilidade fica: voltar a NOT NULL com leads sem nome/telefone já
        // gravadas falharia a meio, e nada no código anterior parte com NULL.
    }
};
