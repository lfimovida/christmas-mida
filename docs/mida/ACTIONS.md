# Mida — auditoria de acções

O que um utilizador **faz** (não consulta) em cada domínio da plataforma, quem o
pode fazer, que controlador/rota/validação o implementa, e se a Mida já o
consegue fazer. Estado: **wave 8** (Setembro 2026).

Regra que governa tudo o que está aqui: uma ferramenta de escrita chama sempre o
**controlador real**, com um `Request` sintético, e nunca escreve no modelo. Se
uma acção não tem um endpoint limpo que a faça sozinha, a Mida não a faz — e a
razão está escrita na coluna «Porquê não».

Legenda: ✅ = ferramenta existe · ⛔ = deliberadamente fora · 🚧 = possível mas
não feito nesta wave.

---

## 1. Processos de crédito

| Acção | Quem (UI) | Controlador · rota · validação | Mida | Porquê não |
|---|---|---|---|---|
| Criar processo | CreditManager, CEO, OperationsDirector, Coordinator, NationalCoordinator, JuniorDistrictDirector, TeamDirector, CreditTeamManager | `ProcessManagementController::store` · `POST /processos/criar` · regras inline (7 obrigatórias + 2.º titular condicional) | ✅ `create_credit_process` | |
| Criar processo pelo assistente de emissão | Consultant e restantes | `FundingProposalEmissionController::firstHolderPost → … → emitPost` · `/proposta/financiamentos/*` | ⛔ | Todo o fluxo vive em `session('proposal')`. Conduzi-lo pela Mida escreveria por cima do rascunho que o utilizador possa ter aberto no browser, e a etapa de carregamento do CC exige ficheiros reais. O `store()` faz o mesmo sem estado de sessão. |
| Alterar prioridade | funções de edição | `updatePriority` · `PATCH /processos/{id}/priority` · `in:alta,media,baixa` | ✅ `update_process_priority` (wave 6) | |
| Mudar de etapa | idem; etapas finais só CEO/GC | `updateStage` · `PATCH /processos/{id}/stage` · `stage` in 14 valores + `cancel_reason` | ✅ `update_process_stage` (wave 6, **melhorado**: enum de etapas + `cancel_reason` obrigatório ao fechar) | |
| Reatribuir o responsável | CreditManager, CEO, Coordinator, NationalCoordinator, JDD, TeamDirector | `updateAssignment` · `PATCH /processos/{id}/atribuir` · `assigned_id exists:users` | ✅ `assign_process` (wave 6) | |
| Atribuir a Gestora de Crédito | CreditManager, CEO, JuniorDistrictDirector | `updateCreditManager` · `POST /processos/{id}/gestora-credito` · `credit_manager_id nullable exists` | ✅ `update_process_credit_manager` | |
| Editar dados de financiamento | funções de edição | `updateFundingDetails` · `PATCH /processos/{id}/funding-details` · `financing_type` in 5 valores, valores monetários | ✅ `update_process_funding_details` | |
| Fixar quem está pendente | funções de edição | `updatePendingSide` · `PATCH /processos/{id}/pending-side` · `in:Cliente,GC,Banco,C,Auto` | ✅ `update_process_pending_side` | |
| Acrescentar 2.º titular a um processo a decorrer | só a gestão de crédito (`canAddAccountHolder`) | `addAccountHolder` · `POST /processos/{proposalId}/holder` · nome/email/telefone/data + NIF | ✅ `add_process_account_holder` (pré-visualização avisa do email RGPD e do recuo de etapa) | |
| Editar / remover um titular | idem | `updateAccountHolder`, `removeAccountHolder` | 🚧 | Remover um titular faz o processo recuar e apaga consentimentos; é uma acção com diálogo de confirmação próprio na UI e sem procura de titulares na Mida (não há ferramenta de leitura que devolva `holder_id`). |
| Adicionar nota | funções de visualização | `addProcessNote` · `POST /processos/{id}/notes` | ✅ `add_process_note` (wave 6) | |
| Carregar documento | funções de edição | `uploadDocument` · `file required|file|mimes:pdf,jpg,jpeg,png` | ⛔ | Exige um ficheiro real vindo do disco do utilizador. Não há forma honesta de o fazer a partir de uma conversa. |
| Aprovar / devolver documentos | gestão de crédito | `approveSelectedDocs`, `rejectSelectedDocs` · `document_ids[]`, `notes[]` | 🚧 | Precisa de IDs de documentos individuais; a `get_process_documents_status` devolve estado agregado, não IDs. Sem uma ferramenta de leitura que os devolva, a Mida teria de os adivinhar. |
| Pedir documentos ao cliente / reenviar / lembrete | gestão de crédito | `resendDocsRequest`, `resendDocsForTypeChange`, `sendDocsReminder`, `finalizeDocsValidation` | 🚧 | Todas enviam email ao cliente. Tecnicamente conduzíveis; ficaram de fora por não haver ainda uma leitura que diga com segurança *se já foi enviado hoje* (o `sendDocsReminder` é 1/dia) — um envio duplicado a um cliente é pior do que uma ferramenta em falta. |
| Enviar documentos aos bancos / agendar / marcar resposta | gestão de crédito (âmbito por processo atribuído) | `sendDocumentsToBanks`, `scheduleBankSend`, `markBankResponded`, … | ⛔ | Envio de email para fora, com anexos, e o âmbito da GC é por processo atribuído (`assertBankManagerProcessScope`) — a mesma razão pela qual a FINE já estava fora do alcance da Mida na wave 6. |
| Carregar / analisar FINE, mapa de simulações, relatório ao cliente | gestão de crédito | `uploadFine`, `analyzeFine`, `updateSimulationMap`, `saveClientReport` | ⛔ | PDFs reais, PDFs gerados no browser e chamadas a IA externa. |
| Apagar processo | CEO, CreditManager | `delete` · `DELETE /processos/{id}` | ⛔ | Destrutivo e irreversível, sem valor conversacional. Fica no ecrã, com o diálogo de confirmação da UI. |

