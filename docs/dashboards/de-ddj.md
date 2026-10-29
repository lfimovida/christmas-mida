# Dashboards do Diretor de Equipa e do DDJ — número → definição → verificado

Referência do LF-1391 (decisão do cliente de 20/09/2026), pelo método do
LF-1390 (`docs/dashboards/consultor.md`): inventariar cada número, escrever a
definição (tabela · filtro · período), confirmar numa amostra da base de dev e
pôr a definição num tooltip «i» no próprio cartão.

Papéis: **`TeamDirector`** (Diretor de Equipa) e **`JuniorDistrictDirector`**
(Diretor Distrital Júnior). Os dois têm exatamente os mesmos quatro separadores
e o mesmo código — `TeamDirectorDashboard.jsx` e
`JuniorDistrictDirectorDashboard.jsx` são hoje ficheiros idênticos a menos do
nome — e só diferem no que a base de dados diz sobre quem está abaixo deles.

Código: `app/Http/Controllers/DashboardController.php` (`index()` para o
Pessoal, `team()` → `teamMembers()` → `buildTeamPayload()` para a Equipa,
`leads()` e `charges()`), `app/Services/Reminders/AtRiskPolicyService.php`,
`resources/js/Components/Dashboard/{TeamDirectorDashboard,JuniorDistrictDirectorDashboard,Personal,Team,TeamMemberCarousel,TeamProduction,Leads,CollectionsPanel}.jsx`.
Os textos dos tooltips vivem em `HINTS` (Personal.jsx), `CHART_HINTS` e os
`hint=` dos contadores (Team.jsx), `KPI_HINTS` / `PROPOSAL_STAGE_HINTS`
(Leads.jsx) e `summaryHints` / `sectionHints` / `stageHints` / `priorityHints`
(CollectionsPanel.jsx).

