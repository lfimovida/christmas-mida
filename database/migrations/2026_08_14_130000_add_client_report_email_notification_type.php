<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * Torna configuráveis, pela página de Configurações de Emails, os destinatários
 * em cópia do "Relatório enviado ao cliente" (o email que a Gestora de Crédito
 * envia com o mapa de simulações + FINEs). O cliente (1º titular) continua a ser
 * o destinatário principal no código (por causa dos anexos); esta configuração
 * define APENAS quem recebe cópia — por defeito o(s) CEO e o responsável
 * hierárquico, mas um admin pode adicionar/remover pela página.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'client_report_sent'],
            [
                'name' => 'Relatório enviado ao cliente',
                'description' => 'Relatório do processo de crédito enviado ao cliente (com o mapa de simulações e as FINEs em anexo). Esta configuração define quem recebe CÓPIA além do cliente (ex.: CEO e responsável hierárquico).',
                'category' => 'financing',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                // "mixed" para a página mostrar funções + emails + o interruptor
                // do responsável hierárquico. user_related_field fica a null de
                // propósito: assim NÃO copia o consultor, mas o superior continua
                // a resolver (fallback creator_id no serviço).
                'recipient_type' => 'mixed',
                'recipient_roles' => ['CEO'],
                'recipient_emails' => null,
                // Criador da proposta = o consultor responsável. Isto inclui-o na
                // cópia e serve também de base ao responsável hierárquico
                // (include_supervisor sobe a partir daqui).
                'user_related_field' => 'creator_id',
                'include_supervisor' => true,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'client_report_sent')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
