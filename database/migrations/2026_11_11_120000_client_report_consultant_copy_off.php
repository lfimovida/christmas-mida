<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1526 — o relatório ao cliente (mapa de simulações + FINEs) chegava também
 * ao consultor, por via do «Campo do Utilizador Relacionado» que o LF-100188
 * manteve de propósito até alguém decidir. André decidiu a 05/11: a cópia ao
 * consultor passa a ser uma opção das Definições de Email («Enviar cópia ao
 * consultor responsável», guardada em include_assigned), desligada por omissão.
 *
 * Na linha client_report_sent: o campo do utilizador relacionado fica vazio e
 * a opção desligada. O resto (funções, emails, responsável hierárquico, o
 * interruptor) fica como estava. Uma linha «Por Utilizador Relacionado» só
 * copiava o consultor: passa a «Por Emails Específicos» sem emails, ou seja,
 * sem cópias (as funções e emails que esse tipo ignorava não nascem).
 *
 * Idempotente. Os outros tipos não são tocados.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('email_notification_settings') || ! Schema::hasTable('email_notification_types')) {
            return;
        }

        $typeIds = DB::table('email_notification_types')->where('key', 'client_report_sent')->pluck('id');
        if ($typeIds->isEmpty()) {
            return;
        }

        DB::table('email_notification_settings')
            ->whereIn('email_notification_type_id', $typeIds)
            ->where('recipient_type', 'user_related')
            ->update([
                'recipient_type' => 'emails',
                'recipient_roles' => null,
                'recipient_emails' => json_encode([]),
                'updated_at' => now(),
            ]);

        DB::table('email_notification_settings')
            ->whereIn('email_notification_type_id', $typeIds)
            ->where(fn ($q) => $q->whereNotNull('user_related_field')->orWhere('include_assigned', true))
            ->update([
                'user_related_field' => null,
                'include_assigned' => false,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Nada a desfazer: quem quiser o consultor em cópia liga a opção.
    }
};
