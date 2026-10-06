# Dashboard do Coordenador Nacional — número → definição → verificado

Referência do LF-1374 (21/09/2026), pelo método do LF-1390
(`docs/dashboards/consultor.md`). Papel: **`NationalCoordinator`** — a L&F
passa a ter dois coordenadores nacionais e ambos usam este papel
(`Coordinator` já não se usa; o código fica, mas não se constrói para ele).

Código: `app/Http/Controllers/DashboardController.php` (`index()` para o
Pessoal; `cs()` / `des()` / `ddjs()` → `tabMembers()` → `networkMembers()` →
`buildTeamPayload()` para a rede), `resources/js/Components/Dashboard/`
`{NationalCoordinatorDashboard,Personal,Team,TeamProduction}.jsx`. Os textos
dos tooltips vivem em `HINTS` (Personal.jsx) e `hintsFor(whose)` (Team.jsx).

## O que o coordenador vê

| Separador | Quem | De onde vem |
|---|---|---|
| **Pessoal** | A produção **própria** do coordenador (apólices, propostas, escrituras e processos em seu nome). | Exatamente o Pessoal do consultor (LF-1390): mesma rota, mesmo código, mesmos tooltips. Os dois coordenadores veem aqui números **distintos**. |
| **C's** | **Todos os consultores da L&F** (todos os utilizadores com o papel `Consultant`), seja qual for o seu superior. | `networkMembers('Consultant')`. Os dois coordenadores veem aqui números **iguais**. |
| **DE's** | Todos os Diretores de Equipa da L&F. | `networkMembers('TeamDirector')`. |
| **DDJ's** | Todos os Diretores Distritais Júnior da L&F. | `networkMembers('JuniorDistrictDirector')`. |

**Correção deste PR — rede inteira, não subárvore.** Até aqui os separadores
C's / DE's / DDJ's mostravam a *subárvore* do coordenador
(`getAllSubordinates()`, pela `supervisor_id`). Isso nunca podia dar «toda a
rede»: na base de dev (dump de produção) **349 dos 377 consultores não têm
superior** e a subárvore do próprio CEO tem 14 pessoas (9 consultores, 4 DE,
0 DDJ). Dois coordenadores com ramos diferentes viam números «nacionais»
diferentes, e um coordenador sem subordinados via tudo a zero. Agora cada
separador lista **todos os detentores do papel na empresa**; o cabeçalho do
carrossel diz «Rede L&F», o número de pessoas, e cada ⓘ diz «de todos os
consultores da L&F» em vez de «da equipa». Escolher alguém no carrossel
continua a restringir tudo a essa pessoa; um id que não está na rede cai em
«Todos».

**LF-100341 (reunião de 25/09):** todos os coordenadores — `Coordinator`,
`NationalCoordinator`, `NorthCoordinator` e `SouthCoordinator` — leem a rede
nestes separadores (`NETWORK_WIDE_ROLES = ProductionScope::COORDINATOR_ROLES`),
e têm ainda os separadores **Carteiras** e **Produção**: a carteira global de
produção da rede **sem a produção pessoal do CEO** (apólices, escrituras e
comissões WP/WT cujo `user_id` é o CEO; propostas cujo `creator_id` é o CEO).
A regra vive numa só classe, `App\Support\ProductionScope`, que também filtra
«Rever Propostas» e o detalhe da apólice para o Coordenador. Os regionais usam o
painel do Coordenador.

**O que não muda:** o CEO continua a ver a subárvore nestes separadores
(fica para o LF-1378 — basta acrescentar `'CEO'` a `NETWORK_WIDE_ROLES`) e vê a
própria produção nas Carteiras e na Produção.

Convenções (iguais ao consultor): **período por defeito** = mês atual
(`applyDateRange`); «Desde sempre» (`period=all`) retira o limite; cada
bloco tem o seu seletor de datas que prevalece. **Atribuição de crédito** =
`assigned_id ?? creator_id`. **Atribuição de seguros** = `policies.user_id` /
`proposals.creator_id`. **Rede** = `scope_ids` = todos os ids do papel, e cada pessoa conta só a
própria produção: os separadores de rede nunca somam a estrutura (só o
separador Equipa o faz, com `subtreeByRoot`).

