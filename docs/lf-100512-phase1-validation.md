# LF-100512 — MIDA nas Reuniões — fecho local da Fase 1

Data: 12/10/2026. **NOT READY para ativação em DEV/produção.** Este documento fecha a continuação local da implementação interrompida; não autoriza a Fase 2 operacional.

## Estado recuperado e preservação

- Worktree: `C:/Users/franc/Documents/GitHub/lf-seguros-web/.codex/worktrees/lf-100512-p3`.
- Branch: `codex/lf-100512-p3-integration`.
- Base integrada: `367ab1b1fff2e4600ec10d050846d763b29a5a8e` (snapshot local de main; não foi atualizado nesta retoma).
- Checkpoints anteriores preservados: `78e8297aa` (PR #587), `ce78046f5` (PR #588 e settings atuais), `2938f0be3` (schema sem FKs e metadata aditiva).
- O início da retoma encontrou 29 ficheiros modificados e oito ficheiros novos. A implementação foi recuperada destes ficheiros, dos testes, logs e dos relatórios locais; não foi reiniciada.
- Relatórios anteriores: `.codex/reports/LF-100512-technical-review-P3-2026-10-12.md` e `.codex/reports/LF-100512-P3-phase1-implementation-2026-10-12.md`, no checkout principal. O segundo recebe uma atualização por acréscimo; este relatório é a cópia versionada do fecho.
- PR #604 continua fora desta integração. Estados remotos dos PRs não foram consultados novamente.
- Sem push, merge remoto, fetch, deploy, alteração de main/outras branches, Coolify, DEV, produção ou protótipo. Sem reset/clean, descarte de código ou dados reais. As chamadas de providers foram simuladas; foi consultada apenas documentação pública Recall.

## Implementação existente consolidada

- Geração UUID durável em criação, callbacks, estado, artefactos, ACK e release; callbacks de gerações antigas e reuniões purgadas são recusados.
- Schema sem FKs MIDA; cleanup explícito de eventos e requester ao eliminar reuniões/utilizadores. Mutex MySQL por reunião, reentrância e bloqueio de reconexão enquanto a ligação detém o lock; testes também com MyISAM.
- Cópia temporária com limites, tamanho, SHA-256, validação do cabeçalho de vídeo/texto, `fsync` e publicação por rename. Existência de ficheiro, HTTP 404 ou tempo decorrido não provam entrega.
- ACK completo da geração atual antes de DELETE/TTL; recuperação de atas cujo callback se perdeu; receipts de release para repetir DELETE; sync também considera reuniões falhadas. A notificação tem estado e retentativas limitadas.
- Intenção de criar bot persistida antes da chamada externa. Resultado ambíguo fica `creation_unknown`; não cria outro bot automaticamente. `/reconcile` exige metadata Recall com app/sid/geração e impede ligação cruzada.
- Metadata inválida fica preservada e isolada; outbox corrompida não é reinicializada. JSON publicado atomicamente. Providers com deadlines, limites de corpo e recusa de redirects; Docker declara Node 24 e `npm ci`.

## Correções efetuadas nesta retoma

1. Fixtures atualizadas para enviar geração, ACK com tamanho/hash, erro Recall tipado como 400 e ausência de texto sensível nos logs. TTL sem ACK é agora uma regressão explícita.
2. HMAC validado sobre corpo raw e upgrade WebSocket vazio; headers inválidos são recusados. Cache de replay só confirma HTTP depois do processamento síncrono bem sucedido, permitindo retry após erro.
3. Outbox reutiliza o deadline que cobre headers e corpo, mesmo se o provider ignorar AbortSignal; resposta limitada a 1 MiB, redirects recusados e erros de provider excluídos dos logs. URLs de callback preservam query ao acrescentar o endpoint ao pathname.
4. Recriação após falha exige geração nova e ACK prévio. Gerações arquivadas e UUIDs libertados não podem ser reutilizados; metadata inválida existente não pode ser sobrescrita por POST.
5. Falha tardia e sinal de criação ambígua passam pelo mesmo mutex e voltam a verificar geração/purge/bot. Uma resposta atrasada não repõe eventos purgados, não altera uma geração substituída e não sobrepõe um callback que já confirmou o bot.
6. Replay passa a usar streams totalmente sintéticos e WebSockets assinados. Acrescentados testes de assinatura/replay/reconciliação/deadlines e de crash/restart com processos Node separados. README alinhado com o contrato atual.

A [documentação oficial Recall](https://docs.recall.ai/docs/authenticating-requests-from-recallai) confirma assinatura `webhook-*` para endpoints realtime e assinatura sem corpo no upgrade. A chave do workspace precisa de ser provisionada no serviço futuro; nenhuma chave real foi consultada/criada. A janela temporal e cache local de replay são proteções adicionais deste worker.

## Ambiente e resultados

PHP 8.2.33, PHPUnit 11.3.1, Node 24.21.0 Windows ARM64. BD isolada: MariaDB 11.4.12 através do driver/protocolo MySQL, `test_lf_seguros`, `127.0.0.1:3407`. O runner confirma ambiente/configuração efetivos, DB, porta e `@@datadir`, comparando-o com `.local-validation/mysql-data` e com o marker inicial. As credenciais são exclusivamente sintéticas. `Http::preventStrayRequests`, mail array e providers falsos impedem pedidos pagos e envio de email real.

| Verificação | Resultado observado | Evidência em `.local-validation/` |
|---|---|---|
| Exclusão mútua, duas ligações PDO/MySQL distintas | 1/1, 3 asserções; segunda ligação só adquire depois de libertar o lock exterior | `resumed-php-mutex.log` |
| Bateria MIDA combinada final | 55/55, 480 asserções, zero falhas; 81 deprecações de descoberta preexistentes | `resumed-php-verified-final.log` |
| Lifecycle de eliminação de contas afetado por User | 8/8, 30 asserções | `resumed-php-account-deletion.log` |
| Worker completo, fakes, assinatura/replay e restart | 63/63, zero falhas/cancelados/skips, após as últimas alterações | `resumed-worker-final-confirmed.log` |
| JS afetado: reuniões, cartões MIDA, email settings e mailbox | Quatro ficheiros passaram: 14 casos Node + 17 asserções do script mailbox (15 resultados Node incluindo o script) | `resumed-js-affected.log` |
| JS global com reporter TAP | 160 ficheiros executados; 151 passaram, nove falharam; 851 casos Node, 1250 asserções de scripts; zero ficheiros sem prova | `resumed-js-full-tap.log` |
| Vite build e manifest | Passou; `public/build/manifest.json` existe. Avisos de assets/chunks preexistentes registados | `resumed-vite-build.log` |
| Sintaxe/Pint/JS check/diff | 19 PHP, Pint 19/19, 17 JS/MJS e `git diff --check` passaram | `resumed-static-verified-final.log` |

A bateria PHP anterior nesta retoma passou 54/54 e 466 asserções. A regressão adicional de resposta tardia reproduziu a falha antes da correção. A descoberta global PHPUnit emite 81 deprecações por metadata antiga em doc-comments; não são 81 testes funcionais falhados nem foram corrigidas neste ticket.

O worker foi reexecutado após cada correção relevante. Os testes de restart terminam abruptamente um processo, iniciam outro com o mesmo diretório sintético e verificam cache de replay, geração/outbox, bot persistido, criação ambígua, metadata inválida e finalização automática da ata. Um crash após receção do callback pode repetir a **mesma entrega**, com o mesmo delivery ID; isto é entrega pelo menos uma vez, não regeneração de ata. A plataforma deduplica o delivery/event seq.

## Falhas JS globais preexistentes

Todas as nove falhas foram reproduzidas no baseline `367ab1b1f`, num checkout detached preexistente, sem alterações rastreadas:

- `homepageReviewProposalsCard.test.mjs`: descoberta usa caminhos Windows e não identifica o componente esperado; baseline 27/28. Confirmado novamente, além da evidência anterior.
- `realEstateNotificationsClick.test.mjs`: import JSX gerado perde escapes no caminho Windows; baseline reproduz o erro de resolução esbuild.
- `avisoCookiesFixosAoFundo`, `avisoCookiesReservaEspaco`, `cantoInferiorDireito`, `healthTotalCabeEmTelemovel`, `sininhoAvisoCookies`: invocação de `node_modules/.bin/tailwindcss` sem entrypoint Windows, ENOENT.
- `idDocumentPurge`, `uploadDisabledNotice`: import ESM por caminho absoluto Windows, `ERR_UNSUPPORTED_ESM_URL_SCHEME`.

Evidências: `resumed-js-baseline-homepage.log`, `resumed-js-baseline-notifications.log`, `resumed-js-baseline-windows.log`. Estes testes/fontes não têm alterações LF-100512. A primeira corrida global Node 24 com reporter por defeito marcou também 79 ficheiros como sem prova, porque o runner só conta TAP; a repetição com `NODE_OPTIONS=--test-reporter=tap` eliminou esse problema de contagem. A suite global continua vermelha; não se declara que toda a aplicação passou.

## Findings e decisões pendentes — mantém NOT READY

| ID | Finding / limite | Próximo passo antes de ativação partilhada |
|---|---|---|
| P1 — segurança | URLs de callback aceitam HTTPS arbitrário para quem tem o bearer; bloqueios de media são lexicais, sem defesa completa a DNS/rebinding | Restringir destino da plataforma e egress; rever hosts autorizados e DNS na arquitetura aprovada |
| P2 — retenção | Artefactos sem prova de produção/ausência bloqueiam release e TTL. `mediaUrls` não fornece prova definitiva para todos os casos de recording/transcript ausente. Purge da plataforma opera os paths atuais; cópias antigas por hash/geração e sessões arquivadas precisam de inventário e política explícitos | André confirmar exceções/retention e limpeza de todas as cópias, metadata/replay/receipts e fornecedores; testar a eliminação completa num ambiente sintético |
| P3 — recuperação | Reconciliação de criação ambígua é segura mas exige identificação externa do bot; não foi feita com Recall real. Metadata/outbox corruptas ficam bloqueadas para preservar evidência; receipts de release corruptos ainda merecem tratamento explícito | Runbook de recuperação, revisão dos estados corruptos e critérios de intervenção; nenhum retry cego ou novo bot |
| P4 — transição | O protocolo exige geração e ACK; a migration permite geração null em linhas históricas. Não existe prova de rollout com worker/plataforma antigos nem mapeamento aprovado de sessões existentes | Definir rollout conjunto, compatibilidade/backfill, rollback e ordem dos PRs com André; não ativar entre versões incompatíveis |
| P5 — infraestrutura | Não foram testados Docker/Alpine/Speech SDK, UID/volumes Linux, perda de energia do host, reconexão real Recall nem carga. Teste de modes 0700/0600 não afirma ACL Linux no Windows. Uma única instância com volume exclusivo continua necessária | Validar imagem/volumes e readiness com fakes; medir uma reunião antes de aumentar concorrência; sem réplicas sem desenho próprio |
| P6 — produto/decisões | Card Decisions e handoffs integrais continuam indisponíveis. CEO por defeito/permissões/retenção atuais preservados; fontes KB, assets, retenção nos providers e política de email/retry/recriação dependem de decisão | Recuperar Decisions com André. Exportador KB público seguro e reload completo pertencem à Fase 2; IMAP e calendário continuam suspensos; custos são LF-100513 |
| P7 — validação global | Nove testes JS preexistentes falham em Windows; 81 deprecações PHPUnit; MariaDB local não prova paridade com outro runtime/versão MySQL instalado | Corrigir/validar o harness em tarefa apropriada e repetir checks no runtime CI/Linux aprovado |

Não se promete exatamente um envio de email perante crash entre envio e atualização de `notification_sent_at`; as retentativas são limitadas e a operação precisa de observabilidade/critério de recuperação. A validação de vídeo verifica cabeçalho, tamanho e hash, não descodifica o conteúdo audiovisual. Estes limites não foram encobertos por testes verdes.

## Checkpoint recuperável e Fase 2

O checkpoint final é o commit incremental com título `LF-100512 checkpoint: finish local Phase 1 verification`, nesta mesma branch, com toda a implementação local, testes e este relatório. Não inclui `.local-validation/`, DB, credenciais, caches ou build. Artefactos recuperáveis em `.local-validation/checkpoints/LF-100512-phase1-2026-10-12.bundle` e `LF-100512-phase1-evidence-2026-10-12.zip`, com SHA-256 em `LF-100512-phase1-2026-10-12.sha256.txt`; o bundle incremental exige a base `367ab1b1f` que já existe neste repositório. O hash do commit e a verificação do bundle são também registados no relatório externo de Fase 1.

Para inspecionar sem tocar no trabalho: `git log -4 --oneline`, `git show --stat <checkpoint>`, `git bundle verify <bundle>`. Só recuperar numa worktree/diretório novo; não fazer reset, clean ou substituir a worktree existente. O runner local `run.php` e os logs ficam preservados; exige `db.env` sintético separado e verifica o datadir antes de qualquer teste destrutivo.

Recomendação: avançar apenas para **preparação local da Fase 2**: fechar P1–P4/Decisions, exportador KB com fontes públicas aprovadas, assets e runbook; depois validar runtime/infra com providers simulados. GO de merge/configuração, reunião real e produção são etapas separadas. Nenhuma foi pedida ou executada nesta retoma.
