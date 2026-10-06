# Dashboard da Diretora Financeira — número → definição → verificado

LF-1376, 21/09/2026. Segue o método do [consultor](consultor.md) (LF-1390):
inventariar cada número, escrever a definição (tabela · filtro · período),
confirmar numa amostra da base de dev e pôr a definição num ⓘ no próprio
cartão.

**Código:** `app/Http/Controllers/DashboardController.php`
(`index()`, `contracts()`, `payments()`, `expenses()`, `total()`, `charges()`,
`wallets()`, `production()`, `close()`),
`resources/js/Components/Dashboard/{FinancialDirectorDashboard,FinancialClose,Payments,ExpensesDashboard,TotalDashboard,ContractsDirectorFinancal,WalletsDashboard,CollectionsPanel,ProductionDashboard}.jsx`.
Os textos dos ⓘ vivem em `HINTS` no topo de cada componente.

**Verificação** (coluna «verificado»): agregados recalculados sobre a base de
**dev** (dump de produção), sempre contagens e somas — nunca nomes, NIF ou
e-mails. **Todos os números desta página são de dev, a 21/09/2026**, e não
batem certo com uma staging: cada staging é semeada de um dump saneado
diferente. Exemplo já observado — «Escriturados por marcar» dá **6 em 17** em
dev e **5 em 16** na staging do teste em Chrome. É o mesmo número, contado em
bases diferentes; o que tem de bater certo é o cartão contra a fila de
`/financeira/escriturados` **no mesmo ambiente**. Testes automáticos:
`tests/Feature/FinancialDirectorDashboardTest.php` (17 testes: a flag e os
números) e `tests/js/financialDashboardTooltips.test.mjs` (todos os cartões
têm ⓘ, nas duas configurações da flag).

**Estado da base de dev a 21/09/2026** (é o que explica metade do «hoje é
muito confuso»): a última geração de comissões é de **julho/2026**, não há
salários lançados, e o último recibo pago da Real Vida é de julho. Como todos
os separadores financeiros de hoje leem **o mês corrente sem seletor de data**,
em setembro estão legitimamente a zeros — e as variações a −100 %.

---

## O trabalho da Diretora Financeira, tal como está no código

O papel `FinancialDirector` é, com o CEO, o único que chega a estes ecrãs:

| Ecrã | Rota | O que ela faz lá |
|---|---|---|
| Escriturados | `/financeira/escriturados` (`role:CEO\|FinancialDirector`) | Marca as escrituras dos processos de crédito já em «Escriturado»: número, data, montante, produtor e mês de comissão. É isto que cria a linha em `fundings` — sem ela a produção de crédito não existe para o motor de comissões. |
| Gerar comissões | `/comissoes/gerar` (idem) | O fecho mensal da empresa inteira. |
| Comissões — Financeira | `/comissoes/financeira` (idem) | Lista de todas as comissões, com filtros de recibo e de pagamento; anexa recibos, marca pagas/não pagas, exporta. |
| Pagamentos internos | `/pagamentos/interno` | Salários dos internos (4 contas em dev), com recibo e marcação de pago. |
| Dívida de cancelados | `/comissoes/divida-cancelados` (idem) | Importa CSV, saldos de abertura, recuperações; livro corrido por pessoa. |
| Comissões em atraso | `/comissoes/em-atraso` (idem) | Relatório. |
| Sincronização RVS | `/rvs/sincronizacao` (idem) | Importa o ficheiro da Real Vida: estado das apólices e recibos. |
| Apólices em risco | `/lembretes/apolices-em-risco` | Cobranças, com âmbito de empresa inteira para este papel. |
| PDEADS elegíveis | `/financeira/pdeads-elegiveis` | Relatório. |
| Definições de comissões | `/admin/definicoes-comissoes` | Limiares e taxas. |