## 2. Leads (CRM)

| Acção | Quem | Controlador · rota · validação | Mida | Porquê não |
|---|---|---|---|---|
| Criar lead | qualquer utilizador autenticado | `LeadController::store` · `POST /leads` · nome, `source` in `Lead::SOURCES`, `interest` in `Lead::INTERESTS`, + telefone **ou** email | ✅ `create_lead` | |
| Mover no funil | dono / estrutura | `move` · `PATCH /leads/{id}/mover` · `status` in `Lead::STATUSES` | ✅ `update_lead_status` | |
| Registar tentativa de contacto | quem vê a lead | `recordAttempt` · `POST /leads/{id}/tentativa` · `outcome` in `Lead::CONTACT_OUTCOMES` | ✅ `record_lead_contact_attempt` | |
| Apanhar do Centro de Leads | quem vê a lead no centro | `claim` · `POST /leads/{id}/apanhar` (limite de 5 activas) | ✅ `claim_lead` | |
| Converter em proposta | dono / estrutura | `convertToProposal` · `POST /leads/{id}/converter` | ✅ `convert_lead` (crédito cria o processo; seguro só encaminha para o simulador, e a pré-visualização di-lo) | |
| Anotar | dono / estrutura | `addNote` · `POST /leads/{id}/nota` | ✅ `add_lead_note` (wave 6) | |
| Editar todos os campos da lead | dono / estrutura | `update` · `PUT /leads/{id}` | 🚧 | É um formulário completo de re-submissão (todos os campos obrigatórios de novo); mudar só o estado já está coberto pelo `update_lead_status`. |
| Distribuir a um consultor / resgatar | funções company-wide | `distribute`, `rescue` | 🚧 | São acções de coordenação em massa feitas no ecrã do Centro de Leads, com a lista à frente. |
| Sinalizar / classificar | dono | `updateFlags` | 🚧 | Baixo valor conversacional; entra no `create_lead` à cabeça. |

## 3. Notificações

| Acção | Quem | Controlador | Mida |
|---|---|---|---|
| Marcar uma como lida | o próprio | `NotificationsController::markAsRead` | ✅ `mark_notification_read` (wave 6) |
| Marcar todas | o próprio | `markAllAsRead` | ✅ mesma ferramenta, `all=true` |

## 4. Apólices

| Acção | Quem | Controlador · validação | Mida | Porquê não |
|---|---|---|---|---|
| Cancelar | AdministrativeCoordinator, CEO | `PolicyController::cancel` | ✅ `cancel_policy` (wave 6) | |
| Reativar | idem | `reactivate` | ✅ `reactivate_policy` (wave 6) | |
| Corrigir número | idem | `update` · `number` único | 🚧 | Correcção administrativa rara, com histórico próprio. |
| Corrigir API base/complementar | idem | `updateApi` · escreve `PolicyPriceHistory` | ⛔ | Mexe directamente no valor que alimenta as comissões. Um erro aqui muda dinheiro de várias pessoas; fica no ecrã. |
| Apagar apólice | CEO | `delete` | ⛔ | Destrutivo e irreversível. |
| Criar apólice | — | não existe endpoint; nasce em `ProposalsController::reviewInsuranceProposalPost` | ⛔ | Não é uma acção autónoma: é o efeito de aprovar uma proposta de seguro. |

