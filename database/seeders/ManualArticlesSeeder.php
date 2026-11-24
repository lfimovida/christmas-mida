<?php

namespace Database\Seeders;

use App\Models\ManualArticle;
use App\Models\ManualArticleTombstone;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Log;

class ManualArticlesSeeder extends Seeder
{
    /**
     * One pre-tagged DRAFT stub per homepage feature card.
     *
     * The matrix below was derived by statically analysing the homepage
     * "Responsibilities" cards and mapping each card to the roles that see it.
     * It is embedded inline on purpose (do NOT read the JSON at runtime).
     * SuperAdmin is treated as CEO. Role names that do not resolve are skipped.
     *
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach ($this->articles() as $entry) {
            try {
                $this->seedArticle($entry);
            } catch (\Throwable $e) {
                // Never let one bad entry abort the whole seed.
                Log::warning('ManualArticlesSeeder: failed to seed article', [
                    'slug' => $entry['slug'] ?? '(unknown)',
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Find the stub by seed_slug (create it if missing and not tombstoned),
     * then (re)sync its roles. Idempotent:
     * an existing article keeps its body/title/etc. — only roles are synced,
     * and not even those once the article was edited in /admin/manual.
     */
    private function seedArticle(array $entry): void
    {
        $isGeneral = (bool) ($entry['is_general'] ?? false);

        // LF-100441: o artigo da matriz é o que tem este seed_slug, mesmo que o
        // admin lhe tenha mudado o slug. Um apagado no admin (lápide) não volta.
        if (ManualArticleTombstone::where('seed_slug', $entry['slug'])->exists()) {
            return;
        }

        $article = ManualArticle::where('seed_slug', $entry['slug'])->first();

        if (! $article && ManualArticle::where('slug', $entry['slug'])->exists()) {
            // O slug está ocupado por um artigo criado no admin (sem seed_slug):
            // é da equipa. Criar outro com o mesmo slug seria um duplicado.
            Log::info('ManualArticlesSeeder: slug ocupado por um artigo do admin, não se cria o stub', [
                'slug' => $entry['slug'],
            ]);

            return;
        }

        $article ??= ManualArticle::create(
            [
                'slug' => $entry['slug'],
                'seed_slug' => $entry['slug'],
                'title' => $entry['title'],
                'category' => $entry['category'],
                'feature_key' => $entry['feature_key'] ?? null,
                'summary' => $entry['summary'] ?? null,
                'body' => $this->placeholderBody($entry['title']),
                'is_general' => $isGeneral,
                'include_in_mida' => true,
                'status' => 'draft',
                'order' => $entry['order'] ?? 0,
            ]
        );

        // LF-100437: corre em CADA arranque (docker/entrypoint.sh). Os papéis
        // de um artigo editado em /admin/manual (admin_edited_at, que só o
        // controlador grava) são os que a L&F escolheu — não se reescrevem.
        if ($article->admin_edited_at !== null) {
            return;
        }

        // Resolve role names to ids; skip any that do not exist.
        $roleIds = [];
        foreach ($entry['roles'] ?? [] as $roleName) {
            $role = Role::where('name', $roleName)->first();
            if ($role) {
                $roleIds[] = $role->id;
            }
        }

        // Sync every run so tags stay correct even for pre-existing articles.
        $article->roles()->sync($roleIds);
    }

    private function placeholderBody(string $title): string
    {
        return "## {$title}\n\n"
            . "_Artigo por preencher._\n\n"
            . "**O que é**\n\n"
            . "**Como aceder**\n\n"
            . "**Passo a passo**\n\n"
            . "> As imagens serão adicionadas durante a documentação.";
    }