O painel de hoje (Contratos · Total · Despesas · Pagamentos · Carteiras ·
Produção) atalha para **dois** destes ecrãs. A proposta deste PR organiza os
separadores à volta da lista acima.

---

## Separador «Fecho do mês» — PROPOSTA, atrás da flag

Rota `/painel/fecho` (`dashboard.close`), `role:CEO|FinancialDirector`, **404
com `Features::experimental()` desligada**. Tudo é da empresa inteira (não há
carteira a que limitar) e o mês é escolhido no seletor; por defeito, **o último
mês que já tem comissões geradas** — não o mês corrente, que antes do fecho
está legitimamente vazio.

| Número | Definição (tabela · filtro · período) | Verificado (dev) | Observações |
|---|---|---|---|
| Escriturados por marcar | `proposals` · `business_sector = fundings` · `stage = Escriturado` · `id NOT IN fundings.proposal_id` · **sem período** | sim — **6** (de 17 escriturados) | Mesma definição de `FinancialEscrituradosController::index()`, para os dois números nunca discordarem. Atalha para a fila. |
| Comissões geradas | `commissions` · `year/month` = mês escolhido · `COUNT` | sim — jul: **14** · ago e set: 0 | `year/month` é o mês A QUE a comissão diz respeito. |
| Total líquido | `SUM(commissions.net_amount)` + `SUM(commission_adjustments.amount)` das mesmas | sim — jul: **3 311,21 €** (sem acertos em julho; os 10 acertos de dev, 820,04 €, são de maio) | É o «Total Líquido» que a lista `/comissoes/financeira` e o recibo em PDF mostram. |
| Sem recibo | as mesmas · sem linha em `commission_receipts` | sim — jul: **14** (0 com recibo) | Conta comissões, não linhas de apólice. |
| Por pagar | as mesmas · estado ≠ «Paga» (ou nulo) | sim — jul: **14** | Igual ao filtro «Não Pagas» da lista da Financeira (apanha «Pendente de Recibo» e «Pendente de Pagamento»). |
| Valor por pagar | `SUM(net_amount)` dessas | sim — jul: **3 311,21 €** | Sem acertos, ao contrário do «Total líquido». |
| Pagas | as mesmas · estado «Paga» | sim — jul: **0** (as 25 pagas da base são de meses anteriores) | Pagas + Por pagar = Geradas, sempre. |
| Escrituras do mês | `fundings` · `deed_date` no mês · `COUNT` | sim — jul: **3** · ago: **2** | Mesma data do gráfico de produção e do contador «Efetuadas» do consultor. |
| Valor escriturado | `SUM(fundings.deed_amount)` no mês | sim — jul: **534 110,56 €** · ago: **513 999,97 €** | Capital financiado, não receita. |
| Salários internos (€) | `salary_payments` · `year/month` = mês · `SUM(amount)` | sim — **0** em todos os meses (`salary_payments` está vazia em dev) | Inclui os ainda não marcados como pagos. |
| Salários lançados | idem, `COUNT` | sim — **0** | |
| Dívida de cancelados (€) | `cancellation_debt_balances`: por pessoa, o `balance_after` do último lançamento; só os positivos; `SUM` · **sem período** | sim — **847,56 €** (25 lançamentos no livro) | A mesma regra de `CancellationDebtBalance::latestBalanceFor`. Não é a soma dos lançamentos. |
| Pessoas com dívida | idem, `COUNT` | sim — **7** | |

Quando a fila de escriturados não está vazia, o bloco mostra uma linha a
lembrar que marcá-los antes de gerar evita repetir o fecho, com atalho para
`/comissoes/gerar`. **O aviso dentro do próprio ecrã de gerar comissões é o
[[LF-1400]] e não foi implementado aqui.**

---

## Separador «Cobranças» — validação, sem flag

