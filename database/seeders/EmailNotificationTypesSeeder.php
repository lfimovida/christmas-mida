<?php

namespace Database\Seeders;

use App\Models\EmailNotificationType;
use App\Models\EmailNotificationSetting;
use Illuminate\Database\Seeder;

class EmailNotificationTypesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $notificationTypes = [
            // Leads & Simulations
            [
                'key' => 'new_lead_created',
                'name' => 'Nova Lead Criada',
                'description' => 'Quando uma simulação pública com informações de contacto é criada',
                'category' => 'leads',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['MarketingDirector', 'OperationsDirector'],
                    'recipient_emails' => null,
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'lead_wants_contact',
                'name' => 'Lead Quer Ser Contactado',
                'description' => 'Quando uma simulação tem a opção "Quero ser contactado" marcada',
                'category' => 'leads',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['MarketingDirector', 'OperationsDirector'],
                    'recipient_emails' => null,
                    'user_related_field' => null,
                ],
            ],

            // Proposals
            [
                'key' => 'new_insurance_proposal',
                'name' => 'Nova Proposta de Seguro',
                'description' => 'Quando uma proposta de seguro é criada',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['AdministrativeCoordinator'],
                    'recipient_emails' => null,
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'new_funding_proposal',
                'name' => 'Nova Proposta de Financiamento',
                'description' => 'Quando uma proposta de financiamento é criada (pública ou interna)',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager', 'AdministrativeCoordinator'],
                    'recipient_emails' => null,
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'proposal_status_changed',
                'name' => 'Estado da Proposta Alterado',
                'description' => 'Quando o estado de uma proposta é alterado',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['AdministrativeCoordinator'],
                    'recipient_emails' => null,
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'proposal_approved',
                'name' => 'Proposta Aprovada',
                'description' => 'Quando uma proposta é aprovada',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => null,
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'proposal_rejected',
                'name' => 'Proposta Rejeitada',
                'description' => 'Quando uma proposta é rejeitada',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => null,
                    'user_related_field' => 'creator_id',
                ],
            ],

            // Financing
            [
                'key' => 'funding_stage_changed',
                'name' => 'Estado do Financiamento Alterado',
                'description' => 'Quando o estado de um processo de financiamento é alterado',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager'],
                    'recipient_emails' => null,
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'funding_created',
                'name' => 'Financiamento Criado',
                'description' => 'Quando um financiamento é escriturado e o registo Funding é criado',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager', 'FinancialDirector'],
                    'recipient_emails' => null,
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'funding_cancelled',
                'name' => 'Financiamento Cancelado',
                'description' => 'Quando um financiamento é cancelado',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager'],
                    'recipient_emails' => null,
                    'user_related_field' => 'creator_id',
                ],
            ],

            // Policies
            [
                'key' => 'policy_created',
                'name' => 'Apólice Criada',
                'description' => 'Quando uma apólice é criada a partir de uma proposta aprovada',
                'category' => 'policies',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['FinancialDirector', 'AdministrativeCoordinator'],
                    'recipient_emails' => null,
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'policy_status_changed',
                'name' => 'Estado da Apólice Alterado',
                'description' => 'Quando o estado de uma apólice é alterado',
                'category' => 'policies',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => null,
                    'user_related_field' => 'user_id',
                ],
            ],

            // Commissions
            [
                'key' => 'commission_generated',
                'name' => 'Comissão Gerada',
                'description' => 'Quando comissões são geradas para um utilizador',
                'category' => 'commissions',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['FinancialDirector', 'OperationsDirector'],
                    'recipient_emails' => null,
                    'user_related_field' => 'user_id',
                ],
            ],
            [
                'key' => 'commission_status_changed',
                'name' => 'Estado da Comissão Alterado',
                'description' => 'Quando o estado de uma comissão é alterado',
                'category' => 'commissions',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => null,
                    'user_related_field' => 'user_id',
                ],
            ],

            // System
            [
                'key' => 'new_user_registered',
                'name' => 'Novo Utilizador Registado',
                'description' => 'Quando um novo membro da equipa é registado',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['OperationsDirector'],
                    'recipient_emails' => null,
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'user_role_changed',
                'name' => 'Função do Utilizador Alterada',
                'description' => 'Quando a função de um utilizador é alterada',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['OperationsDirector'],
                    'recipient_emails' => null,
                    'user_related_field' => null,
                ],
            ],

            // Existing (to be migrated)
            [
                'key' => 'contact_form_submitted',
                'name' => 'Formulário de Contacto Submetido',
                'description' => 'Quando alguém submete o formulário de contacto na página "Sobre Nós"',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true, // Keep existing behavior enabled
                    'recipient_type' => 'emails',
                    'recipient_roles' => null,
                    'recipient_emails' => [], // Empty - CEO should configure via admin
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'recruitment_form_submitted',
                'name' => 'Formulário de Recrutamento Submetido',
                'description' => 'Quando alguém submete o formulário de recrutamento',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true, // Keep existing behavior enabled
                    'recipient_type' => 'emails',
                    'recipient_roles' => null,
                    'recipient_emails' => [], // Empty - CEO should configure via admin
                    'user_related_field' => null,
                ],
            ],
        ];

        foreach ($notificationTypes as $typeData) {
            $defaultSetting = $typeData['default_setting'];
            unset($typeData['default_setting']);

            $notificationType = EmailNotificationType::updateOrCreate(
                ['key' => $typeData['key']],
                $typeData
            );

            // Create default setting if it doesn't exist
            EmailNotificationSetting::updateOrCreate(
                ['email_notification_type_id' => $notificationType->id],
                [
                    'is_enabled' => $defaultSetting['is_enabled'],
                    'recipient_type' => $defaultSetting['recipient_type'],
                    'recipient_roles' => $defaultSetting['recipient_roles'],
                    'recipient_emails' => $defaultSetting['recipient_emails'],
                    'user_related_field' => $defaultSetting['user_related_field'],
                ]
            );
        }
    }
}
