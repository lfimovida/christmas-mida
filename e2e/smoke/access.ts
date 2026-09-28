import type { RoleKey } from '../helpers/env';

/**
 * Matriz papel → caminhos. MEDIDA na staging em main `ccf67d2b5` (27/09/2026),
 * com as contas dev+N de cada papel:
 *   - `allowed`: abre com 200, fica na morada, sem erros. Inclui TODOS os
 *     cartões/links da página inicial do papel (um cartão só se desenha se a
 *     rota deixar o papel entrar — PR #385), menos os de IGNORED_HOME_LINKS.
 *   - `refused`: o papel é recusado (403/404 ou redireccionado para fora).
 *   - `measured: false`: não havia conta desse papel na staging; a lista é o
 *     mínimo esperado e tem de ser medida quando a conta existir.
 *
 * CEO, NorthCoordinator, SouthCoordinator e RealEstateManager foram medidos
 * com as contas `e2e+<papel>@invalid.example` criadas por e2e/seed (sem
 * estrutura: nenhum tem equipa, por isso as listas não dependem dela).
 *
 * Quando um teste de coerência falhar com «link da página inicial fora da
 * matriz», acrescenta o caminho a `allowed` (e a COVERAGE.md).
 */
export interface Access {
  measured: boolean;
  allowed: string[];
  refused: string[];
  /** Links da página inicial que redireccionam, de propósito, para outra página do papel. */
  redirects?: Record<string, string>;
}