O papel já estava em `CHARGES_COMPANY_WIDE_ROLES` e a rota `dashboard.charges`
já respondia: os números da empresa inteira eram calculados para ela e nunca
mostrados, porque o painel não tinha o botão. É a decisão da reunião de 20/09
(«cobranças/pagamentos ficam no CEO e na Financeira» — a mesma que os tira à
Coordenadora Administrativa no PR #341). Definições dos 16 cartões: ver
[consultor.md, separador Cobranças](consultor.md) — o painel é o mesmo
componente, só muda o âmbito (aqui, `ownerIds = null` = empresa inteira).

---

## Separadores que ficam com a flag desligada

### Contratos (`ContractsDirectorFinancal`)

| Número | Definição | Verificado | Observações |
|---|---|---|---|
| Contratos Assinados Neste Mês | `policies` · `policy_status = Ativa` · `start_date` no mês corrente · `COUNT` | sim — 2026: jan 16 · fev 11 · mar 18 · abr 10 · mai 15 · jun 10 · jul 15 · ago 2 · **set 0** | Conta pelo estado e não por `cancel_date`: 72 das 1 388 apólices estão «Ativa» **com** data de cancelamento (a importação mensal da Real Vida só escreve a data). Ver perguntas. |
| Total de Gastos em Internos (gráfico) | `commission_policies` · comissões do ano civil · **sem filtro de pessoa** · `SUM(total_commission)` por `commissions.month` | **corrigido neste PR** — era por `MONTH(commissions.created_at)`; série em dev: 2 426,40 / 2 331,21 / … | Não são «internos»: são as comissões de **toda a gente**, e os salários não entram. **Não é o gráfico do separador «Total»** — esse filtra a `is_interno` e soma salários. Desenho igual, série diferente. |
| Novos Consultores com Contrato (ranking) | `policies` ativas com `start_date` no mês corrente, agrupadas por `user_id`, top 10 por **número** de apólices | definição lida; mostra nomes | Não são consultores novos. O seletor «Campanha» ao lado não filtra nada. |
| `porcargo` / `mediadores` / `pdeads` | Três cópias dos mesmos 3 números (Finalizados 1 325 · Pendentes 0 · Rejeitados 63) | calculados, **não usados** por este componente (só pelo `Contracts.jsx` do CEO) | Finalizados inclui as 72 canceladas; Rejeitados exclui-as. |

### Total (`TotalDashboard`)

Três blocos com títulos diferentes que desenham **o mesmo**: os três gráficos
recebem `dash.gastosInternos` e os seis cartões são duas variáveis repetidas
três vezes.

| Número | Definição | Verificado | Observações |
|---|---|---|---|
| Gráfico (×3) | `commission_policies` · comissões do ano civil · **`users.is_interno = true`** · por `commissions.month` · **mais** `salary_payments` do mês | **corrigido neste PR** (mês da comissão, não da geração); série em dev: **vazia** (4 contas `is_interno` sem comissões, `salary_payments` vazia) | Os três blocos recebem este mesmo array. **É outra série que a de Contratos**, que não filtra pessoa nem soma salários (lá a série é 2 426,40 / 2 331,21 / …). |
| Entradas Neste Mês (×3) | `policy_payments` · `payment_status = paid` · `payment_date` no mês corrente · `SUM(premium_total)` | sim — 2026: fev 25 777,66 · mar 47 960,76 · abr 47 751,83 · mai 24 055,20 · jun 25 657,92 · jul 22 978,88 · **ago e set 0** | Prémio do **cliente**, não receita da L&F. A parte da L&F é `commission_amount`: 47 552,85 € contra 194 119,85 € de prémio. Ver perguntas. |
| Gastos Neste Mês (×3) | comissões do mês + salários do mês | sim — jul 1 883,41 € · ago e set 0 | |

### Despesas (`ExpensesDashboard`)

| Número | Definição | Verificado | Observações |
|---|---|---|---|
| Gráfico Entradas/Despesas | Entradas = `policy_payments` pagos por mês; Despesas = comissões por mês, ano civil | **corrigido neste PR** (mês da comissão) | As chaves `cancelados`/`recuperados` enviadas pelo controlador não são lidas por ninguém (o `ChartDuoLine` lê `entradas`/`despesas`); `recuperados` é, aliás, uma cópia de `despesas`. |
| Total de Gastos deste Mês | comissões do mês + salários do mês | sim — set: 0 | |
| Total de Entradas deste Mês | como «Entradas Neste Mês» | sim — set: 0 | |
| Gastos deste Mês por Tipo | `commission_policies` do mês, `SUM` por `type` (P/T/WP/WT) + «Salários Internos» | sim — na base toda: P 3 196,27 (75) · T 906,24 (34) · WP 6 551,54 (1 767) · **WT: nenhuma linha** | Máximo 8, do maior para o menor. |
| Despesas Mais Caras deste Mês | top 4 linhas individuais de comissão + total de salário por pessoa | definição lida; mostra **nomes de pessoas** como se fossem rubricas | O ficheiro importa 25 ícones (água, luz, renda, IVA, IRC, …) do desenho original: despesas de funcionamento não existem em tabela nenhuma. Ver perguntas. |

### Pagamentos (`Payments`)

| Número | Definição | Verificado | Observações |
|---|---|---|---|
| Total de Gastos | comissões do mês corrente + salários do mês | sim — set: **0** | |
| Último mês | o mesmo, mês anterior | sim — ago: **0** (jul: 1 883,41) | **Corrigido neste PR**: a percentagem por baixo era uma cópia da do cartão acima (o mês passado comparado consigo próprio); passa a ser o último mês contra o anterior. |
| Objetivo Mensal | «Último mês» × 1,1 | sim (fórmula) | **Não é uma meta da L&F** — é um valor de exemplo deixado no código («using last month * 1.1 as example»). Não existe meta de custo configurável: `commission_settings` só tem metas de produção. O ⓘ diz isto. Ver perguntas. |
| Grupo Interno · Aprovadas | `policy_payments` · `paid` · `payment_date` no mês corrente · `COUNT` | sim — set: 0 (jul: 545) | O título e o «Mais >>» apontam para os pagamentos internos, mas o número conta **recibos de cliente da Real Vida**. Ver perguntas. |
| Grupo Interno · Em falta | idem · `overdue` · `due_date` no mês | sim — set: 0; os 12 recibos em atraso da base vencem em julho | |
| Grupo Interno · Pendentes | idem · `pending_cancellation` · `due_date` no mês | **corrigido neste PR** — filtrava por `payment_date`, que é NULL nos 54 recibos em processo de anulação da base: dava zero para sempre | Passou de **impossível** a **vazio agora**: nenhum recibo em anulação vence em setembro, por isso o ecrã continua a mostrar 0. A diferença é real mas não é observável este mês — só num mês com vencimentos. |
| Comissões · Aprovadas / Em falta / Pendentes | `commission_policies` das comissões do mês corrente, por estado da comissão (paid / pending-payment / pending-receipt) | sim — set: 0/0/0; jul: 0/0/378 (os 378 são de «Pendente de Recibo», que é o terceiro contador) | Conta **linhas de apólice**, não pessoas: uma pessoa com 60 apólices conta 60 vezes. O «Mais >>» abre a lista, que conta pessoas. |
| Carteiras · Aprovadas / Em falta / Pendentes | idem, limitado a `type IN (WP, WT)` | sim — set: 0/0/0 | Sem nenhuma linha WT em dev. |
| Vouchers Entregues | top 10 por `SUM(total_commission)` das comissões **pagas** do mês corrente | sim — set: vazio | Não são vouchers: é o ranking de comissões pagas, com nomes e fotografias. O seletor «Campanha» não filtra nada. |
| Lucros e Prejuízos | Receitas = `SUM(premium_total)` dos recibos pagos do mês; Despesas = «Total de Gastos»; Lucro = diferença | sim — set: 0/0/0 | Receita sobrestimada: o prémio do cliente não é da L&F. **Corrigido neste PR** a apresentação: o sinal era decidido por o valor passar de 9, sem € nem milhares, um negativo saía «--123», e um valor negativo desenhava um arco de comprimento negativo. |

### Carteiras (`WalletsDashboard`) — fica nas duas configurações

| Número | Definição | Verificado | Observações |
|---|---|---|---|
| Pagamentos de Carteira por Mês (gráfico) | `commission_policies` · `type IN (WP, WT)` · comissões do ano civil · `SUM` por `commissions.month` | **corrigido neste PR** (mês da comissão) | |
| Valor Total em Carteira | `policies` · `Ativa` · `cancel_date IS NULL` · `SUM(base_api + complementary_api)` · sem período | sim — **616 572,20 €** (1 253 apólices) | `wallet_value` e `portfolio_value` são o mesmo número (`getValorCarteira()` devolve `totalApi()`). Hoje escondido por `HIDE_WALLET_TOTALS` (ponto 118 do cliente). |
| Valor em Carteira (em dia) | idem · `current_payment_status = all_paid` | sim — **318 868,41 €** (659 de 1 388 apólices estão `all_paid`; 578 em cobrança, 12 em atraso, 139 canceladas) | Também escondido por `HIDE_WALLET_TOTALS`. |
| Total Pagamentos Esperados | `commission_policies` · `type IN (WP, WT)` · **sem período nem estado** · `SUM` | sim — **6 551,54 €** (1 767 linhas) | Inclui as já pagas: não é «o que falta pagar». |
| Carteiras por Utilizador | uma ficha por pessoa com apólices ativas: API das apólices + soma das linhas de carteira, ordenadas pelo valor | definição lida | |
| Ficha · Valor em Carteira / Desbloqueio / Pagamentos Esperados / Canceladas em {ano} | ver ⓘ de cada um | definição lida | O desbloqueio é decidido na geração de comissões sobre 12 meses a partir de `unlock_start_date`, não por este ecrã. |

### Produção (`ProductionDashboard`) — fica nas duas configurações

Não é tocada neste PR. Os dois gráficos (`ProductionChart` e
`MonthlyProductionChard`) e os componentes partilhados `Chart2.jsx` /
`WeeklyDoughnutChart.jsx` são corrigidos no **PR #341** (máximo de eixo fixo
que cortava valores, fatias negativas, e a 4.ª semana que parava no dia 28,
deixando 29–31 fora de qualquer semana). **Os números do separador Produção da
Financeira dependem dessas correções**; este PR não as duplica.

