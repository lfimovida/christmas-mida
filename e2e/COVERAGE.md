# Cobertura E2E

Última actualização: 27/09/2026 (main `ccf67d2b5`, staging `lf-staging-authz`).

## Metodologia

- **Smoke**: a página abre com 200, fica na morada (ou na morada de destino
  esperada), desenha um componente Inertia e não tem erros de consola,
  excepções nem 4xx/5xx da própria origem (ruído conhecido em
  `KNOWN_NOISE`, com id).
- **Recusa**: o papel é recusado — 403/404 ou redireccionado para fora — e a
  resposta não é 5xx nem um ecrã vazio.
- **Coerência**: todos os links internos da página inicial de cada papel estão
  na matriz (`e2e/smoke/access.ts`) ou em `IGNORED_HOME_LINKS` com razão.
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

## Público → Centro de Leads (staging)

| Fluxo | Spec | Verificação |
|---|---|---|
| Microsite do Consultor → lead no cesto do Consultor («Leads da Microsite») | `regression/rede/microsite-lead.spec.ts` | Consultor encontra a lead; Gestora de Crédito apaga-a; detalhe → 404 |
| `/financiamento` → lead | `regression/escritorio/public-leads.spec.ts` | Gestora de Crédito encontra-a pelo nome e email; apaga-a |
| `/simular-credito` → «Quero que um gestor me contacte» → lead | `regression/escritorio/public-leads.spec.ts` | idem; saltado se o simulador estiver desligado nas Definições |
| Simulador de seguros → modal de contacto → lead | — | não coberto: no DEV avisaria pessoas reais; na staging a seguradora falha (D4) |

## Autenticação (projecto `auth-tests`, staging)

| Fluxo | Spec |
|---|---|
| login válido, password errada, conta inactiva recusada | `regression/auth/login.spec.ts` |
| teclado: Tab email → password, Enter submete | `regression/auth/login.spec.ts` |
| logout pelo menu da conta; a sessão acaba | `regression/auth/login.spec.ts` |
| recuperar password (conta existente) e link «Esqueci a minha password» | `regression/auth/login.spec.ts` |
| três cliques com o servidor lento = um pedido | `regression/auth/login.spec.ts` |

## Fluxos do backoffice (staging)

| Papel | Fluxo | Spec |
|---|---|---|
| Consultor | Centro de Leads: criar → recarregar → detalhe → apagar (Gestora de Crédito) → 404 | `regression/rede/leads-centre.spec.ts` |
| Consultor | processo de crédito pelo assistente de propostas + Cartão de Cidadão; persiste depois de recarregar | `regression/rede/credit-process.spec.ts` |
| DE | separador EQUIPA do painel lista a equipa; não inclui o Consultor de outro ramo; /equipa | `regression/rede/team-dashboard.spec.ts` |
| DDJ | a equipa inclui o Consultor; a pesquisa encontra-o | `regression/rede/team-dashboard.spec.ts` |
| Coordenadora Administrativa | Consulta de Contratos: pesquisa o Consultor e abre a ficha | `regression/escritorio/office-flows.spec.ts` |
| Diretora Financeira | comissões por utilizador: a pesquisa filtra | `regression/escritorio/office-flows.spec.ts` |
| Diretor(a) da Academia | candidatos → detalhe; «Criar Candidato» | `regression/academia/academy-flows.spec.ts` |
| Formador(a) | turmas → «+ Criar Turma» | `regression/academia/academy-flows.spec.ts` |
| Agente Imobiliário | casas → «Criar Nova Casa»; processos de imobiliário | `regression/imobiliario/real-estate-flows.spec.ts` |

## Telemóvel (projecto `mobile`, 390×844, toque)

| O quê | Spec |
|---|---|
| `/inicio`, `/simular`, `/publico/simular/vida-pleno`, `/financiamento` sem scroll horizontal; CTA por toque; campos ≥ 16 px e tipos tel/email | `regression/mobile/public-mobile.spec.ts` |
| Consultor: `/pagina-inicial`, `/leads`, `/processos`, `/comissoes` sem scroll horizontal; menu da conta por toque; «+ Nova lead» | `regression/mobile/backoffice-mobile.spec.ts` |

## Matriz papel → caminhos (`e2e/smoke/access.ts`)

