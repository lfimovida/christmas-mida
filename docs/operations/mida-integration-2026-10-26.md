# MIDA — candidata local de integração e handoff DEV isolado, 26/10/2026

Código validado: `fa03a576eb4bb7191a24475880a928693afe90cc`. Branch `codex/mida-integration-26oct`, worktree `C:/Users/franc/Documents/GitHub/lf-mida-integration-26oct`, base fixada `bf302a791eba6fdd7ce49a5a66f30977e6b2760b`. O commit que contém este documento acrescenta apenas o handoff e a matriz de resultados ao código validado; o SHA completo desse HEAD é apresentado na entrega e no handoff local de fecho. Não representa publicação nem implantação.

**Candidata local concluída, sem novo bloqueio técnico demonstrado para publicação apenas da branch destinada a DEV sintético isolado.** A suite global não está verde: os 126 casos falhados/erro restantes estão classificados como baseline/ambiente. Assets visuais e relatórios IA FINE continuam NO-GO pelos defeitos reais preexistentes descritos abaixo. Push exige autorização específica de Francisco; merge, deploy e ativações permanecem fora desta entrega.

## Entrega em 15 pontos

1. **Recuperação preservada:** HEAD inicial `18b099adfc236593b16ab43bda4e098d5fd5a792`, 13 ficheiros staged/unstaged recuperados, nenhum untracked Git normal, sem merge/cherry-pick abertos nem conflitos unmerged. `.local-validation` ignorada e toda a evidência anterior foram conservadas. O AGENTS.md não existe neste worktree; aplicaram-se as instruções de `C:/Users/franc/AGENTS.md`, RTK e as fornecidas na tarefa. Nenhum outro worktree foi alterado.
2. **Git e SHAs:** worktree/branch/base/código final acima; origens e merges reais na tabela seguinte. A candidata de entrega é o HEAD que contém este documento, com árvore de aplicação igual à de `fa03a576eb4bb7191a24475880a928693afe90cc`.
3. **Sete PRs incorporados:** #671, #506, #578, #612, #691, #561 e #589 são ancestrais confirmados; presença funcional conferida por testes associados. Não se repetiram merges já concluídos.
4. **Dependências:** #643/#712 incluídos; #721/#758 já na base; #725 excluído intencionalmente e não necessário para #691. A coordenação do leitor comum e MED-2 permanecem com André. Nenhuma funcionalidade Fireworks foi acrescentada.
5. **Conflitos:** nenhum Git pendente. Provider conserva redaction e orçamento; ferramentas preservam scopes e gates, inventário RGPD reúne fontes/financeiro/tickets, notificações acumulam as funcionalidades e os links de crédito usam detailKey. Fontes internas ganharam receipts/fingerprint e revalidação na geração e no histórico.
6. **PHP real:** 40 lotes de regressão concluídos, 202 ficheiros de testes com casos (201 previstos + guard visual novo); consolidação por identidade do caso: **2.506 testes / 19.023 asserções / 2.379 PASS / 41 falhas / 85 erros / 1 skip**. Baselines e repetições não foram somadas. O 112/1439/5 recuperado terminou antes desta continuação; não ficou um PHP antigo em execução. O fatal de memória anterior foi substituído por processos menores a 128 MiB, sem aumentar o limite; nenhum novo OOM nos lotes. Testes de locks/triggers/concurrency usam MariaDB real; SQLite `:memory:` limita-se aos fixtures offline de prompt/chat.
7. **JavaScript/build:** execução completa anterior de 209 ficheiros conservada (120 node:test/1.167 casos; 89 scripts/1.347 asserções impressas; 14 ficheiros vermelhos). Treze falhas reproduzem-se na base por barreiras Windows/SSR; guard corrigido **5/5 PASS**. Worker Meetings em Node 24: **291/291 PASS**, sem rede externa. Build anterior **PASS 4m27s**, 415 entradas no manifesto/419 assets, nenhum ficheiro em falta; não se repetiu o build. As cinco correções frontend recuperadas são anteriores ao manifesto.
8. **RGPD demonstrado:** config true E runtime true para retenção; flag false/missing bloqueia comando e scheduler, inclusive cache antiga true. Leitura pós-retirada, process-links, receipts revogados, reconciliação/idempotência, históricos/fontes, roles e clocks passaram. A nova fuga de diagnósticos com URL privada foi reproduzida e corrigida antes de provider/persistência; a corrida de alteração de associação também foi reproduzida e fechada.
9. **Adversarial:** revisão independente final em `resume-adversarial-final.md`. Resolvidos allowlist/receipt de fontes internas, mapa de capacidades das sete rotas SuperAdmin, guard pré-autoload do worker visual, diagnóstico privado e corrida da associação. Conservam-se os gates de OCR, email, tickets automáticos e captura Meetings. Nenhum novo blocker técnico demonstrado; baseline não é aprovação de ativação.
10. **Commits locais:** sete merges first-parent anteriores; `a142dee198be69ca72b4d77c16ac5fe0eb05203d` materializa correções recuperadas/capacidades/workers; `4ecf83a49f27ab5c68b6b1bc41cd3ddb29d2effb` isola o teste de navegação; `fa03a576eb4bb7191a24475880a928693afe90cc` fecha os diagnósticos privados, a corrida e fixtures offline. Segue-se apenas o commit documental desta entrega. Nada foi descartado.
11. **Estados distintos:** integração em ficheiros **sim**; integração e correções commitadas **sim**; branch publicada **não, nenhum push efetuado**; DEV novo implantado **não**; funcionalidades externas ativadas **não**; testes reais nesse DEV **não**. Os testes locais usam dados/providers sintéticos e não equivalem a uma demo real.
12. **Bloqueios e resolução:** publicação da branch aguarda autorização de push. A release não tem certificação global verde: fixtures Bash/flock precisam de runner Linux, guards estáticos/capacidades pedem tratamento próprio, dois guards FINE e cache de assets são defeitos reais baseline. Manter FINE_EXTRACTION_ENABLED e MIDA_VISUAL_ASSETS_ENABLED false até correção/revisão específica. MED-2 bloqueia ativar retenção; OCR real, email real e captura real continuam vedados.
13. **DEV separado:** André provisiona instância MariaDB, app, storage, filas, cache/session/locks e scheduler exclusivos, rede negada por omissão, fixtures sintéticas, credenciais dedicadas por canal privado e observabilidade sem dados pessoais. Matriz abaixo; Coolify e ambientes atuais não foram alterados.
14. **Rollback:** parar consumidores/scheduler/fluxos do ambiente novo e regressar à imagem previamente fixada e compatível; conservar schema, revisões, clocks/triggers, receipts/outbox/replay, APP_KEY/storage e audits. Sem migrations down destrutivas nem repor bytes expurgados. Se não existir imagem compatível, manter o ambiente parado. Nenhum rollback foi executado.
15. **Ação concreta:** Francisco revê este SHA/evidência e autoriza, se concordar, exatamente o push desta branch para o remoto pretendido. André prepara o DEV isolado e designa operador/domínio/segredos; depois haverá validação sintética nesse ambiente antes de qualquer ativação separadamente autorizada. O pedido antigo de estratégia não deve ser reenviado.