    /**
     * The card -> {roles, category, title} matrix plus one general stub.
     * `order` is assigned incrementally per category at build time below.
     */
    private function articles(): array
    {
        $matrix = [
            ['feature_key' => null, 'title' => 'Introdução ao portal', 'category' => 'Geral', 'slug' => 'introducao', 'is_general' => true, 'roles' => [], 'summary' => 'Introdução geral ao portal L&F e às suas principais áreas.'],
            // LF-101162 — pedido frequente nos tickets (TK-144): a página Perfil e a recuperação da palavra-passe, para todos.
            ['feature_key' => null, 'title' => 'Alterar a palavra-passe e o perfil', 'category' => 'Geral', 'slug' => 'alterar-palavra-passe-e-perfil', 'is_general' => true, 'roles' => [], 'summary' => 'Como mudar a palavra-passe e os dados do perfil (nome, email, código de agente) e recuperar a palavra-passe esquecida.'],

            ['feature_key' => 'DashboardCard', 'title' => 'Dashboard', 'category' => 'Gestão', 'slug' => 'dashboard', 'roles' => ['AdministrativeCoordinator', 'Consultant', 'CreditManager', 'CreditTeamManager', 'FinancialDirector', 'JuniorDistrictDirector', 'MarketingDirector', 'TeamDirector', 'Trainee', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'], 'summary' => 'Painel de indicadores com uma visão geral da atividade consoante a área do utilizador.'],
            ['feature_key' => 'DocumentsCard', 'title' => 'Documentos', 'category' => 'Geral', 'slug' => 'documentos', 'roles' => ['AdministrativeCoordinator', 'Consultant', 'CreditManager', 'CreditTeamManager', 'FinancialDirector', 'JuniorDistrictDirector', 'MarketingDirector', 'TeamDirector', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Acesso aos documentos pessoais e ficheiros partilhados na aplicação.'],
            ['feature_key' => 'CalendarCard', 'title' => 'Calendário', 'category' => 'Geral', 'slug' => 'calendario', 'roles' => ['AdministrativeCoordinator', 'Consultant', 'CreditManager', 'CreditTeamManager', 'FinancialDirector', 'JuniorDistrictDirector', 'MarketingDirector', 'TeamDirector', 'Trainee', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Calendário pessoal para consultar e gerir eventos e compromissos.'],
            ['feature_key' => 'ReviewProposalsCard', 'title' => 'Rever Propostas', 'category' => 'Seguros', 'slug' => 'rever-propostas', 'roles' => ['AdministrativeCoordinator', 'Consultant', 'CreditTeamManager', 'FinancialDirector', 'JuniorDistrictDirector', 'TeamDirector', 'Trainee', 'CEO', 'Coordinator'], 'summary' => 'Análise e revisão das propostas de seguro submetidas.'],
            ['feature_key' => 'StaffRegistrationsCard', 'title' => 'Registos Internos', 'category' => 'Comercial', 'slug' => 'registos-internos', 'roles' => ['AdministrativeCoordinator', 'FinancialDirector', 'JuniorDistrictDirector', 'MarketingDirector', 'TeamDirector', 'CEO', 'SuperAdmin', 'OperationsDirector', 'NationalCoordinator'], 'summary' => 'Registo e gestão dos colaboradores internos da estrutura comercial.'],
            ['feature_key' => 'DocumentsManagementCard', 'title' => 'Gerir Documentos', 'category' => 'Administração', 'slug' => 'gerir-documentos', 'roles' => ['AdministrativeCoordinator', 'CEO', 'SuperAdmin', 'OperationsDirector'], 'summary' => 'Gestão dos documentos disponibilizados aos utilizadores da aplicação.'],
            ['feature_key' => 'SimulateCard', 'title' => 'Simular', 'category' => 'Seguros', 'slug' => 'simular', 'roles' => ['AdministrativeCoordinator', 'Consultant', 'CreditTeamManager', 'JuniorDistrictDirector', 'TeamDirector', 'Trainee', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Criação de novas simulações de seguro para os clientes.'],
            ['feature_key' => 'EmitProposalsCard', 'title' => 'Emitir Propostas', 'category' => 'Seguros', 'slug' => 'emitir-propostas', 'roles' => ['AdministrativeCoordinator', 'Consultant', 'CreditTeamManager', 'TeamDirector', 'Trainee', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Emissão de propostas de seguro a partir de uma simulação.'],
            ['feature_key' => 'ProcessManagementCard', 'title' => 'Processos de Crédito', 'category' => 'Crédito', 'slug' => 'processos-de-credito', 'roles' => ['AdministrativeCoordinator', 'Consultant', 'CreditManager', 'CreditTeamManager', 'JuniorDistrictDirector', 'TeamDirector', 'Trainee', 'CEO', 'OperationsDirector', 'Coordinator', 'NationalCoordinator', 'FinancialDirector', 'NorthCoordinator', 'SouthCoordinator'], 'summary' => 'Acompanhamento e gestão dos processos de crédito ao longo das suas fases.'],
            ['feature_key' => 'AcademyCandidatesCard', 'title' => 'Candidatos à Academia', 'category' => 'Academia', 'slug' => 'candidatos-a-academia', 'roles' => ['AcademyDirector', 'AdministrativeCoordinator', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Gestão das candidaturas de novos formandos à Academia.'],
            ['feature_key' => 'ModulesCard', 'title' => 'Módulos', 'category' => 'Academia', 'slug' => 'modulos', 'roles' => ['AdministrativeCoordinator', 'Trainer', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Consulta e gestão dos módulos de formação da Academia.'],
            ['feature_key' => 'NationalRankingCard', 'title' => 'Ranking Nacional', 'category' => 'Gestão', 'slug' => 'ranking-nacional', 'roles' => ['AdministrativeCoordinator', 'Consultant', 'CreditManager', 'CreditTeamManager', 'FinancialDirector', 'JuniorDistrictDirector', 'MarketingDirector', 'TeamDirector', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Ranking nacional de desempenho dos consultores e equipas.'],
            ['feature_key' => 'PostTrainingFollowupCard', 'title' => 'Acompanhamento Pós-Formação', 'category' => 'Academia', 'slug' => 'acompanhamento-pos-formacao', 'roles' => ['AcademyDirector', 'JuniorDistrictDirector', 'TeamDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Acompanhamento dos formandos após a conclusão da formação.'],
            ['feature_key' => 'SimulationsCard', 'title' => 'Ver Simulações', 'category' => 'Seguros', 'slug' => 'ver-simulacoes', 'roles' => ['Consultant', 'CreditTeamManager', 'Trainee', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Consulta do histórico de simulações de seguro efetuadas.'],
            // LF-100503: a audiência do artigo é a do cartão «Centro de Leads» (LF-100250);
            // o SuperAdmin usa a homepage do CEO. LeadPoolTest verifica a igualdade.
            ['feature_key' => null, 'title' => 'Centro de Leads', 'category' => 'Comercial', 'slug' => 'centro-de-leads', 'roles' => [...\App\Services\Mida\MidaNavigation::LEAD_CENTRE_ROLES, 'SuperAdmin'], 'summary' => 'Quadro Kanban das leads: origens, estados, conversão em proposta e Centro de Leads da L&F.'],
            ['feature_key' => null, 'title' => 'Simuladores públicos (site)', 'category' => 'Comercial', 'slug' => 'simuladores-publicos', 'roles' => ['Consultant', 'CreditTeamManager', 'JuniorDistrictDirector', 'TeamDirector', 'Trainee', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator', 'MarketingDirector'], 'summary' => 'Como funcionam os simuladores do site: resultados sem contacto, pedido de contacto e NIF opcional.'],
            ['feature_key' => null, 'title' => 'Consentimento de marketing', 'category' => 'Marketing', 'slug' => 'consentimento-marketing', 'roles' => ['MarketingDirector', 'CEO', 'SuperAdmin', 'OperationsDirector'], 'summary' => 'Registo de consentimentos, double opt-in, anulação (unsubscribe) e banner de cookies.'],
            ['feature_key' => 'PerformanceEvaluationCard', 'title' => 'Avaliação de Performance', 'category' => 'Gestão', 'slug' => 'avaliacao-de-performance', 'roles' => ['Consultant', 'CreditTeamManager', 'JuniorDistrictDirector', 'TeamDirector', 'Trainee', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Análise do desempenho individual e da equipa.'],
            ['feature_key' => 'CreditCard', 'title' => 'Comissões', 'category' => 'Financeiro', 'slug' => 'comissoes', 'roles' => ['Consultant', 'CreditTeamManager', 'JuniorDistrictDirector', 'TeamDirector', 'Trainee', 'Coordinator', 'NationalCoordinator', 'OperationsDirector'], 'summary' => 'Consulta das comissões do consultor e respetivo detalhe.'],
            ['feature_key' => 'MyPostTrainingFollowupCard', 'title' => 'O Meu Acompanhamento Pós-Formação', 'category' => 'Academia', 'slug' => 'meu-acompanhamento-pos-formacao', 'roles' => ['Consultant', 'JuniorDistrictDirector', 'TeamDirector'], 'summary' => 'Área pessoal de acompanhamento pós-formação do utilizador.'],
            ['feature_key' => 'ClientAnniversariesCard', 'title' => 'Aniversários', 'category' => 'Financeiro', 'slug' => 'aniversarios', 'roles' => ['Consultant', 'JuniorDistrictDirector', 'TeamDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Lembretes de aniversários e renovações de apólices dos clientes.'],
            ['feature_key' => 'ClientsCard', 'title' => 'Clientes', 'category' => 'Comercial', 'slug' => 'clientes', 'roles' => ['CreditManager'], 'summary' => 'Consulta e gestão da carteira de clientes.'],
            ['feature_key' => 'SimulationComparisonCard', 'title' => 'Comparação de Simulações', 'category' => 'Crédito', 'slug' => 'comparacao-de-simulacoes', 'roles' => ['CreditManager'], 'summary' => 'Comparação lado a lado de simulações de financiamento.'],
            ['feature_key' => 'CreditIntermediationCard', 'title' => 'Intermediação de Crédito (Formulário)', 'category' => 'Crédito', 'slug' => 'intermediacao-de-credito', 'roles' => ['CreditManager'], 'summary' => 'Formulário de intermediação de crédito para novos processos.'],
            ['feature_key' => 'EmitFundingCard', 'title' => 'Emitir Financiamento', 'category' => 'Crédito', 'slug' => 'emitir-financiamento', 'roles' => ['CreditManager', 'CreditTeamManager'], 'summary' => 'Emissão de um novo pedido de financiamento.'],
            ['feature_key' => 'EquipaCard', 'title' => 'Equipa', 'category' => 'Gestão', 'slug' => 'equipa', 'roles' => ['CreditTeamManager'], 'summary' => 'Gestão dos elementos da equipa de crédito.'],
            ['feature_key' => 'ExpensesDashboardCard', 'title' => 'Dashboard Despesas', 'category' => 'Financeiro', 'slug' => 'dashboard-despesas', 'roles' => ['FinancialDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Painel de acompanhamento das despesas da empresa.'],
            ['feature_key' => 'PaymentsDashboardCard', 'title' => 'Dashboard Pagamentos', 'category' => 'Financeiro', 'slug' => 'dashboard-pagamentos', 'roles' => ['FinancialDirector'], 'summary' => 'Painel de acompanhamento dos pagamentos.'],
            ['feature_key' => 'CommissionsCard', 'title' => 'Comissões', 'category' => 'Financeiro', 'slug' => 'comissoes-financeiras', 'roles' => ['FinancialDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Gestão financeira das comissões pagas aos consultores.'],
            ['feature_key' => 'ConsultantPaymentsCard', 'title' => 'Pagamentos Consultores', 'category' => 'Financeiro', 'slug' => 'pagamentos-consultores', 'roles' => ['FinancialDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Gestão dos pagamentos devidos aos consultores.'],
            ['feature_key' => 'InternalPaymentsCard', 'title' => 'Pagamentos Internos', 'category' => 'Financeiro', 'slug' => 'pagamentos-internos', 'roles' => ['FinancialDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Gestão dos pagamentos internos da empresa.'],
            ['feature_key' => 'VouchersAndAwardsCard', 'title' => 'Vouchers e Prémios', 'category' => 'Financeiro', 'slug' => 'vouchers-e-premios', 'roles' => ['FinancialDirector'], 'summary' => 'Consulta dos vouchers e prémios atribuídos.'],
            ['feature_key' => 'VouchersManagementCard', 'title' => 'Gerir Vouchers', 'category' => 'Financeiro', 'slug' => 'gerir-vouchers', 'roles' => ['FinancialDirector', 'CEO', 'SuperAdmin', 'OperationsDirector'], 'summary' => 'Criação e gestão de vouchers e prémios.'],
            ['feature_key' => 'StaffEvaluationCard', 'title' => 'Avaliação dos Internos', 'category' => 'Gestão', 'slug' => 'avaliacao-dos-internos', 'roles' => ['FinancialDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Avaliação de desempenho dos colaboradores internos.'],
            ['feature_key' => 'WalletsCard', 'title' => 'Carteiras', 'category' => 'Financeiro', 'slug' => 'carteiras', 'roles' => ['FinancialDirector', 'CEO', 'SuperAdmin', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'], 'summary' => 'Gestão das carteiras financeiras dos consultores.'],
            ['feature_key' => 'GenerateCommissionsCard', 'title' => 'Gerar comissões', 'category' => 'Financeiro', 'slug' => 'gerar-comissoes', 'roles' => ['FinancialDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Processo de geração mensal das comissões.'],
            ['feature_key' => 'CommissionSettingsCard', 'title' => 'Configurações de Comissões', 'category' => 'Financeiro', 'slug' => 'configuracoes-de-comissoes', 'roles' => ['FinancialDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Definição das regras e parâmetros de cálculo das comissões.'],
            ['feature_key' => 'PdeadsEligibleCard', 'title' => 'Elegíveis PDEADS', 'category' => 'Academia', 'slug' => 'elegiveis-pdeads', 'roles' => ['FinancialDirector', 'CEO', 'SuperAdmin', 'OperationsDirector'], 'summary' => 'Lista de colaboradores elegíveis para o programa PDEADS.'],
            ['feature_key' => 'SincronizacaoRVSCard', 'title' => 'Sincronização RVS', 'category' => 'Financeiro', 'slug' => 'sincronizacao-rvs', 'roles' => ['FinancialDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Sincronização de dados com o sistema RVS.'],
            ['feature_key' => 'PoliciesAtRiskCard', 'title' => 'Apólices em Risco', 'category' => 'Seguros', 'slug' => 'apolices-em-risco', 'roles' => ['FinancialDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Monitorização das apólices em risco de anulação ou não pagamento.'],
            ['feature_key' => 'RecruitmentCard', 'title' => 'Recrutamento', 'category' => 'Comercial', 'slug' => 'recrutamento', 'roles' => ['JuniorDistrictDirector', 'TeamDirector', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Gestão do processo de recrutamento de novos consultores.'],
            ['feature_key' => 'OrganizationalChartCard', 'title' => 'Organograma', 'category' => 'Gestão', 'slug' => 'organograma', 'roles' => \App\Support\OrganogramaAccess::roles() /* LF-100195: os papéis que a rota deixa entrar */, 'summary' => 'Visualização da estrutura organizacional da empresa.'],
            ['feature_key' => 'ProductionCard', 'title' => 'Produção', 'category' => 'Comercial', 'slug' => 'producao', 'roles' => ['TeamDirector'], 'summary' => 'Acompanhamento dos indicadores de produção da equipa.'],
            ['feature_key' => 'LeadsCard', 'title' => 'Leads', 'category' => 'Imobiliário', 'slug' => 'leads', 'roles' => ['MarketingDirector'], 'summary' => 'Gestão das leads captadas para o imobiliário.'],
            ['feature_key' => 'SettingsCard', 'title' => 'Administração da Página', 'category' => 'Administração', 'slug' => 'administracao-da-pagina', 'roles' => ['MarketingDirector', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Definições gerais de administração da aplicação.'],
            ['feature_key' => 'AnnouncementsCard', 'title' => 'Anúncios', 'category' => 'Marketing', 'slug' => 'anuncios', 'roles' => ['MarketingDirector', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Criação e gestão de anúncios internos.'],
            ['feature_key' => 'ProductivityCampaignsCard', 'title' => 'Campanhas de Produtividade', 'category' => 'Marketing', 'slug' => 'campanhas-de-produtividade', 'roles' => ['MarketingDirector', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Gestão das campanhas de incentivo à produtividade.'],
            ['feature_key' => 'NewsManagementCard', 'title' => 'Gerir Notícias', 'category' => 'Marketing', 'slug' => 'gerir-noticias', 'roles' => ['MarketingDirector', 'CEO', 'SuperAdmin', 'OperationsDirector'], 'summary' => 'Publicação e gestão das notícias da empresa.'],
            ['feature_key' => 'EmailSettingsCard', 'title' => 'Configurações de Email', 'category' => 'Administração', 'slug' => 'configuracoes-de-email', 'roles' => ['MarketingDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Configuração dos emails automáticos enviados pela aplicação.'],
            ['feature_key' => 'HomepageContentCard', 'title' => 'Conteúdo da página inicial', 'category' => 'Administração', 'slug' => 'conteudo-da-homepage', 'roles' => ['MarketingDirector', 'CEO', 'SuperAdmin'], 'summary' => 'Edição do conteúdo apresentado na página inicial.'],
            ['feature_key' => 'HousesCard', 'title' => 'Casas', 'category' => 'Imobiliário', 'slug' => 'casas', 'roles' => ['MarketingDirector', 'RealEstateAgent', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Gestão dos imóveis disponíveis no portal imobiliário.'],
            ['feature_key' => 'RealEstateSettingsCard', 'title' => 'Configurações Imobiliário', 'category' => 'Imobiliário', 'slug' => 'configuracoes-imobiliario', 'roles' => ['MarketingDirector', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Definições da área de imobiliário.'],
            ['feature_key' => 'RealEstateAnalyticsCard', 'title' => 'Estatísticas Imobiliário', 'category' => 'Imobiliário', 'slug' => 'estatisticas-imobiliario', 'roles' => ['MarketingDirector', 'CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Estatísticas e análise de desempenho da área imobiliária.'],
            ['feature_key' => 'CustomerSupportCard', 'title' => 'Apoio ao Cliente', 'category' => 'Comercial', 'slug' => 'apoio-ao-cliente', 'roles' => ['CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Gestão dos pedidos de apoio ao cliente.'],
            ['feature_key' => 'ContractsCard', 'title' => 'Contratos', 'category' => 'Seguros', 'slug' => 'contratos', 'roles' => ['CEO', 'SuperAdmin', 'FinancialDirector', 'AdministrativeCoordinator'], 'summary' => 'Consulta e gestão dos contratos de seguro.'],
            ['feature_key' => 'DelayedPaymentsCard', 'title' => 'Pagamentos em Atraso', 'category' => 'Financeiro', 'slug' => 'pagamentos-em-atraso', 'roles' => ['CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Acompanhamento dos pagamentos em atraso.'],
            ['feature_key' => 'GeneralSettingsCard', 'title' => 'Configurações Gerais', 'category' => 'Administração', 'slug' => 'configuracoes-gerais', 'roles' => ['CEO', 'SuperAdmin'], 'summary' => 'Configurações gerais e transversais da aplicação.'],
            ['feature_key' => 'ClassesCard', 'title' => 'Turmas', 'category' => 'Academia', 'slug' => 'turmas', 'roles' => ['CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Gestão das turmas de formação da Academia.'],
            ['feature_key' => 'AcademyFollowUpCard', 'title' => 'Acompanhamento da Academia', 'category' => 'Academia', 'slug' => 'acompanhamento-da-academia', 'roles' => ['CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Acompanhamento do progresso dos formandos na Academia.'],
            ['feature_key' => 'EvaluateTraineesCard', 'title' => 'Testes de Avaliação', 'category' => 'Academia', 'slug' => 'testes-de-avaliacao', 'roles' => ['CEO', 'SuperAdmin', 'OperationsDirector', 'Coordinator', 'NationalCoordinator'], 'summary' => 'Gestão dos testes de avaliação dos formandos.'],
            // LF-100518 — a página Email (caixa de email da gestão de crédito, deploy 11).
            ['feature_key' => null, 'title' => 'Caixa de email', 'category' => 'Crédito', 'slug' => 'caixa-de-email', 'roles' => ['CEO'], 'summary' => 'A página Email: ligar a caixa, ler, responder, encaminhar e escrever, e ligar um email a um processo.'],
        ];

        // Assign an incrementing `order` per category (stable insertion order).
        $perCategory = [];
        foreach ($matrix as $i => $entry) {
            $cat = $entry['category'];
            $perCategory[$cat] = ($perCategory[$cat] ?? 0) + 1;
            $matrix[$i]['order'] = $perCategory[$cat];
        }

        return $matrix;
    }
}
