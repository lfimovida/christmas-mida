<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100590 (R3 do #787) — o resumo do dia guarda também a impressão do
 * conteúdo dos emails que leu (sha256, ProcessEmailSummarizer::dayFingerprint),
 * para ficar «desatualizado» quando o conteúdo muda sem mudar a contagem nem o
 * último id. Nulo nos resumos já guardados: esses comparam como antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_email_summaries', function (Blueprint $table) {
            $table->char('content_hash', 64)->nullable()->after('last_email_id');
        });
    }

    public function down(): void
    {
        Schema::table('process_email_summaries', function (Blueprint $table) {
            $table->dropColumn('content_hash');
        });
    }
};
