# Processos de Imobiliário — F5 (LF-100244)

Notas de implementação da quarta fatia do épico [[LF-1148]], empilhada sobre a
[[LF-100243]] (F4, PR #356). Como nas anteriores, o que aqui está são as
**decisões tomadas pelo agente** onde a especificação era omissa. Tudo é
revisável.

## O que espelha o quê

| Imobiliário (F5) | Fonte |
|---|---|
| `RealEstateOfferLink` + `/publico/proposta-imovel/{token}` | `RealEstateRgpdConsent` / `RealEstateListingContractRequest` (token de 64, tabela própria, prova com data/hora/IP) |
| `RealEstateOfferChoiceRequest` + `/publico/propostas-imovel/{token}` | `RealEstateListingContractRequest` (série de pedidos, substituição, prova) |
| `RealEstateCpcvSignatureRequest` + `/publico/cpcv-imobiliario/{token}` | `RealEstateListingContractController` (linha a linha) |
| `RealEstateCpcvClauseWriter` | `RealEstateListingTextWriter` / `FineReportWriter` (um turno, rascunho que a pessoa revê) |
| `RealEstateCreditHandoff` | `LeadController::convertToProposal` (criação + bloco de pós-commit) |
| `RealEstateOfferRegister` | exportação CSV do Centro de Leads (BOM UTF-8 + `CsvValue`) |

## 1. Propostas de compra — as duas vias

Resposta da Margarida (09/09, Q5): **as duas**, sendo a principal o comprador
por link público.

- **Link público** (`real_estate_offer_links`): um token por processo, criado e
  **revogável** pelo consultor. Não é para uma pessoa — circula com o anúncio —,
  por isso a página **não mostra nada do processo**: nem proprietário, nem NIF,
  nem número. Só o imóvel e o preço pedido, que já são públicos em
  `/imobiliario`. Tem teto próprio (`throttle:public-real-estate-offer`, dois
  baldes: por token e por IP), porque é a porta mais aberta da fatia.
- **Entrada manual**: o consultor regista à mão, e essa nasce já registada —
  quem a escreveu foi ele.

**A diferença face ao preço pedido é calculada ao vivo**, contra o preço que o
imóvel tem agora. Não há coluna `diferenca`: um preço revisto tornaria todas as
diferenças guardadas falsas no mesmo instante. O `asking_price_snapshot` existe
só para o ecrã poder dizer «o preço pedido era X quando esta proposta chegou e
está agora em Y» — comparar, não prometer.

**O estado é derivado das datas** (`recebida` → `registada` → `aceite` /
`recusada` / `retirada`), por ordem de irreversibilidade: nunca se mostra
«Aceite» sobre uma proposta que o comprador retirou.

## 2. «Recebida» não é «registada» — onde está o portão

É a regra que mais pesa nesta fatia, e está numa coluna só: `registered_at`.

| Entrada de fora | Onde aterra | O que a torna real |
|---|---|---|
| Proposta pelo link público | `real_estate_offers` com `registered_at = null` | `POST …/propostas/{id}/registar` (consultor autenticado) |
| Escolha do proprietário | `real_estate_offer_choice_requests.chosen_at` (+ IP, user-agent) | `acknowledge`/`accept` do consultor, que é o que marca a proposta aceite |
| CPCV assinado pelo link | `real_estate_cpcv_signature_requests.document_id` | `POST …/cpcv/validar`, que escreve `real_estate_cpcvs.signed_document_id` |

Uma proposta por registar **não** vai ao proprietário (o envio recusa-a), **não**
pode ser aceite, **não** dá origem a CPCV e **não** aparece no registo
descarregável. Um CPCV recebido **não** é o CPCV assinado do processo. E nenhuma
destas entradas escreve uma linha em `real_estate_process_stage_histories`.

A escolha do proprietário é a única coisa que gente de fora escreve e que **vale
por si** — é o acto dele, autenticado pelo token, com prova. Mas vale como
*escolha*, não como *aceitação*: quem aceita é o consultor.

**O que dá ao CPCV e à análise de crédito um negócio sobre que assentar é o
`dealOffer()`** — a proposta aceite e, na falta dela, a escolhida pelo
proprietário (desde que continue em vigor). Ou seja: a escolha do proprietário
*chega* para abrir a análise de crédito, e há um teste que o fixa. A aceitação
não é um portão; é o registo de que o negócio ficou fechado deste lado.

## 3. A página do proprietário (a que não tem desenho)

A Margarida disse-o ela própria: «ainda está por ser desenhado». Sem desenho, a
forma vem das duas páginas públicas que o módulo já tem — mesma moldura, mesmo
tom, mesmo mecanismo.

O que lhe é próprio é o **snapshot**: ele escolhe entre **o que lhe foi
enviado**, não entre uma consulta viva que muda debaixo dos pés de quem está a
ler (clicar numa proposta e escolher outra seria o pior defeito possível aqui).
E o que mudou desde então é **dito**:

- proposta retirada ou recusada → aparece marcada e não se pode escolher;
- propostas registadas que não foram nesta lista → **contadas**, não mostradas
  («escolhe entre estas, ou pede ao teu consultor a lista atualizada»);
- preço pedido diferente do que estava no envio → faixa a dizê-lo.

O mesmo do lado de dentro: o detalhe diz ao consultor quantas propostas
registadas ficaram de fora da lista que o proprietário tem.

**Registo de propostas**: CSV, do mesmo gerador nos dois lados (o que ele
descarrega tem de ser o que o consultor vê). CSV e não PDF porque não há gerador
de PDF do lado do servidor nesta casa, e fingir que há era pior. Passa por
`CsvValue` — o nome do comprador entra por um formulário público e anónimo e sai
num ficheiro que a L&F abre no Excel, que é o par exacto da injeção de fórmulas.
A versão do proprietário não leva contactos, NIF nem notas internas.

## 4. CPCV — sem template, e de propósito

Resposta da Margarida (09/09, Q6): **cada CPCV é diferente**; a Mida ajuda a
redigir, mas **as cláusulas são escritas pelo consultor**. Por isso:

- `real_estate_cpcvs.clauses` nasce **vazio**. Não há cláusulas semeadas, não há
  modelo, não há uma linha de texto jurídico nosso em lado nenhum.
- `RealEstateCpcvClauseWriter` recebe **a instrução do consultor** («o sinal é de
  10% pago na assinatura») e devolve **essa instrução em linguagem de cláusula**.
  Uma cláusula de cada vez. **Sem instrução não há rascunho** — é a fronteira
  entre «ajudar a escrever» e «escrever».
- O prompt proíbe acrescentar prazos, montantes, penalizações, condições
  suspensivas ou foros que não tenham sido pedidos; proíbe citar legislação; e o
  que faltar fica marcado `[entre parêntesis retos]` para o consultor preencher.
- O rascunho aparece numa cláusula nova para ele rever. **Nunca é guardado
  sozinho.**

**O apoio jurídico às cláusulas é do Francisco** e não está nesta fatia. O que
aqui se construiu é o mecanismo.

**`source_snapshot`** guarda o valor da proposta, o preço pedido e os nomes no
momento em que as cláusulas foram gravadas. `changesSinceSnapshot()` compara com
o presente e o ecrã lista o que mudou — um rascunho que descreve um preço que já
mudou é exactamente o defeito que a F3 produziu quatro vezes. Sem snapshot
devolve-se **vazio** e não «nada mudou»: não se afirma o que não se verificou.

## 5. Ligação à análise de crédito — ligar, não duplicar

Resposta da Margarida (09/09, Q7): ao entrar em «Processo em Análise de
Crédito», mostra-se o que um consultor vê numa análise e **o trabalho passa para
a Gestora de Crédito**.

- **Dentro da empresa** (ecrã 56): `RealEstateCreditHandoff::open()` abre uma
  `proposals` do **sector 2**, com Gestora atribuída pelas regras que já existem
  (LF-148, `ProcessAssignmentService::creditManagerOnCreate`), e guarda o id em
  `real_estate_processes.credit_proposal_id`. O **cliente do crédito é o
  COMPRADOR** da proposta aceite, não o proprietário.
  O bloco de pós-commit vai **todo** — auditoria da atribuição, aviso à fila
  «Por atribuir» e `ProposalRgpdConsent::dispatchForProposal` — porque
  `LeadController::convertToProposal` deixou escrito o que acontece a quem o
  salta: processo invisível para a triagem e sem RGPD.
- **Fora da empresa** (ecrã 55): `credit_mode = externa` e o documento «Crédito
  Aprovado» no disco privado.

**O que o ecrã mostra é lido ao vivo** da `proposals` (etapa, Gestora, última
alteração). Não há cópia no imobiliário: uma cópia acabaria a dizer «Documentos
Aprovados» sobre um processo cancelado.

**O «Aceder aqui» só aparece quando abre mesmo.** O papel não chega — um
Consultor entra em `/processos` e ainda assim leva 404 num processo que não é
dele. A pergunta é feita ao módulo de crédito
(`ProcessManagementController::userSeesProposal`, que usa a MESMA consulta do
detalhe de lá), e a quem não abre mostra-se o resumo e o nome da Gestora com
quem falar. Um botão que desse 404 seria o «Ver» sem destino da F3 outra vez.

**Nota:** o `RealEstateAgent` **não** entra hoje em `/processos`
(`ProcessManagementController::ACCESS_ROLES`). Isto não foi alterado — alargar o
acesso ao módulo de crédito é uma decisão de segurança que não é desta fatia.

## 6. Publicação e fotografias — a definição continua a ser uma só

A F4 já tinha as saídas certas: `RealEstateProcess::ADVERTISED_STAGES` +
`ADVERTISING_EXIT_REASONS` dizem que **CPCV e Análise de Crédito = reservado** e
**Escriturado = vendido**. Esta fatia **não acrescentou uma segunda fonte** —
estendeu a que existe:

- `RealEstateOfferController` pergunta `$process->advertises()`: o link de
  propostas **fecha-se sozinho** quando o imóvel sai do mercado. Sem flag nova e
  sem sincronização.
- O ecrã avisa, ao guardar a etapa, que o imóvel vai sair do site **e que as
  fotografias deixam de estar acessíveis** — e só avisa quando ele está mesmo
  publicado (derivado de `advertising.published`, não prometido).
- Há um teste que move a etapa pelo endpoint real e verifica as três
  consequências juntas: site, fotografias (`house-images.show` → 404 anónimo) e
  link de propostas.

## 7. Discos: o que é documento e o que é fotografia

Inalterado, e reforçado: um **CPCV assinado** e um **documento de crédito
aprovado** são documentos, com nomes e valores lá dentro. Vão para o disco
**privado** via `DocumentStorageService::storePersonalFile`, com
`real_estate_process_id` e **nunca** `house_id` (H1 da #298), e leem-se por
`documents.view`. A lista de formatos é `pdf,jpg,jpeg,png` — **nunca** se
acrescentou nada às cinco validações de imagem (`mimes:jpg,jpeg,png,webp`), e há
um teste que tenta um SVG pelas duas portas (consultor e link público).

## 8. Decisões tomadas pelo agente

1. **Um envio, uma proposta.** A página pública não deixa editar o que já
   entrou: era um sítio onde se negoceia sem o consultor, e o consultor deixava
   de poder confiar no que leu.
2. **Escolher fecha a escolha.** Mudar de ideias passa a ser um telefonema ao
   consultor, que reenvia a lista. Uma escolha que se troca sozinha não serve de
   base a um CPCV.
3. **Aceitar sem escolha por link é permitido**, com aviso. Uma decisão tomada
   ao telefone é igualmente válida, e travá-la obrigaria a fabricar uma escolha
   que não aconteceu. O ecrã avisa quando se aceita uma proposta diferente da
   escolhida.
4. **Recusar exige motivo escrito**; marcar como retirada não. Recusar é acto
   nosso e fica no registo; retirar é do comprador e nem sempre há motivo.
5. **Nada se apaga.** Uma proposta é um registo: recusa-se, retira-se, nunca se
   apaga.
6. **O portão F2 (RGPD + contrato) fecha também as propostas, o CPCV e o
   crédito**, como fecha o marketing.
7. **Um CPCV por processo** (`real_estate_cpcvs.real_estate_process_id` único).
   A série de pedidos de assinatura é que é múltipla.
8. **A escolha vive no pedido, não no processo.** Se o consultor enviar uma
   lista nova, a escolha anterior deixa de valer com ela — a escolha era sobre
   aquela lista.
9. **A prioridade traduz-se**: o imobiliário tem quatro níveis e o crédito três;
   «Muito Alta» cai em «alta», que é o topo do outro lado.

## 8-bis. O que a revisão adversarial mudou (22/09)

Três HIGHs, três MEDIUMs e quatro LOWs, todos reproduzidos pelo revisor. O que
mudou, e a lição que cada um deixa:

1. **H1 — uma guarda numa porta e não na vizinha é pior do que guarda nenhuma.**
   O `updateCreditMode` recusava voltar a «externa» com um processo de crédito
   aberto; o `uploadCreditApproval`, o botão do lado no mesmo cartão, escrevia
   `credit_mode = externa` sem perguntar. A guarda passou a viver num sítio só
   (`assertNoOpenCreditProcess`) e as três portas chamam-na.
2. **H2 — a pergunta tem de ser a mesma que a porta faz.** O
   `userSeesProposal()` perguntava `hasAnyRole()`; o `checkAccess()` pergunta
   `getRoleNames()->first()`. Com um utilizador de dois papéis
   (MarketingDirector + CEO) o link desenhava-se e dava 404 — o «Ver» sem
   destino da F3, dentro da funcionalidade construída para o impedir.
3. **H3 — uma autoridade para «esta proposta ainda conta».** O `dealOffer()`
   re-derivava o estado em vez de perguntar ao `live()`: o proprietário
   escolhia, o consultor recusava, e o CPCV continuava a mostrá-la como o
   negócio. A entrega ao crédito só escapava porque faz um `isLive()`
   independente — sorte, não desenho.
4. **M1** — aceitar outra proposta depois da entrega ao crédito deixava duas
   verdades no mesmo ecrã, e o `open()` é idempotente, por isso não havia como
   corrigir pela aplicação. Passou a recusar (a mesma guarda do H1); aceitar de
   novo a **mesma** proposta continua a passar.
5. **M2** — o link do proprietário não caducava: depois de escriturado, o token
   ainda servia um CSV com o nome e o valor de todos os compradores. Passou a
   fechar com o processo, perguntado à porta (como o link do comprador pergunta
   `advertises()`). **É uma decisão do agente**, não uma resposta da L&F.
6. **M3** — a porta pública do CPCV não tinha tecto nem portão de etapa,
   enquanto a da proposta tinha ambos com a justificação escrita ao lado. Ganhou
   `throttle:public-real-estate-cpcv` (mais apertado: este link vai para UMA
   pessoa e não circula com o anúncio) e fecha quando o processo fecha.
7. **L1** — duas frases das notas e de um docblock diziam o que o código não
   faz («é a aceitação que desbloqueia», «`acknowledged_at` marca como aceite»).
   Corrigidas. Numa fatia cuja disciplina é não afirmar o que não se verificou,
   a prosa conta.
8. **L2** — o nome do comprador entra por um formulário anónimo e ia para o
   prompt do CPCV sem cerca. Passa por `oneLine()` (uma linha, entre aspas, sem
   caracteres de controlo) e o prompt de sistema diz que aqueles campos são
   dados e não ordens.
9. **L3** — a `ACCESS_ROLES` ficou editável a partir de outro módulo sem um
   teste atrás. Existe agora o `ProcessManagementAccessMatrixTest`, e o seu
   cabeçalho diz **o que cada um dos dois testes apanha e o que não apanha** —
   a matriz não apanha a mutação da constante, e não pode, porque a porta lê a
   mesma constante. Quem a apanha é o teste da lista exacta (verificado).
10. **L4** — `validateCpcvSignature` passou para trás do portão F2, como todas
    as outras escritas do CPCV.

## 8-ter. Segunda ronda de revisão (22/09) — três pontos

1. **H1 reaberto: a enumeração das portas estava incompleta.** A guarda
   `assertNoOpenCreditProcess()` cobre as três escritas às colunas do crédito —
   isso foi verificado — mas ela existe para impedir que **o negócio mude
   debaixo de um crédito aberto**, e havia caminho: aceitar A → abrir o crédito
   → **recusar A** (`rejectOffer`, sem guarda) → **enviar ao proprietário uma
   lista nova com B** (`sendOfferChoice`, sem guarda) → **o proprietário
   escolhe B pelo link público**. O último passo é de alguém de fora.

   **A correcção é a autoridade, não uma quarta guarda.** Com
   `credit_proposal_id` preenchido, `dealOffer()` devolve o `credit_offer_id` e
   acabou — três guardas onde cabe uma é a forma que já falhou uma vez.

   E, de propósito, **sem `live()` nesse ramo**: se a proposta do crédito for
   recusada, o negócio continua a ser ela (é o que o processo de crédito diz) e
   o ecrã mostra o estado real dela. Um `deal: null` ao lado de um crédito
   aberto é tão falso como o comprador errado.

2. **H2: o código estava certo, o teste não exercitava nada.** O utilizador de
   dois papéis não era o responsável do processo, por isso o
   `getFilteredProposalsQuery()` recusava sozinho e **o predicado do papel nunca
   chegava a ser carregado** — com o defeito reposto, a classe inteira corria
   verde. A forma certa: o utilizador de dois papéis **é** o responsável, por
   isso só o papel o pode travar. Verificado a repor o defeito: fica vermelho.

3. **L3: metade do meu próprio docblock não se sustentava.** Dizia que a matriz
   apanhava «um `hasAnyRole` onde devia estar `getRoleNames()->first()`». Não
   apanha, e não pode: a matriz atribui **um papel por utilizador**, e com um
   papel os dois predicados são indistinguíveis. Corrigido, e acrescentado o
   terceiro teste (dois papéis no mesmo utilizador) que fica mesmo vermelho com
   essa mutação — verificado.

   Um docblock que promete uma rede que não tem é o mesmo defeito que esta
   fatia anda a perseguir, vestido de forma tranquilizadora.

## 8-quater. Terceira ronda (22/09) — o teste que não verificava a entrega

**O fornecedor falso deitava o `$messages` fora**, e os quatro testes do prompt
chamavam o `systemPrompt()`/`userPrompt()` **directamente**, nunca através do
`draftClause()`. Medido pelo revisor: mutar o `draftClause()` para enviar só
`[['role' => 'user', 'content' => $brief]]` — sem prompt de sistema, sem regras,
sem dados do negócio e sem a cerca do L2 — deixava **os 23 testes do CPCV
verdes**.

É a pior forma deste defeito por três razões, e vale a pena tê-las escritas:

1. **É a afirmação de segurança que esta fatia já dá como a mais fraca.** Se a
   metade do fornecedor falso também não fixa nada, a afirmação fica **sem rede
   dos dois lados**.
2. **O fecho do L2 vive inteiro dentro dessas strings.** As notas e o PR
   apontavam para um teste que não demonstrava que elas chegavam a sair.
3. **O passo de aceitação de Outubro não o apanharia.** Quem lê vê o que o
   modelo escreveu, não que as regras nunca lhe foram enviadas — por isso este
   teste é **pré-requisito** do passo de aceitação, não seguimento dele.

Correcção: o `FakeClauseProvider` guarda o `$messages` (e conta as chamadas), e
os testes do prompt passam pelo `draftClause()` e lêem o que foi **entregue** —
duas mensagens e só duas, a de sistema igual ao `systemPrompt()` do serviço, e
a do utilizador com o negócio, a instrução do consultor e a cerca. Verificado a
repor a mutação: **três vermelhos**.

**Nit da mesma ronda:** o `accepted_at` não se limpa ao recusar, por isso uma
proposta presa ao crédito e recusada lia «(aceite)» um parágrafo acima da linha
vermelha que diz «recusada». Nos dois cartões a palavra passa a sair do estado
(`is_live` / `status_label`), não do `accepted`.

## 9. Em aberto (não é desta fatia fechar)

- **Q8 — comissões/honorários da mediação** entram no módulo? Continua sem
  resposta (Francisco). **Define âmbito, não bloqueia**: se entrarem, é cartão
  próprio. Nada nesta fatia calcula ou mostra comissões de mediação.
- **Apoio jurídico às cláusulas do CPCV** — Francisco. Construiu-se o
  mecanismo; não se escreveu texto com peso jurídico.
- **«Reservado = CPCV»** continua a ser tradução nossa (herdada da F4), numa
  constante só.
- **Quem assina o CPCV?** O pedido por link aceita qualquer destinatário
  (comprador ou proprietário) porque a L&F não disse. Se houver regra, é um
  campo a fixar.
- **O `RealEstateAgent` devia entrar em `/processos`** para acompanhar a análise
  do comprador? Hoje não entra, e não se alargou. Decisão da L&F + segurança.
- **A Margarida não desenhou o ecrã do proprietário.** Quando o entregar, o que
  aqui está pode ter de mudar de roupa — a mecânica (snapshot, comparação,
  prova) deve sobreviver. **Separado disso**: a caducidade do link (M2) não é
  falta de desenho, é uma decisão que ninguém tinha tomado — está tomada pelo
  agente (fecha com o processo) e precisa de confirmação.
- **A Mida contra um modelo real.** Os testes com fornecedor falso cobrem tudo o
  que se pode testar sem modelo: a recusa sem instrução, o corte por limite de
  tokens, o conteúdo do prompt e a cerca do L2. **Nenhum deles mostra que um
  modelo real obedece** ao «não acrescentes prazos, montantes, penalizações» — e
  essa é a única afirmação de segurança do serviço. O passo de aceitação está no
  PR **com dono e data**, e tem seis casos: os cinco que se vêem a ler, mais uma
  **instrução deliberadamente incompleta**, que é a falha silenciosa — confirmar
  que o que falta volta entre `[parêntesis rectos]` em vez de o modelo preencher
  um número plausível.
- **O CSV e os números negativos** — cartão de seguimento. A correcção não é uma
  excepção ao `CsvValue` (é a regra «todas as colunas» que o torna seguro), é
  **não emitir um `-` à cabeça**: sinal numa coluna «Acima/Abaixo do pedido», ou
  a convenção contabilística dos parêntesis.

## Fora de âmbito

Escritura (o que acontece **depois** de «Escriturado»), integração Meta,
comissões. Sem integrações externas.
