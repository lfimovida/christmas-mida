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
/**
 * A forma de cada recusa (revisão B do #425, F4): 403, 404, ou o destino do
 * redireccionamento; `/pagina-inicial+erro` é o do RoleMiddleware — página
 * inicial E o erro de permissão (LF-100414; ver expectRefused). Medida na
 * staging a 28/09/2026 — a mesma para todos os
 * papéis recusados. Uma recusa com outra forma (em especial /iniciar-sessao,
 * que é sessão perdida e não guarda) faz falhar o teste.
 */
export type RefusalShape = '403' | '404' | '/pagina-inicial' | '/painel' | '/pagina-inicial+erro';
export const REFUSAL_SHAPE: Record<string, RefusalShape> = {
  // `role:` / RoleMiddleware e as guardas de gestão → página inicial
  '/painel/consulta-contratos': '/pagina-inicial',
  '/comissoes/em-atraso': '/pagina-inicial',
  '/registar': '/pagina-inicial',
  '/rvs/sincronizacao': '/pagina-inicial',
  '/comissoes/gerar': '/pagina-inicial',
  '/admin/documentos': '/pagina-inicial',
  '/academia/modulos': '/pagina-inicial',
  '/academia/dashboard': '/pagina-inicial',
  '/financeira/escriturados': '/pagina-inicial',
  '/admin/vales': '/pagina-inicial',
  '/admin/definicoes-email': '/pagina-inicial',
  '/admin/consentimentos-marketing': '/pagina-inicial',
  '/admin/definicoes-simulador-credito': '/pagina-inicial',
  '/admin/documentos-exigidos': '/pagina-inicial',
  '/admin/manual': '/pagina-inicial',
  '/admin/noticias': '/pagina-inicial',
  '/admin/imoveis': '/pagina-inicial',
  '/admin/imobiliario/definicoes': '/pagina-inicial',
  // BlockNationalCoordinator → página inicial
  '/documentos': '/pagina-inicial',
  '/ranking': '/pagina-inicial',
  '/calendario': '/pagina-inicial',
  '/painel/leads': '/pagina-inicial',
  '/painel/analisar': '/pagina-inicial',
  '/painel/contratos': '/pagina-inicial',
  // LF-100414 — desde o LF-100159 (f5d2f7770) o grupo destas rotas tem
  // `role:`: o RoleMiddleware redirecciona para a página inicial COM o erro
  // «Não tem permissão…». Exige-se o destino E o erro: um redirect para a
  // página inicial sem erro (ou para outro sítio) não é esta recusa.
  '/admin/definicoes-comissoes': '/pagina-inicial+erro',
  '/admin/definicoes-gerais': '/pagina-inicial+erro',
  '/admin/conteudo-homepage': '/pagina-inicial+erro',
  // abort(403)
  '/comissoes/financeira': '403',
  '/imobiliario/processos': '403',
  '/equipa/criar': '403',
  // ProcessManagementAccess (404 para quem não tem o módulo)
  '/processos': '404',
  // OrganogramaAccess (LF-100694, #965): Consultor/Formando sem equipa → 404
  // (medido na corrida nocturna de 11/11, f8e4ce519; LF-100727)
  '/organograma': '404',
  // StaffManagementAccess → painel
  '/equipa': '/painel',
};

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

/**
 * Links-acção da página inicial: não são páginas, fazem uma coisa e
 * redireccionam. Ao contrário de IGNORED_HOME_LINKS, só contam como «na
 * matriz» para um papel que ABRE o destino (`allowed`; uma chave de
 * `redirects` não chega: o papel é mandado para outro lado). Um papel que mostre o cartão sem poder abrir o destino fica
 * vermelho, em vez de passar calado (nota do Ricardo no #1051).
 */
export const HOME_ACTION_LINKS: { pattern: RegExp; target: string; why: string }[] = [
  {
    // LF-100707 (#1040): o cartão «Emitir Propostas» limpa a proposta em
    // sessão e redirecciona para o sector de negócio.
    pattern: /^\/proposta\/resetar-e-redirecionar$/,
    target: '/proposta/sector-de-negocio',
    why: 'acção (limpa a proposta em sessão e redirecciona)',
  },
];

