<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100183 — o expurgo RGPD passa a alcançar as FINEs.
 *
 * Uma FINE traz o nome do cliente, o NIF, o montante do empréstimo, o prazo e
 * as taxas. Quando o titular retira o consentimento, o ficheiro sai do disco e
 * a linha fica — como um documento — com `purged_at`, para o rasto de auditoria
 * continuar a mostrar que aquele banco apresentou uma FINE e que ela foi
 * expurgada. É o mesmo padrão de `documents.purged_at`.
 *
 * `bank_fines.path` passa a aceitar NULL pela mesma razão que
 * `documents.path` já aceita: apagados os bytes, o ponteiro não pode ficar a
 * apontar para um ficheiro que já não existe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_fines', function (Blueprint $table) {
            if (! Schema::hasColumn('bank_fines', 'purged_at')) {
                $table->timestamp('purged_at')->nullable()->after('uploaded_by');
            }
        });

        // Separado do bloco acima: um `change()` no mesmo Blueprint de um
        // `hasColumn` condicional torna a ordem das operações difícil de ler.
        Schema::table('bank_fines', function (Blueprint $table) {
            $table->string('path')->nullable()->change();
        });

        Schema::table('fine_extractions', function (Blueprint $table) {
            if (! Schema::hasColumn('fine_extractions', 'purged_at')) {
                $table->timestamp('purged_at')->nullable()->after('created_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('bank_fines', function (Blueprint $table) {
            if (Schema::hasColumn('bank_fines', 'purged_at')) {
                $table->dropColumn('purged_at');
            }
        });

        Schema::table('fine_extractions', function (Blueprint $table) {
            if (Schema::hasColumn('fine_extractions', 'purged_at')) {
                $table->dropColumn('purged_at');
            }
        });

        // `bank_fines.path` fica nullable de propósito: um rollback que a
        // voltasse a pôr NOT NULL rebentaria com as linhas já expurgadas, que
        // é precisamente o estado que esta migração existe para permitir.
    }
};