## Origens e commits efetivos

| PR | SHA origem fixado | Método / commit que o incorpora |
|---|---|---|
| #671 Meetings | `24899e7ad32b5657f8dfc7c55041589be6f83b4b` | Merge `62acc736e2ed52aedf3e8575130aacd41a0894cd` |
| #506 Fontes/documentos | `f595aafe3aed0f33e70baf0a12c68abc1312df86` | Merge `4a109d169259b597803a491337cd774c05433815` |
| #578 Financeiro | `df37d013c390a0ea9ab3d4ae1605d7de1680b6da` | Merge `677052da9995addee22f76d72d7c5a52309539da` |
| #612 Tickets | `13ee645f69292ccca7c99de495636bff87df6e4b` | Merge `86c8f8ece637b2d526130666203c3a1a6764662b` |
| #691 OCR CC | `2a67a0833d603871e704add985e258c63ad1efb5` | Merge `be47198c0d75c4f019d4bd4f47ce96bba0e510aa` |
| #561 Emails | `9d840912d9f74683a035819b9555daf01d288f9b` | Merge ancestral `c15c817f384a8bc14a06e29b17b7dab68d5d6b3f`, preservando #643; incorporado via `ce2c5b2b434368076ddc32d55e57099e97b70af5` |
| #589 RGPD | `cdc2891a4ea4a62516d7b5b868e23aa3916f451e` | Snapshot merge `76deb87bd95333c0f6a1cd429fa8a6af6ffb1301`; merge na base atual `ce2c5b2b434368076ddc32d55e57099e97b70af5` |

`git merge-base --is-ancestor` confirma todos os sete heads em HEAD. #643 `2ce774073a1381ac17ce26db65c6d8aa395efe95`, #712 `8f1b39dd92a48f8f62bf201c2fe54d7efc86e937` (merge `18b099adfc236593b16ab43bda4e098d5fd5a792`), #721 `000e260c17d1b63ed92aa8ca12144653e76972ff` e #758 `d155a0223837cf9b5a8d392f6f04e16332625bd0` também são ancestrais. O head #725 `14e55467c37d3e65a9d429b542cedc56cfb93cbe` não está disponível no object store local consultado; o ledger documenta a exclusão e não houve fetch/merge automático.

## Validação consolidada e limites

Os números seguintes particionam os casos únicos por área. A matriz por ficheiro e a lista individual dos casos não verdes estão em `mida-integration-2026-10-26-results.json`. Logs/JUnit, comandos e medições permanecem na `.local-validation` deste worktree; os relatórios versionados não incluem tokens da thread, credenciais ou dados de clientes.

A consolidação reúne os 40 lotes e reexecuções focadas após as correções. Não se reexecutaram os 2.506 casos depois do último commit: repetiram-se os caminhos afetados (71 casos de tools/privacidade, 57 de chat/worker e 69 dos fixtures offline), reutilizando a evidência dos restantes. Esta é uma bateria selecionada de integração/regressão, não a suite total da aplicação.

