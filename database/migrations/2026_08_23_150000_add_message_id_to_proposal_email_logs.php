<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O `Message-ID` de cada email que sai para um banco.
 *
 * Esta coluna é urgente por uma razão que não se aplica ao resto da integração
 * de email: **não é preenchível retroativamente**. O `Message-ID` só existe no
 * instante do envio — se não for guardado aí, desaparece. Cada dia sem a coluna
 * é mais um dia de comunicação com bancos que nunca poderá ser associado
 * automaticamente às respostas, e é por isso que ela entra antes de existir
 * seja o que for do lado da receção.
 *
 * Quando a caixa `bancos@` existir, é contra esta coluna que o `In-Reply-To`
 * das respostas vai ser cruzado — daí o índice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('proposal_email_logs')) {
            return;
        }

        Schema::table('proposal_email_logs', function (Blueprint $table) {
            if (!Schema::hasColumn('proposal_email_logs', 'message_id')) {
                $table->string('message_id')->nullable()->after('subject')->index();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('proposal_email_logs')) {
            return;
        }

        Schema::table('proposal_email_logs', function (Blueprint $table) {
            if (Schema::hasColumn('proposal_email_logs', 'message_id')) {
                $table->dropIndex(['message_id']);
                $table->dropColumn('message_id');
            }
        });
    }
};
