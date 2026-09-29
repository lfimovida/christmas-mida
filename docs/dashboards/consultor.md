# Dashboard do Consultor — número → definição → verificado

Referência do LF-1390 (20/09/2026). É o método-base para os restantes papéis
(LF-1391 DE/DDJ, LF-1374 Coordenador Nacional, LF-1375 Administrativa,
LF-1376 Financeira, LF-1378 CEO): inventariar cada número, escrever a
definição (tabela · filtro · período), confirmar numa amostra da base de dev e
pôr a definição num tooltip «i» no próprio cartão.

Código: `app/Http/Controllers/DashboardController.php` (`index()`, `leads()`,
`charges()`), `app/Services/Reminders/AtRiskPolicyService.php`,
`resources/js/Components/Dashboard/{Consultant,Personal,Leads,CollectionsPanel}.jsx`.
Os textos dos tooltips vivem em `HINTS` (Personal.jsx), `KPI_HINTS` /
`PROPOSAL_STAGE_HINTS` (Leads.jsx) e `SUMMARY_HINTS` / `STAGE_HINTS` /
`SECTION_HINTS` (CollectionsPanel.jsx).

**Verificação** (coluna «verificado»): recomputação independente em SQL puro
sobre a base de dev (dump de produção), para dois consultores com produção em
2026 (ids 54 e 136), comparada com o que o controlador devolve ao mesmo
utilizador — no mês atual e em «Desde sempre». Só se transcreveram contagens e
somas; nunca dados pessoais. Testes automáticos:
`tests/Feature/ConsultantDashboardNumbersTest.php` (números) e
`tests/js/consultantDashboardTooltips.test.mjs` (todos os cartões têm tooltip).

Convenções: **período por defeito** = mês atual (`applyDateRange`); «Desde
sempre» (`period=all`) retira o limite; cada bloco tem o seu seletor de datas
que prevalece. **Atribuição de crédito** = `assigned_id ?? creator_id`
(responsável, ou quem submeteu quando ninguém foi atribuído) — a mesma regra
das páginas de processos. **Atribuição de seguros** = `policies.user_id` /
`proposals.creator_id`.

## Separador Pessoal

