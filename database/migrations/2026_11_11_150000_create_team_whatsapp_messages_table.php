<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100389 (fase 1) — conversa WhatsApp das equipas de Seguros e Imobiliário.
 *
 * Tabela PRÓPRIA, separada de `whatsapp_messages`: o canal do crédito está
 * ligado em produção (webhook, purga RGPD, linha do tempo, alertas) e nada
 * dele deve ler ou tocar nestas linhas. Na fase 1 nenhuma linha sai para a
 * Meta: `status` = `simulated` («Simulação — não enviado»). Se a fase 2 as
 * junta a `whatsapp_messages` é decisão do Ricardo (card, §3).
 *
 * Sem chaves estrangeiras: o assunto é polimórfico (apólice ou processo de
 * imobiliário) e, no DEV, `policies` é MyISAM (uma FK para lá falharia). A
 * limpeza é da aplicação (TeamWhatsApp::forgetSubject).
 *
 * Os números de cada equipa ficam em `general_settings`, vazios e inativos.
 */
return new class extends Migration
{
    private const SETTINGS = [
        'whatsapp_team_seguros_phone' => ['type' => 'string', 'description' => 'WhatsApp da equipa de Seguros: número apresentado aos clientes (LF-100389).'],
        'whatsapp_team_seguros_active' => ['type' => 'boolean', 'description' => 'WhatsApp da equipa de Seguros ativo (LF-100389).'],
        'whatsapp_team_imobiliario_phone' => ['type' => 'string', 'description' => 'WhatsApp da equipa de Imobiliário: número apresentado aos clientes (LF-100389).'],
        'whatsapp_team_imobiliario_active' => ['type' => 'boolean', 'description' => 'WhatsApp da equipa de Imobiliário ativo (LF-100389).'],
    ];

    public function up(): void
    {
        Schema::create('team_whatsapp_messages', function (Blueprint $table) {
            $table->id();
            // seguros | imobiliario (o crédito continua em whatsapp_messages).
            $table->string('team', 20);
            // policy | real_estate_process — curto e estável, não o nome da classe.
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            // outbound (a equipa escreveu) | inbound (o cliente; na fase 1 só injetado no DEV).
            $table->string('direction', 10);
            // Número do cliente em E.164, quando havia um utilizável.
            $table->string('phone', 20)->nullable();
            // O número da equipa que falou, como estava nas definições.
            $table->string('team_phone', 20)->nullable();
            $table->text('body');
            // simulated (fase 1). A fase 2 acrescenta queued/sent/delivered/read/failed.
            $table->string('status', 20)->default('simulated');
            // Fase 2: id da Meta (wamid). Sempre nulo na fase 1.
            $table->string('wa_message_id')->nullable()->unique();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id', 'id'], 'team_wa_subject_idx');
        });

        foreach (self::SETTINGS as $key => $row) {
            if (DB::table('general_settings')->where('key', $key)->exists()) {
                continue;
            }
            DB::table('general_settings')->insert($row + [
                'key' => $key,
                'value' => $row['type'] === 'boolean' ? 'false' : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('team_whatsapp_messages');
        DB::table('general_settings')->whereIn('key', array_keys(self::SETTINGS))->delete();
    }
};
