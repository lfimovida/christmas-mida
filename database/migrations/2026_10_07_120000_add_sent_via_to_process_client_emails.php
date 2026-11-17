<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1469 — por onde saiu cada «Enviar email» ao cliente.
 *
 *  - sent_via: `mailbox` (pela caixa ligada da pessoa que envia, #450) ou
 *    `platform` (pelo SMTP da plataforma, em nome da Gestora de Crédito
 *    atribuída ou dos financiamentos, #495). NULL nos envios anteriores a esta
 *    coluna: a vista diz só «Plataforma».
 *  - sent_from / sent_from_name: o remetente que de facto ficou no From (o
 *    endereço e o nome de quem trabalha na L&F, nunca do cliente).
 *
 * Sem chaves estrangeiras nem índices novos: são só para mostrar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_client_emails', function (Blueprint $table) {
            if (! Schema::hasColumn('process_client_emails', 'sent_via')) {
                $table->string('sent_via', 20)->nullable()->after('status');
            }
            if (! Schema::hasColumn('process_client_emails', 'sent_from')) {
                $table->string('sent_from', 255)->nullable()->after('sent_via');
            }
            if (! Schema::hasColumn('process_client_emails', 'sent_from_name')) {
                $table->string('sent_from_name', 255)->nullable()->after('sent_from');
            }
        });
    }

    public function down(): void
    {
        Schema::table('process_client_emails', function (Blueprint $table) {
            foreach (['sent_from_name', 'sent_from', 'sent_via'] as $column) {
                if (Schema::hasColumn('process_client_emails', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