| Número | Definição (tabela · filtro · data · período) | Verificado | Observações |
|---|---|---|---|
| Carteira pessoal (barra API) | `policies` do utilizador · `cancel_date IS NULL` · `start_date >= users.unlock_start_date` (se definida) · **sem período** · `SUM(base_api + complementary_api)`. Limiar: `CommissionSetting::getWalletUnlockThreshold('Consultant', user)` — 20 000 por defeito, `users.wallet_personal_unlock_threshold` prevalece. Estado: `users.wallet_unlocked`. | sim — 54: 42 847,42 (desbloqueada) · 136: 2 828,28 (de 8 671,89 sem o corte da `unlock_start_date`) | A barra é acumulada sem limite, mas o desbloqueio é decidido na geração de comissões sobre 12 meses a partir de `unlock_start_date` → pode estar cheia e a carteira por desbloquear (já assinalado no código). Não filtra por `policy_status_id` (os contadores «Ativas» filtram); na base de dev não há apólices com estado «Cancelada» sem `cancel_date`, e o ecrã de cancelamento manual escreve sempre os dois campos, por isso não diverge. |
| Meta de financiamentos (barra €) | `fundings` do utilizador (`user_id`) · **12 meses móveis**: `deed_date >= DashboardController::fundingTargetWindowStart()` = o dia seguinte à data de hoje há um ano (a 29/09/2026 conta desde 30/09/2025), sem limite superior · `SUM(deed_amount)`. Meta: `getFundingAnnualTarget(role)` (375 000 por defeito), lida como meta para 12 meses. | sim — 54: 133 500 · 136: 208 139,37 (iguais com ano civil ou 12 meses móveis: a escritura mais antiga é de 2026-01-08) | Era a soma de todas as escrituras de sempre; o PR #338 limitou-a ao ano civil e o André decidiu a 21/09/2026 (LF-1390) que a meta é medida sobre **12 meses móveis**: cada escritura conta durante um ano a partir da sua data, por isso em setembro ainda contam as de novembro do ano anterior e a barra não volta a zero em janeiro. Legenda: «meta … dos últimos 12 meses»; o tooltip mostra a data de início da janela (`resultados.funding.from`). É o mesmo cálculo no Pessoal de todos os papéis que chegam a este dashboard (Consultor, DE, DDJ, Coordenador, Coordenador Nacional, CEO e os restantes que não são redirecionados para outro separador). |
| Apólices · Ativas | `policies` · `user_id` · `policy_status_id = active` · `cancel_date IS NULL` · por `start_date` · período. | sim — 54: 0 / 74 · 136: 0 / 21 (mês / desde sempre) | «Mais >>» abre a lista já filtrada ao estado e ao período. |
| Apólices · Canceladas | `policies` · `user_id` · `cancel_date IS NOT NULL` · por `cancel_date` · período. | sim — 54: 0 / 5 · 136: 0 / 2 | Deliberadamente por `cancel_date` e não por estado: a importação mensal Real Vida só escreve a data (72 das 1 388 apólices de dev estão «Ativa» com `cancel_date`). Por estado seriam 2 e 1. |
| Propostas · Recusadas | `proposals` · `creator_id` · `business_sector = insurances` · `proposal_status = insurance-refused` · por `created_at` · período. | sim — 0 / 0 nos dois (as 95 propostas de seguro de dev estão «Aprovada») | Propostas de seguro «Cancelada» (`insurance-cancelled`) não contam em lado nenhum — ver perguntas. |
| Propostas · Pendentes | idem · `proposal_status` em `ProposalStatus::insurancePendingIds()` = slugs `insurance-pending%` (validação, aceitação, pagamento, elementos, motivos médicos, motivos genéricos — 6 estados). | sim — 0 / 0 | O tooltip antigo omitia «motivos genéricos»; corrigido. |
| Escrituras · Efetuadas | `fundings` · `user_id` · por `deed_date` · período · `COUNT`. | sim — 54: 0 / 1 · 136: 0 / 2 | Só existe `Funding` quando a Direção Financeira regista a escritura em /financeira/escriturados. Sem link (nenhuma lista mostra o mesmo conjunto). Em dev há 1 `Funding` cujo processo não está em «Escriturado» — ver perguntas. |
| Escrituras · Por registar | `proposals` de crédito atribuídos · `stage = Escriturado` · sem `Funding` (`id NOT IN fundings.proposal_id`) · por `escriturado_at` · período. | sim — 54: 0 / 0 · 136: 1 / 1 | Efetuadas + Por registar = Escriturados (136: 2 + 1 = 3 ✓). Link só para CEO/Financeira. |
| Escrituras · Agendadas | `proposals` de crédito atribuídos · `stage = Escrituras Agendada` · por `created_at` · período (seletor «Escrituras»). | sim — 54: 0 / 0 · 136: 0 / 1 | Subconjunto de «Pendentes» da Intermediação (dito no tooltip). |
| Intermediação · Escriturados | `proposals` de crédito atribuídos · `stage = Escriturado` · por `created_at` · período (seletor «Intermediação»). | sim — 54: 0 / 1 · 136: 0 / 3 | Inclui os «por registar». |
| Intermediação · Descontinuados / Cancelados / RGPD recusado | idem, `stage` = `Descontinuado` / `Cancelado` / `Recusado RGPD`. | sim — 54: 3 / 0 / 1 · 136: 7 / 0 / 2 (desde sempre) | Lê `stage`, não `proposal_status_id` (134 dos 157 processos de crédito de dev estão parados em `funding-pending-validation`). |
| Intermediação · Pendentes | idem, `stage NOT IN (Escriturado, Descontinuado, Cancelado, Recusado RGPD)` ou `stage IS NULL`. | sim — 54: 2 (Crédito Aprovado + Documentos Aprovados) · 136: 1 (Escrituras Agendada) | Escriturados + Descontinuados + Cancelados + RGPD + Pendentes = todos os processos atribuídos. |
| Produção · Seguros (gráfico) | `policies` · `user_id` · `policy_status_id = active` · `cancel_date IS NULL` · `YEAR(start_date) = ano escolhido` · `SUM(API)` por `MONTH(start_date)`. | sim — 54: fev 508,08 … jul 292,20 · 136: mai 137,52 · jun 780,80 · jul 1 909,96 | Produção **líquida de cancelamentos**: uma apólice cancelada sai do mês em que começou. É a regra das comissões e do ranking. |
| Produção · Financiamentos (gráfico) | `fundings` · `user_id` · `YEAR(deed_date) = ano` · `SUM(deed_amount)` por `MONTH(deed_date)`. | sim — 54: mar 133 500 · 136: abr 133 278,81 · jul 74 860,56 | Escrituras por registar não entram. |
| Top 3 Seguros / Financiamentos | `users` com papel Consultant (o nível do observador) · join `policies` (ativas, sem `cancel_date`, `start_date` no **mês anterior**) / `fundings` (`deed_date` no mês anterior) · `SUM` · top 3. | sim (definição lida; não recomputado — não é um número do próprio utilizador) | Seguros: mostra só nomes e posição (valores de API de terceiros não se expõem, como no ranking). Já tinha tooltip. |
| Navegar por objetivo | Atalhos, não números. | — | Sem tooltip por desenho. |

## Separador Leads

Todos os cartões: `leads` · (`owner_id` = eu OU `assigned_consultant_id` = eu)
· `interest` = filtro (vazio = todos) · `created_at` no mês/ano escolhido (por
defeito o mês atual; «Ano inteiro» = 1 jan–31 dez).

