# Mida — mapa de capacidades

O que a Mida consegue **ler**, **fazer** e **não sabe** em cada domínio da
plataforma, e o que um utilizador de cada função lhe perguntaria de facto.

Estado: wave 8 (Setembro 2026). Código: `app/Services/Mida/MidaToolRegistry.php`.

A auditoria completa das **acções** (o que um utilizador faz, quem pode, que
controlador implementa, e o que a Mida deliberadamente não faz) vive em
[`docs/mida/ACTIONS.md`](ACTIONS.md).

---

## 1. Domínios × capacidade

Legenda: **Ler** = existe ferramenta de consulta · **Agir** = existe ferramenta de
escrita (com protocolo dry-run) · **—** = a Mida não tem ferramenta; encaminha
para o ecrã (o "mapa da plataforma" está no system prompt).

| Domínio | Ler | Agir | Ferramentas |
|---|---|---|---|
| Perfil do utilizador | ✅ | — | `get_current_user` |
| Processos de crédito (lista/detalhe) | ✅ | ✅ | `list_processes`, `get_process`, `add_process_note`, `update_process_priority`, `update_process_stage`, `assign_process` |
| Processos de crédito — **criar** | — | ✅ | `create_credit_process` (formulário em vários passos) |
| Processos de crédito — dados de financiamento, pendente, titular, gestora | ✅ | ✅ | `update_process_funding_details`, `update_process_pending_side`, `add_process_account_holder`, `update_process_credit_manager` |
| Pipeline de crédito (contagens) | ✅ | — | `get_process_pipeline_counts` |
| Documentos de um processo | ✅ | — | `get_process_documents_status` |
| FINE (Ficha de Informação Normalizada) | ✅ | — | `get_fine_summary` |
| Apólices (registo interno) | ✅ | ✅ | `list_policies`, `get_policy`, `cancel_policy`, `reactivate_policy` |
| Carteira Real Vida (cobrança / atraso / anulação) | ✅ | — | `get_policy_risk_counts`, `list_at_risk_policies`, `search_policy_holder` |
| Comissões | ✅ | — | `get_commission_summary`, `list_commission_months`, `list_commission_policies` |
| Carteira / desbloqueio (wallet) | ✅ | — | `get_wallet_status` |
| Dívida de cancelados / fundo de retenção | ✅ | — | `get_debt_and_retention` |
| Leads (CRM) | ✅ | ✅ | `list_leads`, `get_leads_pipeline_counts`, `add_lead_note`, `create_lead`, `update_lead_status`, `record_lead_contact_attempt`, `claim_lead`, `convert_lead` |
| Equipa / estrutura | ✅ | — | `list_team_members` |
| Produção (seguros + financiamento) | ✅ | — | `get_production_summary` |
| Academia — progresso | ✅ | — | `get_academy_progress` |
| Academia — calendário | ✅ | — | `list_upcoming_trainings` |
| Academia — os meus documentos, os meus testes, o meu contrato (LF-101025) | ✅ | — | `list_my_academy_documents`, `list_my_quizzes` (formando, como as suas páginas; nunca perguntas nem respostas), `get_my_consultant_contract` (formando; convertido só em leitura) |
| Academia — formador: painel (turmas, formandos, testes) e perguntas dos formandos nos vídeos (LF-101025) | ✅ | — | `get_trainer_dashboard`, `list_video_questions` (Formador, Diretor da Academia, CEO, Admin, como as rotas; responder é na página) |
| Academia — gestão: painel, turmas, formandos (LF-101025) | ✅ | — | `get_academy_overview`, `list_academy_classes`, `list_academy_trainees` (os papéis de leitura da Academia, como as rotas; formandos só com nome, estado e data) |
| Notificações | ✅ | ✅ | `list_notifications`, `mark_notification_read` |
| Condições dos produtos (IPC/CG Real Vida) | ✅ | — | `search_product_docs` |
| Manual do utilizador | ✅ | — | `search_user_manual` |
| Simuladores (VP / VH / Saúde / AP) | — | — | dependem de APIs externas da Real Vida com estado de sessão; encaminhar para `/simular` |
| Ranking | — | — | a ordenação depende de rollups de estrutura por data (`RankingController::orgMaps`); replicar arriscaria números divergentes |
| Clientes / titulares (PII) | parcial | — | só via `search_policy_holder` (nome, NIF, apólice do snapshot RVS). Não há pesquisa de titulares/pessoas — os dados de saúde, CC e morada nunca saem por ferramenta |
| Propostas de seguro / emissão | — | — | fluxo de wizard com estado de sessão **e dados de saúde**; encaminhar para `/propostas` (ver ACTIONS.md §5) |
| Imobiliário | — | — | sem ferramenta |
| Pagamentos / salários / vouchers | — | — | sem ferramenta |
| Definições, staff, organograma (escrita) | — | — | deliberadamente fora: são acções administrativas |

