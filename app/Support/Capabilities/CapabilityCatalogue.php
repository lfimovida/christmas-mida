<?php

namespace App\Support\Capabilities;

/**
 * LF-100495 (fase 0 do épico LF-100397) — o catálogo de capacidades.
 *
 * Uma capacidade é um verbo sobre um recurso («processos.ver_todos»,
 * «comissoes.gerar»). O catálogo é código: cada capacidade protege código
 * concreto, por isso só um programador acrescenta uma. O que é dado (e um dia
 * se edita num ecrã) é a matriz papel × capacidade, semeada por
 * Database\Seeders\CapabilitiesSeeder igual às listas de papéis de hoje.
 *
 * NADA na aplicação lê isto ainda: só o CapabilityParityTest. Os PRs seguintes
 * trocam, uma área de cada vez, um `role:`/`hasAnyRole([...])` pela
 * capacidade correspondente — e o teste de paridade tem de continuar verde.
 *
 * O que NÃO é capacidade fica como atributo do papel (colunas em `roles`):
 * a página inicial, o âmbito de visibilidade, o nível hierárquico e o plano de
 * comissões. Os filtros de dados (`User::role('Consultant')`) migram para
 * atributos, não para aqui.
 */
final class CapabilityCatalogue
{
    public const GUARD = 'web';