| Número | Definição | Verificado | Observações |
|---|---|---|---|
| Total de Leads | `COUNT(*)` no âmbito acima, todos os estados. | sim — 0 nos dois (as 2 leads de dev estão na pool sem dono) + teste com fixtures (7) | |
| Leads Novas (sem 1º contacto) | `status = novo` · `first_attempt_at IS NULL` · `attempt_count = 0`. | sim (teste) | |
| Leads em Tratamento | `status IN (contactado, qualificado, proposta)` OU (`status = novo` e já com tentativa). | sim (teste) | Novas + Tratamento + Convertidas + Perdidas = Total. |
| Leads Convertidas | `status = ganho`. | sim (teste) | Taxa de conversão = Convertidas ÷ Total, no texto explicativo. |
| Funil de Leads (6 cartões) | `COUNT` por `status` atual. | sim (teste) | Estado atual, não histórico. |
| Funil de Propostas (6 cartões) | `proposals` · `creator_id` no âmbito · setor escolhido · `created_at` no período · por `proposal_status` (`LEAD_FUNNEL` no controlador). | sim — 54: 13/13/0/0/0/13 · 136: 9/9/0/0/0/9 (seguros) | **Herança**: etapas não exclusivas, dois pares são a mesma consulta, e em crédito lê `proposal_status_id`, que não é mantido (o tooltip diz isto). Ver perguntas. |

## Separador Cobranças

Todos os cartões: `rvs_snapshot_receipts` (última sincronização Real Vida;
cada sincronismo substitui os dados) · `owner_user_id` = eu
(`AtRiskPolicyService::scopeFor` — um consultor só vê a sua carteira; recibos
sem consultor atribuído são invisíveis para ele) · **sem período**.

| Número | Definição | Verificado | Observações |
|---|---|---|---|
| Resumo · 5 quadros (Em cobrança, Atraso de Pagamento, Processo de Anulação, Cobrados, Anulados) | por `report` (`in_collection`, `overdue`, `pending_cancellation`, `paid`, `cancelled`): Apólices = `COUNT(DISTINCT policy_number)`, Recibos = `COUNT(*)`, Valor = `SUM(premium_total)`. | sim — 54: 70/98/4 966,73 · 1/2/83,96 · 0 · 69/70/3 611,83 · 1/1/41,49 · 136: 17/23/887,83 · 1/2/250,32 · 1/2/24,64 · 16/16/687,96 · 0 | A mesma apólice pode estar em mais do que um relatório. |
| Por Prioridade (4) | `report = overdue` · `MAX(days_overdue)` por `policy_number` · Baixa 1–30 · Média 31–60 · Alta 61–90 · Muito Alta > 90. | sim — 54 e 136: Baixa 1 | Só o relatório de atraso tem dias; cada apólice conta numa só prioridade. |
| Por Etapa (5 círculos) | O `policies` de cada quadro do Resumo, na ordem do ciclo (Em cobrança → Atraso → Aviso de Anulação → Apólice Cancelada → Cobrados). | sim (iguais ao Resumo) | Não é funil; «Recuperadas» do XD não existe nos dados (sem histórico). |
| Concluídas (2) | Atalhos para as listas «Atraso de pagamento» e «Recibos anulados». Sem número. | — | Tooltip diz onde está o número. |
| «Atualizado a …» | `MAX(updated_at)` dos relatórios. | sim | Botão «Sincronizar» só para CEO/Financeira. |

## Correções neste PR

1. **Meta de financiamentos**: soma limitada ao ano civil em curso (era desde
   sempre contra uma meta anual). Nenhum número muda hoje (não há escrituras
   antes de 2026); a legenda passa a dizer «meta anual». **Substituído** pela
   decisão do André de 21/09/2026: 12 meses móveis (ver a tabela acima).
2. Tooltip de «Pendentes» (seguros) passou a listar os 6 estados (faltava
   «motivos genéricos»).
3. Todos os cartões e gráficos dos três separadores têm tooltip; os antigos
   passaram a dizer também de quem é o número e o período por defeito.

## Perguntas de produto

1. **Meta de financiamentos**: ano civil ou 12 meses móveis? **Decidido** pelo
   André a 21/09/2026: 12 meses móveis (implementado, LF-1390).
2. **Barra da carteira**: deve continuar acumulada sem limite, ou passar à
   janela de 12 meses desde `unlock_start_date` que decide o desbloqueio? (Só
   então a legenda pode voltar a perguntar «quanto falta».)
3. **Propostas de seguro «Cancelada»** (`insurance-cancelled`) não aparecem em
   nenhum contador (Recusadas só conta `insurance-refused`). Juntar a
   «Recusadas», cartão próprio, ou ficar assim? (0 casos em dev.)
4. **Funil de Propostas** (Leads): as etapas descrevem recrutamento
   («Inscreveram-se na L&F»), dois pares são a mesma consulta e em crédito lê
   um estado que já não é mantido. Manter, redefinir ou retirar?
5. **1 escritura registada** em dev pertence a um processo que não está em
   «Escriturado» — conta em «Efetuadas» e no gráfico, não em «Escriturados».
   Corrigir o dado, ou o registo deve mover o processo para «Escriturado»?
6. **Produção líquida**: apólices canceladas saem do mês em que começaram (é a
   regra das comissões). Confirmar que é isso que a L&F quer ver no gráfico.
7. **Top 3** compara com todos os consultores da rede; confirmar se deve ser
   nacional ou por estrutura.