---

## 2. Âmbito por função (quem vê o quê)

As ferramentas replicam **exactamente** o âmbito dos controladores. Quando a regra
era ambígua, escolheu-se o âmbito mais estreito (assinalado com ⚠).

| Domínio | Vê tudo | Vê a estrutura | Só o próprio |
|---|---|---|---|
| Comissões, carteira, dívida | CEO, FinancialDirector | *ninguém* — não existe âmbito de equipa em comissões | todos os restantes, **e só meses publicados** |
| Carteira Real Vida (RVS) | CEO, FinancialDirector | próprio + `getTeamMembers()` | consultores (requer `can_access_insurance`) |
| Processos de crédito | CreditManager, CEO, OperationsDirector, FinancialDirector | funções de equipa | Consultant, AdministrativeCoordinator (criador ou responsável) |
| FINE | CreditManager, CEO, OperationsDirector, FinancialDirector | — | ⚠ CreditTeamManager foi **excluída**: o âmbito dela na UI é por processo atribuído (`assertBankManagerProcessScope`) e não é reproduzível numa ferramenta |
| Leads | CEO, AdministrativeCoordinator, Coordinator, NationalCoordinator, OperationsDirector, FinancialDirector, MarketingDirector, CreditManager | gestores: `getAllSubordinates()` + próprio | Consultant, Trainee, RealEstateAgent — mais o Centro de Leads (leads por atribuir são visíveis a todos, mas **não anotáveis**) |
| Equipa | — | funções com estrutura (`TEAM_ROLES`) | as restantes não recebem a ferramenta |
| Academia | — | — | só o próprio (formando ou formador). ⚠ os calendários de gestão da Academia têm gate próprio e não foram expostos |
| Notificações | — | — | sempre só as próprias |

---

## 3. O que cada função perguntaria (e a ferramenta que responde)

**Consultor**
- "Quanto ganhei de comissões em Julho?" → `get_commission_summary`
- "Quais as apólices que entraram nessa comissão?" → `list_commission_policies`
- "Quanto falta para desbloquear a minha carteira?" → `get_wallet_status`
- "Quantas apólices minhas estão em atraso?" → `get_policy_risk_counts`
- "Mostra-me as piores, com mais de 90 dias" → `list_at_risk_policies` (`priority=very_high`)
- "O cliente Maria Silva tem alguma apólice com problemas?" → `search_policy_holder`
- "Que leads tenho por contactar?" → `list_leads` (`status=novo`)
- "Regista que liguei ao João e ficou de pensar" → `add_lead_note` (dry-run → confirmação)
- "Quanto produzi este mês?" → `get_production_summary`
- "Quanto devo de cancelados?" → `get_debt_and_retention`
- "Regista uma lead nova: João Pinto, 912345678, quer financiamento" → `create_lead`
- "Liguei-lhe e não atendeu" → `record_lead_contact_attempt`
- "Marca essa lead como perdida" → `update_lead_status`
- "Apanha-me essa lead do centro" → `claim_lead`
- "Converte a lead do João em processo" → `convert_lead`

**Diretor de Equipa / DDJ**
- "Quem tenho na minha equipa e quem já desbloqueou a carteira?" → `list_team_members`
- "Qual foi a produção da minha estrutura este ano?" → `get_production_summary` (`scope=team`)
- "Como está a carteira em cobrança da equipa?" → `get_policy_risk_counts`
- "Quanto ganhei em Maio?" → `get_commission_summary` *(as comissões dos membros da equipa **não** são acessíveis — a UI também não as mostra)*

**Gestor(a) de Crédito / CreditManager**
- "Como está o meu pipeline?" → `get_process_pipeline_counts`
- "O que falta ao processo 1234?" → `get_process_documents_status`
- "Resume-me as FINE do processo 1234" → `get_fine_summary`
- "Marca o processo 1234 como Documentos em validação" → `update_process_stage` (dry-run)
- "Passa o processo 1234 para a Ana" → `assign_process`
- "Cria-me um processo para a Maria Silva, 150 mil" → `create_credit_process` (pede os campos em falta um a um → dry-run → confirmação)
- "Põe o 1234 pendente do banco" → `update_process_pending_side`
- "Muda o tipo para Transferência no processo 1234" → `update_process_funding_details`
- "Acrescenta a mulher dele como 2.º titular" → `add_process_account_holder` (avisa do email RGPD)

