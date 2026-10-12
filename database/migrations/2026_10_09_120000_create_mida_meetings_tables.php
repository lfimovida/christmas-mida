<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100512 (P1) — as reuniões da Mida passam a viver na plataforma.
 *
 * O tempo real (áudio da Recall → Azure STT → resposta → TTS → avatar) fica no
 * worker Node; a plataforma é dona da reunião, das permissões, dos eventos, da
 * ata e da retenção. Uma linha por reunião: nada de estado partilhado entre
 * reuniões (o card pede várias Midas em simultâneo).
 *
 * Retenção (mida-meetings:purge, diário): gravação 30 dias, transcrição e
 * eventos 90 dias. A ata não tem prazo (André, 09/10): é o registo da reunião
 * e fica enquanto a reunião existir; uma reunião só sai à mão. Por isso não há
 * `retention_until`. Ver RgpdRetentionInventoryTest::MIDA_MEETINGS_RETENTION.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mida_meetings', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('title', 200);
            $table->string('platform', 20); // zoom | meet | teams
            // Cifrado (cast `encrypted`): o link leva a senha da reunião.
            // Nullable porque o expurgo dos 90 dias o apaga.
            $table->text('join_url')->nullable();
            $table->string('status', 20)->default('scheduled'); // scheduled|joining|live|ended|failed
            $table->string('variant', 20); // web_gpu (3D) | web_4_core (2D)
            // MyISAM is used by mida_* in DEV; retain the application relation
            // without a database foreign key.
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->string('bot_id', 120)->nullable();
            // sha256 do token por reunião com que o worker chama de volta; o
            // token em claro só existe no pedido ao worker.
            $table->char('callback_token_hash', 64);
            // O token em claro, CIFRADO, só enquanto o bot não foi criado: o
            // POST ao worker pode demorar minutos (Recall sem capacidade) e cada
            // nova tentativa tem de levar o MESMO token (o worker é idempotente
            // no uuid). Apagado quando o worker responde.
            $table->text('callback_token_pending')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->boolean('muted')->default(false);
            $table->boolean('suggestions_enabled')->default(true);
            $table->json('participants')->nullable();
            $table->json('usage')->nullable();
            $table->longText('minutes')->nullable();
            $table->timestamp('minutes_received_at')->nullable();
            // As atas de sessões anteriores (o worker recria a reunião com o
            // mesmo uuid depois de `failed`). Sem prazo, como a ata.
            $table->longText('previous_minutes')->nullable();
            $table->string('transcript_path', 255)->nullable();
            $table->string('recording_path', 255)->nullable();
            // Quando a plataforma, já com a sua cópia, mandou o worker apagar
            // os ficheiros dele (DELETE /api/meetings/{uuid}).
            $table->timestamp('worker_released_at')->nullable();
            // O último estado final (ended/failed) recebido do worker: depois
            // da ata, é o sinal de que o worker já mandou tudo.
            $table->timestamp('final_state_at')->nullable();
            // O último callback (eventos, estado, ata): sem notícias há 30 min,
            // o mida-meetings:sync pergunta ao worker (reconciliação).
            $table->timestamp('last_callback_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('ended_at');
        });

        Schema::create('mida_meeting_events', function (Blueprint $table) {
            $table->id();
            // cascadeOnDelete é um no-op nas tabelas MyISAM do dev: o expurgo
            // apaga os eventos explicitamente antes da reunião.
            $table->unsignedBigInteger('meeting_id');
            // Número do evento na reunião, dado pelo worker, sem buracos: um
            // lote repetido (retry do worker) não duplica linhas.
            $table->unsignedInteger('seq')->nullable();
            $table->timestamp('at', 3);
            $table->string('kind', 20); // transcript|mida_said|decision|chat|state|error
            $table->string('speaker', 120)->nullable();
            $table->text('text');
            $table->decimal('confidence', 4, 3)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['meeting_id', 'at']);
            $table->unique(['meeting_id', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_meeting_events');
        Schema::dropIfExists('mida_meetings');
    }
};