/** Links da página inicial que o smoke não abre, com a razão. */
export const IGNORED_HOME_LINKS: { pattern: RegExp; why: string }[] = [
  { pattern: /^\/em-breve$/, why: 'G7: página «Em breve»' },
  { pattern: /^\/calendario$/, why: 'G7: abre «Em breve»' },
  { pattern: /^\/noticias\//, why: 'notícias: dependem dos dados' },
  { pattern: /^\/proposta\/revisao\/apolice\//, why: 'pop-ups de apólices em risco: dependem dos dados' },
  {
    pattern: /^\/proposta\/financiamentos\/iniciar$/,
    why: 'acção (inicia o assistente e redirecciona), não uma página',
  },
  { pattern: /^\/consultor\//, why: 'microsite público do próprio consultor (regression/rede/microsite-lead)' },
];

// Rotas com guarda de papel explícita — a base das recusas.
const GUARDED = [
  '/painel/consulta-contratos', // CEO | AdministrativeCoordinator
  '/comissoes/em-atraso', // CEO | FinancialDirector
  '/registar', // SuperAdmin
  '/rvs/sincronizacao', // CEO | FinancialDirector
  '/admin/definicoes-comissoes',
  '/comissoes/gerar',
  '/admin/documentos',
  '/academia/modulos',
  '/financeira/escriturados',
  '/admin/vales',
];

const except = (...allowed: string[]) => GUARDED.filter((p) => !allowed.includes(p));
const BASE = ['/pagina-inicial', '/manual', '/notificacoes', '/perfil'];

export const ACCESS: Record<RoleKey, Access> = {
  ceo: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel',
      '/leads',
      '/processos',
      '/equipa',
      '/comissoes',
      '/documentos',
      '/organograma',
      '/imobiliario/processos',
      '/admin/imoveis',
      '/academia/dashboard',
      ...except('/registar'),
    ],
    refused: ['/registar'],
  },
  superAdmin: {
    measured: true,
    allowed: [
      ...BASE,
      '/registar',
      '/admin/definicoes-comissoes',
      '/admin/documentos',
      '/academia/modulos',
      '/admin/vales',
    ],
    refused: [
      ...except('/registar', '/admin/definicoes-comissoes', '/admin/documentos', '/academia/modulos', '/admin/vales'),
      '/processos',
    ],
  },
  operationsDirector: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel',
      '/leads',
      '/processos',
      '/equipa',
      '/admin/documentos',
      '/academia/modulos',
      '/admin/vales',
      '/imobiliario/processos',
    ],
    refused: except('/admin/documentos', '/academia/modulos', '/admin/vales'),
  },
  nationalCoordinator: {
    measured: true,
    allowed: [...BASE, '/painel', '/leads', '/processos', '/equipa', '/academia/modulos', '/imobiliario/processos'],
    refused: except('/academia/modulos'),
  },
  coordinator: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel',
      '/leads',
      '/processos',
      '/academia/modulos',
      '/imobiliario/processos',
      '/organograma',
    ],
    refused: except('/academia/modulos'),
  },
  northCoordinator: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel',
      '/leads',
      '/ranking',
      '/simular',
      '/processos',
      '/documentos',
      '/comissoes',
      '/academia/candidatos',
      '/academia/modulos',
      '/academia/dashboard',
      '/organograma',
      '/analise-performance/pessoal',
      '/acompanhamento-pos-formacao',
    ],
    refused: [...except('/academia/modulos'), '/imobiliario/processos'],
  },
  southCoordinator: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel',
      '/leads',
      '/ranking',
      '/simular',
      '/processos',
      '/documentos',
      '/comissoes',
      '/academia/candidatos',
      '/academia/modulos',
      '/academia/dashboard',
      '/organograma',
      '/analise-performance/pessoal',
      '/acompanhamento-pos-formacao',
    ],
    refused: [...except('/academia/modulos'), '/imobiliario/processos'],
  },
  marketingDirector: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel',
      '/painel/leads',
      '/documentos',
      '/ranking',
      '/organograma',
      '/admin/noticias',
      '/admin/definicoes-email',
      '/admin/consentimentos-marketing',
      '/admin/conteudo-homepage',
      '/admin/imoveis',
      '/admin/imobiliario/definicoes',
      '/admin/imobiliario/estatisticas',
      '/simular',
    ],
    refused: [...GUARDED, '/processos', '/imobiliario/processos'],
  },
  financialDirector: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel/despesas',
      '/painel/pagamentos',
      '/painel/carteiras',
      '/comissoes/financeira',
      '/comissoes/gerar',
      '/comissoes/em-atraso',
      '/financeira/escriturados',
      '/financeira/pdeads-elegiveis',
      '/pagamentos/consultor',
      '/pagamentos/interno',
      '/proposta/revisao',
      '/imobiliario/processos',
      '/ranking',
      '/documentos',
      '/admin/vales',
      '/equipa',
      '/rvs/sincronizacao',
      '/lembretes/apolices-em-risco',
      '/admin/definicoes-comissoes',
      '/simular',
    ],
    refused: except(
      '/comissoes/em-atraso',
      '/rvs/sincronizacao',
      '/admin/definicoes-comissoes',
      '/comissoes/gerar',
      '/financeira/escriturados',
      '/admin/vales',
    ),
  },
  adminCoordinator: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel/analisar',
      '/simular',
      '/proposta/sector-de-negocio',
      '/proposta/revisao',
      '/processos',
      '/imobiliario/processos',
      '/equipa',
      '/documentos',
      '/admin/documentos',
      '/ranking',
      '/academia/candidatos',
      '/academia/modulos',
      '/painel/consulta-contratos',
    ],
    refused: except('/painel/consulta-contratos', '/admin/documentos', '/academia/modulos', '/admin/vales'),
  },
  creditManager: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel/credito',
      '/processos',
      '/bancos-mutuantes',
      '/ranking',
      '/documentos',
      '/simular',
      '/leads',
    ],
    refused: [...GUARDED, '/imobiliario/processos'],
    redirects: { '/painel': '/painel/credito' },
  },
  creditTeamManager: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel',
      '/processos',
      '/bancos-mutuantes',
      '/simular',
      '/comissoes',
      '/analise-performance/pessoal',
      '/equipa',
      '/ranking',
      '/documentos',
    ],
    refused: [...GUARDED, '/imobiliario/processos'],
  },
  teamDirector: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel',
      '/simular',
      '/leads',
      '/proposta/sector-de-negocio',
      '/proposta/revisao',
      '/processos',
      '/imobiliario/processos',
      '/documentos',
      '/academia/candidatos',
      '/organograma',
      '/analise-performance/pessoal',
      '/ranking',
      '/comissoes',
      '/lembretes/aniversarios',
      '/lembretes/apolices-em-risco',
      '/acompanhamento-pos-formacao',
      '/equipa',
    ],
    refused: GUARDED,
  },
  districtDirector: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel',
      '/ranking',
      '/simular',
      '/leads',
      '/proposta/revisao',
      '/processos',
      '/imobiliario/processos',
      '/documentos',
      '/academia/candidatos',
      '/organograma',
      '/analise-performance/pessoal',
      '/comissoes',
      '/lembretes/aniversarios',
      '/lembretes/apolices-em-risco',
      '/acompanhamento-pos-formacao',
      '/equipa',
    ],
    refused: GUARDED,
  },
  consultant: {
    measured: true,
    allowed: [
      ...BASE,
      '/painel',
      '/simular',
      '/simulacoes',
      '/leads',
      '/proposta/sector-de-negocio',
      '/proposta/revisao',
      '/processos',
      '/imobiliario/processos',
      '/analise-performance/pessoal',
      '/documentos',
      '/comissoes',
      '/ranking',
      '/lembretes/aniversarios',
      '/lembretes/apolices-em-risco',
    ],
    refused: GUARDED,
  },
  trainee: {
    measured: true,
    allowed: [
      ...BASE,
      '/academia/meu-progresso',
      '/academia/formacao',
      '/academia/meus-quizzes',
      '/academia/meus-documentos',
      '/academia/meu-calendario',
      '/simular',
      '/painel',
      '/simulacoes',
      '/proposta/sector-de-negocio',
      '/proposta/revisao',
      '/processos',
      '/analise-performance/pessoal',
      '/comissoes',
    ],
    refused: [...GUARDED, '/imobiliario/processos'],
  },
  academyDirector: {
    measured: true,
    allowed: [
      ...BASE,
      '/academia/dashboard',
      '/academia/candidatos',
      '/academia/turmas',
      '/academia/formandos',
      '/academia/quizzes',
      '/academia/documentos',
      '/academia/calendario',
      '/academia/modulos',
      '/academia/formador/perguntas',
      '/acompanhamento-pos-formacao',
      '/simular',
    ],
    refused: [...except('/academia/modulos'), '/processos', '/imobiliario/processos'],
  },
  trainer: {
    measured: true,
    allowed: [
      ...BASE,
      '/academia/formador',
      '/academia/formador/turmas',
      '/academia/formador/formandos',
      '/academia/formador/quizzes',
      '/academia/formador/perguntas',
      '/academia/formador/calendario',
      '/academia/formador/documentos',
      '/academia/formador/modulos',
      '/simular',
    ],
    // /academia/dashboard é do Diretor da Academia: o Formador volta à página inicial.
    refused: [...GUARDED, '/processos', '/imobiliario/processos', '/academia/dashboard'],
  },
  realEstateAgent: {
    measured: true,
    allowed: [...BASE, '/admin/imoveis', '/imobiliario/processos', '/simular'],
    refused: [...GUARDED, '/processos'],
  },
  realEstateManager: {
    measured: true,
    allowed: [
      ...BASE,
      '/imobiliario/processos',
      '/admin/imoveis',
      '/admin/imobiliario/definicoes',
      '/admin/imobiliario/estatisticas',
      '/agente-imobiliario/leads',
      '/agente-imobiliario/estatisticas',
      '/simular',
      '/documentos',
      '/ranking',
    ],
    refused: [...GUARDED, '/processos', '/academia/dashboard'],
  },
  inactive: { measured: true, allowed: [], refused: [] },
};

