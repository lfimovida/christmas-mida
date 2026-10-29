<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100188 — cinco tipos de email tinham, em Admin → Definições de Email,
 * destinatários que o envio nunca lia. Passam a ler a configuração como
 * CÓPIAS do destinatário principal, que continua fixo (o banco, o cliente, o
 * próprio utilizador). Esta migração reescreve cada linha com o que o envio
 * fazia de facto até hoje, para que nada mude até alguém a editar:
 *
 *  - documents_sent_to_bank / bank_daily_reminder: só o banco recebia, por
 *    isso a linha passa a «Por Emails Específicos» sem emails = sem cópias
 *    (o que estivesse gravado nunca foi lido; ligá-lo agora era mudar quem
 *    recebe a documentação do cliente sem ninguém ter decidido isso);
 *  - user_set_password / trainee_set_password: só o próprio utilizador, e
 *    assim fica (o link é pessoal; a página já não deixa juntar cópias);
 *  - client_report_sent: o consultor responsável recebia cópia sempre que o
 *    campo estivesse gravado, mesmo com «Por Funções» ou «Por Emails
 *    Específicos», que o escondem. O envio passa a respeitar o tipo; para
 *    essas linhas o equivalente exacto é «Misto» com o mesmo campo.
 *
 * E o recipient_type 'form_email', que o seeder semeava e o serviço não
 * conhece (só o salvava a rede do LF-100152), passa a user_related +
 * form_email — o mesmo destinatário, dito da forma que o serviço lê.
 *
 * Idempotente: corrida duas vezes não muda nada da segunda.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('email_notification_settings') || ! Schema::hasTable('email_notification_types')) {
            return;
        }

        $typeIds = fn (array $keys) => DB::table('email_notification_types')->whereIn('key', $keys)->pluck('id');

        DB::table('email_notification_settings')
            ->where('recipient_type', 'form_email')
            ->update(['recipient_type' => 'user_related', 'user_related_field' => 'form_email', 'updated_at' => now()]);

        $noCopy = [
            'recipient_type' => 'emails',
            'recipient_roles' => null,
            'recipient_emails' => json_encode([]),
            'user_related_field' => null,
            'include_supervisor' => false,
            'include_assigned' => false,
            'updated_at' => now(),
        ];
        if (Schema::hasColumn('email_notification_settings', 'include_credit_manager')) {
            $noCopy['include_credit_manager'] = false;
        }
        DB::table('email_notification_settings')
            ->whereIn('email_notification_type_id', $typeIds(['documents_sent_to_bank', 'bank_daily_reminder']))
            ->update($noCopy);

        $userOnly = [
            'recipient_type' => 'user_related',
            'recipient_roles' => null,
            'recipient_emails' => json_encode([]),
            'user_related_field' => 'form_email',
            'include_supervisor' => false,
            'include_assigned' => false,
            'updated_at' => now(),
        ];
        if (Schema::hasColumn('email_notification_settings', 'include_credit_manager')) {
            $userOnly['include_credit_manager'] = false;
        }
        DB::table('email_notification_settings')
            ->whereIn('email_notification_type_id', $typeIds(['user_set_password', 'trainee_set_password']))
            ->update($userOnly);

        // «Misto» lê funções E emails: limpa-se a parte que o tipo antigo
        // ignorava, para não nascer uma cópia que antes não saía.
        foreach (['roles' => 'recipient_emails', 'emails' => 'recipient_roles'] as $from => $ignored) {
            DB::table('email_notification_settings')
                ->whereIn('email_notification_type_id', $typeIds(['client_report_sent']))
                ->where('recipient_type', $from)
                ->whereNotNull('user_related_field')
                ->where('user_related_field', '!=', '')
                ->where('user_related_field', '!=', 'form_email')
                ->update(['recipient_type' => 'mixed', $ignored => null, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Nada a desfazer: cada linha ficou com o que o envio já fazia.
    }
};