## Verificação

Não há utilizadores `NationalCoordinator` em dev (0; há 1 CEO, 1 DDJ, 4 DE,
377 consultores, 5 estagiários). Por isso:

- **Pessoal**: é o mesmo código que o Pessoal do consultor, verificado no
  LF-1390 com dois consultores (0 diferenças). Não se repetiu a amostra.
- **Rede**: recomputação **em SQL puro** sobre a base de dev, para o conjunto
  de todos os detentores de cada papel (o que `networkMembers` devolve),
  comparada com as mesmas expressões Eloquent que `buildTeamPayload` usa
  (`whereIn('user_id', $scopeIds)` etc.). Só contagens e somas; nunca dados
  pessoais. Corrida a 21/09/2026 (mês atual = setembro de 2026).
- **Testes automáticos**: `tests/Feature/NationalCoordinatorDashboardNumbersTest.php`
  (dois coordenadores com ramos diferentes: mesma rede, Pessoal distinto,
  rede = soma dos Pessoais de todos os consultores, regional continua na
  subárvore, «Mais >>» abre) e `tests/js/nationalCoordinatorDashboardTooltips.test.mjs`
  (todos os cartões dos quatro separadores têm ⓘ e dizem de quem é o número).

### Separador C's (todos os consultores — 377 em dev)