| Área (partição sem dupla contagem) | Testes | Asserções | PASS | Falhas | Erros | Skip |
|---|---:|---:|---:|---:|---:|---:|
| Chat, ferramentas e regressões | 591 | 5829 | 590 | 1 | 0 | 0 |
| Emails | 131 | 832 | 131 | 0 | 0 | 0 |
| FINE | 615 | 1997 | 493 | 36 | 85 | 1 |
| Financeiro | 179 | 1600 | 179 | 0 | 0 | 0 |
| Fontes | 148 | 834 | 148 | 0 | 0 | 0 |
| Meetings | 163 | 1048 | 163 | 0 | 0 | 0 |
| OCR CC | 37 | 169 | 37 | 0 | 0 | 0 |
| Papéis e capacidades | 47 | 1091 | 43 | 4 | 0 | 0 |
| RGPD, proveniência e histórico | 447 | 4345 | 447 | 0 | 0 | 0 |
| Tickets | 148 | 1278 | 148 | 0 | 0 | 0 |

### Classificação dos 126 casos PHP restantes

| Classe causal | Casos | Evidência / ação |
|---|---:|---|
| Stubs Bash de texto/Poppler/OCR sob PHP Windows | 108 | `resume-fine-environment.md`, `resume-fine-all-failures-addendum.md`; binários Poppler reais funcionam. Rodar as fixtures num Linux isolado com Bash/flock; não substituir stubs por PDFs/fornecedores reais |
| HTTP FINE 422 na mesma base | 5 | `resume-baseline-fine-http.xml`, 5/5 reproduzidos; não inventar detalhes de body que o JUnit não guardou |
| Permissões POSIX/Windows | 1 | probe chmod e `FineSubmissionStorageTest`; validar 0600 em runner suportado |
| Guardas estáticas antigas em Detail/SimMap | 5 | 3 FineSingleUploadFlow + 2 SimMapFinePrefill; mesmos literais/regex já falham no conteúdo da base |
| Guardas reais de relatório FINE | 2 | comportamento reproduzido com os métodos reais; não rejeitam duas formulações indevidas. FINE_EXTRACTION_ENABLED=false até correção específica |
| CapabilityParity baseline | 4 | reprodução na base exata; scanner de paths Windows, grants required-documents, grants email/homepage, prop myContract omitida. Mapeamento novo das fontes foi corrigido sem alargar a guarda |
| Cache de integridade de assets visuais | 1 | método real reproduz veredicto cached true para bytes alterados com metadados iguais, enquanto verificação forçada rejeita. Quatro ficheiros causais idênticos à base; MIDA_VISUAL_ASSETS_ENABLED=false até hardening |

Há ainda **1 skip**, a fixture Type3 ausente em FineVisionFallback; não o contar como falha nem como PASS. Baseline FINE focada Acquisition/JsonShapes: 28 testes, 18 erros e 3 falhas equivalentes; é prova de reprodução, não parte do total da candidata. CapabilityParity na base: 18/627/5, incluindo um 500 exclusivo da extração sem manifesto Vite; a candidata passa esse request e conserva quatro causas conhecidas. Asserts existentes não foram removidos ou enfraquecidos.

### Gates e correções finais

- Retenção adversarial: 33/145 PASS; clocks: 12/154 PASS; recovery: 4/88 PASS. Unit MidaRetentionActivation cobre runtime/cache e o filtro real do scheduler.
- Sources: InternalSourceRevocation 9/51, LegacyRevocationRead 7/32, PrimaryFence 3/25, WithdrawalReceipt 2/27, todos PASS; restantes testes de fontes/proveniência/histórico igualmente verdes.
- Diagnóstico seguro: RED inicial 8 casos/7 falhas demonstrou seguro bloqueado e URL de crédito enviada ao provider; revogação da fixture foi corrigida para o gate autocommit. A primeira tentativa revelou ainda uma corrida real (1 teste/1 falha) ao remover a associação. O ID esperado é agora capturado pela aplicação e revalidado antes de qualquer conversão. IDs sintéticos únicos impedem que a revogação durável de um caso contamine o seguinte.
- Fecho dessa correção: `resume-retest-diagnostic-full.xml`, **71 testes/487 asserções PASS**, incluindo contrato direto original, nove casos novos de send/stream/histórico/outro dono/retirada/corrida e gates relacionados. O chat recebe apenas um erro genérico; o helper direto mantém o link autorizado. Não se alargou canReadProcess nem proposalsTouched.
- Chat final + guard worker: 57/349 PASS; fixtures offline de settings: 56/230 + 13/668 PASS. O schema offline vem da migration real em SQLite `:memory:`; não substitui testes de locks/triggers MariaDB.
- Storage temporário recebeu token próprio por processo. Os seis testes/classes de privacidade sujeitos à sobreposição inicial foram repetidos em bases e diretórios distintos: 66/437 PASS e concorrência real 4/102 PASS, nos dois engines, sem somar estes casos outra vez.
- Worker visual recusa falta/mismatch de base, JSON/endpoint inconsistentes e URLs DB antes do autoload; 3/9 PASS e concorrência/schema visual 6/114 PASS. O incidente antigo permanece descrito em `visual-worker-prebootstrap-probe-incident.md`; não se repetiu o acesso inseguro.
- Todos os 40 lotes usaram limite PHP de 128 MiB e memória RSS medida; o máximo de heap reportado foi 124 MiB. O worker visual mantém o limite finito pré-existente de 512 MiB para os subprocessos desse teste. Não se aumentou o limite da bateria para ocultar o fatal anterior.

