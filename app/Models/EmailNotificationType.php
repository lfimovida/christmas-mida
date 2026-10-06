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
        'funding_documents_expired',
        'funding_documents_rejected',
        'funding_document_removed_client',
        'funding_documents_approved',
        'funding_cancelled_client',
        'funding_approved_client',
        'funding_deeded_client',
        // Apólices — o cliente da apólice
        'policy_created_client',
        // Público — quem preencheu o formulário
        'recruitment_candidate_confirmation',
        'marketing_consent_confirmation',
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
    ];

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
