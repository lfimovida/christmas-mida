# MIDA — retoma dos bloqueios de 27/10

Estado: **NOT READY**. Base local `50fb61e0f1788eb7140eb5d3b06ab7c5959da89d`; os merges de #761 e #763 não foram repetidos. A documentação histórica mantém os resultados anteriores.

## P1 — BLOCKED, com mitigação provisória

O modelo conseguia enviar `dry_run=false` e a execução não exigia uma confirmação emitida pelo servidor. A regressão `MidaUnconfirmedWriteSafetyTest` reproduziu a nota sintética gravada apesar do pedido para não alterar dados: antes, 1 falha, esperado 0/obtido 1; depois, 1/1 passou, com zero notas. O preflight usou MariaDB 11.4.12 exclusiva, base nova, `APP_ENV=testing`, HTTP sem fake bloqueado e mail array. A barreira provisória em `executeForChat` recusa as 19 ferramentas de escrita quando o modelo pede a execução, e também `remember` e `forget`. Previews não são alterados. Isto desativa igualmente escritas legítimas por chat: não é o protocolo solicitado e não deve ser considerado correção completa. Caminhos internos de replay continuam a usar apenas previews; chamadas diretas ao registry não são um novo mecanismo de autorização.

A recusa de `forget` também impede o apagamento solicitado por chat; a regressão de privacidade abaixo evidencia essa limitação. A resposta final continua a depender do modelo e pode descrever incorretamente o resultado de uma ferramenta recusada: não apresentar esta mitigação como um fluxo utilizável ou como satisfação de um pedido de eliminação. A lista deve ser revista sempre que forem acrescentadas ferramentas com efeitos.

Ferramentas recusadas na execução: `add_process_note`, `update_process_priority`, `update_process_stage`, `assign_process`, `cancel_policy`, `reactivate_policy`, `add_lead_note`, `mark_notification_read`, `create_credit_process`, `update_process_funding_details`, `update_process_pending_side`, `add_process_account_holder`, `update_process_credit_manager`, `create_lead`, `update_lead_status`, `record_lead_contact_attempt`, `claim_lead`, `convert_lead`, `start_insurance_proposal`, `remember` e `forget`.

Falta um protocolo durável que vincule preview efetivamente apresentado a utilizador, conta, conversa, ferramenta, argumentos, estado e prazo; revalide revogação e permissões; consuma a confirmação atomicamente; e resolva falhas e efeitos externos com garantia contra duplicação. Sem o protocolo e regressões de notas, etapas, prioridades, leads, troca de conta, expiração, concorrência, repetição e falhas parciais, não desbloquear publicação. Uma resposta do modelo não é evidência de confirmação.

## RGPD — BLOCKED: 17 falhas resolvidas, eliminação por chat indisponível

O lote anterior tinha 17 falhas na retenção e a suite isolada passava 33/33. Reproduziu-se um subconjunto: `MidaIntegrationWithdrawalReceiptTest` seguido de `MidaRetentionSchemaIsolationTest` falhou 1/3, pois o estado singleton da migration foi truncado e o indicador de migrations permanecia verdadeiro. O comando de retenção recusou a operação por schema incompleto, preservando dados. As fixtures de receipts e snapshots passam a invalidar o indicador após truncação, permitindo reconstrução pela migration. Não se alterou o produto nem se desligou o guard RGPD. O lote original mais a nova regressão terminou 89/90, 609 asserções: retenção 33/33, snapshot 1/1, tool gate 3/3, singleton 1/1. A única falha é `MidaToolEvidencePrivacyTest::test_forget_does_not_copy_receipts_from_the_superseded_prompt`, porque a mitigação P1 recusa `forget`; a eliminação solicitada não ocorre e o teste preserva a falha. Não afirmar que toda a suite de privacidade passou. A repetição separada `rgpd-isolated-27-p1` passou 33/33, 145 asserções.

## MariaDB — BLOCKED

Em MariaDB 11.4.12 isolada, a reprodução anterior com duas conexões e `innodb_snapshot_isolation=ON` na sessão devolveu 1020; OFF devolveu a versão corrente. A partir de 11.6.2 o valor por omissão é ON segundo a documentação MariaDB. A transação pode ter começado fora de `MidaFragmentStore::locked()`, e callbacks podem envolver MyISAM ou efeitos externos; repetir o callback interno ou apenas a query não é um retry seguro da transação inteira. Desligar a flag numa ligação de longa duração muda a consistência de outros fluxos. Nenhuma alteração global, retry indiscriminado ou adaptação para esconder erro foi feita. Falta um ponto transacional seguro com revalidação e testes reais de rollback, revogação e efeitos duplicados; ≥11.6.2 não está disponível para validação nesta máquina.

Uma cópia local do teste de snapshot real, com `SET SESSION innodb_snapshot_isolation=ON` antes da transação, reproduziu a exceção genérica em `MidaFragmentStore::locked()` durante a leitura de histórico após retirada concorrente; a sonda confirmou código de driver 1020 (1/1, 13 asserções). O teste sem essa opção passou no lote combinado. Não foi validada uma solução após correção.

## Testes adicionais desta retoma

`p1-and-maria-27`: 26 testes, 118 asserções, 1 erro na sonda de snapshot acima. Os dois testes de mitigação P1 passaram (43 asserções, incluindo as 19 ferramentas e memória); Fireworks com HTTP fake 19/19 (54) e AzureEmailSummaryPrivacy 4/4 (9). `p1-confirm-existing-27`: o teste de preview e confirmação legítima do #763 falhou 1/1, 7 asserções, porque a nota não foi gravada após confirmação; o teste não foi enfraquecido. `maria-code-retention-27`: 34/34, 158 asserções; a sonda considera sucesso identificar o 1020, não significa que o erro tenha sido corrigido. Os logs e JUnit identificados pelos labels permanecem em `.local-validation`. Não houve teste de rede real nem em staging.

## Ambiente e continuidade

Nenhuma migration de produto ou configuração de produção foi adicionada; não é necessário alterar workers para esta mitigação. Os requisitos de DEV isolado e flags off mantêm-se no handoff de 26/10. A instância de testes foi desligada depois de confirmados o PID próprio 26560, o datadir e a ausência de PHP ativo; evidências preservadas. Sem push, merge em main, PR, deploy, staging, Coolify ou chamadas pagas. A branch não está pronta para publicação: restaurar primeiro o protocolo completo, a eliminação de memória e a regressão de confirmação, e resolver o 1020 com testes de concorrência e efeitos externos.

O commit de código e handoff comunicado é `8f4419de872b8b0f85c557d850b08759def0084a`. A atualização consolidada foi publicada na thread TalkBawt autorizada e confirmada por leitura posterior na sequência **8**. Este registo é acrescentado num commit apenas documental; o SHA final da branch é o HEAD que o contém.
