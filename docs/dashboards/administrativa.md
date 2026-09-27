# Dashboard da Coordenadora Administrativa — número → definição → verificado

Referência do LF-1375 (decisões de 20/09/2026, aplicadas com o método do
LF-1390 — ver `docs/dashboards/consultor.md`): inventariar cada número,
escrever a definição (tabela · filtro · período), confirmar numa amostra da
base de dev e pôr a definição num tooltip «i» no próprio cartão.

Código: `app/Http/Controllers/DashboardController.php` (`analyse()`,
`contracts()` → `staffContracts()`, `production()`, `leads()`),
`resources/js/Components/Dashboard/{AdministrativeCoordinator,StaffContracts,Analyze,ProductionDashboard,Leads}.jsx`.
Os textos dos tooltips vivem em `HINTS` (StaffContracts.jsx, Analyze.jsx,
ProductionDashboard.jsx) e `KPI_HINTS` / `PROPOSAL_STAGE_HINTS` (Leads.jsx).

**Separadores** (depois deste PR): Contratos · Leads · Produção · Análise.
`/painel` aterra em Análise (`config/lf.php`, `role_reference`). Não existe
«Pessoal» (decisão 1), «Cobranças» (decisão 6) nem «Emissões na Real Vida»
(decisão 5); `/painel/cobrancas`, `/painel/equipa` e `/painel/pagamentos`
devolvem este papel ao início (Pagamentos respondia 200 com a barra de
separadores e um payload de zeros).

**Estas listas são apresentação, não autorização.** O grupo `/painel` não tem
middleware de papel: qualquer conta autenticada continua a conseguir pedir
`/painel/pagamentos` e ler o payload nas props do Inertia, e `production()`
não valida `?user_id=`. Acrescentar um papel a `CHARGES_HIDDEN_ROLES` /
`PAYMENTS_HIDDEN_ROLES` esconde uma área; não a protege. O guarda a sério —
middleware de papel no grupo `/painel` e autorização do `?user_id=` — é o
[[LF-100124]], já com PR #290 aberto (a revisão deste PR mediu o efeito:
props de pagamentos da empresa legíveis por um Consultor, e `?user_id=` a
devolver o nome e o email de outra pessoa).

**Verificação** (coluna «verificado»): recomputação independente em SQL
puro sobre a base de dev (dump de produção) a 21/09/2026, só contagens e
somas — nunca dados pessoais. Testes automáticos:
`tests/Feature/AdministrativeCoordinatorDashboardTest.php` (números,
redirecionamentos, ausência das Emissões) e
`tests/js/administrativeDashboardTooltips.test.mjs` (todos os cartões têm
tooltip; Pessoal/Cobranças/Emissões/Mediadores não se desenham).

Este papel vê **toda a empresa**: nenhum número abaixo é filtrado pelo
utilizador.

## Separador Contratos (pessoas por cargo)

«Contratos» são os contratos de pessoal: quantas pessoas a empresa tem, por
cargo (decisão 4). Não conta apólices nem propostas. **Sem período** — é o
estado atual das contas.

| Número | Definição | Verificado (dev) | Observações |
|---|---|---|---|
| Pessoal ativo | `users` com pelo menos um cargo · sem o cargo «Inativo(a)» (é assim que a Gestão de Pessoal arquiva alguém: `StaffController::archive` → `syncRoles(['Inactive'])`) · sem `SuperAdmin` (conta técnica) · `COUNT(DISTINCT users.id)`. | sim — 396 (398 contas − 1 Inativo − 1 SuperAdmin) | Cada pessoa conta uma vez mesmo com dois cargos (0 casos em dev; 0 contas sem cargo). |
| Por cargo (um cartão por cargo) | `users` ⋈ `model_has_roles` ⋈ `roles` · **o mesmo filtro, aplicado à pessoa** (não à linha de cargo) · `COUNT(DISTINCT users.id)` por `roles.name` · rótulo = `roles.display_name` · ordem = `StaffController::ROLE_RANKS` (hierarquia). Cargos sem ninguém não aparecem. | sim — CEO 1 · Dir. Financeiro 1 · Dir. de Marketing 1 · Dir. da Academia 1 · Super Gestor de Crédito 1 · Coordenadora Administrativa 1 · Formador 1 · Gestor de Crédito 2 · DDJ 1 · DE 4 · Consultor 377 · Formando 5 (soma 396 = Pessoal ativo) | Os três números usam **uma só regra**: antes os cartões filtravam a linha de cargo, o total filtrava a pessoa e «Arquivados» contava um cargo — uma conta «Consultor + Inativo(a)» aparecia no cartão de Consultor e em Arquivados e faltava ao total. Hoje ninguém tem dois cargos, mas [[LF-313]] é exatamente sobre isso. Com dois cargos **ativos** a pessoa conta nos dois cartões e uma vez no total (o tooltip diz-o). Cruzado com a enumeração de cargos dos Registos Internos: 396, cargo a cargo. |
| Arquivados | `users` com o cargo «Inativo(a)» · `COUNT`. | sim — 1 | Não entra em nenhum dos outros números. |
| ~~Mediadores~~ | **Retirado.** Nada nos dados diz quem é mediador de seguros: `agent_code` (código de agente Real Vida) existe em 391 das 398 contas, incluindo CEO, Financeira e a própria Administrativa; `is_interno` marca só 4 contas internas. | — | Pergunta de produto (abaixo). |
| ~~Emissões na Real Vida Seguros~~ | **Retirado** deste separador (decisão 5; fica no CEO — LF-1392). | — | |

