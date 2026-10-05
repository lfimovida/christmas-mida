<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1462 — a mensagem de WhatsApp do cliente passa a ter sino próprio e
 * destinatários configuráveis, no tipo que já existia (whatsapp_client_replied,
 * LF-152): um segundo tipo duplicava o email e dava dois interruptores para o
 * mesmo evento.
 *
 * - `mail_enabled` (boolean, ligada por omissão): o email deste tipo pode ser
 *   desligado deixando só o sino. Só o tipo whatsapp_client_replied a lê. A
 *   coluna `channel` não serve: é email/whatsapp/both e nenhum valor tira o
 *   email. Sem FK (MyISAM-safe).
 * - O tipo passa a chamar-se «WhatsApp: mensagem recebida do cliente» e liga
 *   `include_credit_manager` (LF-100473): a gestora atribuída era destinatária
 *   fixa em código, agora é a opção do ecrã — ligada, para ninguém deixar de
 *   ser avisado. O que um admin já configurou (ligado/desligado, cargos) fica.
 */
return new class extends Migration
{
    private const KEY = 'whatsapp_client_replied';

    public function up(): void
    {
        if (! Schema::hasColumn('email_notification_settings', 'mail_enabled')) {
            Schema::table('email_notification_settings', function (Blueprint $table) {
                $table->boolean('mail_enabled')->default(true)->after('include_credit_manager');
            });
        }

        $typeId = DB::table('email_notification_types')->where('key', self::KEY)->value('id');
        if ($typeId) {
            DB::table('email_notification_types')->where('id', $typeId)->update([
                'name' => 'WhatsApp: mensagem recebida do cliente',
                'description' => 'Quando um cliente envia uma mensagem ou um ficheiro por WhatsApp num processo de crédito. Entra no sino de quem trata do processo (e tem acesso a ele) e, se o email estiver ligado, também por email, com a hora até à qual é possível responder — a Meta só permite resposta em texto livre durante 24 horas.',
            ]);
            DB::table('email_notification_settings')
                ->where('email_notification_type_id', $typeId)
                ->update(['include_credit_manager' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('email_notification_settings', 'mail_enabled')) {
            Schema::table('email_notification_settings', function (Blueprint $table) {
                $table->dropColumn('mail_enabled');
            });
        }
    }
};