### Classificação dos 14 ficheiros JavaScript

| Ficheiro | Classificação comprovada |
|---|---|
| avisoCookiesFixosAoFundo.test.mjs | Baseline Windows: Tailwind extensionless ENOENT |
| avisoCookiesLogin.test.mjs | Mesmo bloqueio Tailwind |
| avisoCookiesReservaEspaco.test.mjs | Mesmo bloqueio Tailwind |
| cantoInferiorDireito.test.mjs | Mesmo bloqueio Tailwind |
| designTokensGuard.test.mjs | Baseline #712 e violações integradas corrigidas; 5/5 PASS atual |
| healthTotalCabeEmTelemovel.test.mjs | Baseline Windows: Tailwind extensionless ENOENT |
| homepageRoleCards.test.mjs | Baseline SSR: document ausente; reprodução anterior 1 PASS/23 FAIL |
| idDocumentPurge.test.mjs | Baseline Windows: import ESM recebe protocolo c: |
| modalA11y.test.mjs | Baseline Windows: Tailwind extensionless ENOENT |
| propertyMissingPrice.test.mjs | Baseline Node/SSR: navigator global ausente |
| propertyMissingRooms.test.mjs | Mesmo bloqueio navigator |
| simulatorRatesNotificationClick.test.mjs | Baseline Windows: import de esbuild perde backslashes |
| sininhoAvisoCookies.test.mjs | Baseline Windows: Tailwind extensionless ENOENT |
| uploadDisabledNotice.test.mjs | Baseline Windows: import ESM recebe protocolo c: |

Os 13 testes fora do guard não chegaram a validar comportamento após essas barreiras. Reproduções e comparação de bytes com a base estão em `resume-js-classification.md` e JSONs adjacentes. Não há smoke real de browser/DEV, nem IA paga, áudio Ava, CC real, SMTP/IMAP real ou captação real nesta entrega.

### Cobertura associada aos PRs

| PR | Famílias de teste efetivamente executadas |
|---|---|
| #671 | MidaMeeting*, MidaMeetings, Recall, policies/nav/roles, worker Node 291 casos |
| #506 | DataSourcesAdmin/Sync, InternalSources/Revocation, Dre/External, SourceGates/RoleRevocation/Wording, prompt anti-injection |
| #578 | DynamicFinancialSettings*, DynamicHousing*, CreditSimulatorSettings, alertas/reconciliação financeira, conflitos/locks/revisões |
| #612 | MidaAutomaticTicketSupport, MidaTicketSuggestion, SupportTicket, parser/JSON provider, drafts/escalamento e scopes |
| #691 | CitizenCardOcrTest e CitizenCardExtractionServiceTest, três gates, confirmação e provider redaction |
| #561 | EmailAiSummary*, MidaEmailChat/Context/Injection, ciclo MyISAM e purgas de emails/RGPD |
| #589/#643 | Retention/MemoryClock, Withdrawal/Erasure/receipts, primary fences, fragments/history/process-links, concorrência InnoDB/MyISAM e diagnósticos seguros |

### Estado do harness e dos processos

MariaDB 11.4.12 foi reutilizada apenas após confirmar PID 20560, listener loopback 127.0.0.1:3336 e datadir `.local-validation/db-mida-integration-26oct`. Cada processo recebeu uma base nova `test_lf_seguros_mida_integration_<PID>`; CREATE recusa reutilização. APP_ENV=testing, sem .env/config cache, DB URLs/socket limpos, queue mysql/sync e mail array; endpoint/config/DATABASE()/datadir efetivos e origem do autoload verificados. HTTP Laravel sem fake é recusado; worker Node teve guard TCP/DNS/UDP e mocks loopback. O snapshot de rede dos PHP mostrou apenas a MariaDB de testes; isso é evidência pontual, não um firewall global.

O gestor sequencial foi suspenso apenas depois de identificar por cwd/argv o processo deste worktree; o PHP em curso concluiu, JUnit/exit foram preservados e só depois o gestor foi encerrado. Os lotes restantes usaram dois processos disjuntos; reexecuções focadas também tiveram bases/tokens próprios. `resume-runner-transition.json` e `resume-storage-isolation-check.json` registam a operação. Não se interromperam processos não comprovadamente pertencentes ao worktree.

Após todos os testes, confirmou-se ausência de PHP de teste ativo e fez-se SHUTDOWN apenas da instância com endpoint/datadir/ownership validados. Porta 3336 já não escuta; datadir/bases/logs ficam preservados (`resume-owned-process-cleanup.json`). Para retestar, será necessário reiniciar explicitamente essa instância, repetir os preflights e usar novos labels/bases. O start inicial recusa datadir existente; não apagar a evidência para o contornar. Ponytail/Superpowers não estavam disponíveis nas ferramentas/PATH/skills consultadas; usou-se RTK e gestão explícita dos processos.

