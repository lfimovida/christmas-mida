<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Support\Capabilities\CapabilityCatalogue;
use App\Support\MarketingStudioAccess;
use App\Support\MidaAccess;
use App\Support\MidaMeetingAccess;
use App\Support\ProcessEmailAccess;
use App\Support\VisibilityScope;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * LF-100495 (fase 0 do épico LF-100397) — cria as capacidades do
 * CapabilityCatalogue nas tabelas do Spatie e dá-as aos papéis EXATAMENTE como
 * as listas de papéis de hoje (rotas `role:`, classes *Access, constantes
 * *_ROLES, permissions.js). Também preenche os atributos do papel.
 *
 * As listas abaixo são literais de propósito: são a futura fonte de verdade.
 * Hoje são uma cópia, e o CapabilityParityTest prova, papel a papel, que a
 * cópia dá a mesma resposta que o código que ainda decide.
 *
 * Idempotente: só toca nas permissões do catálogo (a `manage mida visual
 * assets`, de fora do catálogo, fica como está) e só em papéis que existem.
 */
class CapabilitiesSeeder extends Seeder
{
    // Grupos que se repetem. Só aqui e só para ler melhor a matriz.
    private const ACADEMY_VIEWERS = [
        'AcademyDirector', 'CEO', 'SuperAdmin', 'OperationsDirector', 'NationalCoordinator',
        'Coordinator', 'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator',
    ];

    private const ACADEMY_ADMINS = ['AcademyDirector', 'CEO', 'SuperAdmin'];

    private const FINANCE = ['CEO', 'FinancialDirector'];

    /**
     * Todos os papéis menos o Coordenador Nacional (NationalCoordinatorBlockedRoutes),
     * o Inativo (EnsureUserIsActive desliga-o em qualquer rota) e o 3D Designer
     * (RestrictVisualDesigner nega-lhe tudo o que não está em VisualDesignerAccess).
     */
    private const EVERYONE_BUT_NATIONAL_COORDINATOR = [
        'SuperAdmin', 'CEO', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
        'NorthCoordinator', 'SouthCoordinator', 'FinancialDirector', 'OperationsDirector',
        'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector', 'Trainer', 'Trainee',
        'CreditManager', 'CreditTeamManager', 'RealEstateManager', 'RealEstateAgent',
    ];

    private const REGIONAL_NETWORK = ['CEO', 'Coordinator', 'NationalCoordinator', 'OperationsDirector', 'NorthCoordinator', 'SouthCoordinator'];