/** Links da página inicial que a matriz do papel não explica (vazio = coerente). */
export function homeLinksOutsideMatrix(
  links: string[],
  access: { allowed: string[]; redirects?: Record<string, string> },
  knownWrong: string[] = [],
): string[] {
  const inMatrix = (p: string) => access.allowed.includes(p) || p in (access.redirects ?? {});
  return links.filter((l) => {
    if (inMatrix(l) || knownWrong.includes(l)) return false;
    if (IGNORED_HOME_LINKS.some((i) => i.pattern.test(l))) return false;
    const action = HOME_ACTION_LINKS.find((a) => a.pattern.test(l));
    return !(action && access.allowed.includes(action.target));
  });
}

// Rotas com guarda de papel explícita — a base das recusas.
const GUARDED = [
  '/painel/consulta-contratos', // CEO | AdministrativeCoordinator | FinancialDirector (LF-1653, #943)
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
    // BlockNationalCoordinator: estas páginas mandam o Coordenador Nacional para a
    // página inicial (NationalCoordinatorBlockedRoutes).
    refused: [
      ...except('/academia/modulos'),
      '/documentos',
      '/ranking',
      '/calendario',
      '/painel/leads',
      '/painel/analisar',
      '/painel/contratos',
    ],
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
    refused: [...except('/academia/modulos'), '/equipa'],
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
    // /imobiliario/processos recusado aos regionais é o comportamento de HOJE
    // (RealEstateProcess::STRUCTURE_ROLES não os tem). A decisão do André no
    // LF-100326 fala de processos e academia, não de imobiliário: está em
    // aberto. Se o imobiliário lhes for aberto, mover para `allowed`.
    refused: [...except('/academia/modulos'), '/imobiliario/processos', '/equipa'],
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
    // /imobiliario/processos recusado aos regionais é o comportamento de HOJE
    // (RealEstateProcess::STRUCTURE_ROLES não os tem). A decisão do André no
    // LF-100326 fala de processos e academia, não de imobiliário: está em
    // aberto. Se o imobiliário lhes for aberto, mover para `allowed`.
    refused: [...except('/academia/modulos'), '/imobiliario/processos', '/equipa'],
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
      // LF-1653 (#943, 09/11): a Diretora Financeira abre a Consulta de Contratos (capacidade).
      '/painel/consulta-contratos',
    ],
    refused: except(
      '/painel/consulta-contratos',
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
    refused: [...GUARDED, '/imobiliario/processos', '/equipa/criar'],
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
    // LF-100308: DE e DDJ não criam colaboradores (StaffManagementAccess::REGISTER_ROLES).
    refused: [...GUARDED, '/equipa/criar'],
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
    refused: [...GUARDED, '/equipa/criar'],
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
    // LF-100727: desde o #965 (LF-100694) o Consultor sem ninguém ativo abaixo
    // não lê o organograma (OrganogramaAccess::TEAM_ONLY_ROLES); a conta de
    // teste não tem equipa. Um Consultor com equipa continua a vê-lo.
    refused: [...GUARDED, '/organograma'],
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
    // LF-100727: o Formando sem equipa deixou de ler o organograma (#965, LF-100694).
    refused: [...GUARDED, '/imobiliario/processos', '/organograma'],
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
  deactivationTarget: { measured: true, allowed: [], refused: [] },
};