## 5. Propostas de seguro / emissão

Tudo em `routes/emit_proposals.php` é um assistente com estado de sessão
(`EnsureProposalSessionExists` + `session('proposal')['steps']`), e o
`PersonRequest` chega a ler a própria sessão para decidir as suas regras. Além
disso os dados exigidos incluem **peso, altura e problemas de saúde** de cada
pessoa segura. ⛔ **Fora, e não é uma limitação temporária**: nem o estado de
sessão nem a recolha conversacional de dados de saúde são coisas que uma
ferramenta deva fazer. A Mida encaminha para `/simular` e `/propostas`.

O lado da revisão (`ProposalsController::reviewInsuranceProposalPost`, cancelar,
reativar) já é conduzível, mas aprovar uma proposta **cria a apólice e envia
email ao cliente**: 🚧 deixado para uma wave que trate o domínio da revisão como
um todo, e não uma acção solta.

## 6. Pessoas / clientes

Não existe `PersonController` nem `ClientController`. O "cliente" é
`Policyholder` / `InsuredPerson` (seguros, só dentro do assistente) ou
`AccountHolder` (crédito, criado com o processo). ⛔ Não há criação autónoma de
uma pessoa, e as tabelas de seguros contêm dados de saúde — a wave 6 já tinha
tomado esta decisão e mantém-se. A única "criação de cliente" que a Mida faz é a
que acompanha um processo de crédito (`create_credit_process`,
`add_process_account_holder`), onde os campos são nome, data de nascimento,
email, telefone e NIF, e mais nada.

## 7. Documentos (biblioteca corporativa)

`DocumentsController::store/update` exigem `file required|file`; `destroy` e
`assignUsers` são conduzíveis mas são administração pura (CEO, SuperAdmin,
OperationsDirector, AdministrativeCoordinator) sem ferramenta de leitura que
devolva IDs de documento. ⛔ nesta wave.

## 8. Academia

`AcademyClassesController::enroll` (inscrever formandos numa turma) e
`AcademyScheduleController::store` (marcar uma sessão) são conduzíveis e têm
regras limpas. 🚧 **Não feitas**: ambas precisam de `class_id`, `module_id` e
`trainee_ids`, e a Mida não tem nenhuma ferramenta de leitura que devolva esses
IDs — só `get_academy_progress` e `list_upcoming_trainings`, ambas na
perspectiva do próprio. Uma ferramenta de escrita que obrigasse o utilizador a
saber IDs de cor não é uma ferramenta, é um formulário mal feito. Primeiro as
leituras (`list_academy_classes`, `list_trainees`), depois a inscrição.

`AcademyTraineeModulesController::progress/complete` (progresso de vídeo) ⛔: é a
prova de que o formando viu o vídeo. Marcá-lo por conversa esvazia o mecanismo.

## 9. Acompanhamento pós-formação, imobiliário, staff, definições, pagamentos

⛔ Fora. `PostTrainingFollowupController::sendForm` envia emails em massa;
imobiliário, staff (`StaffController`), organograma, definições e pagamentos são
administração — a mesma linha que a wave 6 traçou e que continua a valer: a Mida
age sobre o **trabalho** do utilizador, não sobre a configuração da empresa.

---

## 10. O que fica por poder fazer, e a razão em uma linha

1. **Carregar qualquer ficheiro** (documentos do processo, FINE, CC, vídeos da Academia) — precisa de um ficheiro real do disco.
2. **Assinar o RGPD** — é o cliente que assina, numa rota pública com token; não há endpoint interno que o faça.
3. **Emitir uma proposta de seguro** — assistente com estado de sessão e dados de saúde.
4. **Pagar, gerar recibos, mexer em salários/vouchers** — domínio financeiro, sem endpoint que a Mida deva tocar.
5. **Enviar coisas para fora** (documentos aos bancos, emails em massa, relatórios ao cliente) — decidido: nada sai para um terceiro por iniciativa de uma conversa.
6. **Aprovar/devolver documentos e inscrever na Academia** — falta primeiro a leitura que devolva os IDs; é a próxima wave natural.
7. **Apagar seja o que for** — nenhuma ferramenta da Mida apaga registos.