## Separador Leads

Igual ao do consultor (`docs/dashboards/consultor.md`, «Separador Leads»),
com a diferença de âmbito: `leadsScopeIds()` devolve `null` para este papel,
por isso conta **todas as leads da empresa** (o mesmo âmbito do CRM de leads
para ela). Sem alterações neste PR; os tooltips já existiam (LF-1390).

## Separador Produção (toda a empresa, seguros + financiamentos)

Era o separador «Equipa» (`dashboard.team`): os subordinados diretos da
utilizadora — ela não tem nenhum, logo um carrossel vazio sobre zeros, com
seguros por defeito. Passa a ser o separador **Produção** da empresa
(`dashboard.production`, o mesmo da Direção Financeira), com os dois
negócios um a seguir ao outro (decisão 3). Não há um «total» único porque a
API de seguros não são euros: «total» = os dois negócios.

| Número | Definição | Verificado (dev, 2026) | Observações |
|---|---|---|---|
| Total {ano} · Seguros | Soma dos 12 meses do gráfico anual de seguros (abaixo). Calculado no ecrã a partir da série. | sim — 45 848,39 API | |
| Total {ano} · Financiamentos | Soma dos 12 meses do gráfico anual de financiamentos. | sim — 2 498 189,34 € (12 escrituras) | |
| Produção anual · Seguros | `policies` · `policy_status_id = active` · `cancel_date IS NULL` · `YEAR(start_date) = ano escolhido` (seletor; defeito = ano atual) · `SUM(base_api + complementary_api)` por `MONTH(start_date)`. | sim — jan 7 211,40 · fev 1 367,40 · mar 5 467,54 · abr 5 424,39 · mai 5 065,69 · jun 4 165,28 · jul 4 488,69 · ago 12 658,00 · set–dez 0 | Produção líquida de cancelamentos (regra das comissões), como no consultor. |
| Produção mensal · Seguros | idem · `YEAR/MONTH(start_date)` = mês escolhido · `SUM` por `DAY(start_date)`. | sim (mesma consulta, por dia; setembro = 0) | |
| Produção anual · Financiamentos | `fundings` · `YEAR(deed_date) = ano` · `SUM(deed_amount)` por `MONTH(deed_date)`. | sim — jan 380 000 · mar 283 500 · abr 133 278,81 · mai 653 300 · jul 534 110,56 · ago 513 999,97 · restantes 0 | Escrituras por registar não entram. **Corrigido**: os dois gráficos de financiamentos diziam «API»; passam a «€». |
| Produção mensal · Financiamentos | idem · por `DAY(deed_date)` no mês escolhido. | sim (setembro = 0) | |

`?user_id=` (ligação vinda de Carteiras) restringe tudo a uma pessoa; o
título e os tooltips passam a dizer «de <nome>».

## Separador Análise

