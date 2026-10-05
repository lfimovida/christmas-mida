<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100467 — o titular a quem a nota ao cliente foi dirigida (WhatsApp/email).
 * Sem chave estrangeira de propósito: há tabelas MyISAM em dev e o titular
 * pode desaparecer; a lista de notas só mostra o rótulo se ainda o encontrar.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('process_notes', 'recipient_holder_id')) {
            Schema::table('process_notes', function (Blueprint $table) {
                $table->unsignedBigInteger('recipient_holder_id')->nullable()->after('delivery_channels');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('process_notes', 'recipient_holder_id')) {
            Schema::table('process_notes', function (Blueprint $table) {
                $table->dropColumn('recipient_holder_id');
            });
        }
    }
};