Definições (inalteradas): Seguros = `policies` · `Ativa` · `cancel_date IS
NULL` · `SUM(API)` por mês do ano escolhido e por dia do mês escolhido;
Financiamentos = `fundings` · `SUM(deed_amount)` por `deed_date`. Verificado
em dev — seguros 2026 por mês: jan 7 211,40 · fev 1 367,40 · mar 5 467,54 ·
abr 5 424,39 · mai 5 065,69 · jun 4 165,28 · jul 4 488,69 · ago 12 658,00;
financiamentos: jan 380 000 · mar 283 500 · abr 133 278,81 · mai 653 300 ·
jul 534 110,56 · ago 513 999,97.

Nenhum número deste painel depende de reativações nem de uma taxa de
retenção, pelo que o problema do LF-100262 (o `RealVidaPaymentWriter`
descancela apólices sem escrever histórico, deixando «Recuperados» a zero
para sempre) **não afeta a Financeira**.

---

## Interação com o PR #290 (LF-100124) — invisível ao controlo de versões

`/painel/fecho` fica **dentro do grupo `painel`**. O PR #290 acrescenta
`DashboardAccess` como **primeiro** middleware desse grupo, e é
**deny-by-default**: uma rota que não esteja em `ROUTE_ROLES` nem em
`SELF_SCOPED` leva `abort(403)`. Como o middleware do grupo corre **antes** do
`role:` da própria rota, a guarda desta rota nunca chega a executar.

