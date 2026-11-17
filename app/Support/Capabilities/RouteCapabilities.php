<?php

namespace App\Support\Capabilities;

use Illuminate\Routing\Route;
use Illuminate\Support\Str;

/**
 * LF-100495 — que capacidade substitui a guarda de papel de cada rota.
 *
 * É o plano de migração das rotas, escrito como dados: cada rota com uma
 * guarda de papel (`role:`, DashboardAccess, StaffManagementAccess, …) tem
 * aqui a capacidade que a vai substituir. O CapabilityParityTest gera a lista
 * das rotas a partir do router e falha se uma rota guardada por papel não
 * estiver mapeada, ou se a capacidade não der a MESMA resposta que a guarda
 * de hoje, papel a papel.
 *
 * Ninguém na aplicação lê isto ainda. Quando o PR de uma área trocar o
 * `role:A|B` por `can:capacidade`, a linha FICA: o teste passa a correr o
 * `can:` (Authorize) como guarda da rota, exige que a capacidade do `can:`
 * seja a desta linha e continua a comparar papel × rota — é assim que apanha
 * o SuperAdmin a ganhar acesso pelo Gate::before.
 *
 * O padrão casa com o nome da rota (Str::is); uma rota sem nome casa por
 * `uri:<uri>`. A PRIMEIRA linha que casa ganha — as específicas vêm antes.
 */
final class RouteCapabilities
{
    /** Rotas guardadas cuja guarda deixa passar toda a gente (SELF_SCOPED). */
    public const OPEN = ['dashboard', 'dashboard.charges'];