| Número | Definição | Verificado (dev, 2026) | Observações |
|---|---|---|---|
| Cancelados (barras por mês) | `policies` · `cancel_date IS NOT NULL` · `YEAR(cancel_date) = ano atual` · `COUNT` por `MONTH(cancel_date)`. Sem seletor de ano. | sim — jan 20 · fev 36 · mar 26 · abr 15 · mai 8 · jun 10 · jul 0 · ago 20 · set 0 | **Corrigido**: o eixo tinha máximo fixo 30 — fevereiro (36) aparecia cortado. O seletor de datas ao lado do título não fazia nada e foi retirado. |
| Recuperados (barras por mês) | `policy_status_histories` · `status = reactivated` · `YEAR(effective_date) = ano atual` · `COUNT` por `MONTH(effective_date)`. Uma linha por reativação (`PolicyReactivationService`: ação manual na apólice e sincronização de estados Real Vida). | sim — 0 em todos os meses (0 reativações registadas até hoje; 142 histórias, todas `cancelled`) | **Corrigido**: contava apólices **novas** sem cancelamento por mês de início (15, 7, 18, 10, 15, 10, 15, 2 …) sob o título «Recuperados». O componente é partilhado, por isso **o número também muda na Análise do CEO** (~92/ano → 0). Enquanto não houver reativações registadas o cartão diz porquê, em vez de mostrar um zero seco. As 142 histórias da base são todas `cancelled`: o importador mensal de recibos desfaz cancelamentos falsos **sem escrever histórico** e `PolicyReactivationService` carimba a data de registo, não a do evento — [[LF-100262]]. Ver pergunta de produto 1. |
| Cancelados do Mês (4 anéis) | Mesma consulta de Cancelados · mês atual · blocos de dias 1–7, 8–14, 15–21, **22–fim do mês**. Anel = parte do total do mês. | sim — 0/0/0/0 em setembro | **Corrigido**: o 4.º bloco parava no dia 28 (`min(28, dias)`): os dias 29–31 não contavam em lado nenhum. O anel assumia máximo 10 (valor 12 dava uma fatia negativa) — passa a ser a fração do mês. O seletor de mês ao lado do título não fazia nada e foi retirado. |
| Recuperados do Mês (4 anéis) | Mesma consulta de Recuperados · mês atual · mesmos blocos. | sim — 0/0/0/0 | |
| ~~Emissões na Real Vida Seguros~~ | **Retirado** deste papel (decisão 5): o controlador não envia os três números e o componente não os desenha. No CEO continua igual. | — | |

## Correções neste PR (além das seis decisões)

1. «Recuperados» passa a contar reativações (era «apólices novas»).
2. 4.ª semana do mês vai até ao último dia (os dias 29–31 não contavam).
3. Eixo dos gráficos «Cancelados»/«Recuperados» sem máximo fixo (cortava em 30).
4. Anéis semanais proporcionais ao mês (o máximo fixo 10 dava fatias negativas).
5. `/painel/pagamentos` deixa de responder com uma página vazia a este papel.
6. Seletores de data/mês inertes nos gráficos da Análise retirados
   (`Chart2`/`WeeklyDoughnutChart` só os desenham quando há handler — em
   Pagamentos, Total e Marketing também não havia nenhum).
7. Gráficos de financiamentos em «€» (diziam «API»); títulos «Produção
   anual/mensal · Seguros/Financiamentos» + «Toda a empresa» (diziam «Produção
   Pessoal» num separador da empresa inteira); linha de totais do ano.
8. Estes três últimos pontos tocam o mesmo componente que o CEO e a
   Financeira veem em Produção/Análise — mesmos dados, só rótulos e tooltips.

## Perguntas de produto (não alteradas)

1. **Recuperados**: passou a «reativações» (0 até hoje em dev). Querem
   também um gráfico de «Apólices novas» (o que o antigo mostrava), ou chega
   a produção do separador Produção?
2. **Mediadores**: que definição? (agentes com estatuto de mediador ASF?
   consultores com código de agente? só os cargos comerciais?) Sem uma
   coluna que o diga, o bloco fica de fora.
3. **Pessoal ativo**: deve contar Formandos (5) e a conta da própria
   Administrativa? Hoje conta todos os cargos exceto «Inativo(a)» e a conta
   técnica.
4. **Análise sem seletor de ano**: os gráficos são sempre do ano civil em
   curso. Querem escolher o ano (como em Produção)?
5. **Cancelados**: por `cancel_date` (campo da importação mensal Real Vida)
   e não pelo histórico de estados (142 vs 135 em 2026) — a mesma regra do
   consultor. Confirmar.