## 6. Flags e valores seguros iniciais

Aplicar explicitamente por ambiente e em app, scheduler e workers; não copiar segredos ou `.env` do DEV atual. Os nomes abaixo são reais no código combinado, salvo o contexto local indicado.

```dotenv
MIDA_ENABLED=false
FINE_EXTRACTION_ENABLED=false
MIDA_EMAIL_CONTEXT_ENABLED=false
MIDA_RETENTION_PURGE_ENABLED=false
MIDA_CONVERSATION_RETENTION_DAYS=90
MIDA_TICKET_DRAFTS_ENABLED=false
MIDA_TICKET_AUTO_SUPPORT_ENABLED=false
MIDA_TICKET_INFORM_ESCALATION=false
CC_EXTRACTION_ENABLED=false
CC_EXTRACTION_LEGAL_APPROVED=false
CC_EXTRACTION_PROVIDER_APPROVED=false
PROCESS_EMAIL_ENABLED=false
PROCESS_EMAIL_AI_SUMMARIES=false
PROCESS_EMAIL_DEV_AUTOLINK=false
MIDA_VISUAL_ASSETS_ENABLED=false
MIDA_AVATAR_ROLES=none
MIDA_VOICE_ROLES=none
MIDA_MEET_WORKER_URL=
MIDA_MEET_WORKER_TOKEN=
MIDA_MEET_CALLBACK_ORIGIN=
MIDA_SPEECH_KEY=
PROJECTSTASKS_TICKETS_URL=
PROJECTSTASKS_TICKETS_SECRET=
PROCESS_EMAIL_SIZE_REPORT_WEBHOOK=
DISCORD_ALERTS_WEBHOOK=
MAIL_MAILER=array
QUEUE_CONNECTION=sync
```

`MAIL_MAILER=array` é a configuração inicial de teste; não impede por si só clientes SMTP/IMAP diretos dos emails de processos, pelo que esses fluxos ficam desligados e a rede de saída deve ser bloqueada. Não incluir credenciais reais de email, Azure, Recall, Fireworks, WhatsApp, seguradoras ou webhooks na imagem/ambiente de ensaio.

Para testar chat e drafts mais tarde, habilitar separadamente apenas após dados sintéticos e egress autorizados; drafts exigem `MIDA_TICKET_DRAFTS_ENABLED=true`, MIDA disponível e gestores elegíveis. O modo automático permanece false. Ligar MIDA não autoriza embeddings de documentos reais nem OCR.

Fontes: a migration e `MidaDataSource` criam DRE/IMPIC com `enabled=true`. Antes de ligar MIDA num DEV novo, desligar explicitamente as fontes na sua base sintética e rever o corpus. Não há master env flag próprio de documentos internos. Desligar fonte impede pesquisa/sync e conserva o corpus, que regressa ao reativar; rever corpus antes disso.

Financeiro: **não existe master env flag**. `config/dynamic_financial_settings.php` traz `euribor_frequency='monthly_average'` e `dre_enabled=true`; `settings:detect-external` está agendado sem gate às 18:30. Para fase totalmente offline, manter scheduler parado e rede externa bloqueada. Um operador só deve iniciar o scheduler depois de definir uma configuração efetiva aprovada (`euribor_frequency=null`, `dre_enabled=false` impedem as recolhas) ou autorizar explicitamente essas fontes públicas. Não apresentar variáveis env inventadas como se o código já as lesse.

Meetings: acesso por definição DB `mida_meetings_access_roles`, default CEO/SuperAdmin, independente de `MIDA_ENABLED`; lista vazia nega a todos. URL/token vazios mantêm worker não configurado. Conservar o hold real 423 `provider_pre_capture_unverified`; não há flag que o deva remover.


FINE: `FINE_EXTRACTION_ENABLED=false` é um gate real de `services.fine.enabled`: bloqueia extração e `generateClientReportDraft()` (404). Mantê-lo false até corrigir/revalidar os dois guards baseline de relatórios e executar as fixtures POSIX num runner adequado. Não basta manter MIDA_ENABLED=false, pois este é um gate separado.

Assets visuais: `MIDA_VISUAL_ASSETS_ENABLED=false`, avatar/voz none. Há um defeito real baseline de cache de integridade comprovado no Windows; não ligar esta funcionalidade antes do hardening e respetiva validação.

## 7. Migrations novas relativamente à base

Lista exata observada por `git diff --name-status bf302a791eba6fdd7ce49a5a66f30977e6b2760b -- database/migrations` na árvore combinada; lista recuperada; a confirmação no SHA final pertence ao fecho Git:

