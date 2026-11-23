<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1919 — o uso da voz em tempo real (gpt-realtime), que o browser comunica a
 * partir de cada `response.done` (o áudio vai do browser para o Azure, o servidor
 * não vê a chamada). O áudio custa ~8× o texto, por isso os tokens vêm separados
 * (texto/áudio, entrada/em cache/saída), e `client_reported` marca a linha como
 * comunicada pelo cliente, nunca medida. Só números, como o resto da tabela.
 */
return new class extends Migration
{
    private const COLUMNS = ['input_text_tokens', 'input_audio_tokens', 'cached_audio_tokens', 'output_text_tokens', 'output_audio_tokens'];

    public function up(): void
    {
        if (! Schema::hasTable('mida_ai_usage') || Schema::hasColumn('mida_ai_usage', 'client_reported')) {
            return;
        }

        Schema::table('mida_ai_usage', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                $table->unsignedInteger($column)->nullable();
            }
            $table->boolean('client_reported')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('mida_ai_usage') || ! Schema::hasColumn('mida_ai_usage', 'client_reported')) {
            return;
        }

        Schema::table('mida_ai_usage', function (Blueprint $table) {
            $table->dropColumn([...self::COLUMNS, 'client_reported']);
        });
    }
};