Cada caminho «Abre» é um teste de smoke; cada «Recusado» é um teste de
guarda; mais um teste de coerência por papel. «Conta medida: não» = não havia
conta desse papel na staging; os testes são saltados até haver.

### Grupo `direcao` (projecto `direcao-tests`)

| Papel | Conta medida | Abre (smoke) | Recusado |
|---|---|---|---|
| CEO (`CEO`) | **não** | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/leads` `/processos` `/equipa` `/comissoes` `/documentos` `/painel/consulta-contratos` `/comissoes/em-atraso` | `/registar` |
| SuperAdmin (`SuperAdmin`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/registar` `/admin/definicoes-comissoes` `/admin/documentos` `/academia/modulos` `/admin/vales` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/rvs/sincronizacao` `/comissoes/gerar` `/financeira/escriturados` `/processos` |
| Diretor(a) de Operações (`OperationsDirector`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/leads` `/processos` `/equipa` `/admin/documentos` `/academia/modulos` `/admin/vales` `/imobiliario/processos` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/financeira/escriturados` |
| Coordenador(a) Nacional (`NationalCoordinator`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/leads` `/processos` `/equipa` `/academia/modulos` `/imobiliario/processos` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/financeira/escriturados` `/admin/vales` |
| Coordenador(a) (`Coordinator`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/leads` `/processos` `/academia/modulos` `/imobiliario/processos` `/organograma` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/financeira/escriturados` `/admin/vales` |
| Coordenador(a) Norte (`NorthCoordinator`) | **não** | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` | `/registar` `/admin/definicoes-comissoes` |
| Coordenador(a) Sul (`SouthCoordinator`) | **não** | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` | `/registar` `/admin/definicoes-comissoes` |
| Diretor(a) de Marketing (`MarketingDirector`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/painel/leads` `/documentos` `/ranking` `/organograma` `/admin/noticias` `/admin/definicoes-email` `/admin/consentimentos-marketing` `/admin/conteudo-homepage` `/admin/imoveis` `/admin/imobiliario/definicoes` `/admin/imobiliario/estatisticas` `/simular` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/academia/modulos` `/financeira/escriturados` `/admin/vales` `/processos` `/imobiliario/processos` |

### Grupo `escritorio` (projecto `escritorio-tests`)

| Papel | Conta medida | Abre (smoke) | Recusado |
|---|---|---|---|
| Diretora Financeira (`FinancialDirector`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel/despesas` `/painel/pagamentos` `/painel/carteiras` `/comissoes/financeira` `/comissoes/gerar` `/comissoes/em-atraso` `/financeira/escriturados` `/financeira/pdeads-elegiveis` `/pagamentos/consultor` `/pagamentos/interno` `/proposta/revisao` `/imobiliario/processos` `/ranking` `/documentos` `/admin/vales` `/equipa` `/rvs/sincronizacao` `/lembretes/apolices-em-risco` `/admin/definicoes-comissoes` `/simular` | `/painel/consulta-contratos` `/registar` `/admin/documentos` `/academia/modulos` |
| Coordenadora Administrativa (`AdministrativeCoordinator`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel/analisar` `/simular` `/proposta/sector-de-negocio` `/proposta/revisao` `/processos` `/imobiliario/processos` `/equipa` `/documentos` `/admin/documentos` `/ranking` `/academia/candidatos` `/academia/modulos` `/painel/consulta-contratos` | `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/financeira/escriturados` |
| Gestor(a) de Crédito (`CreditManager`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel/credito` `/processos` `/bancos-mutuantes` `/ranking` `/documentos` `/simular` `/leads` `/painel→/painel/credito` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/academia/modulos` `/financeira/escriturados` `/admin/vales` `/imobiliario/processos` |
| Gestor(a) de Equipa de Crédito (`CreditTeamManager`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/processos` `/bancos-mutuantes` `/simular` `/comissoes` `/analise-performance/pessoal` `/equipa` `/ranking` `/documentos` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/academia/modulos` `/financeira/escriturados` `/admin/vales` `/imobiliario/processos` |

### Grupo `rede` (projecto `rede-tests`)

| Papel | Conta medida | Abre (smoke) | Recusado |
|---|---|---|---|
| Diretor de Equipa (DE) (`TeamDirector`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/simular` `/leads` `/proposta/sector-de-negocio` `/proposta/revisao` `/processos` `/imobiliario/processos` `/documentos` `/academia/candidatos` `/organograma` `/analise-performance/pessoal` `/ranking` `/comissoes` `/lembretes/aniversarios` `/lembretes/apolices-em-risco` `/acompanhamento-pos-formacao` `/equipa` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/academia/modulos` `/financeira/escriturados` `/admin/vales` |
| Diretor Distrital Júnior (DDJ) (`JuniorDistrictDirector`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/ranking` `/simular` `/leads` `/proposta/revisao` `/processos` `/imobiliario/processos` `/documentos` `/academia/candidatos` `/organograma` `/analise-performance/pessoal` `/comissoes` `/lembretes/aniversarios` `/lembretes/apolices-em-risco` `/acompanhamento-pos-formacao` `/equipa` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/academia/modulos` `/financeira/escriturados` `/admin/vales` |
| Consultor (`Consultant`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/painel` `/simular` `/simulacoes` `/leads` `/proposta/sector-de-negocio` `/proposta/revisao` `/processos` `/imobiliario/processos` `/analise-performance/pessoal` `/documentos` `/comissoes` `/ranking` `/lembretes/aniversarios` `/lembretes/apolices-em-risco` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/academia/modulos` `/financeira/escriturados` `/admin/vales` |
| Formando(a) (`Trainee`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/academia/meu-progresso` `/academia/formacao` `/academia/meus-quizzes` `/academia/meus-documentos` `/academia/meu-calendario` `/simular` `/painel` `/simulacoes` `/proposta/sector-de-negocio` `/proposta/revisao` `/processos` `/analise-performance/pessoal` `/comissoes` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/academia/modulos` `/financeira/escriturados` `/admin/vales` `/imobiliario/processos` |

### Grupo `academia` (projecto `academia-tests`)

| Papel | Conta medida | Abre (smoke) | Recusado |
|---|---|---|---|
| Diretor(a) da Academia (`AcademyDirector`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/academia/dashboard` `/academia/candidatos` `/academia/turmas` `/academia/formandos` `/academia/quizzes` `/academia/documentos` `/academia/calendario` `/academia/modulos` `/academia/formador/perguntas` `/acompanhamento-pos-formacao` `/simular` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/financeira/escriturados` `/admin/vales` `/processos` `/imobiliario/processos` |
| Formador(a) (`Trainer`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/academia/formador` `/academia/formador/turmas` `/academia/formador/formandos` `/academia/formador/quizzes` `/academia/formador/perguntas` `/academia/formador/calendario` `/academia/formador/documentos` `/academia/formador/modulos` `/simular` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/academia/modulos` `/financeira/escriturados` `/admin/vales` `/processos` `/imobiliario/processos` `/academia/dashboard` |

### Grupo `imobiliario` (projecto `imobiliario-tests`)

| Papel | Conta medida | Abre (smoke) | Recusado |
|---|---|---|---|
| Agente Imobiliário (`RealEstateAgent`) | sim | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` `/admin/imoveis` `/imobiliario/processos` `/simular` | `/painel/consulta-contratos` `/comissoes/em-atraso` `/registar` `/rvs/sincronizacao` `/admin/definicoes-comissoes` `/comissoes/gerar` `/admin/documentos` `/academia/modulos` `/financeira/escriturados` `/admin/vales` `/processos` |
| Gestor(a) Imobiliário (`RealEstateManager`) | **não** | `/pagina-inicial` `/manual` `/notificacoes` `/perfil` | `/registar` `/admin/definicoes-comissoes` |

A conta `Inactive` não tem sessão: o teste é o login recusado
(`regression/auth/login.spec.ts`).

## Não coberto (ainda)

- Aprovações e mudanças de etapa nos processos de crédito (dependem de RGPD
  assinado pelo cliente e de documentos validados).
- Emissão de propostas de seguros (assistente `/proposta/seguros/*`).
- Comissões: geração e publicação (escrevem dados financeiros).
- Mida (assistente) e voz.
- CEO, NorthCoordinator, SouthCoordinator, RealEstateManager: sem conta de teste na staging.
