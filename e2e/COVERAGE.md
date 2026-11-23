# Cobertura E2E

Última actualização: 28/09/2026 (main `ccf67d2b5`). Leitura: DEV (contas e2e+); escrita: staging `lf-staging-authz`.

## Metodologia

- **Smoke**: a página abre com 200, fica na morada (ou na morada de destino
  esperada), desenha um componente Inertia e não tem erros de consola,
  excepções nem 4xx/5xx da própria origem (ruído conhecido em
  `KNOWN_NOISE`, com id).
- **Recusa**: o papel é recusado — 403/404 ou redireccionado para fora — e a
  resposta não é 5xx nem um ecrã vazio.
- **Coerência**: todos os links internos da página inicial de cada papel estão
  na matriz (`e2e/smoke/access.ts`) ou em `IGNORED_HOME_LINKS` com razão; um
  link-acção (`HOME_ACTION_LINKS`) só conta se o seu destino estiver na matriz
  do papel.
- **Regressão**: fluxo do princípio ao fim pela UI, com persistência
  verificada depois de recarregar quando há escrita.

## Site público (projecto `public-tests`, DEV)

| Rota | Spec | Tipo |
|---|---|---|
| `/` → `/inicio`, `/sobre`, `/simular`, `/recrutamento`, `/imobiliario`, `/condicoes-gerais`, `/politica-privacidade`, `/cookies`, `/publico/simulacoes`, `/iniciar-sessao`, `/recuperar-password` | `smoke/public.smoke.spec.ts` | smoke |
| `/inicio` (CTA, rodapé, aviso de cookies com persistência) | `regression/public/homepage.spec.ts` | regressão |
| `/simular` (5 cartões → 5 simuladores) | `regression/public/simulators.spec.ts` | regressão |
| `/publico/simular/vida-habitacao` | `regression/public/simulators.spec.ts` | até aos resultados |
| `/publico/simular/vida-pleno` (+ erros por campo) | `regression/public/simulators.spec.ts` | até aos resultados |
| `/publico/simular/saude` | `regression/public/simulators.spec.ts` | até aos resultados |
| `/publico/simular/acidentes-pessoais` | `regression/public/simulators.spec.ts` | até aos resultados |
| `/simular-credito` → `/simular-credito/resultados` | `regression/public/simulators.spec.ts` | até aos cenários |
| `/inicio`, `/simular`, `/simular-credito`, `/financiamento`, `/iniciar-sessao`, `/recuperar-password` | `regression/public/a11y.spec.ts` | axe WCAG 2.1 AA |

## Escrita — staging (projecto `write-tests`, pasta `regression/write/`)