    /** capacidade => papéis que a têm hoje (origem no comentário). */
    public const GRANTS = [
        // routes/academy.php
        'academia.ver' => self::ACADEMY_VIEWERS,
        'academia.gerir' => self::ACADEMY_ADMINS,
        'academia.avaliar' => self::ACADEMY_ADMINS,
        'academia.contratos_formandos' => self::ACADEMY_ADMINS,
        'academia.ver_videos' => [...self::ACADEMY_VIEWERS, 'Trainer', 'Trainee'],
        'academia.formando' => ['Trainee'],
        // = AcademyTraineeFormacaoController::REPLY_ROLES
        'academia.formador' => ['Trainer', 'AcademyDirector', 'CEO', 'SuperAdmin'],
        // = permissions.js hasRecruitmentAccess
        'recrutamento.ver' => [...self::ACADEMY_VIEWERS, 'TeamDirector', 'JuniorDistrictDirector'],
        'recrutamento.decidir' => self::ACADEMY_ADMINS,
        // routes/web.php acompanhamento-pos-formacao; PostTrainingFollowupController::ADMIN_ROLES
        'pos_formacao.acompanhar' => ['CEO', 'SuperAdmin', 'AcademyDirector', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NorthCoordinator', 'SouthCoordinator'],
        'pos_formacao.administrar' => ['CEO', 'SuperAdmin', 'AcademyDirector'],

        // EmailSettingsAccess, role: das rotas admin/*, *SettingsAccess, *ManagementAccess
        'admin.emails' => ['CEO', 'SuperAdmin', 'MarketingDirector'],
        'admin.consentimentos_marketing' => ['CEO', 'SuperAdmin', 'MarketingDirector'],
        'admin.conteudo_homepage' => ['CEO', 'SuperAdmin', 'MarketingDirector'],
        'admin.definicoes_gerais' => ['CEO', 'SuperAdmin'],
        'admin.definicoes_comissoes' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'admin.simulador_credito' => ['CEO', 'SuperAdmin'],
        // RequiredDocumentsSettingsAccess; LF-1494: a Diretora de Crédito também
        'admin.documentos_exigidos' => ['CEO', 'SuperAdmin', 'CreditManager'],
        // As rotas de fontes internas conservam a guarda role:SuperAdmin.
        'admin.mida_fontes' => ['SuperAdmin'],
        'admin.documentos' => ['CEO', 'SuperAdmin', 'OperationsDirector', 'AdministrativeCoordinator'],
        // = permissions.js hasDocumentsManagementAccess
        'admin.vales' => ['CEO', 'SuperAdmin', 'OperationsDirector', 'AdministrativeCoordinator', 'FinancialDirector'],
        'admin.manual' => ['CEO', 'SuperAdmin', 'OperationsDirector', 'MarketingDirector'],
        // = permissions.js hasNewsManagementAccess
        'admin.noticias' => ['CEO', 'SuperAdmin', 'OperationsDirector', 'MarketingDirector'],
        // = SupportTicket::MANAGER_ROLES
        'tickets.gerir' => ['SuperAdmin', 'CEO'],
        'sistema.registar_utilizador' => ['SuperAdmin'],

        // HousingManagementAccess (servidor; o permissions.js diverge, ver o teste)
        'imobiliario.gerir' => ['RealEstateManager', 'RealEstateAgent', 'CEO', 'SuperAdmin', 'AdministrativeCoordinator', 'MarketingDirector', 'OperationsDirector'],
        // RealEstateAgentController::VIEWER_ROLES
        'imobiliario.agente_painel' => ['RealEstateAgent', 'RealEstateManager'],
        'imobiliario.agente_leads_editar' => ['RealEstateAgent'],
        // RealEstateProcess::allowedRoles(), SEE_ALL_ROLES, CLOSE_ROLES
        'imobiliario.processos' => ['RealEstateManager', 'CEO', 'SuperAdmin', 'OperationsDirector', 'FinancialDirector', 'Consultant', 'RealEstateAgent', 'AdministrativeCoordinator', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator'],
        'imobiliario.processos_ver_todos' => ['RealEstateManager', 'CEO', 'SuperAdmin', 'OperationsDirector', 'FinancialDirector'],
        'imobiliario.processos_fechar' => ['RealEstateManager', 'CEO', 'SuperAdmin'],

        // role:CEO|FinancialDirector (comissões, salários, RVS, financeira)
        'comissoes.gerar' => self::FINANCE,
        // LF-1492 — o `role:` da rota commissions.dashboard
        'comissoes.painel' => ['CEO', 'FinancialDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'],
        'comissoes.rever_publicar' => self::FINANCE,
        'comissoes.pagar' => self::FINANCE,
        'comissoes.em_atraso' => self::FINANCE,
        // LF-1651 — CommissionSavingsController::ROLES
        'comissoes.a_guardar' => self::FINANCE,
        'comissoes.diagnostico' => self::FINANCE,
        // ComissoesController::FINANCIAL_ROLES
        'comissoes.ver_financeiro' => self::FINANCE,
        // HierarchyFinanceScope::ROLES (LF-1399)
        'comissoes.ver_equipa' => ['TeamDirector', 'JuniorDistrictDirector', 'NationalCoordinator'],
        // HomepageNavigationAccess::PERSONAL_COMMISSIONS_ROLES (LF-1472: as chefias comerciais também)
        'comissoes.ver_proprias' => ['Consultant', 'Coordinator', 'CreditTeamManager', 'JuniorDistrictDirector', 'NationalCoordinator', 'OperationsDirector', 'TeamDirector', 'Trainee'],
        'salarios.gerir' => self::FINANCE,
        'divida_cancelados.gerir' => self::FINANCE,
        'financeira.escriturados' => self::FINANCE,
        'financeira.pdeads' => ['CEO', 'FinancialDirector', 'OperationsDirector'],
        'rvs.sincronizar' => self::FINANCE,
        'pagamentos.internos' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'AdministrativeCoordinator'],
        'pagamentos.consultores' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'AdministrativeCoordinator'],
        // role: de painel/consulta-contratos (LF-1653: a Diretora Financeira também)
        'contratos_consultores.gerir' => ['CEO', 'AdministrativeCoordinator', 'FinancialDirector'],
        // App\Support\AccountingAccess::ROLES (LF-1656)
        'contabilidade.pacote' => self::FINANCE,

        // ProcessManagementAccess::ROLES / SEES_EVERY_PROCESS_ROLES; role: de routes/web.php e proposals.php
        'processos.ver' => ['CreditManager', 'CreditTeamManager', 'CEO', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator', 'OperationsDirector', 'FinancialDirector', 'Trainee'],
        'processos.ver_todos' => ['CreditManager', 'CEO', 'OperationsDirector', 'FinancialDirector'],
        'processos.criar' => ['CreditManager', 'CEO', 'OperationsDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'JuniorDistrictDirector', 'TeamDirector', 'CreditTeamManager'],
        'processos.atribuir' => ['CreditManager', 'CEO', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'JuniorDistrictDirector', 'TeamDirector'],
        'processos.apagar' => ['CEO', 'CreditManager'],
        'processos.mudar_gestora' => ['CreditManager', 'CEO', 'JuniorDistrictDirector'],
        // LF-1124: a rota admite todos os papéis dos processos (ProcessManagementAccess::ROLES);
        // é canAssignBusinessPartner (dono/consultor/equipa de crédito) que decide no controlador.
        'processos.mudar_parceiro' => ['CreditManager', 'CreditTeamManager', 'CEO', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator', 'OperationsDirector', 'FinancialDirector', 'Trainee'],
        // = DevReminderDebugController::ALLOWED_ROLES
        'processos.debug_lembretes' => ['CreditManager', 'CreditTeamManager', 'CEO'],
        // ReviewProposalsAccess::ROLES (mais a flag can_access_insurance do utilizador)
        'propostas.rever' => ['CEO', 'Coordinator', 'NationalCoordinator', 'FinancialDirector', 'AdministrativeCoordinator', 'TeamDirector', 'JuniorDistrictDirector', 'CreditTeamManager', 'Consultant', 'Trainee'],
        'propostas.atribuir' => ['CreditManager', 'CEO', 'JuniorDistrictDirector', 'TeamDirector'],
        // LF-1102: o Administrativo entra para manter as predefinições da empresa;
        // a Gestora de Crédito fica (o seu contacto por banco), mas sem as editar.
        'bancos.gerir' => ['CreditManager', 'CreditTeamManager', 'CEO', 'AdministrativeCoordinator'],
        // = BancoMutuanteController::COMPANY_EDITOR_ROLES
        'bancos.gerir_empresa' => ['CEO', 'AdministrativeCoordinator', 'CreditManager'],
        // LF-1132 — o `role:` das rotas whatsapp-unmatched.*
        'whatsapp.por_associar' => ['CreditManager', 'CEO'],
        // = ProcessEmailAccess::DEFAULT_ROLES (o teste confirma), dentro de
        // ProcessEmailAccess::ROLES, mais a flag process_email.enabled. LF-100454:
        // quem vê a caixa é a definição `process_email_access_roles`; run() grava-a
        // quando existe, e até à fase 2 nada pode ler esta capacidade.
        'email_processos.usar' => ['CEO', 'SuperAdmin'],
        'email_processos.ver_todos' => ['CreditManager', 'CEO'],
        // IdentityDocumentAccess::TRANSVERSAL_ROLES
        'documentos_identificacao.ver_todos' => ['SuperAdmin', 'CEO', 'CreditManager', 'FinancialDirector', 'AdministrativeCoordinator'],

        // middleware national-coordinator.blocked
        'ranking.ver' => self::EVERYONE_BUT_NATIONAL_COORDINATOR,
        'calendario.ver' => self::EVERYONE_BUT_NATIONAL_COORDINATOR,
        'documentos.ver' => self::EVERYONE_BUT_NATIONAL_COORDINATOR,
        'leads.painel' => self::EVERYONE_BUT_NATIONAL_COORDINATOR,
        // HomepageNavigationAccess::leadCentre (o SuperAdmin tem a página do CEO)
        'leads.centro' => ['CEO', 'SuperAdmin', 'Consultant', 'Coordinator', 'JuniorDistrictDirector', 'NationalCoordinator', 'OperationsDirector', 'TeamDirector'],
        // Lead::COMPANY_WIDE_ROLES, LeadController::DISTRIBUTOR_ROLES / LEAD_ADMIN_ROLES
        'leads.ver_todas' => ['CEO', 'AdministrativeCoordinator', 'Coordinator', 'NationalCoordinator', 'OperationsDirector', 'FinancialDirector', 'MarketingDirector', 'CreditManager'],
        'leads.distribuir' => ['CEO', 'AdministrativeCoordinator', 'Coordinator', 'NationalCoordinator', 'OperationsDirector', 'FinancialDirector', 'MarketingDirector', 'CreditManager'],
        'leads.administrar' => ['CEO', 'CreditManager'],
        // HomepageNavigationAccess::atRiskPolicies (mais can_access_insurance); AtRiskPolicyService::SEE_ALL_ROLES
        // LF-100353: o Coordenador, o Coordenador Nacional e o Diretor de Operações também
        'apolices.em_risco' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'Consultant', 'JuniorDistrictDirector', 'TeamDirector', 'Coordinator', 'NationalCoordinator', 'OperationsDirector'],
        'apolices.em_risco_ver_todas' => self::FINANCE,
        // ClientContactVisibility::FULL_ACCESS_ROLES
        'clientes.contactos_completos' => ['CEO', 'FinancialDirector', 'AdministrativeCoordinator'],
        // OrganogramaAccess::roles() (LF-100195, André 21/10): quem gere a equipa + VisibilityScope::ROLES
        'organograma.ver' => ['CEO', 'SuperAdmin', 'OperationsDirector', 'NationalCoordinator', 'Coordinator', 'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator', 'FinancialDirector', 'MarketingDirector', 'TeamDirector', 'JuniorDistrictDirector', 'Consultant', 'Trainee'],
        // role: de organograma.update-supervisor = OrganogramaController::EDIT_ROLES
        'organograma.mudar_supervisor' => ['CEO', 'OperationsDirector', 'NationalCoordinator', 'AdministrativeCoordinator', 'FinancialDirector'],

        // StaffManagementAccess::ROLES / REGISTER_ROLES; o CreditTeamManager só abre a lista
        'staff.ver' => ['CEO', 'OperationsDirector', 'NationalCoordinator', 'AdministrativeCoordinator', 'TeamDirector', 'JuniorDistrictDirector', 'FinancialDirector', 'CreditTeamManager'],
        // = permissions.js hasStaffManagementAccess
        'staff.gerir' => ['CEO', 'OperationsDirector', 'NationalCoordinator', 'AdministrativeCoordinator', 'TeamDirector', 'JuniorDistrictDirector', 'FinancialDirector'],
        'staff.registar' => ['CEO', 'OperationsDirector', 'NationalCoordinator', 'AdministrativeCoordinator', 'FinancialDirector'],

        // DashboardAccess::ROUTE_ROLES
        'paineis.analise' => ['CEO', 'SuperAdmin', 'AdministrativeCoordinator', 'OperationsDirector'],
        'paineis.contratos' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'AdministrativeCoordinator'],
        'paineis.equipa' => ['CEO', 'TeamDirector', 'JuniorDistrictDirector'],
        'paineis.ddjs' => self::REGIONAL_NETWORK,
        'paineis.des' => self::REGIONAL_NETWORK,
        'paineis.cs' => self::REGIONAL_NETWORK,
        'paineis.pagamentos' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'paineis.fecho' => self::FINANCE,
        'paineis.despesas' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'paineis.total' => ['CEO', 'SuperAdmin', 'FinancialDirector'],
        'paineis.credito' => ['CEO', 'SuperAdmin', 'CreditManager', 'OperationsDirector'],
        'paineis.carteiras' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'],
        'paineis.producao' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator', 'OperationsDirector'],

        // = MidaAccess::DEFAULT_ROLES (o teste confirma). run() grava a
        // definição `mida_visible_roles` quando existe: até à fase 2 a fonte de
        // verdade é Definições Gerais e nada pode ler esta capacidade.
        'mida.usar' => ['CEO', 'SuperAdmin', 'MarketingDirector', '3D Designer'],
        'mida.modo_deus' => ['CEO', 'SuperAdmin'],
        'mida.reunioes' => ['CEO', 'SuperAdmin'],
        'mida.reunioes_financeiro' => ['CEO', 'SuperAdmin'],

        // = MarketingStudioAccess::DEFAULT_ROLES (LF-1558); run() grava a
        // definição `marketing_studio_roles` quando existe.
        'marketing.estudio' => ['CEO', 'SuperAdmin', 'MarketingDirector'],
    ];

    /**
     * Atributos do papel: o que o papel decide e não é acesso.
     *
     * - homepage: a página Homepage/<x>.jsx (HomepageController::pageFor(homepageRole())).
     * - visibility_scope: SÓ para os cinco papéis governados pela definição
     *   «âmbito de visibilidade por papel» (VisibilityScope::ROLES); null = o
     *   papel não é governado por ela. NÃO quer dizer «vê tudo»: o âmbito das
     *   linhas (próprio / atribuído / subárvore / tudo) continua no código de
     *   cada área (p.ex. ProcessManagementAccess::proposalsQuery). Os literais
     *   são os VisibilityScope::DEFAULTS (o teste confirma); run() grava o
     *   valor da definição no momento do seed. Até à fase 2 a fonte de verdade
     *   é Definições Gerais e nada pode ler esta coluna (o teste falha).
     * - hierarchy_level: StaffController::ROLE_RANKS (menor = mais autoridade);
     *   VisibilityScope::NARROWER_ROLES é exatamente o nível >= 9.
     * - commission_plan: a classe de GenericCommissionMethods::getCommissionClasses(), ou null.
     */
    public const ATTRIBUTES = [
        'SuperAdmin' => ['homepage' => 'CEO', 'visibility_scope' => null, 'hierarchy_level' => 0, 'commission_plan' => null],
        'CEO' => ['homepage' => 'CEO', 'visibility_scope' => null, 'hierarchy_level' => 1, 'commission_plan' => null],
        'FinancialDirector' => ['homepage' => 'FinancialDirector', 'visibility_scope' => null, 'hierarchy_level' => 2, 'commission_plan' => null],
        'OperationsDirector' => ['homepage' => 'OperationsDirector', 'visibility_scope' => 'rede_inteira', 'hierarchy_level' => 2, 'commission_plan' => 'operations_director'],
        'MarketingDirector' => ['homepage' => 'MarketingDirector', 'visibility_scope' => null, 'hierarchy_level' => 2, 'commission_plan' => null],
        'AcademyDirector' => ['homepage' => 'AcademyDirector', 'visibility_scope' => null, 'hierarchy_level' => 2, 'commission_plan' => null],
        'CreditManager' => ['homepage' => 'CreditManager', 'visibility_scope' => null, 'hierarchy_level' => 2, 'commission_plan' => null],
        'RealEstateManager' => ['homepage' => 'RealEstateManager', 'visibility_scope' => null, 'hierarchy_level' => 2, 'commission_plan' => null],
        'NationalCoordinator' => ['homepage' => 'NationalCoordinator', 'visibility_scope' => null, 'hierarchy_level' => 3, 'commission_plan' => 'national_coordinator'],
        'AdministrativeCoordinator' => ['homepage' => 'AdministrativeCoordinator', 'visibility_scope' => null, 'hierarchy_level' => 3, 'commission_plan' => null],
        'Trainer' => ['homepage' => 'Trainer', 'visibility_scope' => null, 'hierarchy_level' => 3, 'commission_plan' => null],
        '3D Designer' => ['homepage' => '3DDesigner', 'visibility_scope' => null, 'hierarchy_level' => 3, 'commission_plan' => null],
        'NorthCoordinator' => ['homepage' => 'NorthCoordinator', 'visibility_scope' => null, 'hierarchy_level' => 4, 'commission_plan' => null],
        'SouthCoordinator' => ['homepage' => 'SouthCoordinator', 'visibility_scope' => null, 'hierarchy_level' => 4, 'commission_plan' => null],
        'CreditTeamManager' => ['homepage' => 'CreditTeamManager', 'visibility_scope' => null, 'hierarchy_level' => 4, 'commission_plan' => 'credit_team_manager'],
        'Coordinator' => ['homepage' => 'Coordinator', 'visibility_scope' => null, 'hierarchy_level' => 5, 'commission_plan' => 'coordinator'],
        'JuniorDistrictDirector' => ['homepage' => 'JuniorDistrictDirector', 'visibility_scope' => 'propria_estrutura', 'hierarchy_level' => 6, 'commission_plan' => 'junior_district_director'],
        'TeamDirector' => ['homepage' => 'TeamDirector', 'visibility_scope' => 'propria_estrutura', 'hierarchy_level' => 7, 'commission_plan' => 'team_director'],
        'Consultant' => ['homepage' => 'Consultant', 'visibility_scope' => 'propria_estrutura', 'hierarchy_level' => 9, 'commission_plan' => 'consultant'],
        'RealEstateAgent' => ['homepage' => 'RealEstateAgent', 'visibility_scope' => null, 'hierarchy_level' => 9, 'commission_plan' => null],
        'Trainee' => ['homepage' => 'Trainee', 'visibility_scope' => 'propria_estrutura', 'hierarchy_level' => 10, 'commission_plan' => null],
        'Inactive' => ['homepage' => 'Default', 'visibility_scope' => null, 'hierarchy_level' => 99, 'commission_plan' => null],
    ];

    public function run(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        foreach (CapabilityCatalogue::names() as $name) {
            Permission::findOrCreate($name, CapabilityCatalogue::GUARD);
        }

        $grants = self::GRANTS;
        $grants['mida.usar'] = MidaAccess::visibleRoles();
        $grants['mida.reunioes'] = MidaMeetingAccess::roles();
        $grants['email_processos.usar'] = ProcessEmailAccess::visibleRoles();
        $grants['marketing.estudio'] = MarketingStudioAccess::roles();

        $visibility = VisibilityScope::settings();

        foreach (Role::with('permissions')->where('guard_name', CapabilityCatalogue::GUARD)->get() as $role) {
            $wanted = array_keys(array_filter($grants, fn (array $roles) => in_array($role->name, $roles, true)));
            $held = $role->permissions->pluck('name')->all();

            // Só as do catálogo: o que não é do catálogo (p.ex. «manage mida
            // visual assets») não é desta matriz e fica intacto.
            $revoke = array_diff(array_intersect($held, CapabilityCatalogue::names()), $wanted);
            foreach ($revoke as $name) {
                $role->revokePermissionTo($name);
            }
            // Spatie clears this relation on revocation; strict DEV forbids a lazy reload.
            $role->loadMissing('permissions');
            $role->givePermissionTo(array_values(array_diff($wanted, $held)));

            if (array_key_exists($role->name, self::ATTRIBUTES)) {
                $attributes = self::ATTRIBUTES[$role->name];
                if (array_key_exists($role->name, $visibility)) {
                    $attributes['visibility_scope'] = $visibility[$role->name];
                }
                $role->forceFill($attributes)->save();
            }
        }

        $registrar->forgetCachedPermissions();
    }
}