/**
 * Área de administração / definições: cada papel abre só as suas. Só se
 * ABRE cada página (GET) — nada é gravado; «RVS sincronização» abre sem
 * disparar a sincronização. Medido na staging a 27/09/2026 para os 20
 * papéis com sessão; o que não está em SETTINGS_OPEN[papel] tem de ser
 * recusado.
 */
export const SETTINGS_PAGES = [
  '/admin/definicoes-gerais',
  '/admin/definicoes-email',
  '/admin/consentimentos-marketing',
  '/admin/definicoes-comissoes',
  '/admin/definicoes-simulador-credito',
  '/admin/documentos-exigidos',
  '/admin/conteudo-homepage',
  '/admin/manual',
  '/admin/noticias',
  '/admin/documentos',
  '/admin/vales',
  '/admin/imoveis',
  '/admin/imobiliario/definicoes',
  '/rvs/sincronizacao',
  '/comissoes/financeira',
];

export const SETTINGS_OPEN: Record<Exclude<RoleKey, 'inactive'>, string[]> = {
  ceo: [
    '/admin/definicoes-gerais',
    '/admin/definicoes-email',
    '/admin/consentimentos-marketing',
    '/admin/definicoes-comissoes',
    '/admin/definicoes-simulador-credito',
    '/admin/documentos-exigidos',
    '/admin/conteudo-homepage',
    '/admin/manual',
    '/admin/noticias',
    '/admin/documentos',
    '/admin/vales',
    '/admin/imoveis',
    '/admin/imobiliario/definicoes',
    '/rvs/sincronizacao',
    '/comissoes/financeira',
  ],
  superAdmin: [
    '/admin/definicoes-gerais',
    '/admin/definicoes-email',
    '/admin/consentimentos-marketing',
    '/admin/definicoes-comissoes',
    '/admin/definicoes-simulador-credito',
    '/admin/documentos-exigidos',
    '/admin/conteudo-homepage',
    '/admin/manual',
    '/admin/noticias',
    '/admin/documentos',
    '/admin/vales',
    '/admin/imoveis',
    '/admin/imobiliario/definicoes',
  ],
  operationsDirector: [
    '/admin/manual',
    '/admin/noticias',
    '/admin/documentos',
    '/admin/vales',
    '/admin/imoveis',
    '/admin/imobiliario/definicoes',
  ],
  nationalCoordinator: [],
  coordinator: [],
  northCoordinator: [],
  southCoordinator: [],
  marketingDirector: [
    '/admin/definicoes-email',
    '/admin/consentimentos-marketing',
    '/admin/conteudo-homepage',
    '/admin/manual',
    '/admin/noticias',
    '/admin/imoveis',
    '/admin/imobiliario/definicoes',
  ],
  financialDirector: ['/admin/definicoes-comissoes', '/admin/vales', '/rvs/sincronizacao', '/comissoes/financeira'],
  adminCoordinator: ['/admin/documentos', '/admin/vales', '/admin/imoveis', '/admin/imobiliario/definicoes'],
  creditManager: [],
  creditTeamManager: [],
  teamDirector: [],
  districtDirector: [],
  consultant: [],
  trainee: [],
  academyDirector: [],
  trainer: [],
  realEstateAgent: ['/admin/imoveis', '/admin/imobiliario/definicoes'],
  realEstateManager: ['/admin/imoveis', '/admin/imobiliario/definicoes'],
};
