<?php

use App\Support\MidaUploadLimit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1661 — anexos (PDF e fotografias) enviados no chat da Mida.
 *
 * Uma linha por ficheiro: o ficheiro vive cifrado (Crypt) no disco privado,
 * 0600; o texto extraído no servidor fica cifrado na coluna `extracted_text`
 * (cast `encrypted`). Sem chaves estrangeiras, como as outras mida_* (o DEV é
 * um dump de produção com mida_* em MyISAM, onde uma cascata não faz nada): os
 * apagamentos são feitos no código (MidaAttachmentStore), ficheiro primeiro.
 *
 *  - message_id fica nulo até a mensagem ser enviada; sent_at marca o pedido
 *    que a reclamou (um anexo só serve uma mensagem).
 *  - cc_suspected: parece um Cartão de Cidadão. Nada dele vai ao modelo nem se
 *    guarda texto até proposal_id/account_holder_id (o titular indicado) e o
 *    consentimento desse titular assinado (cc_unlocked_at).
 *  - filed_document_id/filed_at: para o LF-1662 (arquivar no processo).
 *  - expires_at: 30 dias depois do envio, se nunca for arquivado (decisão D2).
 *
 * E o contador diário de ficheiros (decisão D3) junta-se ao da Mida
 * (`mida_daily_usage.uploads`), com a definição em Configurações Gerais.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_attachments')) {
            Schema::create('mida_attachments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('conversation_id')->index();
                $table->unsignedBigInteger('message_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->index();
                // Cifrado (cast `encrypted`): o nome que a pessoa deu ao ficheiro
                // pode ser o nome do cliente («CC João Silva.jpg»).
                $table->text('original_name');
                $table->string('mime', 100);
                $table->unsignedBigInteger('size');
                $table->char('sha256', 64);
                $table->string('path', 255)->nullable();
                $table->boolean('encrypted')->default(true);
                $table->longText('extracted_text')->nullable();
                $table->unsignedSmallInteger('page_count')->nullable();
                $table->string('detected_type', 32)->nullable();
                $table->boolean('cc_suspected')->default(false);
                $table->unsignedBigInteger('proposal_id')->nullable()->index();
                $table->unsignedBigInteger('account_holder_id')->nullable();
                $table->timestamp('cc_unlocked_at')->nullable();
                $table->unsignedBigInteger('filed_document_id')->nullable();
                $table->timestamp('filed_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('expires_at')->nullable()->index();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('mida_daily_usage') && ! Schema::hasColumn('mida_daily_usage', 'uploads')) {
            Schema::table('mida_daily_usage', function (Blueprint $table) {
                $table->unsignedInteger('uploads')->default(0)->after('turns');
            });
        }

        if (! DB::table('general_settings')->where('key', MidaUploadLimit::SETTING_KEY)->exists()) {
            DB::table('general_settings')->insert([
                'key' => MidaUploadLimit::SETTING_KEY,
                'value' => (string) MidaUploadLimit::DEFAULT_DAILY_LIMIT,
                'type' => 'integer',
                'description' => 'Número máximo de ficheiros que cada pessoa pode enviar à Mida por dia (o dia de Lisboa). 0 = sem limite.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('general_settings')->where('key', MidaUploadLimit::SETTING_KEY)->delete();
        if (Schema::hasColumn('mida_daily_usage', 'uploads')) {
            Schema::table('mida_daily_usage', fn (Blueprint $table) => $table->dropColumn('uploads'));
        }
        Schema::dropIfExists('mida_attachments');
    }
};