Consequência se os dois PRs entrarem sem mais nada: **`/painel/fecho` devolve
403 a toda a gente**, incluindo à Diretora Financeira — que, com a flag ligada,
é mandada para lá pelo `index()` e apanha uma recusa como primeiro ecrã.

**Nada disto aparece como conflito**: `routes/web.php` junta-se sem colisão,
porque os dois PRs escrevem em sítios diferentes do ficheiro. A correção é a
entrada no mapa do #290 — `'dashboard.close' => ['CEO', 'FinancialDirector']`
— que está a ser acrescentada lá.

Do mesmo cruzamento, duas boas notícias:

- **O separador Cobranças sobrevive intacto**: `dashboard.charges` já está em
  `SELF_SCOPED`.
- A **única** colisão real com o #290 é `HandleInertiaRequests.php`, onde os
  dois acrescentam uma chave ao mesmo `share()` (`features` deste PR via #335,
  `deniedDashboardPanels` do #290) — resolve-se mantendo as duas.

---

## Quem mais vê estes números mudar

Os separadores financeiros não são só dela. `CEODashboard.jsx` desenha
**`Payments`, `ExpensesDashboard`, `TotalDashboard` e `WalletsDashboard`**, e o
CEO passa pelos **mesmos métodos do controlador**. Por isso, **com a flag
ligada ou desligada**, mudam também para ele:

| O que muda | Onde ele vê |
|---|---|
| Gráfico Entradas/Despesas por mês (mês da comissão) | Despesas |
| Gráfico de gastos com internos por mês (mês da comissão) | Total |
| Gráfico de pagamentos de carteira por mês (mês da comissão) | Carteiras |
| «Grupo Interno · Pendentes» deixa de ser zero permanente | Pagamentos |
| A percentagem do cartão «Último mês» | Pagamentos |
| Os três donuts de «Lucros e Prejuízos» (sinal, formato, arco) | Pagamentos |
| As setas de «Total de Gastos» e «Objetivo Mensal» | Pagamentos |
| A secção nova «Gastos deste Mês por Tipo» (o grelhado nunca disse o que repartia) | Despesas |
| As legendas «vs o mês anterior a esse» e «vs o valor calculado» (eram ambas «vs mês passado») | Pagamentos |
| Todos os ⓘ novos | Pagamentos, Despesas, Total, Carteiras |

Nenhum destes é «diferente em vez de certo»: são as correções listadas abaixo,
e o CEO passa a ver os mesmos números corrigidos que ela.

**O que NÃO muda para o CEO:** o separador **Contratos**. Ele renderiza
`Contracts.jsx`; `ContractsDirectorFinancal.jsx` está importado no painel dele
mas **não é usado**. O gráfico de Contratos que este PR corrige e explica é,
portanto, só da Financeira.

Os restantes papéis que chegam a estes métodos não desenham nenhum destes
quatro componentes. Em particular, **`WalletsDashboard` só é importado por
`CEODashboard.jsx` e `FinancialDirectorDashboard.jsx`** — mais ninguém. Os
coordenadores **alcançam** `wallets()` (o PR #290 até os autoriza lá), mas nem
`CoordinatorDashboard.jsx` nem `NationalCoordinatorDashboard.jsx` têm
`NavButton` ou ramo para `wallets`: ambos caem no `reference !== "people"` e
desenham o **painel de Equipa** contra a carga de carteiras. É anterior a este
PR e não é tocado aqui — ver «Fora de âmbito».

O único separador cujo conjunto muda é o dela, e só com a flag ligada. O CEO
ganha o **«Fecho do mês»** na barra (também só com a flag ligada) porque a rota
já o aceitava: sem ramo no painel dele, `/painel/fecho` dava-lhe um ecrã em
branco. **Nenhum separador é retirado ao CEO.**

## Correções neste PR

1. **Mês dos gráficos de comissões** (5 consultas): agrupavam por
   `MONTH(commissions.created_at)` — o mês em que a geração correu — em vez de
   `commissions.month`. Em dev, as 71 comissões foram **todas** criadas no mês
   seguinte ao seu, por isso os gráficos de Contratos, Despesas (×2), Total e
   Carteiras estavam inteiros deslocados um mês para a frente e não batiam
   certo com os cartões ao lado, que já liam `year/month`.
2. **Grupo Interno · Pendentes**: filtrava recibos em processo de anulação por
   `payment_date`, NULL em 54 de 54 — zero permanente. Passa a `due_date`.
3. **Variação do cartão «Último mês»**: era a mesma expressão do cartão «Total
   de Gastos». Passa a comparar o último mês com o anterior a ele.
4. **Donuts de «Lucros e Prejuízos»**: sinal decidido por `value > 9`, sem € nem
   separador de milhares, dois sinais num negativo, e arco de comprimento
   negativo. (É o `<Doughnut>` inline do `Payments.jsx` — não o
   `WeeklyDoughnutChart.jsx`, que é corrigido no PR #341.)
5. **`ChartDuoLine.jsx`**: tinha `import { FC } from 'react'` (TypeScript num
   `.jsx`), um named export que não existe. O bundler do browser tolerava-o,
   o Node em ESM não — qualquer teste que renderizasse o gráfico rebentava.
6. **`FinancialDirectorDashboard.jsx`**: o redirecionamento de «people» apontava
   para `/dashboard/payments`, que não é rota nenhuma (as rotas do painel vivem
   sob `/painel`). Passa a `route('dashboard.payments')`.
7. **Cobranças** ganha botão no painel (decisão de 20/09). O botão passou a
   viver num componente só dele, `ChargesNavButton.jsx`, que esconde o
   separador quando a conta não tem `can_access_insurance` — `charges()`
   devolve-lhe 404, e um atalho que aterra num erro lê-se como a página estar
   avariada. **A primeira versão pôs a guarda só no painel da Financeira e
   estava errada**: as contas sem seguros que existem são `CreditTeamManager`,
   papel que o `Pages/Dashboard/Index.jsx` não enumera e que por isso cai no
   painel de **Consultor** — a guarda tinha ficado no único painel onde nunca
   faz falta. Agora os **seis** painéis que desenham o botão usam o mesmo
   componente, e `tests/js/chargesTabCreditOnly.test.mjs` verifica-os painel a
   painel, descobrindo a lista por quem importa o componente.
8. **Setas de «Total de Gastos» e «Objetivo Mensal»**: apontavam sempre para
   cima, mesmo com a cor a dizer que tinha descido. Seguem a variação, como o
   cartão do meio já fazia.
9. **`/painel/fecho` para o CEO**: a rota aceitava-o (os ecrãs que o separador
   atalha são todos `role:CEO|FinancialDirector`) mas `CEODashboard.jsx` não
   tinha ramo para o desenhar — ecrã em branco. Passa a ter o separador, com a
   flag ligada. **Nenhum separador é retirado ao CEO.**
10. ⓘ em todos os cartões, contadores e títulos de secção dos seis separadores.
11. **Tooltip do gráfico do separador «Total»** dizia que a série somava as
    comissões de toda a gente sem salários — é o contrário: filtra a
    `is_interno` e soma os salários. Era texto copiado de `contracts()`, onde
    está certo. Corrigido nos dois componentes e nas duas linhas desta tabela.

---

## O que a validação em Chrome consegue e não consegue mostrar

Três das correções estão certas no código mas **não são observáveis no mês
corrente**. Dizê-lo é parte do trabalho: um ecrã que continua a mostrar 0 não é
prova de que o defeito ficou, nem de que foi resolvido.

| Correção | O que se vê hoje | Porquê |
|---|---|---|
| «Grupo Interno · Pendentes» | continua **0** | A causa do zero permanente desapareceu (já não filtra por uma coluna que é NULL em 54/54), mas nenhum recibo em anulação vence em setembro. Passou de **impossível** a **vazio agora**. |
| Donuts de «Lucros e Prejuízos» | **0 / 0 / 0** | Sem valores negativos não há arco invertido para ver. O que **é** visível é o formato: `+0 €` onde o código antigo escrevia `-0`. |
| Setas de «Total de Gastos» e «Objetivo Mensal» | não aparecem | A linha da percentagem é condicional a variação ≠ 0, e a variação é 0 num mês sem gastos. |

**A que se demonstra bem é a do cartão «Último mês»**: −100 % contra 0 %, seta
para baixo, a vermelho, e a legenda nova «vs o mês anterior a esse». É por essa
que se deve começar.

Bem visível também, e pela razão certa: os dois ⓘ dos gráficos de **Total** e
**Contratos** lêem-se lado a lado como descrevendo séries diferentes e a negar
explicitamente ser o outro — precisamente porque a série do Total está toda a
zeros e a de Contratos não.

---

## Perguntas de produto

1. **«Objetivo Mensal»** é hoje o mês passado + 10 %. Qual é a meta de custo da
   L&F — um valor fixo por mês, uma percentagem da produção, ou tira-se o
   cartão?
2. **«Entradas» / «Receitas»** somam o prémio pago pelo cliente à Real Vida
   (194 119,85 € na base de dev). A receita da L&F é a comissão sobre esse
   prémio (`policy_payments.commission_amount`, 47 552,85 €). Passar as
   entradas — e o «Lucro Líquido» — para a comissão?
3. **«Despesas»** são hoje só comissões e salários internos. As despesas de
   funcionamento que o desenho previa (renda, luz, água, comida, contabilidade,
   IVA, IRC, autárquicas, …) não existem em nenhuma tabela. Entram no sistema
   (e como: lançamento manual, importação), ou o separador fica só com o custo
   de comissões?
4. **«Pagamentos Grupo Interno»** conta recibos de cliente da Real Vida e
   atalha para os salários internos. Deve contar os **salários** (a tabela
   `salary_payments`, hoje vazia), ou mudar de título?
5. **«Vouchers Entregues»** é o ranking de comissões pagas, com nomes e fotos, e
   o seletor «Campanha» não filtra nada. Há campanhas de vouchers para
   registar, ou o bloco passa a chamar-se o que é?
6. **«Novos Consultores com Contrato»** é o ranking de quem fez mais apólices no
   mês. Quer-se mesmo a entrada de novos consultores (existe em
   `users.register_date`), ou o ranking de produção?
7. **Contratos Finalizados / Rejeitados** contam por `policy_status_id`: as 72
   apólices «Ativa» com data de cancelamento contam como finalizadas e não como
   canceladas. Passar a contar por `cancel_date`, como o resto da aplicação
   (comissões, ranking, gráfico de produção)?
8. **Seletor de mês.** Os quatro separadores financeiros leem o mês corrente sem
   seletor, e o fecho de um mês corre no mês seguinte — por isso ficam a zeros
   durante semanas. O «Fecho do mês» proposto abre no último mês com comissões:
   é essa a regra que se quer, ou um seletor em todos eles?
9. **«Total»** desenha o mesmo gráfico três vezes com títulos diferentes (e a série dele — comissões só dos internos mais salários — está vazia em dev, enquanto a de «Contratos» não). A
   proposta retira o separador; se ficar, quais eram os três gráficos que o
   desenho pedia?
10. **Total Pagamentos Esperados** (Carteiras) soma todas as linhas de carteira
    de sempre, incluindo as já pagas. Devia ser só o que falta pagar?
