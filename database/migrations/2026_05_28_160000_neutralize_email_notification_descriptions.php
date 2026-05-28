<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Several email notification descriptions hard-coded the *default*
     * recipients ("aos CreditManager + CEO + criador", "à Diretora Financeira",
     * etc.) — once an admin reconfigures the setting from /admin/definicoes-email,
     * the description stops matching reality. Rewrites these descriptions to
     * describe only the trigger (when the email fires), leaving the WHO to the
     * configuration UI. Also drops the "(Notificação ao Consultor e Gestora de
     * Crédito)" suffix from the rgpd_consent_expired name for the same reason.
     */
    private const UPDATES = [
        [
            'key' => 'funding_documents_submitted',
            'name' => null,
            'description_new' => 'Dispara quando o cliente clica "Submeter documentos" e a documentação fica a aguardar validação manual.',
            'description_old' => 'Notificação aos CreditManager + CEO + criador quando o cliente clica "Submeter documentos" e a documentação fica a aguardar validação manual.',
        ],
        [
            'key' => 'rgpd_consent_expired',
            'name' => ['new' => 'Consentimento RGPD Expirado', 'old' => 'Consentimento RGPD Expirado (Notificação ao Consultor e Gestora de Crédito)'],
            'description_new' => 'Dispara quando o consentimento RGPD expira sem aceitação (após 7 dias sem resposta do cliente).',
            'description_old' => 'Notificação enviada ao consultor que emitiu a proposta e à Gestora de Crédito quando o consentimento RGPD expira sem aceitação.',
        ],
        [
            'key' => 'trainee_reproved',
            'name' => null,
            'description_new' => 'Dispara quando um formando é reprovado num teste da academia.',
            'description_old' => 'Notificação enviada à Diretora Financeira quando um formando é reprovado num teste da academia.',
        ],
        [
            'key' => 'post_training_followup_form_submitted',
            'name' => null,
            'description_new' => 'Dispara quando um formando submete o formulário de acompanhamento pós-formação.',
            'description_old' => 'Notificação enviada ao diretor quando um formulário de acompanhamento pós-formação é submetido.',
        ],
    ];

    public function up(): void
    {
        foreach (self::UPDATES as $u) {
            $data = ['description' => $u['description_new'], 'updated_at' => now()];
            if (is_array($u['name'])) {
                $data['name'] = $u['name']['new'];
            }
            DB::table('email_notification_types')
                ->where('key', $u['key'])
                ->update($data);
        }
    }

    public function down(): void
    {
        foreach (self::UPDATES as $u) {
            $data = ['description' => $u['description_old'], 'updated_at' => now()];
            if (is_array($u['name'])) {
                $data['name'] = $u['name']['old'];
            }
            DB::table('email_notification_types')
                ->where('key', $u['key'])
                ->update($data);
        }
    }
};
