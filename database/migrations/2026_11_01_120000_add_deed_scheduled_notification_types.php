<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-1112 — «Escrituras Agendada»: email automático ao cliente e ao consultor
 * com os contactos do gestor do banco escolhido (André, 21/10). Dois tipos,
 * cada um com o seu interruptor em Admin → Definições de Email, como o par
 * funding_documents_rejected / _consultant.
 *
 * Registado por migração e não só pelo seeder porque produção já está semeada
 * (mesmo critério do funding_approved_client, 2026_08_23_091000).
 */
return new class extends Migration
{
    private const TYPES = [
        'funding_deed_scheduled_client' => [
            'name' => 'Escritura Agendada — contactos do gestor do banco (Cliente)',
            'description' => 'Quando o processo passa a «Escrituras Agendada»: email ao cliente com o nome, telefone e email do gestor do banco escolhido. Sem gestor registado no processo, nada sai e a Gestora de Crédito é avisada.',
            'user_related_field' => 'form_email',
        ],
        'funding_deed_scheduled_consultant' => [
            'name' => 'Escritura Agendada — contactos do gestor do banco (Consultor)',
            'description' => 'Quando o processo passa a «Escrituras Agendada»: o mesmo email com os contactos do gestor do banco, ao consultor do processo.',
            'user_related_field' => 'creator_id',
        ],
    ];

    public function up(): void
    {
        foreach (self::TYPES as $key => $data) {
            $type = EmailNotificationType::updateOrCreate(
                ['key' => $key],
                [
                    'name' => $data['name'],
                    'description' => $data['description'],
                    'category' => 'financing',
                    'is_active' => true,
                ]
            );

            EmailNotificationSetting::firstOrCreate(
                ['email_notification_type_id' => $type->id],
                [
                    // DESLIGADOS: um email novo a clientes reais liga-se de
                    // propósito, em Definições de Email, depois de a L&F
                    // aprovar o texto.
                    'is_enabled' => false,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => $data['user_related_field'],
                    'include_supervisor' => false,
                    'include_assigned' => false,
                ]
            );
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TYPES) as $key) {
            $type = EmailNotificationType::where('key', $key)->first();
            if ($type) {
                EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
                $type->delete();
            }
        }
    }
};