1. `2026_09_28_120000_create_dynamic_financial_settings_tables.php`
2. `2026_10_01_000001_create_mida_data_sources_table.php`
3. `2026_10_01_000002_create_mida_data_source_audits_table.php`
4. `2026_10_01_100100_create_mida_internal_document_tables.php`
5. `2026_10_06_200000_create_email_ai_summaries.php`
6. `2026_10_07_180000_create_mida_message_fragments.php`
7. `2026_10_08_120000_add_mida_email_dependencies.php`
8. `2026_10_10_120000_add_pending_erasure_to_mida_process_lifecycles.php`
9. `2026_10_14_160000_add_mida_suggestion_to_support_tickets.php`
10. `2026_10_14_170000_add_automatic_ticket_support_audit.php`
11. `2026_10_20_120000_hash_name_scenario_fingerprints_on_proposals.php`
12. `2026_10_22_100000_add_revoked_receipts_to_mida_process_lifecycles.php`
13. `2026_10_23_090000_create_rgpd_withdrawal_erasures.php`
14. `2026_10_23_100000_add_retention_clock_to_mida_memories.php`
15. `2026_10_23_120000_add_vh_euribor_revision.php`

Meetings tem schema pré-existente na base (migrations 09/10 e hardening 12/10); não há migration nova do #671 neste diff.

Requisitos: MariaDB com comportamento real de locks/triggers, não SQLite. Confirmar engines por tabela; `mida_*` pode ser MyISAM, sem FKs/cascades. Conservar tabelas de intenção/lifecycle/receipts em engines transacionais onde requerido. Tickets/comments são convertidos para InnoDB e comments.user_id fica nullable; ALTER pode bloquear uma base com dados. Financeiro usa InnoDB e revisões monotónicas. Retention clock exige privilégios CREATE TRIGGER, grants/DEFINER/binlog compatíveis, singleton UTC `deployed_at`, `ready=true` e os triggers `mida_memory_retention_insert`/`mida_memory_retention_update`. Não renovar a origem num mero markUsed. DDL parcial deve ser reconciliado antes de escritores/scheduler novos.

Não executar migrations numa cópia produtiva ou ambiente partilhado nesta fase. A futura aplicação exige plano de backup e confirmação do destino. Não usar `migrate:fresh` no DEV; só o harness local sintético de testes o pode executar na sua DB exclusiva.


## 8. Workers, filas e scheduler

| Componente | Execução/agenda no código | Condição inicial |
|---|---|---|
| Tickets automático | `php artisan queue:work mida_tickets --queue=mida-tickets --timeout=240 --tries=3`; driver database, jobs, retry_after 660, after_commit true | Não iniciar; auto-support false. Drafts não exige consumidor automático |
| Meetings Node | `tools/mida-meet`, `npm start`/node server.js; package engines >=20, operacionalmente runtime dedicado Node 24 conforme handoff | Não provisionar/ativar agora; serviço independente e volume exclusivo |
| Emails summaries | Trabalho afterResponse no worker HTTP, sem fila dedicada pressuposta | PROCESS_EMAIL_AI_SUMMARIES=false e contexto false |
| Retirada MIDA | `mida:retry-withdrawal-purges --limit=25`, cada minuto | Só em DB sintética; pode concluir apagamentos jurídicos já autorizados |
| Reconciliação MIDA | `mida:reconcile-erasures --limit=100`, cada 5 minutos; tem `--dry-run` | Só em DB sintética; não depende de ativar IA |
| Retenção MIDA | `mida:prune-private-history`, 03:30 Europe/Lisbon, gate config+runtime | Off; apenas dry-run revisto no futuro |
| Fontes DRE/IMPIC | `mida:sync-dre --limit=20`, 05:30/13:30/21:30; `mida:sync-impic --limit=5`, segunda 05:45 | MIDA e fonte precisam enabled; desativar fontes antes de ligar chat |
| Financeiro | `settings:detect-external`, 18:30 Europe/Lisbon | Sem gate env; manter scheduler parado/egress negado inicialmente |
| Meetings sync | `mida-meetings:sync --creates` cada minuto; `--copies` cada 15 min; `--reconcile` cada 5 min | URL/token vazios; sem worker externo |
| Meetings retenção | `mida-meetings:purge`, 06:40 Europe/Lisbon | Independente da flag private-history; dados e storage têm de ser sintéticos/exclusivos |

Agenda usa onOneServer/withoutOverlapping e vários comandos runInBackground; exige cache de locks partilhada entre instâncias **deste ambiente**, isolada de outros ambientes, e proc_open compatível. Não duplicar cron com `schedule:work`. Comentários históricos sobre cron/produção não provam como o futuro DEV estará instalado: o operador deve inspecionar a execução real.

O scheduler completo também contém envios bancários, reminders, IMAP poll, mailbox retention, academia, purgas WhatsApp/FINE/uploads, ProjectsTasks e outros trabalhos pré-existentes. **Não iniciar o scheduler completo sobre dados/storage importados**, nem assumir que `MIDA_RETENTION_PURGE_ENABLED=false` bloqueia esses comandos. No primeiro ensaio, testar comandos selecionados com fixtures e mail/HTTP fakes; ativação regular exige auditoria de toda a agenda e isolamento operacional.


## 9. Isolamento obrigatório do futuro DEV