| Papel | Fluxo | Spec |
|---|---|---|
| visitante → Consultor | microsite → lead no cesto do Consultor («Leads da Microsite»); Gestora de Crédito apaga-a → 404 | `write/rede/microsite-lead.spec.ts` |
| visitante → Gestora de Crédito | `/financiamento` → lead; simulador de crédito → «quero que um gestor me contacte» → lead (saltado se o simulador estiver desligado) | `write/escritorio/public-leads.spec.ts` |
| cliente (link de documentos) | LF-101053: «👁 Ver» → voltar → carregar outro → aparece na lista, sem «O pedido não chegou ao fim», sem duplicados; dois links no mesmo browser: carregar e remover no separador A fica no link A (links docsFlowA/B do seed, ficheiros apagados pelo seed) | `write/publico/links-docs-fluxo.spec.ts` |
| Consultor | Centro de Leads: criar → recarregar → detalhe → apagar → 404 (+ E2E-2/LF-100378: o SuperAdmin é recusado, decisão LF-100491) | `write/rede/leads-centre.spec.ts` |
| Gestora de Crédito, CEO | CSV de leads (origem simulador): a coluna «Marketing» de cada lead = a da lista para o mesmo utilizador, e o CSV não traz leads que a lista esconde (LF-100890 / LF-101050; só leitura) | `rede/leads-export-marketing.spec.ts` |
| Consultor, Formando | processo de crédito pelo assistente com CC carregado; persistência (Consultor); modo de simulação (Formando) | `write/rede/credit-process.spec.ts` |
| Consultor, Formando | proposta de seguro (acidentes pessoais) pelo assistente: aterra em «Rever Propostas» com o toast de sucesso (Formando: «Modo de Treino»), nunca «sessão expirou» (LF-1756) | `write/rede/insurance-emit.spec.ts` |
| Gestora de Crédito / Super Gestora | cria processo em nome do Consultor; portão RGPD recusa avançar; atribuição a GC; GC abre o processo; descontinuar com motivo | `write/escritorio/credit-manager.spec.ts` |
| Coordenadora Administrativa → Consultor | biblioteca: carrega PDF atribuído ao Consultor → ele vê-o → apaga → desaparece para os dois | `write/escritorio/documents-library.spec.ts` |
| CEO / Consultor / Diretora de Marketing / SuperAdmin | WhatsApp das equipas (flag, fase 1): CEO vê o painel na apólice e no processo de imobiliário e uma mensagem fica «Simulação — não enviado»; Consultor sem acesso não tem painel e o POST dá 404; bloco das Definições de Email só CEO/SuperAdmin (Marketing abre a página sem ele; Consultor é redirecionado). Saltado sem E2E_WRITE_WA_* | `write/escritorio/team-whatsapp.spec.ts` |
| Agente / Gestor Imobiliário | o Agente cria uma casa (pendente); a Gestão vê-a; casa de OUTRO agente não aparece ao Agente; a Gestão apaga | `write/imobiliario/houses.spec.ts` |
| Consultor, conta inactiva | login, password errada, conta inactiva recusada, teclado, logout, recuperação de password; arquivo a meio da sessão (`write/auth/deactivation.spec.ts`: a sessão aberta acaba e o login seguinte é recusado; com SESSION_DRIVER=database quem a termina é `User::syncRoles` → `endAllSessions`, por isso o middleware EnsureUserIsActive em si só é provado pelo teste PHP `tests/Feature/InactiveUserSessionTest.php`) (+ B1/B2/C1/C3/G9, corrigidos no LF-100369) | `write/auth/login.spec.ts` |

## Só-leitura — DEV (projectos `<grupo>-tests`; a fixture bloqueia escritas)

| Papel | Fluxo | Spec |
|---|---|---|
| CEO | Configurações Gerais e definições do simulador de crédito abrem | `direcao/admin-flows.spec.ts` |
| SuperAdmin | formulário de registo de utilizadores; definições de email | `direcao/admin-flows.spec.ts` |
| Diretor(a) de Marketing | notícias → «Criar Nova Notícia» | `direcao/admin-flows.spec.ts` |
| CEO, SuperAdmin / Dir. Operações, Coord. Nacional, Dir. Marketing, Consultor, DE | LF-101038: `/dev/popups/ajuda` abre (200, JSON) só para CEO e SuperAdmin; os outros 404 (só estado e chaves no relatório; o corpo tem dados reais) | `direcao/dev-popups.spec.ts`, `rede/dev-popups.spec.ts` |
| Coordenadores Norte/Sul/Nacional/Coordenador | processos oferecem «Criar Novo Processo»; candidatos da academia | `direcao/admin-flows.spec.ts` |
| Coordenadora Administrativa | Consulta de Contratos: pesquisa o Consultor e abre a ficha | `escritorio/office-flows.spec.ts` |
| Diretora Financeira | comissões: a pesquisa filtra; página RVS abre sem sincronizar | `escritorio/office-flows.spec.ts` |
| DE, DDJ | painel da equipa; a equipa do DE não inclui o Consultor de outro ramo; a do DDJ inclui | `rede/team-dashboard.spec.ts` |
| DE, DDJ, Consultor, Formando | quem vê «Criar Novo Processo» em /processos | `rede/process-hub.spec.ts` |
| Consultor | D1/F1/G5/G7 (corrigidos no LF-100369) e E2E-1/LF-100377 | `rede/known-ui-bugs.spec.ts` |
| Diretor(a) da Academia, Formador(a) | candidatos → detalhe → criar; turmas → criar | `academia/academy-flows.spec.ts` |
| Agente Imobiliário | casas → «Criar Nova Casa»; processos de imobiliário | `imobiliario/real-estate-flows.spec.ts` |