/**
 * Ecrãs de morada fixa corrigidos nos fins-de-semana de 14-15/11/2026 que o
 * smoke não abria (LF-100898, parte A). MEDIDOS na staging `lf-staging-authz`
 * a 15/11/2026 (main `a824dfb6b`), um GET por papel e por caminho: `abre` =
 * 200, mesma morada, componente Inertia, zero erros de consola/rede; os
 * restantes papéis com sessão foram mandados para a página inicial (200 em
 * /pagina-inicial), e entram em `refused` quando `refuse` é verdadeiro.
 *   - `refuse: false` em /equipa/criar: a forma da recusa varia com o papel
 *     (403 para Gestor de Equipa de Crédito/DE/DDJ — já em `refused` —, redirect
 *     para /painel nos outros) e REFUSAL_SHAPE é por caminho; não se mede aqui.
 *   - `refuse: false` em /pagamentos/meus-recibos e /tickets: abrem a todos.
 * Fora desta lista, medido e deixado de fora: /proposta/rascunhos (redirecciona
 * para /proposta/sector-de-negocio em todos os papéis).
 */
const ALL_ROLES = (Object.keys(ACCESS) as RoleKey[]).filter((r) => r !== 'inactive' && r !== 'deactivationTarget');
const WEEKEND_PAGES: { path: string; opens: RoleKey[]; refuse: boolean }[] = [
  ...['turmas', 'documentos', 'quizzes', 'rascunhos', 'calendario'].map((a) => ({
    path: `/academia/${a}/criar`,
    opens: ['ceo', 'superAdmin', 'academyDirector'] as RoleKey[],
    refuse: true,
  })),
  ...['turmas', 'documentos', 'calendario'].map((a) => ({
    path: `/academia/formador/${a}/criar`,
    opens: ['academyDirector', 'trainer'] as RoleKey[],
    refuse: true,
  })),
  ...['quizzes', 'rascunhos'].map((a) => ({
    path: `/academia/formador/${a}/criar`,
    opens: ['ceo', 'superAdmin', 'academyDirector', 'trainer'] as RoleKey[],
    refuse: true,
  })),
  { path: '/admin/manual/criar', opens: ['ceo', 'superAdmin', 'operationsDirector', 'marketingDirector'], refuse: true },
  { path: '/admin/noticias/criar', opens: ['ceo', 'superAdmin', 'operationsDirector', 'marketingDirector'], refuse: true },
  { path: '/admin/tickets', opens: ['ceo', 'superAdmin'], refuse: true },
  { path: '/comissoes/a-guardar', opens: ['ceo', 'financialDirector'], refuse: true },
  {
    path: '/comissoes/painel',
    opens: ['ceo', 'nationalCoordinator', 'coordinator', 'northCoordinator', 'southCoordinator', 'financialDirector'],
    refuse: true,
  },
  { path: '/whatsapp/por-associar', opens: ['ceo', 'creditManager'], refuse: true },
  {
    path: '/equipa/criar',
    opens: ['ceo', 'operationsDirector', 'nationalCoordinator', 'financialDirector', 'adminCoordinator'],
    refuse: false,
  },
  { path: '/pagamentos/meus-recibos', opens: ALL_ROLES, refuse: false },
  { path: '/tickets', opens: ALL_ROLES, refuse: false },
];
for (const { path, opens, refuse } of WEEKEND_PAGES) {
  if (refuse) REFUSAL_SHAPE[path] = '/pagina-inicial';
  for (const role of ALL_ROLES) {
    const access = ACCESS[role];
    if (opens.includes(role)) {
      if (!access.allowed.includes(path)) access.allowed.push(path);
    } else if (refuse && !access.refused.includes(path)) {
      access.refused.push(path);
    }
  }
}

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