**CEO / Diretor Financeiro**
- "Como está a comissão do agente X em Abril?" → `get_commission_summary` (`user_id`)
- "Que meses de comissão tem o agente X?" → `list_commission_months`
- "Quantas apólices tem a empresa em processo de anulação?" → `get_policy_risk_counts`
- "Qual a dívida de cancelados do agente X?" → `get_debt_and_retention`

**Formando (Trainee)**
- "Onde vou no meu percurso de formação?" → `get_academy_progress`
- "Que testes tenho para fazer?" / "Que nota tive no teste do módulo 1?" → `list_my_quizzes`
- "Onde está o manual do formando?" → `list_my_academy_documents`
- "O meu contrato já foi validado?" → `get_my_consultant_contract`
- "Tenho perguntas dos formandos por responder?" → `list_video_questions`
- "Quantas turmas tenho a decorrer?" → `get_trainer_dashboard`
- "Quantas candidaturas estão pendentes na Academia?" → `get_academy_overview`
- "Quem concluiu a formação?" → `list_academy_trainees` (status=completed)
- "Quando é a minha próxima sessão?" → `list_upcoming_trainings`

**Coordenador Administrativo**
- "Cancela a apólice 123456" → `cancel_policy` (dry-run)
- "Que leads estão no Centro de Leads?" → `list_leads`

---

## 4. Regras transversais

- **Nunca inventar números.** O system prompt (`MidaSystemPrompt::RULES`) proíbe
  estimativas: todo o valor apresentado tem de vir do resultado de uma ferramenta
  desta conversa.
- **Dizer quando não vê.** Quando uma ferramenta recusa por âmbito de função, ou
  devolve vazio por causa da publicação de comissões, a Mida explica o motivo em
  vez de responder "não há nada".
- **Escrita sempre com dry-run.** Ver `docs/mida/ADDING_TOOLS.md` §4.
- **Formulários pedidos a conta-gotas.** Uma acção com muitos campos devolve
  `missing_fields` com etiquetas em PT-PT; a Mida pergunta um campo de cada vez e
  **nunca inventa dados de cliente**. Ver `ADDING_TOOLS.md` §5.
- **A pré-visualização diz o que não se desfaz.** Emails ao cliente, pedidos de
  RGPD, processos que recuam de etapa e estados finais aparecem num campo
  `atenção`/`efeitos` que o system prompt manda ler antes de pedir confirmação.
- **Saídas pequenas.** Cada ferramenta tem `limit` com tecto e devolve
  `returned` + `total_matching`, para o modelo poder dizer honestamente quantos
  registos existem sem receber a tabela inteira.

## 5. Ambiguidades deixadas de fora de propósito

1. **CreditTeamManager e a FINE** — o âmbito é por processo atribuído; a
   ferramenta ficaria mais larga do que a UI. Excluída.
2. **Ranking** — `RankingController` sobrepõe `supervisions` a `users.supervisor_id`
   a uma data e esconde valores no sector de seguros; uma reimplementação
   divergiria dos números do ecrã.
3. **Pesquisa de clientes/pessoas** — não existe um modelo canónico de cliente
   (`Policyholder` / `InsuredPerson` / `AccountHolder`) e as tabelas contêm dados
   de saúde. Só se expõe o que o snapshot RVS já mostra ao utilizador.
4. **Comissões de equipa** — nenhum ecrã as mostra a um Diretor de Equipa; a
   ferramenta não abre essa porta.
5. **`Policy::current_payment_status`** — guarda o *pior* estado histórico; as
   contagens de risco usam o snapshot RVS, como o `AtRiskPolicyService`.

6. **Acções que ficaram por fazer por falta de leitura** — aprovar/devolver
   documentos e inscrever formandos numa turma exigem IDs (de documento, de
   turma, de formando) que nenhuma ferramenta de leitura devolve hoje. Primeiro
   as leituras, depois as escritas; ver `ACTIONS.md` §1 e §8.
7. **Nada sai para um terceiro por iniciativa de uma conversa** — envio de
   documentos aos bancos, emails em massa e relatórios ao cliente ficam no ecrã.
   As duas excepções (`create_credit_process` e `add_process_account_holder`)
   disparam o pedido de RGPD porque é isso que o próprio ecrã faz, e a
   pré-visualização diz-lo por palavras.
