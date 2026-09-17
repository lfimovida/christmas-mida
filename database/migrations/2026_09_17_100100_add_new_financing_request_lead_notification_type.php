<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;

/**
 * LF-100248 — "Novo Pedido de Financiamento (site)".
 *
 * The public financing form used to create a process and announce it with
 * new_funding_proposal. It now creates a lead, so the internal alert points to
 * the lead instead. Default recipients: the roles new_funding_proposal already
 * reached for website requests, plus the CEO — all of them management, the
 * only people who see an unassigned site financing lead.
 *
 * Registered by migration as well as the seeder because production is already
 * seeded and the seeder uses firstOrCreate (same as 2026_08_29_100100).
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'new_financing_request_lead'],
            [
                'name' => 'Novo Pedido de Financiamento (site)',
                'description' => 'Quando alguém envia o formulário de financiamento do site. Entra como lead no Centro de Leads.',
                'category' => 'financing',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'roles',
                'recipient_roles' => ['CEO', 'AdministrativeCoordinator', 'CreditManager', 'FinancialDirector'],
                'recipient_emails' => [],
                'user_related_field' => null,
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'new_financing_request_lead')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
    }
};