export const SETTINGS_OPEN: Record<Exclude<RoleKey, 'inactive' | 'deactivationTarget'>, string[]> = {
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
  // LF-1494 (15/10): a Super Gestora gere as listas de documentos de financiamento.
  creditManager: ['/admin/documentos-exigidos'],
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

/**
 * Cartões que a página inicial oferece e que só aparecem com as secções
 * abertas ou como cartões-div (revisão B do #425, F2) — medidos com
 * homepageTargets() na staging a 28/09/2026: todos abrem com 200 para o
 * próprio papel. Somam-se a `allowed` no smoke (cada um é aberto) e na
 * coerência.
 *
 * Acrescentados a 27/10/2026 (LF-100566), cada um conferido em main 4d9f14374
 * (guarda da rota + controlador + regra do cartão):
 *   - /mida/reunioes (CEO): MidaMeetingAccess, Definições Gerais, por omissão só o CEO (LF-100512).
 *   - /mida/financeiro (SuperAdmin): MidaMeetingFinancePolicy CEO+SuperAdmin; o
 *     cartão «Reuniões MIDA» leva aqui quem não tem as reuniões (LF-100513).
 *   - /comissoes e /lembretes/apolices-em-risco (Coordenador, Coordenador
 *     Nacional, Diretor de Operações): HomepageNavigationAccess, «Área
 *     Comercial» (LF-100353, #651); a rota de comissões só pede sessão, a de
 *     apólices em risco CanAccessInsurance.
 *   - /proposta/revisao (Coordenador Nacional): ReviewProposalsAccess::ROLES (LF-1503, 22/10).
 *   - /painel/analisar e /painel/credito (Diretor de Operações): DashboardAccess (LF-1380, #446).
 *   - /admin/documentos-exigidos (Super Gestora de Crédito): RequiredDocumentsSettingsAccess
 *     (LF-1494, 15/10; só as listas de financiamento).
 *   - /academia/contrato (Formando): ConsultantContractAccess (LF-1161).
 *
 * Acrescentados a 09/11/2026 (LF-100693, corrida nocturna de 09/11 em main 28a63449e):
 *   - /simulacoes/historico (CEO, SuperAdmin, DO, Coordenadores, Gestor(a) de Equipa de
 *     Crédito, DE, DDJ): cartão do LF-1404; a rota só pede sessão (SimulationHistoryController).
 *   - /admin/mida/fontes (SuperAdmin): grupo `role:SuperAdmin`.
 *   - /organograma (Diretora Financeira, Coordenadora Administrativa): OrganogramaAccess::STAFF_ROLES
 *     (lista do André, 21/10).
 *   - /bancos-mutuantes (Coordenadora Administrativa): cartão da área de administração.
 * 11/11/2026 (LF-100727): o /organograma do Consultor saiu daqui — desde o #965
 * (LF-100694) o Consultor e o Formando sem equipa já não o veem (estão em `refused`).
 */
export const HOMEPAGE_EXTRA: Partial<Record<RoleKey, string[]>> = {
  ceo: [
    '/academia/calendario',
    '/academia/candidatos',
    '/academia/documentos',
    '/academia/formador/perguntas',
    '/academia/formandos',
    '/academia/quizzes',
    '/academia/turmas',
    '/acompanhamento-pos-formacao',
    '/admin/consentimentos-marketing',
    '/admin/conteudo-homepage',
    '/admin/definicoes-email',
    '/admin/definicoes-gerais',
    '/admin/definicoes-simulador-credito',
    '/admin/documentos-exigidos',
    '/admin/imobiliario/definicoes',
    '/admin/imobiliario/estatisticas',
    '/admin/noticias',
    '/analise-performance/equipa',
    '/bancos-mutuantes',
    '/comissoes/financeira',
    '/financeira/pdeads-elegiveis',
    '/lembretes/aniversarios',
    '/lembretes/apolices-em-risco',
    '/pagamentos/consultor',
    '/pagamentos/interno',
    '/painel/analisar',
    '/painel/carteiras',
    '/painel/contratos',
    '/painel/credito',
    '/painel/despesas',
    '/painel/equipa',
    '/painel/leads',
    '/painel/pagamentos',
    '/proposta/revisao',
    '/proposta/sector-de-negocio',
    '/ranking',
    '/simulacoes',
    '/simular',
    '/mida/reunioes',
    '/simulacoes/historico',
  ],
  superAdmin: [
    '/academia/calendario',
    '/academia/candidatos',
    '/academia/dashboard',
    '/academia/documentos',
    '/academia/formandos',
    '/academia/quizzes',
    '/academia/turmas',
    '/acompanhamento-pos-formacao',
    '/admin/consentimentos-marketing',
    '/admin/conteudo-homepage',
    '/admin/definicoes-email',
    '/admin/definicoes-gerais',
    '/admin/definicoes-simulador-credito',
    '/admin/documentos-exigidos',
    '/admin/imobiliario/definicoes',
    '/admin/imobiliario/estatisticas',
    '/admin/imoveis',
    '/admin/noticias',
    '/analise-performance/equipa',
    '/documentos',
    '/imobiliario/processos',
    '/leads',
    '/lembretes/aniversarios',
    '/lembretes/apolices-em-risco',
    '/organograma',
    '/pagamentos/consultor',
    '/pagamentos/interno',
    '/painel/analisar',
    '/painel/carteiras',
    '/painel/contratos',
    '/painel/credito',
    '/painel/despesas',
    '/painel/pagamentos',
    '/proposta/sector-de-negocio',
    '/ranking',
    '/simulacoes',
    '/simular',
    '/mida/financeiro',
    '/simulacoes/historico',
    '/admin/mida/fontes',
  ],
  operationsDirector: [
    '/academia/calendario',
    '/academia/candidatos',
    '/academia/dashboard',
    '/academia/documentos',
    '/academia/formandos',
    '/academia/quizzes',
    '/academia/turmas',
    '/admin/imobiliario/definicoes',
    '/admin/imobiliario/estatisticas',
    '/admin/imoveis',
    '/admin/noticias',
    '/analise-performance/pessoal',
    '/documentos',
    '/financeira/pdeads-elegiveis',
    '/organograma',
    '/proposta/sector-de-negocio',
    '/ranking',
    '/simulacoes',
    '/simular',
    '/comissoes',
    '/lembretes/apolices-em-risco',
    '/painel/analisar',
    '/painel/credito',
    '/simulacoes/historico',
  ],
  nationalCoordinator: [
    '/academia/candidatos',
    '/academia/dashboard',
    '/academia/formandos',
    '/academia/quizzes',
    '/academia/turmas',
    '/analise-performance/pessoal',
    '/organograma',
    '/proposta/sector-de-negocio',
    '/simulacoes',
    '/simular',
    '/comissoes',
    '/lembretes/apolices-em-risco',
    '/proposta/revisao',
    '/simulacoes/historico',
  ],
  coordinator: [
    '/academia/calendario',
    '/academia/candidatos',
    '/academia/dashboard',
    '/academia/documentos',
    '/academia/formandos',
    '/academia/quizzes',
    '/academia/turmas',
    '/analise-performance/pessoal',
    '/documentos',
    '/proposta/revisao',
    '/proposta/sector-de-negocio',
    '/ranking',
    '/simulacoes',
    '/simular',
    '/comissoes',
    '/lembretes/apolices-em-risco',
    '/simulacoes/historico',
  ],
  creditManager: ['/admin/documentos-exigidos'],
  trainee: ['/academia/contrato'],
  realEstateAgent: ['/agente-imobiliario/estatisticas', '/agente-imobiliario/leads'],
  northCoordinator: ['/simulacoes/historico'],
  southCoordinator: ['/simulacoes/historico'],
  creditTeamManager: ['/simulacoes/historico'],
  teamDirector: ['/simulacoes/historico'],
  districtDirector: ['/simulacoes/historico'],
  financialDirector: ['/organograma'],
  adminCoordinator: ['/organograma', '/bancos-mutuantes'],
};

/**
 * Links que a página inicial oferece HOJE a um papel mas não devia (defeito
 * com card). A coerência ignora-os e um teste por entrada afirma que o defeito
 * continua lá; quando for corrigido o teste fica VERMELHO: apaga a entrada daqui
 * e de e2e/KNOWN-BUGS.md.
 */
export const KNOWN_WRONG_HOME_LINKS: Partial<Record<RoleKey, { path: string; id: string }[]>> = {
  // Vazio desde 11/11/2026: o LF-100694 (organograma do Formando) foi corrigido no #965.
};
