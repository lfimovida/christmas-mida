<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1468 — push (OneSignal, app móvel) como 3.º canal das notificações, ligado
 * por tipo nas Definições de Email. Desligado por omissão em todos os tipos:
 * ligar é uma decisão do administrador, tipo a tipo. Coluna aditiva, sem FK
 * (o dev tem tabelas MyISAM).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('email_notification_settings', 'push_enabled')) {
            Schema::table('email_notification_settings', function (Blueprint $table) {
                $table->boolean('push_enabled')->default(false)->after('mail_enabled');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('email_notification_settings', 'push_enabled')) {
            Schema::table('email_notification_settings', function (Blueprint $table) {
                $table->dropColumn('push_enabled');
            });
        }
    }
};
