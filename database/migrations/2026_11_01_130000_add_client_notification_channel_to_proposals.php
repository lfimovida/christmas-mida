<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1164 — o canal das notificações automáticas ao cliente, por processo.
 *
 *  - client_notification_channel — 'email' | 'email_whatsapp'; NULL = o
 *    omissão (ProcessNotificationChannels::DEFAULT, email + WhatsApp onde houver
 *    consentimento: o comportamento de antes deste card).
 *  - client_notification_channel_set_by / _set_at — quem escolheu e quando.
 *
 * Sem chave estrangeira: dev tem MyISAM, e um utilizador apagado não deve levar
 * a escolha consigo (a anonimização trata do id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            if (! Schema::hasColumn('proposals', 'client_notification_channel')) {
                $table->string('client_notification_channel', 20)->nullable();
            }
            if (! Schema::hasColumn('proposals', 'client_notification_channel_set_by')) {
                $table->unsignedBigInteger('client_notification_channel_set_by')->nullable();
            }
            if (! Schema::hasColumn('proposals', 'client_notification_channel_set_at')) {
                $table->timestamp('client_notification_channel_set_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            foreach (['client_notification_channel', 'client_notification_channel_set_by', 'client_notification_channel_set_at'] as $column) {
                if (Schema::hasColumn('proposals', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