    /** @var array<string, string> padrão => capacidade */
    public const MAP = [
        // ---------------------------------------------------------- Academia
        'academy.trainee.*' => 'academia.formando',
        'academy.trainer.*' => 'academia.formador',
        'academy.modules.videos.stream' => 'academia.ver_videos',
        'academy.candidates.find-by-email' => 'recrutamento.decidir',
        'academy.candidates.destroy' => 'recrutamento.decidir',
        'academy.candidates.send-email' => 'recrutamento.decidir',
        'academy.candidates.reject' => 'recrutamento.decidir',
        'academy.candidates.register' => 'recrutamento.decidir',
        'academy.candidates.*' => 'recrutamento.ver',
        'academy.evaluations.*' => 'academia.avaliar',
        'academy.quiz-attempts.grade' => 'academia.avaliar',
        'academy.trainees.complete' => 'academia.contratos_formandos',
        'academy.trainees.contract.*' => 'academia.contratos_formandos',
        'academy.index' => 'academia.ver',
        'academy.dashboard' => 'academia.ver',
        'academy.schedule.index' => 'academia.ver',
        'academy.schedule.show' => 'academia.ver',
        'academy.documents.index' => 'academia.ver',
        'academy.documents.download' => 'academia.ver',
        'academy.documents.view' => 'academia.ver',
        'academy.trainees.index' => 'academia.ver',
        'academy.trainees.show' => 'academia.ver',
        'academy.modules.index' => 'academia.ver',
        'academy.quizzes.index' => 'academia.ver',
        'academy.quizzes.show' => 'academia.ver',
        'academy.classes.index' => 'academia.ver',
        'academy.classes.show' => 'academia.ver',
        'academy.*' => 'academia.gerir',
        'post-training-followup.*' => 'pos_formacao.acompanhar',

        // ---------------------------------------------------- Administração
        'admin.email-settings.*' => 'admin.emails',
        'admin.marketing-consents.*' => 'admin.consentimentos_marketing',
        'admin.homepage-content.*' => 'admin.conteudo_homepage',
        'admin.general-settings.*' => 'admin.definicoes_gerais',
        'admin.commission-settings.*' => 'admin.definicoes_comissoes',
        'admin.credit-simulator-settings.*' => 'admin.simulador_credito',
        'admin.mida.sources.*' => 'admin.mida_fontes',
        'admin.required-documents.*' => 'admin.documentos_exigidos',
        'documents.manage' => 'admin.documentos',
        'documents.store' => 'admin.documentos',
        'documents.create' => 'admin.documentos',
        'documents.update' => 'admin.documentos',
        'documents.destroy' => 'admin.documentos',
        'documents.assign' => 'admin.documentos',
        'documents.edit' => 'admin.documentos',
        'vouchers.*' => 'admin.vales',
        'admin.manual.*' => 'admin.manual',
        'news.*' => 'admin.noticias',
        'admin.tickets.*' => 'tickets.gerir',
        'register' => 'sistema.registar_utilizador',
        'register.store' => 'sistema.registar_utilizador',

        // -------------------------------------------------------- Imobiliário
        'admin.houses.*' => 'imobiliario.gerir',
        'admin.real-estate.*' => 'imobiliario.gerir',
        'real-estate-agent.leads.store' => 'imobiliario.agente_leads_editar',
        'real-estate-agent.leads.update' => 'imobiliario.agente_leads_editar',
        'real-estate-agent.leads.delete' => 'imobiliario.agente_leads_editar',
        'real-estate-agent.*' => 'imobiliario.agente_painel',

        // ---------------------------------------------- Comissões e financeira
        'generate-commission' => 'comissoes.gerar',
        'verify-wallet-unlock' => 'comissoes.gerar',
        'commissions.generate' => 'comissoes.gerar',
        'commissions.generate-post' => 'comissoes.gerar',
        'commissions.overdue' => 'comissoes.em_atraso',
        'commissions.dashboard' => 'comissoes.painel',
        'commissions.savings*' => 'comissoes.a_guardar',
        'commissions.test' => 'comissoes.diagnostico',
        'commissions.team*' => 'comissoes.ver_equipa',
        'uri:api/commissions/*' => 'comissoes.pagar',
        'uri:web-api/commission*' => 'comissoes.rever_publicar',
        'uri:api/salaries*' => 'salarios.gerir',
        'cancellation-debt.*' => 'divida_cancelados.gerir',
        'financial.escriturados*' => 'financeira.escriturados',
        'pdeads.eligible' => 'financeira.pdeads',
        'rvs.sync*' => 'rvs.sincronizar',
        'payments.internal' => 'pagamentos.internos',
        'payments.consultant' => 'pagamentos.consultores',
        'consultant-contracts.*' => 'contratos_consultores.gerir',
        'organograma.update-supervisor' => 'organograma.mudar_supervisor',
        'organograma.bulk-update-supervisor' => 'organograma.mudar_supervisor',

        // ------------------------------------------------- Crédito (processos)
        'bancos-mutuantes.store' => 'bancos.gerir_empresa',
        'bancos-mutuantes.update' => 'bancos.gerir_empresa',
        'bancos-mutuantes.destroy' => 'bancos.gerir_empresa',
        'bancos-mutuantes.*' => 'bancos.gerir',
        'whatsapp-unmatched.*' => 'whatsapp.por_associar',
        'process.dev.simulate-reminder-day' => 'processos.debug_lembretes',
        'process.store' => 'processos.criar',
        'process.assignable-users' => 'processos.atribuir',
        'process.update-assignment' => 'processos.atribuir',
        'process.delete' => 'processos.apagar',
        'process.update-credit-manager' => 'processos.mudar_gestora',
        'process.update-business-partner' => 'processos.mudar_parceiro',
        'proposals.update-assignment' => 'propostas.atribuir',

        // ------------------------------------------------ Rede comercial
        'ranking.index' => 'ranking.ver',
        'calendar' => 'calendario.ver',
        'agenda.entries.index' => 'calendario.ver',
        'documents' => 'documentos.ver',
        'documents.download' => 'documentos.ver',
        'documents.view' => 'documentos.ver',
        'dashboard.leads' => 'leads.painel',

        // -------------------------------------------------------------- Equipa
        'staff' => 'staff.ver',
        'staff.create' => 'staff.registar',
        'staff.store' => 'staff.registar',
        'staff.*' => 'staff.gerir',

        // ------------------------------------------------------------- Painéis
        'dashboard.analyse' => 'paineis.analise',
        'dashboard.contracts' => 'paineis.contratos',
        'dashboard.team' => 'paineis.equipa',
        'dashboard.ddjs' => 'paineis.ddjs',
        'dashboard.des' => 'paineis.des',
        'dashboard.cs' => 'paineis.cs',
        'dashboard.payments' => 'paineis.pagamentos',
        'dashboard.close' => 'paineis.fecho',
        'dashboard.expenses' => 'paineis.despesas',
        'dashboard.total' => 'paineis.total',
        'dashboard.credit' => 'paineis.credito',
        'dashboard.wallets' => 'paineis.carteiras',
        'dashboard.production' => 'paineis.producao',
    ];

    /** A chave pela qual uma rota casa com MAP: o nome, ou `uri:<uri>`. */
    public static function key(Route $route): string
    {
        $name = $route->getName();

        return ($name !== null && $name !== '') ? $name : 'uri:'.$route->uri();
    }

    /** A capacidade que substitui a guarda de papel da rota, ou null. */
    public static function for(Route $route): ?string
    {
        $key = self::key($route);

        foreach (self::MAP as $pattern => $capability) {
            if (Str::is($pattern, $key)) {
                return $capability;
            }
        }

        return null;
    }
}