    /** nome => o que deixa fazer (uma linha, pt-PT). */
    public const CAPABILITIES = [
        // ---------------------------------------------------------- Academia
        'academia.ver' => 'Abrir a Academia: calendário, documentos, formandos, módulos, quizzes e turmas (só leitura)',
        'academia.gerir' => 'Criar e editar módulos, quizzes, rascunhos, turmas, sessões e documentos da Academia',
        'academia.avaliar' => 'Lançar avaliações e corrigir tentativas de quiz dos formandos',
        'academia.contratos_formandos' => 'Validar ou rejeitar o contrato de um formando e concluir a formação',
        'academia.ver_videos' => 'Ver os vídeos dos módulos da Academia',
        'academia.formando' => 'Área do formando: os meus módulos, quizzes, calendário, documentos e contrato',
        'academia.formador' => 'Área do formador: turmas, sessões, quizzes, documentos e perguntas dos formandos',
        'recrutamento.ver' => 'Abrir o Recrutamento: lista de candidatos, criar, editar e avançar etapas',
        'recrutamento.decidir' => 'Recusar, apagar, contactar ou registar um candidato como formando',
        'pos_formacao.acompanhar' => 'Abrir o acompanhamento pós-formação',
        'pos_formacao.administrar' => 'Criar, enviar e rever acompanhamentos pós-formação (escrita)',

        // ---------------------------------------------------- Administração
        'admin.emails' => 'Definições de email e WhatsApp (que notificações saem e para quem)',
        'admin.consentimentos_marketing' => 'Ver e retirar consentimentos de marketing',
        'admin.conteudo_homepage' => 'Editar os textos e imagens da página inicial',
        'admin.definicoes_gerais' => 'Definições gerais da plataforma',
        'admin.definicoes_comissoes' => 'Taxas e exceções das comissões',
        'admin.simulador_credito' => 'Valores do simulador de crédito',
        'admin.mida_fontes' => 'Gerir fontes e documentos internos da Mida',
        'admin.documentos_exigidos' => 'Documentos exigidos por tipo de financiamento e imóvel',
        'admin.documentos' => 'Gerir a biblioteca de documentos (criar, editar, atribuir)',
        'admin.vales' => 'Gerir vales (vouchers)',
        'admin.manual' => 'Gerir o manual da plataforma',
        'admin.noticias' => 'Gerir notícias',
        'tickets.gerir' => 'Ver e tratar todos os tickets de suporte',
        'sistema.registar_utilizador' => 'Registar um utilizador pela página técnica /registar',

        // -------------------------------------------------------- Imobiliário
        'imobiliario.gerir' => 'Imóveis, definições e estatísticas do Imobiliário',
        'imobiliario.agente_painel' => 'Painel do agente imobiliário (estatísticas e leads)',
        'imobiliario.agente_leads_editar' => 'Criar, editar e apagar as próprias leads de agente imobiliário',
        'imobiliario.processos' => 'Abrir os processos de Imobiliário',
        'imobiliario.processos_ver_todos' => 'Ver todos os processos de Imobiliário da empresa',
        'imobiliario.processos_fechar' => 'Fechar um processo de Imobiliário',

        // ---------------------------------------------- Comissões e financeira
        'comissoes.gerar' => 'Gerar comissões do mês e desbloquear carteiras',
        'comissoes.painel' => 'Painel de comissões pagas e por pagar (global e por processo; coordenadores só a sua estrutura)',
        'comissoes.rever_publicar' => 'Rever, ajustar, excluir apólices e publicar as comissões do mês',
        'comissoes.pagar' => 'Marcar comissões como pagas e exportar recibos',
        'comissoes.em_atraso' => 'Relatório de prémios em atraso (valor dos recibos em atraso, por agente)',
        'comissoes.a_guardar' => 'Comissões a guardar: em atraso e fundo dos cancelados, por pessoa e acumulado até ao mês (LF-1651)',
        'comissoes.diagnostico' => 'Página de diagnóstico do cálculo de comissões',
        'comissoes.ver_financeiro' => 'Vista financeira das comissões (todas as pessoas)',
        'comissoes.ver_equipa' => 'Comissões, pagamentos e carteira da própria estrutura (LF-1399)',
        'comissoes.ver_proprias' => 'Cartão «As minhas comissões» na página inicial',
        'salarios.gerir' => 'Salários: lançar, pagar e anexar recibos',
        'divida_cancelados.gerir' => 'Dívida de apólices canceladas: importar, saldos e recuperação',
        'financeira.escriturados' => 'Processos escriturados (financeira)',
        'financeira.pdeads' => 'PDEADs elegíveis',
        'rvs.sincronizar' => 'Sincronização com a RVS',
        'pagamentos.internos' => 'Pagamentos internos',
        'pagamentos.consultores' => 'Pagamentos a consultores',
        'contratos_consultores.gerir' => 'Consulta e gestão dos contratos dos consultores',
        // LF-1656 — hoje AccountingAccess (flag ACCOUNTING_PACK_ENABLED + CEO/DF).
        'contabilidade.pacote' => 'Contabilidade: pacote mensal de documentos para a contabilidade',

        // ------------------------------------------------- Crédito (processos)
        'processos.ver' => 'Abrir a gestão de processos de crédito',
        'processos.ver_todos' => 'Ver todos os processos de crédito da empresa (sem filtro de estrutura)',
        'processos.criar' => 'Criar um processo de crédito',
        'processos.atribuir' => 'Atribuir um processo a outra pessoa',
        'processos.apagar' => 'Apagar um processo de crédito',
        'processos.mudar_gestora' => 'Mudar a gestora de crédito de um processo',
        'processos.mudar_parceiro' => 'Mudar o parceiro de negócio de um processo',
        'processos.debug_lembretes' => 'Simular o dia de lembretes de um processo (ferramenta de desenvolvimento)',
        'propostas.rever' => 'Rever propostas de seguro',
        'propostas.atribuir' => 'Atribuir uma proposta a outra pessoa',
        'bancos.gerir' => 'Bancos mutuantes e os seus gestores',
        'bancos.gerir_empresa' => 'Predefinições da empresa dos bancos mutuantes (criar, editar e remover bancos)',
        'whatsapp.por_associar' => 'Ver, associar a um processo ou descartar as mensagens WhatsApp por associar',
        'email_processos.usar' => 'Caixa de email dos processos (o envelope do topo)',
        'email_processos.ver_todos' => 'Emails de todos os processos, não só os próprios',
        'documentos_identificacao.ver_todos' => 'Ver documentos de identificação em qualquer setor',

        // ------------------------------------------------ Rede comercial
        'ranking.ver' => 'Ranking',
        'calendario.ver' => 'Calendário',
        'documentos.ver' => 'Biblioteca de documentos (leitura)',
        'leads.painel' => 'Painel de leads',
        'leads.centro' => 'Cartão «Centro de leads» na página inicial',
        'leads.ver_todas' => 'Ver as leads de toda a empresa',
        'leads.distribuir' => 'Atribuir leads a outra pessoa',
        'leads.administrar' => 'Exportar a base de leads e apagar uma lead (RGPD)',
        'apolices.em_risco' => 'Cartão de apólices em risco na página inicial',
        'apolices.em_risco_ver_todas' => 'Ver as apólices em risco de toda a empresa',
        'clientes.contactos_completos' => 'Ver sempre os contactos completos dos clientes',
        'organograma.ver' => 'Abrir o organograma',
        'organograma.mudar_supervisor' => 'Mudar o superior de qualquer pessoa no organograma',

        // -------------------------------------------------------------- Equipa
        'staff.ver' => 'Abrir a lista da equipa',
        'staff.gerir' => 'Editar, arquivar e mudar o histórico de cargos e limites da equipa',
        'staff.registar' => 'Registar um novo colaborador',

        // ------------------------------------------------------------- Painéis
        'paineis.analise' => 'Painel «Analisar»',
        'paineis.contratos' => 'Painel de contratos',
        'paineis.equipa' => 'Painel da equipa',
        'paineis.ddjs' => 'Painel dos DDJs',
        'paineis.des' => 'Painel dos DEs',
        'paineis.cs' => 'Painel dos Cs',
        'paineis.pagamentos' => 'Painel de pagamentos',
        'paineis.fecho' => 'Fecho financeiro do mês',
        'paineis.despesas' => 'Painel de despesas',
        'paineis.total' => 'Painel total',
        'paineis.credito' => 'Painel de crédito',
        'paineis.carteiras' => 'Painel de carteiras',
        'paineis.producao' => 'Painel de produção',

        // ---------------------------------------------------------------- Mida
        'mida.usar' => 'Falar com a Mida',
        'mida.modo_deus' => 'Modo deus da Mida',
        'mida.reunioes' => 'Criar e acompanhar reuniões da Mida',
        'mida.reunioes_financeiro' => 'Consultar custos das reuniões da Mida',

        // ----------------------------------------------------------- Marketing
        // LF-1558 — Marketing → Estúdio (imagens por IA).
        'marketing.estudio' => 'Gerar imagens no Estúdio de Marketing',
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::CAPABILITIES);
    }

    public static function describe(string $capability): ?string
    {
        return self::CAPABILITIES[$capability] ?? null;
    }
}