## Telemóvel (projecto `mobile`, 390×844, toque)

| O quê | Spec |
|---|---|
| `/inicio`, `/simular`, `/publico/simular/vida-pleno`, `/financiamento` sem scroll horizontal; CTA por toque; campos ≥ 16 px e tipos tel/email | `regression/mobile/public-mobile.spec.ts` |
| Consultor: `/pagina-inicial`, `/leads`, `/processos`, `/comissoes` sem scroll horizontal; menu da conta por toque; «+ Nova lead» | `regression/mobile/backoffice-mobile.spec.ts` |

### Lacunas do deploy 15 (LF-100999)

| Papel | O quê | Ficheiro |
|---|---|---|
| visitante | o campo do contacto do recrutamento enche a caixa a 390 e 1440 px (#1202) | `public/phone-input.spec.ts` |
| CEO | a 390 px: Manual criar/editar e Perfil com margem lateral ≥16 px (#1205); ficha de um colaborador sem scroll horizontal (#1091); Estúdio v1 abre (#795, só com o Estúdio ligado no alvo) | `direcao/deploy15-gaps.spec.ts` |
| Consultor | a 390 px: Rascunhos de propostas com margem ≥16 px (#1205); 404 no Estúdio quando `E2E_MARKETING_STUDIO_ON=1` (#795) | `rede/deploy15-gaps.spec.ts` |
| Agente Imobiliário | a 390 px: Estatísticas com margem ≥16 px (#1205) | `imobiliario/deploy15-gaps.spec.ts` |
| CEO (escrita) | criar colaborador vazio a 390 px: recusado, nada gravado, o primeiro erro vem para o ecrã (#1091) | `write/direcao/staff-create-first-error.spec.ts` |

## Matriz papel → caminhos (`e2e/smoke/access.ts`)

Cada caminho «Abre» é um teste de smoke; cada «Recusado» é um teste de
guarda (com a forma exacta da recusa e a sessão viva no fim); cada página de administração é aberta ou recusada conforme
`SETTINGS_OPEN`; mais um teste de coerência por papel (todos os links da
página inicial estão na matriz). A conta `Inactive` não tem sessão: o teste é
o login recusado (`write/auth/login.spec.ts`).


### Grupo `direcao` (projecto `direcao-tests`)

| Papel | Abre (smoke; * = cartão só visível com a secção aberta ou cartão-div) | Recusado (forma) |
|---|---|---|
| CEO (`CEO`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/leads` `/processos` `/equipa` `/comissoes` `/documentos` `/organograma` `/imobiliario/processos` `/admin/imoveis` `/academia/dashboard` `/painel/consulta-contratos` `/comissoes/em-atraso` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/academia/modulos` `/financeira/escriturados` `/admin/vales` `/academia/calendario`* `/academia/candidatos`* `/academia/documentos`* `/academia/formador/perguntas`* `/academia/formandos`* `/academia/quizzes`* `/academia/turmas`* `/acompanhamento-pos-formacao`* `/admin/consentimentos-marketing`* `/admin/conteudo-homepage`* `/admin/definicoes-email`* `/admin/definicoes-gerais`* `/admin/definicoes-simulador-credito`* `/admin/documentos-exigidos`* `/admin/imobiliario/definicoes`* `/admin/imobiliario/estatisticas`* `/admin/noticias`* `/analise-performance/equipa`* `/bancos-mutuantes`* `/comissoes/financeira`* `/financeira/pdeads-elegiveis`* `/lembretes/aniversarios`* `/lembretes/apolices-em-risco`* `/pagamentos/consultor`* `/pagamentos/interno`* `/painel/analisar`* `/painel/carteiras`* `/painel/contratos`* `/painel/credito`* `/painel/despesas`* `/painel/equipa`* `/painel/leads`* `/painel/pagamentos`* `/proposta/revisao`* `/proposta/sector-de-negocio`* `/ranking`* `/simulacoes`* `/simular`* `/mida/reunioes`* `/simulacoes/historico`* | `/registar` (/pagina-inicial) |
| SuperAdmin (`SuperAdmin`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/registar` `/admin/definicoes-comissoes` `/admin/documentos` `/academia/modulos` `/admin/vales` `/academia/calendario`* `/academia/candidatos`* `/academia/dashboard`* `/academia/documentos`* `/academia/formandos`* `/academia/quizzes`* `/academia/turmas`* `/acompanhamento-pos-formacao`* `/admin/consentimentos-marketing`* `/admin/conteudo-homepage`* `/admin/definicoes-email`* `/admin/definicoes-gerais`* `/admin/definicoes-simulador-credito`* `/admin/documentos-exigidos`* `/admin/imobiliario/definicoes`* `/admin/imobiliario/estatisticas`* `/admin/imoveis`* `/admin/noticias`* `/analise-performance/equipa`* `/documentos`* `/imobiliario/processos`* `/leads`* `/lembretes/aniversarios`* `/lembretes/apolices-em-risco`* `/organograma`* `/pagamentos/consultor`* `/pagamentos/interno`* `/painel/analisar`* `/painel/carteiras`* `/painel/contratos`* `/painel/credito`* `/painel/despesas`* `/painel/pagamentos`* `/proposta/sector-de-negocio`* `/ranking`* `/simulacoes`* `/simular`* `/mida/financeiro`* `/simulacoes/historico`* `/admin/mida/fontes`* | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/comissoes/gerar` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/processos` (404) |
| Diretor(a) de Operações (`OperationsDirector`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/leads` `/processos` `/equipa` `/admin/documentos` `/academia/modulos` `/admin/vales` `/imobiliario/processos` `/academia/calendario`* `/academia/candidatos`* `/academia/dashboard`* `/academia/documentos`* `/academia/formandos`* `/academia/quizzes`* `/academia/turmas`* `/admin/imobiliario/definicoes`* `/admin/imobiliario/estatisticas`* `/admin/imoveis`* `/admin/noticias`* `/analise-performance/pessoal`* `/documentos`* `/financeira/pdeads-elegiveis`* `/organograma`* `/proposta/sector-de-negocio`* `/ranking`* `/simulacoes`* `/simular`* `/comissoes`* `/lembretes/apolices-em-risco`* `/painel/analisar`* `/painel/credito`* `/simulacoes/historico`* | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) |
| Coordenador(a) Nacional (`NationalCoordinator`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/leads` `/processos` `/equipa` `/academia/modulos` `/imobiliario/processos` `/academia/candidatos`* `/academia/dashboard`* `/academia/formandos`* `/academia/quizzes`* `/academia/turmas`* `/analise-performance/pessoal`* `/organograma`* `/proposta/sector-de-negocio`* `/simulacoes`* `/simular`* `/comissoes`* `/lembretes/apolices-em-risco`* `/proposta/revisao`* `/simulacoes/historico`* | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/documentos` (/pagina-inicial) `/ranking` (/pagina-inicial) `/calendario` (/pagina-inicial) `/painel/leads` (/pagina-inicial) `/painel/analisar` (/pagina-inicial) `/painel/contratos` (/pagina-inicial) |
| Coordenador(a) (`Coordinator`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/leads` `/processos` `/academia/modulos` `/imobiliario/processos` `/organograma` `/academia/calendario`* `/academia/candidatos`* `/academia/dashboard`* `/academia/documentos`* `/academia/formandos`* `/academia/quizzes`* `/academia/turmas`* `/analise-performance/pessoal`* `/documentos`* `/proposta/revisao`* `/proposta/sector-de-negocio`* `/ranking`* `/simulacoes`* `/simular`* `/comissoes`* `/lembretes/apolices-em-risco`* `/simulacoes/historico`* | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/equipa` (/painel) |
| Coordenador(a) Norte (`NorthCoordinator`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/leads` `/ranking` `/simular` `/processos` `/documentos` `/comissoes` `/academia/candidatos` `/academia/modulos` `/academia/dashboard` `/organograma` `/analise-performance/pessoal` `/acompanhamento-pos-formacao` `/simulacoes/historico`* | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/imobiliario/processos` (403) `/equipa` (/painel) |
| Coordenador(a) Sul (`SouthCoordinator`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/leads` `/ranking` `/simular` `/processos` `/documentos` `/comissoes` `/academia/candidatos` `/academia/modulos` `/academia/dashboard` `/organograma` `/analise-performance/pessoal` `/acompanhamento-pos-formacao` `/simulacoes/historico`* | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/imobiliario/processos` (403) `/equipa` (/painel) |
| Diretor(a) de Marketing (`MarketingDirector`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/painel/leads` `/documentos` `/ranking` `/organograma` `/admin/noticias` `/admin/definicoes-email` `/admin/consentimentos-marketing` `/admin/conteudo-homepage` `/admin/imoveis` `/admin/imobiliario/definicoes` `/admin/imobiliario/estatisticas` `/simular` | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/academia/modulos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/processos` (404) `/imobiliario/processos` (403) |

### Grupo `escritorio` (projecto `escritorio-tests`)

| Papel | Abre (smoke; * = cartão só visível com a secção aberta ou cartão-div) | Recusado (forma) |
|---|---|---|
| Diretora Financeira (`FinancialDirector`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel/despesas` `/painel/pagamentos` `/painel/carteiras` `/comissoes/financeira` `/comissoes/gerar` `/comissoes/em-atraso` `/financeira/escriturados` `/financeira/pdeads-elegiveis` `/pagamentos/consultor` `/pagamentos/interno` `/proposta/revisao` `/imobiliario/processos` `/ranking` `/documentos` `/admin/vales` `/equipa` `/rvs/sincronizacao` `/lembretes/apolices-em-risco` `/admin/definicoes-comissoes` `/simular` `/painel/consulta-contratos` `/organograma`* | `/registar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/academia/modulos` (/pagina-inicial) |
| Coordenadora Administrativa (`AdministrativeCoordinator`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel/analisar` `/simular` `/proposta/sector-de-negocio` `/proposta/revisao` `/processos` `/imobiliario/processos` `/equipa` `/documentos` `/admin/documentos` `/ranking` `/academia/candidatos` `/academia/modulos` `/painel/consulta-contratos` `/organograma`* `/bancos-mutuantes`* | `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) |
| Gestor(a) de Crédito (`CreditManager`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel/credito` `/processos` `/bancos-mutuantes` `/ranking` `/documentos` `/simular` `/leads` `/painel`→`/painel/credito` `/admin/documentos-exigidos`* | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/academia/modulos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/imobiliario/processos` (403) |
| Gestor(a) de Equipa de Crédito (`CreditTeamManager`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/processos` `/bancos-mutuantes` `/simular` `/comissoes` `/analise-performance/pessoal` `/equipa` `/ranking` `/documentos` `/simulacoes/historico`* | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/academia/modulos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/imobiliario/processos` (403) `/equipa/criar` (403) |

### Grupo `rede` (projecto `rede-tests`)

| Papel | Abre (smoke; * = cartão só visível com a secção aberta ou cartão-div) | Recusado (forma) |
|---|---|---|
| Diretor de Equipa (DE) (`TeamDirector`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/simular` `/leads` `/proposta/sector-de-negocio` `/proposta/revisao` `/processos` `/imobiliario/processos` `/documentos` `/academia/candidatos` `/organograma` `/analise-performance/pessoal` `/ranking` `/comissoes` `/lembretes/aniversarios` `/lembretes/apolices-em-risco` `/acompanhamento-pos-formacao` `/equipa` `/simulacoes/historico`* | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/academia/modulos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/equipa/criar` (403) |
| Diretor Distrital Júnior (DDJ) (`JuniorDistrictDirector`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/ranking` `/simular` `/leads` `/proposta/revisao` `/processos` `/imobiliario/processos` `/documentos` `/academia/candidatos` `/organograma` `/analise-performance/pessoal` `/comissoes` `/lembretes/aniversarios` `/lembretes/apolices-em-risco` `/acompanhamento-pos-formacao` `/equipa` `/simulacoes/historico`* | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/academia/modulos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/equipa/criar` (403) |
| Consultor (`Consultant`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/simular` `/simulacoes` `/leads` `/proposta/sector-de-negocio` `/proposta/revisao` `/processos` `/imobiliario/processos` `/analise-performance/pessoal` `/documentos` `/comissoes` `/ranking` `/lembretes/aniversarios` `/lembretes/apolices-em-risco` | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/academia/modulos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/organograma` (404) |
| Formando(a) (`Trainee`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/academia/meu-progresso` `/academia/formacao` `/academia/meus-quizzes` `/academia/meus-documentos` `/academia/meu-calendario` `/simular` `/painel` `/simulacoes` `/proposta/sector-de-negocio` `/proposta/revisao` `/processos` `/analise-performance/pessoal` `/comissoes` `/academia/contrato`* | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/academia/modulos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/imobiliario/processos` (403) `/organograma` (404) |

### Grupo `academia` (projecto `academia-tests`)

| Papel | Abre (smoke; * = cartão só visível com a secção aberta ou cartão-div) | Recusado (forma) |
|---|---|---|
| Diretor(a) da Academia (`AcademyDirector`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/academia/dashboard` `/academia/candidatos` `/academia/turmas` `/academia/formandos` `/academia/quizzes` `/academia/documentos` `/academia/calendario` `/academia/modulos` `/academia/formador/perguntas` `/acompanhamento-pos-formacao` `/simular` | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/processos` (404) `/imobiliario/processos` (403) |
| Formador(a) (`Trainer`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/academia/formador` `/academia/formador/turmas` `/academia/formador/formandos` `/academia/formador/quizzes` `/academia/formador/perguntas` `/academia/formador/calendario` `/academia/formador/documentos` `/academia/formador/modulos` `/simular` | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/academia/modulos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/processos` (404) `/imobiliario/processos` (403) `/academia/dashboard` (/pagina-inicial) |

### Grupo `imobiliario` (projecto `imobiliario-tests`)

| Papel | Abre (smoke; * = cartão só visível com a secção aberta ou cartão-div) | Recusado (forma) |
|---|---|---|
| Agente Imobiliário (`RealEstateAgent`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/admin/imoveis` `/imobiliario/processos` `/simular` `/agente-imobiliario/estatisticas`* `/agente-imobiliario/leads`* | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/academia/modulos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/processos` (404) |
| Gestor(a) Imobiliário (`RealEstateManager`) | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/imobiliario/processos` `/admin/imoveis` `/admin/imobiliario/definicoes` `/admin/imobiliario/estatisticas` `/agente-imobiliario/leads` `/agente-imobiliario/estatisticas` `/simular` `/documentos` `/ranking` | `/painel/consulta-contratos` (/pagina-inicial) `/comissoes/em-atraso` (/pagina-inicial) `/registar` (/pagina-inicial) `/rvs/sincronizacao` (/pagina-inicial) `/admin/definicoes-comissoes` (403) `/comissoes/gerar` (/pagina-inicial) `/admin/documentos` (/pagina-inicial) `/academia/modulos` (/pagina-inicial) `/financeira/escriturados` (/pagina-inicial) `/admin/vales` (/pagina-inicial) `/processos` (404) `/academia/dashboard` (/pagina-inicial) |

### Administração / definições (`SETTINGS_OPEN`)

✓ = abre, · = recusado.

| Papel | `definicoes-gerais` | `definicoes-email` | `consentimentos-marketing` | `definicoes-comissoes` | `definicoes-simulador-credito` | `documentos-exigidos` | `conteudo-homepage` | `manual` | `noticias` | `documentos` | `vales` | `imoveis` | `imobiliario/definicoes` | `/rvs/sincronizacao` | `/comissoes/financeira` |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| CEO | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| SuperAdmin | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · |
| Diretor(a) de Operações | · | · | · | · | · | · | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · |
| Coordenador(a) Nacional | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Coordenador(a) | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Coordenador(a) Norte | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Coordenador(a) Sul | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Diretor(a) de Marketing | · | ✓ | ✓ | · | · | · | ✓ | ✓ | ✓ | · | · | ✓ | ✓ | · | · |
| Diretora Financeira | · | · | · | ✓ | · | · | · | · | · | · | ✓ | · | · | ✓ | ✓ |
| Coordenadora Administrativa | · | · | · | · | · | · | · | · | · | ✓ | ✓ | ✓ | ✓ | · | · |
| Gestor(a) de Crédito | · | · | · | · | · | ✓ | · | · | · | · | · | · | · | · | · |
| Gestor(a) de Equipa de Crédito | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Diretor de Equipa (DE) | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Diretor Distrital Júnior (DDJ) | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Consultor | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Formando(a) | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Diretor(a) da Academia | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Formador(a) | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Agente Imobiliário | · | · | · | · | · | · | · | · | · | · | · | ✓ | ✓ | · | · |
| Gestor(a) Imobiliário | · | · | · | · | · | · | · | · | · | · | · | ✓ | ✓ | · | · |


### Ecrãs de morada fixa corrigidos a 14-15/11/2026 (LF-100898, parte A)

Medidos a 15/11/2026 na staging `lf-staging-authz` (main `a824dfb6b`), um GET por
papel; entram na matriz acima (`WEEKEND_PAGES` em `e2e/smoke/access.ts`). Os
outros papéis são recusados com redirect para `/pagina-inicial`, excepto onde se diz.

| Caminho | Abre (smoke) | Recusa |
|---|---|---|
| `/academia/{turmas,documentos,quizzes,rascunhos,calendario}/criar` | CEO, SuperAdmin, Diretor(a) da Academia | todos os outros |
| `/academia/formador/{turmas,documentos,calendario}/criar` | Diretor(a) da Academia, Formador(a) | todos os outros |
| `/academia/formador/{quizzes,rascunhos}/criar` | CEO, SuperAdmin, Diretor(a) da Academia, Formador(a) | todos os outros |
| `/admin/manual/criar`, `/admin/noticias/criar` | CEO, SuperAdmin, Diretor(a) de Operações, Diretor(a) de Marketing | todos os outros |
| `/admin/tickets` | CEO, SuperAdmin | todos os outros |
| `/comissoes/a-guardar` | CEO, Diretora Financeira | todos os outros |
| `/comissoes/painel` | CEO, Coordenador(a) Nacional, Coordenador(a), Norte, Sul, Diretora Financeira | todos os outros |
| `/whatsapp/por-associar` | CEO, Gestor(a) de Crédito | todos os outros |
| `/equipa/criar` | CEO, Diretor(a) de Operações, Coordenador(a) Nacional, Diretora Financeira, Coordenadora Administrativa | não medido aqui (a forma varia: 403 ou `/painel`); Gestor de Equipa de Crédito, DE e DDJ já em `refused` |
| `/pagamentos/meus-recibos`, `/tickets` | todos os papéis com sessão | — |

Já cobertos antes (ficam como estão): `/admin/manual` (`SETTINGS_OPEN`),
`/academia/formacao` (Formando, `allowed`), `/academia/contrato` (Formando,
`HOMEPAGE_EXTRA`). Deixado de fora: `/proposta/rascunhos` (redirecciona para
`/proposta/sector-de-negocio` em todos os papéis) e `/comissoes/ultima` (muda no #1146).

## Não coberto (ainda)

- Validação de documentos e avanço normal de etapa num processo: o RGPD só se
  aceita na página pública com o token que vai no email ao cliente (a UI do
  processo não o mostra); o registo manual de RGPD (PR #94) não está em main.
  Coberto: o portão RGPD recusa avançar, e fechar (Descontinuado) grava.
- Emissão de seguros além de acidentes pessoais (saúde, vida habitação, vida pleno) e a persistência da proposta emitida.
- Comissões: geração e publicação (escrevem dados financeiros).
- Mida (assistente) e voz.
