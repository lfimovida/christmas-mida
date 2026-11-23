<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmailNotificationType extends Model
{
    use HasFactory;

    protected $fillable = [
        'key',
        'name',
        'description',
        'category',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Tipos cujo destinatário principal é o endereço EXTERNO que o processo
     * entrega a EmailNotificationService::send() como $dynamicEmail — o
     * titular do processo, o candidato, o formando, o subscritor. É a lista
     * dos tipos que o código chama com esse 4.º argumento; vive aqui porque é
     * o único sítio onde essa relação fica explícita e verificável.
     *
     * Consequências (LF-100152):
     *  - Administração → Definições de Email não deixa gravar, para estes
     *    tipos, uma configuração que não inclua «form_email» (o ecrã bloqueia
     *    o campo e a rota recusa);
     *  - EmailNotificationService::getRecipients() junta sempre o endereço
     *    externo, com aviso no log, se uma linha já gravada não o incluir.
     *
     * Quem juntar um send() com $dynamicEmail a um tipo novo acrescenta-o aqui.
     */
    public const CLIENT_FACING_KEYS = [
        // Financiamentos — o titular do processo
        'rgpd_consent_request',
        'rgpd_consent_reminder',
        'rgpd_consent_confirmed',
        'rgpd_consent_rejected',
        'funding_documents_request',
        'funding_documents_reminder',
        'funding_property_documents_request',
        'funding_property_documents_reminder',
        // LF-1101 — documentos adicionais (opcionais) pedidos pela gestora
        'funding_additional_docs_request',
        'funding_documents_expired',
        'funding_documents_rejected',
        'funding_document_removed_client',
        'funding_documents_approved',
        'funding_portal_documents_client', // LF-1560 (fatia 2)
        'funding_cancelled_client',
        'funding_approved_client',
        'funding_deeded_client',
        'funding_deed_scheduled_client', // LF-1112
        // Seguros — a pessoa (tomador / pessoa segura) que consente (LF-1113 fase 1b)
        'insurance_rgpd_consent_request',
        // Seguros — o tomador, ao submeter: «proposta recebida — falta um passo» (LF-1773)
        'insurance_proposal_received_client',
        // Seguros — o tomador, «Reenviar pedido» depois de emitida a apólice (LF-101106)
        'insurance_policy_issued_client',
        // Apólices — o cliente da apólice
        'policy_created_client',
        // Público — quem preencheu o formulário
        'recruitment_candidate_confirmation',
        'marketing_consent_confirmation',
        'public_simulation_access_link', // LF-100637
        // Academia — o formando
        'trainee_registered',
        'quiz_available',
        'schedule_created',
        'academy_day_document_issued',
        'academy_absence_advanced',
        'trainee_enrolled_in_class',
        // Contrato de consultor (LF-100170) — minuta pronta, validado, rejeitado
        'academy_contract_ready',
        'academy_contract_validated',
        'academy_contract_rejected',
        // Imobiliário — o proprietário do imóvel (entraram em main depois do
        // LF-100152; o ClientFacingKeysCoverageTest apanhou-os no merge)
        'real_estate_rgpd_consent_request',
        'real_estate_rgpd_consent_confirmed',
        'real_estate_owner_reminder',
        'real_estate_listing_contract_request',
        'real_estate_property_documents_request',
        'real_estate_property_document_rejected',
        // LF-100383: «Concluir e aprovar» tells the owner his documents are done
        'real_estate_property_documents_approved',
        // F5 (#359): proposta escolhida pelo proprietário e CPCV a assinar
        'real_estate_offer_choice_request',
        'real_estate_cpcv_signature_request',
        // Simulador de crédito — quem pediu a simulação
        'credit_simulation_sent',
        // LF-1772 (fatia 2) — convite para reunião ao cliente da apólice / do processo
        'team_meeting_invite',
    ];

    /**
     * LF-100188 — tipos cujo destinatário PRINCIPAL é escolhido pelo próprio
     * envio e não pela página: o novo utilizador, os bancos escolhidos no
     * processo, o 1.º titular. Não passam por send() (não há notificação
     * genérica que os sirva) e por isso não estão em CLIENT_FACING_KEYS.
     *
     * Na página, a configuração de destinatários destes tipos define só quem
     * recebe CÓPIA; o principal aparece como fixo, com o texto daqui. O
     * envio lê as cópias com EmailNotificationService::copyRecipients().
     */
    public const FIXED_PRIMARY_RECIPIENT_KEYS = [
        'user_set_password'      => 'O próprio utilizador criado',
        'trainee_set_password'   => 'O próprio formando criado',
        'documents_sent_to_bank' => 'Os bancos escolhidos em cada processo',
        'bank_daily_reminder'    => 'Os bancos que ainda não responderam',
        // LF-252: os bancos a quem o dossier do processo retirado foi enviado.
        'rgpd_withdrawal_bank_notice' => 'Os bancos que receberam o dossier do processo',
        'client_report_sent'     => 'O cliente (1.º titular do processo)',
    ];

    /**
     * Dos tipos acima, os que não admitem cópia nenhuma: o email leva um link
     * pessoal para definir a password, e uma cópia entregava a conta a quem a
     * recebesse. A página não mostra destinatários e a rota não os grava.
     */
    public const NO_COPY_KEYS = [
        'user_set_password',
        'trainee_set_password',
        // LF-100642: uma cópia do código confirmava a retirada por outra pessoa.
        // Não está em CLIENT_FACING_KEYS porque não passa por send() (sai por
        // notifyNow); sem cópias, a página grava-o sempre como «form_email».
        'rgpd_withdrawal_code',
    ];

    public function fixedPrimaryRecipient(): ?string
    {
        return self::FIXED_PRIMARY_RECIPIENT_KEYS[$this->key] ?? null;
    }

    public function allowsCopies(): bool
    {
        return ! in_array($this->key, self::NO_COPY_KEYS, true);
    }

    public static function isClientFacingKey(string $key): bool
    {
        return in_array($key, self::CLIENT_FACING_KEYS, true);
    }

    /**
     * O destinatário principal deste tipo é o endereço externo do processo?
     */
    public function isClientFacing(): bool
    {
        return self::isClientFacingKey($this->key);
    }

    /**
     * Get the settings for this notification type
     */
    public function setting()
    {
        return $this->hasOne(EmailNotificationSetting::class, 'email_notification_type_id');
    }

    /**
     * Get user preferences for this notification type
     */
    public function userPreferences()
    {
        return $this->hasMany(NotificationPreference::class, 'email_notification_type_id');
    }
}