- Identificar app/branch/SHA e URL exclusivamente do novo ambiente; não reutilizar serviço atual.
- DB: instância/serviço MariaDB dedicado, hostname, porta, nome, user, grants e datadir/volume próprios; impedir alcance ao DEV/produção por ACL de rede. DB_URL/DATABASE_URL/DB_QUEUE_CONNECTION não podem apontar a ligações antigas. Sem fallback para base partilhada.
- Dados: criar do zero fixtures sintéticas. Não importar dump de produção; esta candidata contém reconciliadores e outros comandos que podem apagar dados independentemente da retenção MIDA.
- Storage: volume, bucket, prefixo e credenciais exclusivos; confirmar cada disk Laravel, uploads privados, temporários, internal docs, FINE e Meetings. Não montar diretórios do DEV/prod. Nunca publicar documentos privados por symlink genérico.
- Queue: jobs/failed_jobs e, se usado Redis, instância ou database/prefixo exclusivos; nenhum consumidor deve ler filas atuais. `DB_QUEUE_CONNECTION` resolve para a DB nova.
- Cache/session/locks: backend e prefixos próprios; partilha só dentro da mesma app/scheduler/worker. SESSION_DOMAIN/cookie, APP_URL e cookies separados. APP_KEY nova para DB/storage novo; não copiar key da produção nem alterar keys dos ambientes existentes.
- Email: array ou sink local autorizado; sem SMTP real, IMAP ou caixas reais; desligar automações e retirar credenciais. Egress SMTP/IMAP negado. Fakes para os testes, sem destinatários reais.
- Rede externa: negar por omissão. Azure/Recall/Fireworks/seguradoras/WhatsApp/webhooks/ProjectsTasks desligados e sem segredos. Abrir apenas destinos autorizados mais tarde, após evidência sintética e autorização de custos.
- Worker e scheduler com a mesma imagem/SHA/config cache, mas serviços exclusivos. Não copiar volumes, env ou jobs pendentes de ambientes existentes.
- Logs/monitorização: não exportar prompts, CCs, emails, conteúdos internos ou identificadores pessoais; sink separado, alertas externos inicialmente vazios.
- Confirmar por evidência executável dentro de cada container: effective database, DATABASE(), cache/queue/mail driver, disks e flags; um nome de app diferente não prova isolamento de dados.


Meetings usa named locks `lf:mida-meet:<id>` globais ao servidor, sem namespace da base. O DEV novo precisa de instância MariaDB separada; apenas mudar o schema num servidor partilhado não garante isolamento dos locks.

## 10. Serviços externos, URLs e permissões

- Chat/embeddings: `MIDA_AZURE_ENDPOINT`, `MIDA_AZURE_API_KEY`, `MIDA_AZURE_DEPLOYMENT`, `MIDA_AZURE_API_VERSION`, `MIDA_AZURE_EMBEDDING_DEPLOYMENT`. Só credenciais dedicadas futuras, autorização de custos, corpus sintético revisto e termos/região aprovados. Não configurar agora.
- Voz: `MIDA_SPEECH_KEY`, `MIDA_SPEECH_REGION`, `MIDA_SPEECH_VOICE`; roles none e key vazia na fase offline.
- OCR CC: PHP GD + Poppler pdfinfo/pdftoppm e Azure; três gates off. Rota síncrona pode processar CC existente, não apenas upload novo. Não há job/backfill aprovado. Só ligar depois de barreira efetiva comprovada que limita documentos a sintéticos autorizados e aprovações legal/provider/operacional.
- Fontes internas/DRE: pdftotext/Poppler, storage privado, corpus textual e permissões SuperAdmin. Embeddings podem enviar texto ao Azure; upload não equivale a autorização de processamento de documentos reais.
- Financeiro: BPstat/DRE públicos, conectividade só após autorização da fase de teste. Observações/propostas não alteram valores sem decisão humana CEO/SuperAdmin. Nenhum valor financeiro real pode ser editado neste trabalho.
- Meetings: futuro domínio app privado + origem HTTPS de callbacks `MIDA_MEET_CALLBACK_ORIGIN`, worker HTTPS/WSS privado e URL pública restrita do worker conforme protocolo; não inventar/dominar um hostname existente. Bearer/HMAC, proteção replay, rotação de tokens, ficheiros privados 0700/0600, storage durável e volume exclusivo. Recall EU, Azure STT/TTS/OpenAI apenas após autorização. `MIDA_MEET_INVITES=0`, `MIDA_MEET_LEGACY_ADMIN=0`, `MIDA_MEET_ALLOW_UNSIGNED_RECALL=0`, `MIDA_MEET_ALLOW_HTTP=0`; sem IMAP auto-join. Conservar hold 423; autoridade de captação/verificação legal e fornecedor continuam NO-GO. Mute/checkbox/HTTP claim não constituem consentimento nem prova de paragem.
- Domínios, URLs reais do novo DEV, operador e segredos ainda não foram fornecidos; são decisões de infraestrutura posteriores, não bloqueiam integração local.


## 15. Plano de configuração do novo DEV

