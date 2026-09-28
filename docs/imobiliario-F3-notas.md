# Processos de Imobiliário — F3 (LF-100242)

Notas de implementação da segunda fatia do épico LF-1148, empilhada sobre a
LF-1166 (PR #298). Como na fatia anterior, o que aqui está são as **decisões
tomadas pelo agente** onde a especificação era omissa. Tudo é revisável.

## O que espelha o quê

| Imobiliário (F3) | Crédito (fonte) |
|---|---|
| `PropertyRequiredDocument` (`property_required_documents`) + `forProperty()` | `FundingRequiredDocument` (`funding_required_documents`) + `forType()` com recurso a «Crédito Pessoal» |
| `documents.property_required_document_id` | `documents.funding_required_document_id` |
| `PropertyDocumentsCard` (detalhe) | painel de documentos exigidos do `ProcessManagementController` |
| `RealEstateListingTextWriter` | `FineReportWriter` (um turno, prompt fixo, rascunho que a pessoa revê) |
| `Admin\RequiredDocumentsController` | **não existia** — é a novidade dos dois lados |

## A checklist é dados, não código

A pergunta Q3 do épico («que documentos compõem a Requisição de Documentos do
Imóvel?») está com o Francisco desde 09/09. A fatia não espera por ela: a lista
vive na tabela, é lida por `PropertyRequiredDocument::forProperty($house)` e
edita-se em **Administração → Documentos Exigidos**. Quando a resposta vier, é
uma alteração de dados.

A lista semeada — caderneta predial, certidão permanente, licença de utilização,
certificado energético, ficha técnica de habitação, planta — está marcada como
**lista inicial, a confirmar pelo Francisco** no modelo, no seeder, na migração
e no próprio ecrã. Não é uma decisão da L&F.

`property_type` existe pela mesma razão que `financing_type` existe no crédito:
se a lista vier a mudar conforme o tipo de imóvel, basta semear linhas com esse
tipo. Enquanto não muda, tudo vive sob o tipo genérico `*` e `forProperty()` cai
lá — nenhum processo fica sem checklist.

## Discos: o que é público e o que não é

Duas coisas diferentes com o mesmo ar:

- **Documentos do imóvel** (caderneta, certidão, certificado energético) são
  documentação do **proprietário**, com nome, NIF e morada lá dentro. Vão para o
  disco **privado** via `DocumentStorageService::storePersonalFile`, numa linha
  `documents` com `real_estate_process_id` e **nunca** `house_id` (com `house_id`
  entravam no ramo dos documentos do imóvel público e ficavam legíveis por
  qualquer agente imobiliário — revisão H1 da LF-1166). Leem-se por
  `documents.view`, que autoriza antes de servir.
- **Fotografias do imóvel** são as fotos do **anúncio**, feitas para serem vistas
  por toda a gente em `/imobiliario`. Ficam onde as fotografias de imóveis sempre
  ficaram: `house_images`, disco público, a mesma convenção de Gestão de Imóveis.

O material de marketing (flyers, plantas comerciais) fica no disco privado por
precaução: é material interno até alguém decidir publicá-lo.

## Decisões tomadas pelo agente

1. **Um ficheiro por linha da checklist.** Carregar outra vez substitui: o
   anterior sai do disco e da tabela depois de o novo entrar.
2. **Completa = todas as linhas obrigatórias têm ficheiro.** Uma lista vazia ou
   uma lista onde tudo é opcional **nunca** conta como completa — senão um
   processo chegava ao marketing sem ninguém ter entregado nada.
3. **Apagar um documento não faz o processo recuar.** Ele pode já estar no
   marketing com fotografias e texto feitos. *Pergunta em aberto para a L&F.*
4. **Uma linha da checklist com ficheiros carregados não se apaga** no ecrã de
   backoffice (as FKs são `nullOnDelete` e deixá-los órfãos seria pior). Torna-se
   não obrigatória.
5. **A Mida devolve, não guarda.** O rascunho do texto do anúncio aparece na
   caixa de texto; é o consultor que o revê e guarda. A origem fica registada
   (`marketing_listing_text_source`: `mida` | `consultor`).
6. **O prompt leva os TÍTULOS dos documentos entregues, não os ficheiros.** Saber
   que o certificado energético está entregue é informação de venda; o PDF tem
   dados do proprietário que não têm que ir num prompt. E o prompt proíbe
   inventar divisões, acabamentos, vistas, transportes ou distâncias.

## Avanço automático das etapas

Requisito do Francisco (18/09): «Os processos iniciais do Imobiliário terão de
ser automáticos até ao marketing do imóvel.» A leitura implementada em
`RealEstateStageAutoAdvance`: da abertura ao marketing não há **decisão**
nenhuma a tomar, só **acontecimentos**.

| De | Para | Acontecimento |
|---|---|---|
| Novo | Angariação do Imóvel | há um pedido de RGPD vivo (enviado ou assinado) |
| Angariação do Imóvel | Requisição de Documentos do Imóvel | RGPD assinado **e** contrato registado (o portão que já existia) |
| Requisição de Documentos do Imóvel | Marketing do Imóvel | checklist completa |
| Marketing do Imóvel | — | **para aqui** |

De «Marketing do Imóvel» em diante cada passagem depende de trabalho humano ou
de coisas que só existem nas fatias seguintes (anúncio publicado, propostas,
CPCV, escritura). **Onde não há acontecimento, não se inventou um.**

O «pedido vivo» é deliberadamente mais apertado que `rgpdRequested()` (que os
lembretes usam): um consentimento recusado ou substituído não conta, senão
reabrir um processo recusado fazia-o saltar logo para «Angariação».

**Saída de emergência.** O avanço manual nunca desaparece. Recuar a etapa à mão
desliga `auto_advance_enabled` desse processo — senão o acontecimento que já
aconteceu empurrava-o outra vez para a frente no instante seguinte. Volta a
ligar-se no detalhe, num clique, e ao ligar retoma o funil.

**Rasto.** `real_estate_process_stage_histories.trigger_type` (`auto` | `manual`)
é o que torna isto depurável: o detalhe marca cada linha do histórico como
Automático ou Manual. A coluna chama-se `trigger_type` porque `TRIGGER` é
palavra reservada em MySQL.

## Ao fundir com a main

A migração da LF-1166 semeava o sector «Imobiliário» numa tabela
`business_sectors` vazia e ficava com o **id 1**. Quatro testes da main fixam os
ids dos sectores base de propósito, porque `ProcessManagementController::store()`
grava `business_sector_id = 2` à mão. A migração passa a semear só quando já
existem sectores (= produção); numa base vazia é o `BusinessSectorSeeder` que
cria os três.

## Fora de âmbito

Anúncio, flyers e campanhas são a [[LF-100243]] (F4); propostas, CPCV e a
ligação ao crédito são a [[LF-100244]] (F5). «Pilotar o Drone» entra só como
«Brevemente», sem backend, por decisão de 06/09. Sem integrações externas —
nada de Idealista nem de portais.