**Verificação** (coluna «verificado»): a 21/09/2026, sobre a base de dev (dump
de produção), correndo o próprio controlador autenticado como o DE **id 14** e
como o DDJ **id 7** — os únicos dois com hierarquia ligada — e recomputando
cada contador com SQL independente, no mês atual e em «Desde sempre», nos dois
modos do interruptor da Equipa (o interruptor saiu depois, no #367). Só se transcreveram contagens e somas; nunca
dados pessoais. Testes automáticos: `tests/Feature/TeamDashboardNumbersTest.php`
(números, subárvore, equipa vazia, âmbitos) e
`tests/js/teamDashboardTooltips.test.mjs` (todos os cartões dos dois dashboards
têm tooltip, nos quatro separadores).

## O que o DE e o DDJ veem

| Separador | Quem entra | De onde vem |
|---|---|---|
| **Pessoal** | A produção **própria** do diretor. | `index()` — a mesmíssima rota, o mesmo método e o mesmo componente que o consultor usa (`config/lf.php` dá `role_reference = people` aos três papéis, por isso não há redireccionamento). Todos os números da tabela de `consultor.md` valem aqui tal e qual. |
| **Equipa** | A **estrutura inteira abaixo** do diretor (LF-100342): os subordinados diretos no carrossel, cada um a contar também quem está abaixo dele — seja qual for o papel (consultores, DE, DDJ, papéis administrativos). | `team()` → `teamMembers()` (diretos pelo **pai efetivo**, `App\Support\ProductionStructure`) → `buildTeamPayload()`. O próprio diretor **não** entra: vive no Pessoal (#367). |
| **Leads** | O diretor **e toda a sua estrutura**. | `leadsScopeIds()` = `getAllSubordinates()` + o próprio — a mesma visibilidade do CRM de leads. |
| **Cobranças** | O diretor **e a sua estrutura**. | `AtRiskPolicyService::scopeFor()` → `getTeamMembers()` + o próprio (DE = diretos; DDJ = subárvore completa). |

**Três separadores em quatro não são pessoais.** Só o Pessoal é do próprio. É
a maior diferença face ao dashboard do consultor, onde os quatro números falam
todos da mesma pessoa, e é a origem da correção 2 abaixo.

### Quem conta para a produção de equipa (LF-100342)

Reunião de 25/09: a soma da produção de equipa tem de incluir **todos** os
consultores e administradores da estrutura. Há uma só definição, em
`App\Support\ProductionStructure`, usada pelo separador Equipa, pelos
separadores de ramo do Coordenador (`subtreeMembers()`), pela «Produção de
Equipa» da Análise de Performance e pela base «estrutura» do Ranking:

- **equipa = toda a gente abaixo da pessoa**, a qualquer profundidade, **seja
  qual for o papel**; a produção da própria pessoa fica no separador Pessoal /
  na «Produção Pessoal» (decisão do #367, validada a 23/09). A base «estrutura»
  do Ranking soma a pessoa mais a equipa, como sempre somou;
- cada pessoa tem **um só pai efetivo**: a linha de `supervisions` ativa hoje
  (a mais recente, se houver várias), senão `users.supervisor_id`. Assim quem
  só está ligado pela tabela de supervisões entra, e quem está ligado pelos dois
  caminhos entra **uma vez** (a dupla contagem da [[LF-100118]] não volta);
- travessia com «já visto»: um ciclo em `supervisor_id` não pendura o pedido.

Medido em dev a 27/09/2026 (só contagens, produção de seguros ativa de 2026):
com a regra antiga (só `supervisor_id`) o CEO perdia 1 pessoa ligada só pela
tabela `supervisions`, e a «Produção de Equipa» da Análise de Performance
perdia os papéis sem grupo próprio (ex.: Coordenadora Administrativa).
Incluir o próprio na Equipa foi medido e **não** adotado: a Equipa do CEO
duplicava (+99 %), a dos 4 diretores com estrutura subia 0–71 %, e os 3
diretores sem estrutura veriam no separador Equipa uma cópia do Pessoal em vez
de «ninguém para analisar» (o sinal da LF-1414). Nas 35 supervisões
ativas de dev não há nenhuma que discorde de `supervisor_id` (34 iguais, 1 com
`supervisor_id` nulo). O que continua de fora é quem não tem superior nenhum
(LF-1414: 348 dos 381 consultores de dev) — isso é configuração, não código.

**Não mudou:** as comissões (`subordinatesAt()`, com datas por mês de
comissão) — são outra fronteira e a decisão sobre a fonte autoritativa é da
[[LF-100118]]; os separadores de rede (C's/DE's/DDJ's do Coordenador Nacional,
por papel); Leads e Cobranças (fronteiras de autorização, `getTeamMembers()`).

### Âmbito de visibilidade por cargo (LF-100309)

Quem o separador **Equipa** mostra ao DE e ao DDJ é decidido por uma definição
de backoffice — Definições Gerais → «Âmbito de visibilidade por cargo»
(`visibility_scope_by_role`, lida só por `App\Support\VisibilityScope`). A
mesma definição governa o organograma e a lista/ficha de candidatos do
Recrutamento.

| Valor | Separador Equipa |
|---|---|
| `propria_estrutura` (omissão) | O que está descrito acima: os subordinados diretos no carrossel, a subárvore nos números. |
| `rede_inteira` | O nível abaixo em **toda a empresa** — DE → todos os consultores, DDJ → todos os DE — pelo mesmo caminho de rede dos separadores do Coordenador Nacional (LF-1374). As listas do «Mais >>» continuam limitadas à estrutura (LF-100264) e o separador avisa (`drilldown_limited`). |

Leads e Cobranças **não** são governados pela definição: espelham o CRM de
leads e as Apólices em Risco, que são fronteiras de autorização próprias.

### ⚠️ «A tua equipa» quer dizer três coisas diferentes no mesmo dashboard

> **Atualização [[LF-100264]] (decisão do André, 20/10/2026).** Para VER, a
> equipa de um Diretor de Equipa passou a ser a estrutura toda abaixo dele:
> `User::getTeamViewScope()` (TeamDirector → `getAllSubordinates()`; os outros
> papéis = `getTeamMembers()`). As listas do «Mais >>», as Cobranças
> (`AtRiskPolicyService::scopeFor`), /processos, os documentos e a Mida de
> leitura usam-na; um DE com dois níveis lê o mesmo número no cartão e na
> lista. Para EDITAR (cargos, ficha, processos, escrita da Mida) continua
> `getTeamMembers()` — só os diretos. O texto abaixo descreve o estado
> anterior e fica como histórico; a tabela VER/EDITAR está no PR do card.

Não assumas que os âmbitos batem certo — **não batem**, e não é um descuido
deste PR: são três funções distintas, escritas em alturas diferentes, e este PR
documentou-as em vez de as unificar (mexer nelas muda a visibilidade do CRM de
leads e da página Apólices em Risco, que não são deste card).

| Separador | Função | Inclui o próprio? | Profundidade |
|---|---|---|---|
| **Equipa** | `teamMembers()` = `ProductionStructure` (pai efetivo: `supervisions` ativa, senão `users.supervisor_id`) | **Não** | Diretos no carrossel; a subárvore nos números, sempre (desde o #367 não há interruptor; chip «Inclui a estrutura» quando alguém do carrossel tem gente abaixo, LF-100336) |
| **Leads** | `leadsScopeIds()` = `User::getAllSubordinates()` | **Sim** | Subárvore completa, para os dois papéis |
| **Cobranças** | `AtRiskPolicyService::scopeFor()` = `User::getTeamMembers()` | **Sim** | **Depende do papel**: `TeamDirector` → só os **diretos**; `JuniorDistrictDirector` → subárvore completa |

Exemplo mínimo, um DE com **C1** abaixo e **C2** abaixo de C1:

| Separador | Conjunto | Contagem que aparece |
|---|---|---|
| Equipa | {C1, C2} | 2 pessoas |
| Cobranças | {DE, C1} | «(2 pessoas ao todo)» |
| Leads | {DE, C1, C2} | «(3 pessoas)» |

Os dois «2» são **conjuntos diferentes** — um tem o C2 e não o DE, o outro tem
o DE e não o C2. Em dev isto nunca se vê porque a equipa do único DE com gente
ligada é **plana** (7 consultores, nenhum com subordinados): sem ninguém a dois
níveis, a diferença entre os três reduz-se ao **próprio** — DE 14: Equipa 7,
Leads 8, Cobranças 8. É a mesma diferença que um DDJ tem sempre, porque a
`getTeamMembers()` de um DDJ já é a subárvore — DDJ 7: Equipa 9, Leads 10,
Cobranças 10. (Medido na base de dev a 21/09/2026.)

Ver as perguntas de produto 4 e 6: é uma decisão da L&F, não uma escolha
técnica, se as Cobranças de um DE devem ser a estrutura toda ou só os diretos.

**Onde isto se vê no ecrã ([[LF-100264]]).** As listas abertas em «Mais >>»
são narradas pelo `ProposalsController`, que intersecta os ids do link com
`getTeamMembers()` — ou seja, com a terceira definição. Para um DE com dois
níveis, o cartão «Ativas» conta a subárvore e a lista mostra só os diretos: na
validação em browser, **um cartão de 56 sobre uma lista de 27**. Nunca mostra a
mais (a lista é sempre um subconjunto do contado) e um DDJ não é afetado,
porque o `getTeamMembers()` desse papel já é a subárvore — a mesma navegação
deu 236 = 236.

Não se corrigiu aqui, porque `getTeamMembers()` é a **fronteira de autorização
da empresa** — **22 chamadas em 11 ficheiros** fora deste PR (contagem de
21/09/2026, linhas de comentário excluídas; mais a que este PR acrescenta).
São **três** no `StaffController`: a guarda `assertCanManageRoleFor()` que faz
`abort(403, 'Só pode alterar cargos de membros da sua equipa.')` (:97), a flag
`$canEditRole` do ecrã (:775) e a própria rota de escrita `update()` (:823).
Dela dependem ainda os documentos (`DocumentsController:174`,
`CCDocumentController:937`), os recibos de comissão
(`CommissionReceiptController:63`), os processos de crédito
(`ProposalsController` ×5, `ProcessManagementController` ×4), o
`User::canViewUserPerformance()` e o que a Mida revela (`MidaToolRegistry` ×3,
`MidaDigestService:308`). Alargá-la para o `TeamDirector` dava-lhe, sem ninguém
decidir, poder para **mudar o cargo de um subordinado de 2.º nível** e para ler
os documentos e os processos dele. É o [[LF-100264]].

O que se corrigiu foi a **promessa**: `team.drilldown_limited` é calculado no
servidor — compara os `scope_ids` contados com o que o destino vai honrar — e o
separador diz, na página e não só no tooltip, que as listas podem vir mais
curtas e que **o número do cartão é o correto**. O aviso aparece só quando é
verdade (nunca num DDJ, nunca num DE de equipa plana, nunca no CEO, cujo ramo
no `ProposalsController` não intersecta nada) e desaparece sozinho quando o
[[LF-100264]] for feito.

**O outro lado do mesmo problema, e este corrigiu-se ([[LF-1374]]).** O
«Mais >>» do cartão «Pendentes» (Propostas, seguros) do separador Equipa saía
**sem `status_id`**: o cartão contava os seis estados pendentes e a lista abria
com **todas** as propostas de seguro do período, aprovadas e recusadas
incluídas. Em validação de browser, **cartão a 0 sobre uma lista de 1** — a
proposta 44, `proposal_status_id = 1`, «Aprovada». Aqui o número também estava
certo; o que mentia era o destino.

Não era regressão dos merges de 22/09: a chamada estava nua em
`4b4642da9`, `6747934c7`, `3a5042342`, `2ed8a5918` e `85d6ccb7b`. O que mudou
foi o **raio**: o `Team.jsx` é o separador Equipa/rede de cinco dashboards
(CEO, Coordenador, Coordenador Nacional, DE e DDJ), e com o [[LF-1374]] o mesmo
link passou a apontar à rede toda — na produção, os 378 consultores da empresa
sob um título que diz «Pendentes».

A correção é uma palavra (`proposalsLink('pending')`, como no Pessoal desde
cb38d3e29) e o comentário que a justificava a menos foi apagado: dizia que a
lista filtra por um único estado e por isso não podia receber nenhum — verdade
quando foi escrito (1df4c20cc, 05/08), falsa cinco dias depois, quando o
`ProposalStatus::PENDING_FILTER_VALUE` passou a exprimir o grupo. O docblock
desse modelo já prometia que contador, filtro da lista e aviso de «pendentes de
meses anteriores» leem todos a mesma regra.

**E o mesmo em miniatura no bloco Intermediação ([[LF-1374]], corrigido).** O
«Mais >>» do cartão «Pendentes» do crédito ia para `route("processes")` **nu**,
enquanto os cinco irmãos do mesmo bloco passam pelo `creditLink(...)`. Na
Equipa de um DE: cartão a **4**, quadro a **6** — os dois a mais são os
processos do próprio diretor, que este separador exclui de propósito. No
Pessoal da mesma pessoa: **2** contra **4**.

Os comentários do componente justificavam duas coisas — mandar «Pendentes» ao
quadro (atravessa todas as fases abertas, e nenhuma página mostra isso) e
deixar cair o **período** (decisão de 5 de agosto). Nenhuma delas justificava
deixar cair as **pessoas**; a exceção era sobre o destino, não sobre a
audiência.

E o defeito era mais fundo do que o link: o `ProcessManagementController::index()`
**não recebia sequer a `Request`**, por isso o quadro não podia honrar o
narrowing nem que o link o levasse — os `consultant_ids` só eram lidos no
`getProposalsWithSearch()`, por onde o quadro não passa. Medido: com os
parâmetros já no URL, o quadro continuava a responder 6. Corrigiram-se os dois
lados, e a lista passa a mostrar o chip do filtro como as páginas de etapa e de
concluídos já faziam.

E o chip trouxe consigo a sua própria armadilha, apanhada em revisão: um filtro
que se **afirma** tem de ser verdadeiro, reversível e sobreviver ao clique
seguinte. As três falharam.

**Reversível.** O ✕ limpava só `consultant_ids` + `team_roots`, portanto era
inerte no caminho do marcador de rede. A causa não era faltarem chaves: eram
**duas listas** — a que estreita e a que se limpa — crescidas em alturas
diferentes. Passam a ser uma (`CREDIT_SCOPE_KEYS`), de onde o chip deriva as
suas, e um teste PHP prende-lhe a terceira, que é o que o servidor lê.

**Verdadeiro.** A frase do chip dizia «esta lista é mais curta do que o contador
do dashboard» — falsa precisamente no caso que existe para cobrir. A comparação
tem **duas** variáveis por baixo, as pessoas *e o período*, e com uma subárvore
povoada de processos com mais de um mês a segunda inverte a primeira: medido,
contador 2 contra quadro 3. Passa a dizer o **mecanismo** («só os consultores da
tua estrutura, não os da rede toda»), que é verdade em qualquer combinação.

**Sobrevive ao clique.** O quadro estreitado largava o estreitamento na primeira
navegação, porque cada `route(...)` interno reconstrói o URL pelo nome da rota:
coluna a 4, clique, lista de 6, com o chip no ecrã a garantir um filtro. O
percurso inteiro — quadro → coluna → lista → **Voltar** → detalhe → **Voltar** —
passa pelo `creditRoute`, e a varredura que o prende olha para o **destino**, não
para a forma da chamada: uma navegação escrita com variável intermédia (forma que
já existe no repo) passava pela primeira versão dela.

Convenções (iguais ao consultor): **período por defeito** = mês atual
(`applyDateRange`); «Desde sempre» (`period=all`) retira o limite; cada bloco
tem o seu seletor de datas que prevalece. **Atribuição de crédito** =
`assigned_id ?? creator_id`. **Atribuição de seguros** = `policies.user_id` /
`proposals.creator_id`.

## Separador Pessoal

Idêntico ao do consultor — **mesma rota, mesmo código, mesmos tooltips**. A
tabela completa está em `docs/dashboards/consultor.md`; não se repete aqui para
não haver duas versões a divergir. Verificado de ponta a ponta nos dois
utilizadores:

| Número | Verificado (DE 14 · DDJ 7, desde sempre) |
|---|---|
| Apólices · Ativas | 83 · 62 |
| Apólices · Canceladas | 18 · 9 |
| Propostas · Recusadas / Pendentes | 0/0 · 0/0 |
| Escrituras · Efetuadas / Por registar / Agendadas | 0/2/0 · 0/0/0 |
| Intermediação · Escriturados / Descontinuados / Cancelados / RGPD / Pendentes | 2/5/0/0/1 · 0/1/0/0/0 |
| Carteira pessoal (barra API) | 35 704,72 · 33 477,59, ambas desbloqueadas |
| Meta de financiamentos | 0 · 0, contra 375 000 |
| Produção · Seguros (2026, por mês) | 2 038,32 / 79,08 / 423,84 / 0 / 378,60 / 0 / 68,04 · tudo a 0 |

Todos batem certo com a recomputação em SQL, contador a contador, no mês atual
e em «Desde sempre». **Três diferenças legítimas** face ao consultor, todas por
desenho:

1. **A barra da carteira usa sempre o limiar do Consultor** (20 000 por
   defeito), não o do papel do observador. É deliberado e já estava comentado
   no código: o `wallet_unlocked` que a barra anuncia é escrito pelo
   `ConsultantWalletUnlock`, que mede contra essa linha. As linhas acima de
   Consultor na tabela «Desbloqueio de Carteira» são limiares de **equipa**
   (`team_wallet_unlocked`), que ainda não têm barra nenhuma.
2. **A meta de financiamentos** vem de `getFundingAnnualTarget($user_role)`, ou
   seja é a meta do papel do observador — a do DE não é a do consultor. A soma
   é a mesma do consultor: escrituras próprias dos últimos 12 meses móveis
   (decisão do André de 21/09/2026, LF-1390).
3. **O Top 3** compara o observador com os seus pares do mesmo papel
   («Diretores de Equipa», «Diretores de Distrito Júnior») e não com os
   consultores, e o tooltip diz que o pódio é sobre produção **individual** —
   os diretores são os únicos para quem essa distinção significa alguma coisa.

## Separador Equipa

Todos os contadores: as mesmas tabelas, filtros e datas do separador Pessoal,
trocando «o utilizador» por «os ids da equipa». As definições estão nos
tooltips de cada cartão e são as do consultor com o sujeito mudado.

| Número | Definição | Verificado (DE 14 · DDJ 7) | Observações |
|---|---|---|---|
| Carrossel «Equipa» | Os diretos pelo pai efetivo (`ProductionStructure::directReportIds`), ordenados por nome. O próprio não entra. Antes da LF-100342: só `users.supervisor_id = observador`. | 7 consultores · 8 consultores | O DDJ de dev **não tem DE nenhum abaixo**: os 4 DE reportam ao CEO. Ver perguntas de produto. |
| Chip «Inclui a estrutura» (ex-interruptor Individual / Com equipa) | O interruptor saiu no #367: o separador Equipa conta SEMPRE cada cartão do carrossel por si **mais** toda a gente abaixo dele (`subtreeByRoot`, um `SELECT` por nível, com guarda de ciclos e limite de 10 níveis). O gráfico e a lista mostram o chip «Inclui a estrutura» só quando alguém do carrossel tem gente abaixo (`scope_available`); nos separadores de ramo e de rede não há chip (LF-100336). | sem chip (nenhum dos 7 tem equipa) · com chip | Antes do LF-100336 os separadores de ramo de um Coordenador mostravam «Individual», um modo que já não se escolhe. |
| Apólices · Ativas | `policies` · `user_id IN (ids)` · estado «Ativa» · `cancel_date IS NULL` · por `start_date` · período. | 0 / 75 · 0 / 102 (mês / desde sempre) | |
| Apólices · Canceladas | `policies` · `user_id IN (ids)` · `cancel_date IS NOT NULL` · por `cancel_date` · período. | 0 / 6 · 0 / 7 | |
| Propostas · Recusadas / Pendentes | `proposals` · `creator_id IN (ids)` · setor seguros · estado · por `created_at` · período. | 0/0 · 0/0 | As 95 propostas de seguro de dev estão «Aprovada». |
| Escrituras · Efetuadas | `fundings` · `user_id IN (ids)` · por `deed_date` · período. | 0 / 0 · 0 / 2 | |
| Escrituras · Por registar | processos de crédito dos ids na fase «Escriturado» sem `Funding` · por `escriturado_at` · período. | 0 · 0 | **Tooltip corrigido**: dizia «Período pela data da escritura», que é precisamente a data que ainda não existe. |
| Escrituras · Agendadas | fase «Escrituras Agendada» · por `created_at` · período. | 0 / 1 · 0 / 1 | **Tooltip corrigido**: não dizia qual era o período. |
| Intermediação · Escriturados / Descontinuados / Cancelados / RGPD recusado / Pendentes | `stage` · por `created_at` · período. | 0/7/1/0/2 · 2/9/0/1/5 (desde sempre) | As cinco cobrem todos os processos dos ids. |
| Produção por consultor (lista) | Reparte o bloco «Apólices» / «Escrituras» pelas pessoas do carrossel, da maior para a menor; no separador Equipa cada linha traz a estrutura dela (chip «Inclui a estrutura»). Segue o período **desse bloco**, não o da página. | soma = 26 750,51 = SQL sobre os `scope_ids` · soma = 54 441,56 (seguros) e 283 500,00 (financiamentos) = SQL | **A invariante do cartão**: totais = soma dos membros mostrados, nos dois utilizadores. Quem não produziu é contado («outros N sem produção»), não listado. |
| Produção · Seguros (gráfico) | API das apólices dos ids, estado «Ativa», sem `cancel_date`, por mês de `start_date`, no ano escolhido. | DE: 630,53 / 250,56 / 441,48 / 777,78 / 0 / 2 138,04 · DDJ: 0 / 795,72 / 1 185,22 / 3 510,09 / 2 138,40 / 143,16 / 1 008,61 | **Passou a ter tooltip neste PR.** O ano do gráfico é independente do período dos blocos. |
| Produção · Financiamentos (gráfico) | `fundings.deed_amount` dos ids, por mês de `deed_date`, no ano escolhido. | — | **Passou a ter tooltip neste PR.** |

### Equipa vazia

Na base de dev, **3 dos 4 Diretores de Equipa (ids 15, 99 e 120) não têm
ninguém ligado** e veem uma Equipa vazia. O carrossel já explica («Ainda não há
ninguém para analisar aqui.») e os contadores ficam todos a zero — confirmado
em teste: `whereIn('user_id', [])` dá zero, nunca o total da empresa. É o
comportamento certo, mas a causa é de dados, não de código: **349 dos 377
consultores de dev não têm `supervisor_id`**. Enquanto a L&F não ligar a
hierarquia, o separador Equipa destes três diretores é uma página de zeros
legítima.

O próprio DDJ reporta a um **Consultor** (id 6) e os 4 DE reportam ao **CEO**.
A `supervisor_id` de dev não está ordenada por papel; nada no dashboard assume
que esteja, e o carrossel deriva a sua legenda dos papéis que lá estão
(«consultores», e não «diretores de equipa»).

## Separador Leads

Mesmos cartões e mesmas definições do consultor (`docs/dashboards/consultor.md`)
com **um âmbito diferente**: `leadsScopeIds()` devolve `getAllSubordinates()` +
o próprio. O ecrã já o dizia e continua a dizê-lo, em `scope_label`: «Tu e a tua
equipa (8 pessoas)» para o DE 14 e «(10 pessoas)» para o DDJ 7. Verificado: 8 e
10 ids, contra as 2 leads de dev, que estão na pool sem dono — daí os zeros.

## Separador Cobranças

Mesmos 16 cartões do consultor, lidos do último sincronismo Real Vida
(`rvs_snapshot_receipts`), **sem período**. O âmbito é
`AtRiskPolicyService::scopeFor()`: 8 carteiras para o DE 14 (150 apólices em
cobrança, 199 recibos) e 10 para o DDJ 7 (146 apólices, 202 recibos).

**Corrigido neste PR (correção 2).** Os dezasseis tooltips diziam «só das
apólices de que és consultor» a toda a gente. Para um diretor isso é falso por
construção — 150 apólices contra as 83 dele — e é exatamente a frase que faria
alguém abrir um bug. O âmbito passa a vir do servidor
(`resultados.scope_label`, escrito a partir dos mesmos ids com que os
contadores foram feitos) e aparece também por cima dos quadros, não só dentro
do ⓘ. O consultor continua a ler o que lia.

| Âmbito | Texto |
|---|---|
| 1 carteira (consultor, ou diretor sem ninguém ligado) | «só das apólices de que és consultor» |
| N carteiras (DE, DDJ, Gestora de Crédito) | «das apólices da tua carteira e das da tua equipa (N pessoas ao todo)» — N conta o próprio |
| Toda a empresa (CEO, Financeira, Administrativa) | «de toda a carteira da L&F» |

## Correções neste PR

1. **A Equipa abre na hierarquia.** *(Superado: o #367 tirou o interruptor e
   o separador Equipa passou a somar SEMPRE a estrutura, para qualquer papel; o
   `defaultTeamScope()` foi apagado no LF-100336. Fica o registo do que se
   corrigiu na altura.)* `defaultTeamScope()`: para `TeamDirector` e
   `JuniorDistrictDirector` o separador Equipa abre em «Com equipa», ou seja com
   cada pessoa do carrossel a valer pela sua estrutura, o que é o mesmo que
   dizer que os contadores cobrem a **subárvore inteira**. Antes abria em
   «Individual» e quem estivesse mais fundo do que um subordinado direto não
   entrava em número nenhum do separador — no dev, o consultor 184, que está sob
   o consultor 181, que está sob o DDJ. O interruptor existia; estava a um
   clique, desligado por defeito, e por definição invisível para quem não
   soubesse já que o número estava curto. «Individual» continua disponível e
   passa a ser escrito no URL (`team_scope=personal`), para que uma escolha
   deliberada sobreviva ao defeito do papel. Papéis sem gente abaixo de ninguém
   no carrossel (o caso do DE 14) não mudam um único número: os dois modos dão o
   mesmo e o interruptor nem é oferecido.
2. **Cobranças diz de quem são os números** — ver acima.
3. **A promessa do interruptor passou a ser verdade.** *(O interruptor saiu
   no #367; o aviso sobre as listas de «Mais >>» continua.)* O tooltip dizia que a
   escolha Individual / Com equipa se aplicava «às listas abertas em "Mais
   >>"». Para um DE com dois níveis não se aplica — ver o aviso dos três
   âmbitos. Agora o separador diz o contrário, e só quando é o caso
   ([[LF-100264]]).
4. **Tooltips**: os dois gráficos de produção do separador Equipa tinham o
   marcador `data-dashboard-card` mas nenhum ⓘ; passaram a ter. Os tooltips de
   «Agendadas» e «Por registar» da Equipa passaram a dizer o período (o de «Por
   registar» dizia o período errado).

## Perguntas de produto

1. **O carrossel da Equipa deve mostrar a subárvore inteira em vez dos
   subordinados diretos?** A opção tomada mantém o carrossel nos diretos (é
   quem o diretor gere) e põe a subárvore nos números, com cada cartão a dizer
   «+N na equipa». A alternativa — pôr toda a gente no carrossel — duplica
   pessoas na lista «Produção por consultor» (o pai aparece com a equipa e o
   filho outra vez sozinho) e mistura papéis na mesma fila.
2. **Na base de dev o DDJ não tem Diretores de Equipa abaixo** (tem 8
   consultores diretos) e os 4 DE reportam ao CEO. O card diz «DDJ → os seus DE
   e consultores». É a `supervisor_id` que está errada, ou o distrito é mesmo
   assim? O código trata os dois casos sem alterações.
3. **349 dos 377 consultores de dev não têm `supervisor_id`.** Enquanto assim
   for, a Equipa de 3 dos 4 DE é uma página de zeros. Quem liga a hierarquia, e
   quando?
4. **Leads e Cobranças são da estrutura, o Pessoal é do próprio.** Confirmar que
   é isto que a L&F quer: um diretor que queira ver *só as suas* cobranças não
   tem hoje forma de o pedir.
5. **A meta de financiamentos do DE/DDJ** é a do papel dele
   (`getFundingAnnualTarget`). Confirmar os valores em `commission_settings`
   para estes dois papéis — em dev ambos leem os 375 000 por defeito.
6. **As Cobranças de um DE devem ser a estrutura toda ou só os diretos?** Hoje
   são só os diretos (`getTeamMembers()` devolve os diretos para
   `TeamDirector` e a subárvore para `JuniorDistrictDirector`), enquanto as
   Leads do mesmo DE são a estrutura toda e a Equipa é a subárvore. Ver o aviso
   dos três âmbitos acima. Qual das três é a definição que a L&F quer, para as
   outras duas irem atrás?
7. **A Equipa de um DE deve, por defeito, incluir a gente de outro diretor
   abaixo dele?** É o que o separador Equipa faz desde o #367 quando a
   hierarquia tem um diretor sob outro: soma sempre a estrutura de cada pessoa
   do carrossel. Em dev
   não acontece (nenhum consultor do DE 14 tem equipa), mas acontecerá assim
   que a `supervisor_id` for ligada a sério.
8. Mantêm-se todas as perguntas do consultor (`docs/dashboards/consultor.md`),
   porque o separador Pessoal é literalmente o mesmo ecrã.

## O que este PR não toca

- `Chart2.jsx`, `WeeklyDoughnutChart.jsx` e o bug da «4.ª semana até ao dia 28»
  (PR #341, LF-1375): **nenhum número destes dois dashboards depende deles**.
  Os gráficos daqui são `ProductionChart` → `Chart.jsx`; o `Chart2` e o
  `WeeklyDoughnutChart` só são desenhados no separador Análise da
  Coordenadora Administrativa, e o ciclo de semanas vive em `analyse()`, que
  estes papéis não chegam a abrir.
- `networkMembers()` / `NETWORK_WIDE_ROLES` (PR #340, LF-1374): são as abas
  C's / DE's / DDJ's do Coordenador Nacional, que passam por `des()`, `ddjs()`
  e `cs()`. O DE e o DDJ entram por `team()`, que continua a ser subárvore — os
  dois PR não se contradizem: um alarga o topo da rede, o outro aprofunda o
  ramo.
- A recursão sem guarda de `User::getAllSubordinates()` (uma query por nó, sem
  a proteção contra ciclos que `subtreeByRoot()` tem). Alimenta os **Leads** e
  as **Cobranças**, e aí a exposição continua de pé. Em dev não há ciclos
  nenhuns na `supervisor_id` (verificado: 0 ciclos, 0 auto-supervisões, 0
  órfãos), por isso não é um problema hoje — mas basta uma linha com
  `supervisor_id = id` para esgotar a memória do pedido.

  **O separador Equipa é a exceção, e por pouco não deixou de o ser.** A
  guarda é o `subtreeByRoot()` (limite de 10 níveis + filtro de «já visto»),
  mas o aviso do «Mais >>» chamava o `getTeamMembers()`, que para um DDJ é
  precisamente a recursão sem guarda: o mesmo `/painel/equipa` que respondia em
  **0,14 s** passou a estourar os **512 MB**. O aviso passou a ser calculado só
  para um `TeamDirector` — onde o `getTeamMembers()` é o
  `getDirectSubordinates()`, uma única query — e a propriedade ficou reposta.
  Fixada em teste: `a_self_supervising_viewer_does_not_bring_down_the_equipa_tab`.
  A lição é a do costume: uma propriedade que ninguém testa não sobrevive ao
  próximo bloco de código, por mais que esteja escrita aqui.

  **O único ciclo que esta página consegue alcançar é o observador a
  supervisionar-se a si próprio** — e não por sorte: fechar um ciclo obriga a
  que o superior do nó de entrada esteja dentro do ciclo, que é exatamente o
  que desliga esse nó dos subordinados do observador. Pôr `supervisor_id = id`
  num consultor não provoca ciclo nenhum aqui: **faz a pessoa desaparecer da
  Equipa do seu diretor**, calada, e leva a produção dela atrás. Não estoira —
  esconde. O diretor vê uma equipa mais pequena e não tem como saber porquê. É
  pré-existente, é da mesma família de «a hierarquia não está configurada», e
  está registado no [[LF-1414]]; fixado em
  `a_self_supervising_member_disappears_from_the_equipa_with_their_production`
  para que quem o corrigir veja o comportamento mudar de propósito.