| Número | Definição (tabela · filtro · data · período) | Verificado (dev, mês atual / desde sempre) | Observações |
|---|---|---|---|
| Rede L&F (carrossel) | `users` com papel `Consultant`, ordenados por nome; `team.network = true`. | sim — 377 (SQL = Eloquent) | Subárvore do CEO daria 9. |
| Apólices · Ativas | `policies` · `user_id IN rede` · `policy_status_id = active` · `cancel_date IS NULL` · por `start_date` · período. | sim — 0 / 907 | «Mais >>» abre `/proposta/revisao?view=policies&user_ids=…` — ver «Mais >>» abaixo. |
| Apólices · Canceladas | `policies` · `user_id IN rede` · `cancel_date IS NOT NULL` · por `cancel_date` · período. | sim — 0 / 86 | Por `cancel_date`, não por estado (regra da importação Real Vida). |
| Propostas · Recusadas | `proposals` · `creator_id IN rede` · `business_sector = insurances` · `insurance-refused` · por `created_at` · período. | sim — 0 / 0 | As 95 propostas de seguro de dev estão «Aprovada». |
| Propostas · Pendentes | idem · `ProposalStatus::insurancePendingIds()` (6 estados). | sim — 0 / 0 | |
| Escrituras · Efetuadas | `fundings` · `user_id IN rede` · por `deed_date` · período · `COUNT`. | sim — 0 / 5 | |
| Escrituras · Por registar | processos de crédito atribuídos à rede · `stage = Escriturado` · sem `Funding` · por `escriturado_at` · período. | sim — 1 / 3 | O 1 do mês: processo antigo que passou a «Escriturado» este mês — por isso conta aqui e não em «Escriturados» (que filtra por `created_at`). |
| Escrituras · Agendadas | idem · `stage = Escrituras Agendada` · por `created_at`. | sim — 0 / 4 | |
| Intermediação · Escriturados | idem · `stage = Escriturado` · por `created_at`. | sim — 0 / 8 | Efetuadas + Por registar = 5 + 3 = 8 ✓ |
| Intermediação · Descontinuados / Cancelados / RGPD recusado | idem · `stage` = `Descontinuado` / `Cancelado` / `Recusado RGPD`. | sim — 0 / 49 · 0 / 11 · 0 / 7 | |
| Intermediação · Pendentes | idem · `stage NOT IN (4 fechados)` ou `NULL`. | sim — 0 / 22 | 8 + 49 + 11 + 7 + 22 = 97 processos atribuídos a consultores. |
| Produção · Seguros (gráfico) | `policies` · rede · ativas · sem `cancel_date` · `YEAR(start_date) = ano` · `SUM(API)` por mês. | sim — 2026: jan 2 293,93 · fev 1 288,32 · mar 2 570,98 · abr 5 039,07 · mai 4 134,24 · jun 3 954,68 · jul 3 743,97 (total 23 025,19 = SQL) | Líquida de cancelamentos. |
| Produção · Financiamentos (gráfico) | `fundings` · rede · `YEAR(deed_date) = ano` · `SUM(deed_amount)` por mês. | sim — 2026: mar 283 500 · abr 133 278,81 · mai 350 000 · jul 74 860,56 (total 841 639,37 = SQL) | |
| Produção por consultor (lista) | `SUM(API)` / `SUM(deed_amount)` por `user_id` na rede, no período do bloco «Apólices» / «Escrituras», ordenada; os sem produção contam-se («Outros N …»). | sim (definição lida; soma por pessoa das mesmas linhas dos contadores) | Com 377 pessoas a lista só mostra quem produziu. |
| Individual / Com equipa | **Já não existe em lado nenhum** (saiu no #367). Nos separadores de rede cada pessoa conta só por si, sem chip; um `team_scope` escrito à mão é ignorado. | — | O carrossel já tem TODOS os detentores do papel, por isso somar a estrutura só podia acrescentar pessoas de **outros** papéis: em dev o único DDJ está debaixo de um consultor, e isso levava «todos os consultores da L&F» de 907 para 969 apólices ativas — os separadores C's e DDJ's deixavam de ser disjuntos. No separador Equipa a estrutura conta sempre, com o chip «Inclui a estrutura» quando alguém do carrossel tem gente abaixo (LF-100336). |

### Separador DE's (todos os Diretores de Equipa — 4 em dev)

| Número | Verificado (mês / desde sempre) |
|---|---|
| Ativas · Canceladas | 0 / 141 · 0 / 22 |
| Recusadas · Pendentes (seguros) | 0 / 0 · 0 / 0 |
| Efetuadas · Por registar · Agendadas | 0 / 0 · 0 / 3 · 0 / 0 |
| Escriturados · Descontinuados · Cancelados · RGPD · Pendentes | 0 / 3 · 0 / 8 · 0 / 0 · 0 / 0 · 0 / 2 |
| Produção · Seguros 2026 | jan 2 199,00 · fev 79,08 · mar 1 533,36 · abr 385,32 · mai 530,61 · jul 744,72 (5 472,09 = SQL) |
| Produção · Financiamentos 2026 | — (0) |

Definições iguais às do C's com `rede` = detentores de `TeamDirector`. A
subárvore do CEO daria os mesmos 4 DE — por acaso, porque em dev os 4 têm o
CEO como superior; não é garantido.

### Separador DDJ's (todos os Diretores Distritais Júnior — 1 em dev)

| Número | Verificado (mês / desde sempre) |
|---|---|
| Ativas · Canceladas | 0 / 62 · 0 / 9 |
| Escriturados · Descontinuados · Pendentes | 0 / 0 · 0 / 1 · 0 / 0 |
| Produção · Seguros 2026 / Financiamentos 2026 | — / — |

A subárvore do CEO daria **0** DDJ (o único DDJ de dev não tem superior) —
com a subárvore o separador aparecia vazio até para o CEO.

### Separador Pessoal (produção própria do coordenador)

A tabela é a de `docs/dashboards/consultor.md` — mesma rota (`index()`),
mesmos contadores, mesmos tooltips. Diferenças para um coordenador:

| Cartão | Para o Coordenador Nacional |
|---|---|
| Carteira pessoal (barra API) | Mesmo limiar da linha Consultant (20 000 API, ou valor individual). Mas `WalletUnlockVerifier::supportsRole()` só conhece Consultant e TeamDirector: a flag `wallet_unlocked` de um coordenador **nunca é escrita automaticamente** — a barra pode encher e dizer sempre «por desbloquear». Ver perguntas. |
| Meta de financiamentos | Escrituras próprias dos **últimos 12 meses móveis** (mesmo cálculo do consultor, LF-1390) contra `getFundingAnnualTarget('NationalCoordinator')` → 375 000 € por defeito (não há linha própria em `commission_settings`). Ver perguntas. |
| Top 3 Seguros / Financiamentos | Grupo «Toda a rede comercial» (DDJ + DE + consultores, mês anterior). O coordenador lê o pódio mas nunca aparece nele. |

## «Mais >>» — as listas que cada contador abre

| Contador | Destino | Estado para o Coordenador Nacional |
|---|---|---|
| Apólices Ativas / Canceladas, Propostas Recusadas / Pendentes | `proposal.review` (`/proposta/revisao`) com **`scope=network&network_role=Consultant`** (ou `user_id=<id>` com alguém escolhido) | **Corrigido neste PR**: a página fazia `abort(404)` ao papel (só CEO / Coordinator / FinancialDirector). Passa a tratar o Coordenador Nacional como o Coordinator: lista de toda a empresa, restringida às pessoas do marcador; detalhe com tomador anonimizado e **sem** documentos. Idem `proposal.review-policy`. O marcador substituiu a enumeração de todos os ids (`user_ids` + `team_roots`): numa staging pequena o URL já tinha **4 478 caracteres** (55 % do limite de 8 KB do nginx) e partia acima de ~700 consultores. O marcador **não é uma permissão**: só é honrado para os papéis que leem a rede (`DashboardController::readsWholeNetwork`) e para os três papéis dos separadores; para qualquer outro resolve a «sem restrição», que é o mesmo que não o enviar. |
| Agendadas / Escriturados / Descontinuados / Cancelados / RGPD / Pendentes | `process.stage` / `process.completed` / `processes` com `consultant_ids` (ou o marcador `scope=network`) | **Parcialmente corrigido ([[LF-1374]]), o resto depende do LF-100236.** O que estava partido e já não está: o `ProcessManagementController` não tinha uma única ocorrência de `networkScopeIds` nem de `network_role` e deixava cair os dois **em silêncio** — mesmo utilizador, mesmos parâmetros, mesma página, e o lado dos seguros honrava-os. Passa a lê-los, com a mesma guarda (`DashboardController::readsWholeNetwork` + os três papéis), e o chip da lista passa a nomear o conjunto que a query usou. O que continua: em main o Coordenador Nacional só vê os processos da **sua subárvore**, por isso um contador de rede abre na mesma uma lista mais curta. Isso é visibilidade, não navegação — fica no **LF-100236** (branch `task15`), que traz também os guards dos documentos e não pode entrar aos bocados. Preso em `CreditDrilldownScopeTest::test_the_network_counter_still_outruns_the_credit_list_until_lf_100236`, que falha no dia em que o `task15` entrar. **O chip da lista diz isto em voz alta e sem contagem** («consultores da rede L&F» + «esta lista é mais curta do que o contador do dashboard»): enumerar o marcador daria «378 consultores» por cima de um quadro a 0 — a lacuna afirmada e errada, que é pior do que o silêncio. Quando o LF-100236 entrar, o chip volta sozinho à etiqueta contada. |
| Por registar | `financial.escriturados` | Só CEO / Financeira; sem link para o coordenador (como no consultor). |

**`status_id` em «Pendentes» ([[LF-1374]], corrigido depois deste PR).** O
cartão «Pendentes» das Propostas abria a lista **sem filtro de estado** — o
contador soma os seis estados pendentes e o destino mostrava todas as propostas
de seguro do período. Com o marcador de rede isso deixou de ser o ramo de um
diretor e passou a ser a empresa inteira. Passa a levar
`status_id=pending` (`ProposalStatus::PENDING_FILTER_VALUE`), o mesmo sentinela
que o separador Pessoal envia desde 10/08 e que o `ProposalsController` expande
para os seis ids.

## Privacidade do coordenador (o que ele NÃO recebe)

A regra «vê o ponto de situação de tudo, exceto a documentação do cliente»
(LF-100236) estava aplicada ao que o ecrã **desenha**, não ao que o servidor
**envia**. Ao abrir estas páginas a toda a rede, isso passou a ser um problema
real: `policies[]` transporta modelos `Policy` inteiros (`$guarded = []`, sem
`$hidden`), por isso `holder_name` e `taxpayer_number` de **todos os clientes
da rede** viajavam nas props — invisíveis no ecrã (o JSX lê um `policy.nif`
que não existe), mas a um `console.log` de distância.

Neste PR a anonimização passa a ser feita no **payload**, num só sítio
(`ProposalsController::anonymisesClientData` + `withoutClientIdentity`), e
aplica-se à lista consolidada (propostas e apólices), ao detalhe da apólice e
ao detalhe da proposta. O teste procura o nome e o NIF no JSON das props, não
no ecrã. Um consultor continua a ver os seus clientes.

A primeira versão desta correção percorria **caminhos conhecidos** e limpava
uma **lista de campos** — e dois sítios passaram por ela:

- `client_name`, uma cópia achatada do nome do tomador que a lista escreve em
  cada linha para a caixa de pesquisa (52 de 825 linhas numa staging);
- o **detalhe da proposta**, que nunca era passado pela limpeza: o ecrã
  mostrava «Cliente (Anónimo)» enquanto as props levavam o cartão de cidadão,
  a data de nascimento, a morada, o telefone, o email e os **problemas de
  saúde** do tomador, os nomes e NIF de todas as pessoas seguras, e uma
  apólice com o NIF.

Por isso a limpeza passou a ser por **chave, em profundidade**
(`CLIENT_IDENTITY_KEYS`), em vez de por caminho: uma chave de identificação é
apagada onde quer que apareça na árvore. `name` é o caso especial — metade do
payload são nomes de estados, tipos de seguro e pessoal da casa — por isso só
é apagado dentro de um registo de cliente (`CLIENT_RECORD_KEYS`, herdado para
baixo). O rótulo que o ecrã mostra («Cliente (Anónimo)») é reposto **depois**
da limpeza, a partir de uma constante, nunca do valor que acabou de sair.

O teste também deixou de ser por nome de campo: varre a árvore inteira das
props e falha em **qualquer** string que contenha o nome, o NIF, o cartão de
cidadão, o email, o telefone, a morada ou os problemas de saúde plantados no
fixture — e diz em que caminho os encontrou. Verificado por mutação: retirar a
limpeza do detalhe, ou tirar `client_name` da lista de chaves, faz o teste
falhar a apontar o sítio exato.

### A pesquisa também era uma forma de chegar ao cliente

Com o payload limpo, sobrava a **caixa de pesquisa**: a consulta continuava a
filtrar pelo nome do tomador (`orWhereHas('…policyHolder', …)`) enquanto todas
as linhas do coordenador dizem «Cliente (Anónimo)». Isso torna a caixa num
**oráculo** — escreve-se um nome e a contagem de resultados diz se aquela
pessoa é cliente da casa e qual é a linha dela, letra a letra, sem o nome
aparecer uma única vez. É o mesmo erro do payload uma camada abaixo: o guarda
estava na saída e não na pergunta.

Para os papéis anonimizados a cláusula do tomador sai da pesquisa; ficam o
número da apólice / id da proposta, o consultor e o estado — que é o que um
coordenador tem de procurar. O teste procura o nome exato e dois prefixos
(um oráculo constrói-se com prefixos), nas duas vistas, e exige **zero**
linhas; o controlo vivo é o consultor a encontrar o mesmo cliente, e duas
pesquisas do coordenador (número e consultor) que têm de continuar a devolver
resultados.

### Três notas de comportamento (não são regressões)

- **Dados de pessoal nas linhas do coordenador** (`user.taxpayer_number`,
  `iban`, `phone_number`, `address`, `birth_date`) passam a vir a `null`
  também: a limpeza é por chave e essas não distinguem o titular do consultor.
  É uma melhoria de privacidade, mas é uma mudança de comportamento e fica
  dita aqui. **`email` é a exceção**: tem a mesma regra de contexto que
  `name` (`CLIENT_SCOPED_KEYS`), porque apagado em todo o lado esvaziava
  `policy.user.email` — o endereço do **consultor** — e o ecrã da apólice
  mostrava um Email em branco no cartão «Consultor». O email de um cliente
  continua a sair, porque o tomador e as pessoas seguras são registos de
  cliente.
- **O que NÃO passa pela limpeza:** `statusHistory` (o histórico de estados da
  proposta). Leva nomes de pessoal e as **notas de texto livre** que cada
  mudança de estado regista — logo só contém dados de cliente se alguém os
  tiver escrito lá à mão. Fica dito em vez de se implicar cobertura total.
- **Tabelas de referência** (`gender`, `family_relationship`, estados, tipos,
  planos) ficam **fora** da herança do registo de cliente: «Feminino» ou
  «Cônjuge» são linhas de uma tabela partilhada e apagá-las só deixava campos
  vazios. Corrigido depois do segundo passe de Chrome, que apanhou
  `insured_people[].gender.name` a null.

**Auditoria dos restantes sítios** (a pedido da revisão — dois sítios tinham
escapado a uma correção escrita para isto mesmo):

| Sítio | Estado |
|---|---|
| `reviewProposals` (lista), `reviewInsuranceProposal`, `reviewPolicy` | corrigidos aqui |
| `reviewFundingProposal` / `…Post` | `abort(404)` para os coordenadores — fora de alcance |
| `cancelInsuranceProposal`, `reactivateInsuranceProposal`, `delete*` | só AdministrativeCoordinator / CEO |
| `ProposalEmissionController` | fluxo de criação: são dados da própria sessão, não de clientes de terceiros |
| `DashboardController::wallets()` | desde o LF-100408 (decisão do André, 29/09) **não** anonimiza: a coordenação vê nomes reais, só da sua rede (o Coordenador Nacional a rede de produção da empresa — consultores, DE e DDJ, sem o CEO nem outros coordenadores —, os outros a subárvore — `walletScopeIds()`), num separador «Carteiras»; a contagem de apólices não é link para ele, porque /proposta/revisao lhe dá 404 |
| `DashboardController::production()` | **corrigido aqui**: dizia `=== 'Coordinator'`, por isso um Coordenador Nacional que escrevesse `/painel/producao` via nomes completos e emails de colegas onde o regional vê o primeiro nome. São dados de pessoal, não de clientes, e a página não tem separador em nenhum dashboard — mas o URL é alcançável |
| `ProcessManagementController` (crédito) | monta o payload à mão e já anonimiza email, telefone e NIF dos titulares para os quatro papéis — **mas** (a) envia `birth_date` sem condição (`:3233`), (b) anonimiza o nome com `explode(' ', $name)[0] . ' (Anónimo)'`, o padrão que aqui foi substituído por uma constante justamente por deixar passar o primeiro nome verdadeiro, e (c) **procura por nome de titular** (`:1954`), o mesmo oráculo descrito acima. É a superfície do LF-100236 (`task15` reescreve este ficheiro), por isso fica **assinalado para esse card** em vez de corrigido aqui |

Os dois rótulos («Cliente (Anónimo)» na lista e no detalhe) **etiquetam um
campo que a limpeza já esvaziou** — nunca sobrepõem. Escrito ao contrário, o
rótulo encobre a limpeza: tire-se `name` de `CLIENT_SCOPED_KEYS` e o **ecrã**
continua a dizer «Cliente (Anónimo)» enquanto o payload leva o nome
verdadeiro, que é exatamente como uma fuga sobrevive a um passe de browser. E
a lista só rotula as linhas que **tinham** cliente: uma apólice importada sem
proposta não tem tomador nenhum, e dizer-lhe «Cliente (Anónimo)» fazia o
coordenador ler «está escondido» onde não há nada.

Varrimento dos contentores de pessoal (confirmado na revisão): `user`,
`creator`, `assignee`, `supervisor` e `changed_by` **não são** registos de
cliente, e os emails de clientes vivem **só** em `policyholders` e
`insured_people` — não há um gémeo achatado de `client_name` para o email. É
por isso que a regra de contexto do `email` é suficiente.

A lista de chaves é a **guarda**; o varrimento de valores do teste é a
**rede** — e é a rede que torna os buracos da lista sobreviveis. O revisor
independente pôs isto à prova: construiu um registo de cliente pendurado numa
chave (`tomador`) deliberadamente fora de `CLIENT_RECORD_KEYS`, a limpeza
deixou-o passar e **o teste apanhou-o**, porque procura *valores* em toda a
árvore e não chaves conhecidas. A ressalva mantém-se: só apanha os campos que
o fixture planta.

> **Aviso para quem mexer nos eager loads:** `withoutClientIdentity` é uma
> *denylist* — apaga as chaves que conhece, por isso um campo de cliente que
> chegue com uma chave nova passa (foi assim que `client_name` escapou). O que
> a mantém segura hoje é o carregamento estreito das relações
> (`policyHolder:id,…,name`). Alargar um desses carregamentos, ou acrescentar
> uma coluna a `policyholders` / `insured_people`, reabre o buraco se a chave
> não for acrescentada a `CLIENT_IDENTITY_KEYS`.

**Reatribuição:** o coordenador deixa de poder reatribuir propostas
(`ProcessAssignmentService::REASSIGN_ROLES`, o middleware da rota e o cartão
no ecrã). Era a única escrita que lhe restava nesta página e trazia com ela,
nas props, a lista de **toda a empresa** com id, nome e **email** de cada
possível responsável. Isto inverte `test_coordinator_can_reassign` /
`_national_` (atualizados no mesmo commit): a permissão é anterior à decisão
de 20/09 de que o dashboard do coordenador é uma leitura da rede. Se a L&F
quiser coordenadores a reatribuir, volta em card próprio.

## Correções neste PR

1. **Rede inteira nos separadores C's / DE's / DDJ's** do Coordenador
   Nacional (era a subárvore; ver acima). `team.network` no payload.
2. **Tooltips** em todos os cartões e gráficos dos separadores de rede (os
   gráficos não tinham; a lista «Produção por …» passou a ser cartão
   marcado), com o «de quem» correto: «de todos os consultores da L&F», «de
   <nome>» quando alguém está escolhido. Nos dashboards de ramo (DE, DDJ,
   Coordinator, CEO) o texto continua «da equipa».
3. **`/proposta/revisao`** e o detalhe de proposta / apólice deixam de dar 404
   ao Coordenador Nacional, **com** a anonimização acima.
4. **Anonimização no payload** (nome e NIF do tomador) e **fim da
   reatribuição** para os papéis de coordenador — ver a secção anterior.
5. **«Com equipa» desligado nos separadores de rede** — mantinha as contas
   disjuntas (ver a tabela do C's). *(Depois o #367 tirou o interruptor de
   todo.)*
6. **«Mais >>» com marcador `scope=network`** em vez de enumerar todos os ids
   no URL.

## Perguntas de produto (não alteradas)

1. **Trainees e outros papéis** — a rede tem 3 separadores (C's, DE's,
   DDJ's). Os 5 estagiários (`Trainee`) e um eventual `Coordinator` regional
   não aparecem em nenhum. Acrescentar separador, ou juntá-los aos C's?
2. **CEO** — tem o mesmo problema da subárvore (vê 9 dos 377 consultores e 0
   DDJ). Aplicar a mesma regra em LF-1378?
3. **Carteira pessoal do coordenador** — a barra existe mas o desbloqueio
   automático não corre para este papel. Esconder a barra, ou passar a
   verificar o papel?
4. **Meta de financiamentos** — 375 000 € por defeito faz sentido para a
   produção própria de um coordenador? Se não, definir a linha
   `NationalCoordinator` em `commission_settings` (ou esconder a barra).
5. **Top 3 no Pessoal** — o coordenador nunca aparece; manter como leitura
   da rede, ou substituir por outra coisa?
6. **«Mais >>» de crédito** — só bate certo depois do LF-100236; confirmar
   a ordem de merge (#338 → este → `task15`, ou `task15` primeiro). O
   marcador `scope=network` já vai nesses links, mas as páginas de crédito
   ainda não o resolvem (é código do `task15`), por isso hoje caem no âmbito
   próprio do papel — o mesmo que faziam antes.
7. **Reatribuição pelo coordenador** — retirada (ver acima). Se era
   intencional, é um card próprio para a repor.
7. As perguntas do LF-1390 (carteira sem janela, propostas «Cancelada»,
   funil de propostas, produção líquida) aplicam-se igualmente. A de «ano
   civil vs 12 meses» foi decidida pelo André a 21/09/2026: 12 meses móveis,
   já aplicado a este Pessoal.