1. Francisco apresenta SHA local testado e handoff; confirma autorização específica de destino antes de push.
2. André cria ambiente dedicado ligado à branch publicada posteriormente; antes de iniciar app/scheduler/workers confirma isolamento da secção 9. Não alterar DEV atual.
3. Operador captura estado/config/release inicial deste ambiente, backup restrito e plano de retorno; aplica flags off e sem segredos externos; mantém scheduler e consumidores externos parados.
4. Só na DB nova sintética, com destino confirmado, aplica migrations autorizadas e verifica engines/triggers/clocks/revisões/receipts. Carrega fixtures sintéticas, roles e documentos de teste revistos; fontes inicialmente disabled.
5. Confirma build/manifesto, health/autorização e recusa dos efeitos sensíveis. Testa o plano sintético offline abaixo e inspeciona logs sem conteúdo pessoal.
6. Revê agenda completa antes de iniciar scheduler exclusivo; reconfigura finance/source gates efetivos ou mantém recolhas bloqueadas. Não iniciar cron duplicado.
7. André aprova separadamente eventuais chamadas IA sintéticas/custos e os fluxos que podem ser ligados. Preservar email real/OCR real/captação/purge off. Registar URL, SHA, caso e resultado para cada ativação.


## 16. Plano de testes sintéticos

- Identidades e roles dedicados: CEO/SuperAdmin, gestor autorizado, colaborador elegível, utilizador sem acesso; alternância de conta, refresh e estado antigo.
- Chat/tools: respostas fakes, mínimo contexto, atribuição de processo, FINE sintética, process-links, histórico e autorização/scopes de ambos os lados dos conflitos.
- RGPD: processos/titulares/email/ticket/fragmentos sintéticos, retirada e retries com falhas injetadas; ausência de leitura pós-revogação; fences em paralelo; clocks/revisões sem retrocesso; flag false preserva linhas elegíveis e bloqueia purga efetiva, config cache true/runtime false também bloqueia.
- Emails: corpos e assuntos inventados, sem caixa real; contexto e summarizer off bloqueiam providers; fakes cobrem estados enabled exclusivamente na suíte isolada.
- Fontes: PDF textual fictício e pesquisa; disable impede sync/leitura, re-enable conserva corpus revisto; failure de embeddings sem fuga de dados.
- Tickets: rascunho apenas para gestores, revisão humana, sem comentário/notificação/sync automático quando desligado; feedback e escalation em fakes; revalidação após mudança concorrente.
- OCR: imagem/PDF fabricado sem identidade pessoal; todas as entradas com gates off não chamam provider; confirmação seletiva e token/reautorização/alteração de ficheiro; documento legado sintético sem autorização também recusado. Nenhum CC real.
- Meetings: worker/provider fakes, hold 423, consentimento/role/sessão/generation, callbacks HMAC e replay, artefactos/quota/custos/retries; sem gravação/bot/chamada real.
- Financeiro: MariaDB concorrente, alterações monotónicas e revisões, aprovação humana, erro/retry, locks e rollback de aplicação compatível; nenhuma configuração real.
- Scheduler/workers: listar agenda, testar gates selecionados e nenhuma saída real, confirmar queues/storage/cache isolados e ausência de jobs herdados.


## 17. Rollback e comandos de verificação

Rollback futuro é operação separada do operador autorizado. Desligar fluxos externos/novos, drenar e parar consumidores/scheduler do ambiente novo, conservar evidência e voltar app/worker/scheduler a uma release conhecida **compatível com o schema/revisões**, capturada antes da mudança. Não usar main antiga como writer financeiro se ignora revisões. Manter retenção false em todas as réplicas. Conservar schema, clocks, singleton ready/deployed_at, triggers, receipts/outbox/replay, revisões/audits, APP_KEY e storage. Não executar migrations down destrutivas nem restaurar bytes expurgados. Flags off não desfazem dados já enviados a fornecedor. Nenhum rollback executado.

Verificação Git local de fecho, sem efeitos em DEV:

```powershell
rtk git rev-parse HEAD
rtk git status --short
rtk git ls-files -u
rtk git diff --check
rtk git diff --cached --check
rtk git diff --name-status bf302a791eba6fdd7ce49a5a66f30977e6b2760b -- database/migrations
```

Novos testes devem usar o harness de grupos da continuação e labels únicos, guardando preflight, comando, exit/JUnit e memória medida. Não sobrescrever logs nem lançar outra bateria enquanto o estado da atual for desconhecido. Não executar artisan com fallback DB. Encerrar apenas a instância de testes cujo endpoint/datadir/ownership foram comprovados, depois de todos os testes; não tocar em outros mysqld/PHP/Node.


## 18. Condições para publicar e próximas ações

Publicação exige candidata local commitada, SHA fixado, ausência de unmerged/markers, diff revisto, build/manifesto disponível, testes adequados e falhas classificadas por reprodução, revisão adversarial concluída com bloqueios operacionais documentados, flags off provadas e confirmação específica de Francisco do remoto/branch/SHA. Nenhum push automático; não abrir PR para main nem fazer merge.

Francisco: rever relatório final e candidata; confirmar se André necessita do ref remoto e autorizar exatamente o push da branch/SHA validada. André: definir o ambiente dedicado/operador/domínios/isolamento e decisões pendentes, sem exigir ativação de riscos para testar o restante. Só depois, operador autorizado configura o novo DEV conforme plano; testers executam apenas cenários sintéticos autorizados. IA real, purge, CC real, email real e gravações reais continuam fora da autorização desta tarefa.
