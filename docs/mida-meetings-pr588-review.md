# MIDA Meetings — entrega consolidada para o PR #588

LF-100505 / LF-100512 / LF-100513 / LF-100519. Preparação local de 16/10/2026.

**O PR pode estar pronto para revisão de código sem estar autorizado para ativar a gravação real. O estado operacional permanece NO-GO.**

## Objetivo e integração

Consolidar a participação da MIDA nas reuniões, a integração na plataforma e o controlo financeiro numa única revisão, reutilizando o PR #588. Inclui o worker anteriormente publicado no PR #587 e a sequência local até `5e2a041b3`, sem squash ou cherry-picks repetidos.

Os heads publicados `a1b3887e3` (#587) e `3ee3e2c75` (#588) são antepassados da branch consolidada. O merge local `7c2cec47b` tem como pais `5e2a041b3` e `dfc12942c` (main remota confirmada após fetch). Não houve conflitos textuais. Os 102 caminhos alterados apenas em main permaneceram idênticos a main; os sete caminhos partilhados foram revistos separadamente.

As worktrees anteriores foram preservadas. Tickets (#612), Resumos de Emails (#561) e Fireworks não fazem parte desta entrega. As proteções gerais de email do PR #608 permanecem em main; a proteção específica IMAP do worker já está incorporada nesta sequência.

## Arquitetura e funcionalidades

- Laravel guarda reuniões, eventos, gerações, metadados de artefactos e custos. Aplica autorização no servidor, disponibiliza a interface e recebe callbacks autenticados e deduplicados.
- O worker Node mantém estado por reunião, transcrição, voz/avatar, atas, uso e uma outbox persistente. O contrato inclui geração, tokens por reunião e recuperação sem criar bots duplicados.
- A interface permite acompanhar reuniões e intervenções, consultar atas/transcrições e descarregar os artefactos autorizados. Os PDFs são gerados pelo Laravel, preservando os downloads originais e a autorização dos documentos.
- O cartão «Reuniões MIDA» usa a Área Administrativa existente. Os separadores Reuniões/Custos seguem flags independentes do servidor; não há atalhos globais adicionais.
- O financeiro conserva tarifas versionadas e estimativas, distingue valores desconhecidos/parciais/estimados e permite reconciliação/importação offline. Fixtures de faturação e créditos não demonstram preços ou direitos de uma conta real.
- O conhecimento do worker exige documentos/manuais aprovados e snapshots verificáveis. Esta entrega não autoriza a inclusão de processos ou dados de clientes no conhecimento.

## Permissões, retenção e segurança

Reuniões: CEO por omissão; cargos adicionais dependem de Definições Gerais. Um utilizador autorizado vê as suas reuniões; o CEO pode ver todas. As policies são chamadas diretamente, evitando que o bypass global de SuperAdmin conceda acesso operacional.

Financeiro: leitura agregada provisória para CEO/SuperAdmin, pendente de confirmação do André. Essa leitura não concede acesso a reuniões privadas, comandos ou artefactos. O cartão e os separadores respeitam o que a plataforma oferece ao cargo.

Retenção preservada: gravações 30 dias; transcrições, eventos, participantes e links 90 dias; atas enquanto a reunião existir, até eliminação normal. As relações e limpezas MIDA são explícitas, sem novas foreign keys para tabelas `mida_*`; os testes cobrem MyISAM e geração/callbacks antigos.

O transporte real de criação Recall continua bloqueado por `provider_pre_capture_unverified`/HTTP 423. Nenhuma variável de ambiente, checkbox, convite, claim HTTP de autorização, restart ou retry permite ultrapassá-lo. A validade eficaz existe apenas no harness sintético. Mute não constitui paragem da captação pelo fornecedor.

IMAP, administração legacy, callbacks sem assinatura e alertas financeiros externos permanecem desativados. Credenciais de fornecedor pertencem exclusivamente ao secret store do ambiente autorizado; nunca ao Git, frontend, imagem ou documentação.

## Alterações próprias desta consolidação

Além do merge de main, corrigem-se três linhas vazias finais e alarga-se o teste Laravel de recusa de criação para cobrir explicitamente o HTTP 423: sem bot, estado falhado e sem nova tentativa pelo scheduler. Não há nova funcionalidade nem alteração de autorização ou retenção.

O antigo handoff de Fase 2 é histórico e foi identificado como substituído por este documento para a estratégia de publicação.

## Validação desta entrega

Ambiente: PHP 8.2.33 e Node 24.12.0, worktree independente, dependências instaladas reutilizadas sem atualização de lockfiles. MariaDB exclusivamente local, criada para esta execução; preflight verifica `APP_ENV=testing`, driver MySQL, base `test_lf_seguros`, porta 3416 e datadir privado da worktree antes de operações destrutivas. Não se utiliza `lf_seguros`.

| Verificação | Resultado |
|---|---|
| Ancestralidade dos dois PRs e integração de main | PASS; main-only paths preservados |
| Worker: authorization, qualification, API, lifecycle, outbox, restart, recording recovery e IMAP guard | 89/89 PASS, com bloqueio de rede externa |
| Frontend: cartão, separadores, páginas, experiência/atas, financeiro e routeAccess | 207/207 PASS |
| Build Vite de produção | PASS; avisos de assets/fontes e chunks grandes permanecem |
| Qualification estática | 18/18 PASS; `Operational GO: NO` |
| Laravel focado | 119/119 PASS, 1.701 asserções; mais 2 casos de recusa (502/423), 18 asserções |
| Integração HTTP/worker/browser offline | 8/8 grupos PASS; duas reuniões, recuperação, callbacks, PDFs/artefactos, custos e cargos; zero pageerrors |
| Segurança do histórico e árvore publicável | Gitleaks 8.30.1: zero deteções no histórico publicável e nos 190 ficheiros candidatos; revisão manual de dados/artefactos e fixtures |
| `git diff --check` | PASS após correção dos três EOF |

Os comandos e resultados sanitizados finais são registados abaixo. Logs, bases, PDFs, imagens, receipts, ledgers e contas de ensaio ficam exclusivamente em `.local-validation`, ignorada pelo Git.

Seleção PHP executada com runner privado que valida a ligação efetiva antes do PHPUnit: `MidaMeetingsTest`, `MidaMeetingPhase1Test`, `MidaMeetingPhase2Test`, `MidaMeetingFinancialPanelTest`, `MidaMeetingPdfTest`, `MidaFinancialAlertDeliveryTest`, `MidaRoleNavigationTest`, `MidaProcessLinkTest`, `RgpdRetentionInventoryTest`, `EmailSettingsChannelTest`, `EmailSettingsClientRecipientTest` e `MailLoginBanBrakesTest`. A seleção passou; a descoberta da suite emitiu 81 avisos de metadata PHPUnit depreciada em testes legados sem alterações. O novo caso 423 foi executado depois, isoladamente, com ambos os datasets (502/423), sem avisos.

Worker executado com `node --import ./test-support/offline-guard.mjs --test` nos ficheiros `authorization`, `qualification-check`, `api`, `lifecycle`, `outbox`, `restart`, `recording-recovery` e `imap-login-guard`. Frontend executado com o mesmo guard nos testes `midaMeetingsAdminCard`, `midaMeetingNavigation`, `midaMeetingsPages`, `midaMeetingExperience`, `midaMeetingFinance`, `homepageRouteAccessCards` e `homepageReviewProposalsCard`. Build: `node node_modules/vite/bin/vite.js build`. Sintaxe PHP do teste alterado e sintaxe Node do lifecycle passaram.

A primeira tentativa PHP não chegou aos testes por conflito de autoload nas dependências ligadas por junction; foi resolvida copiando as dependências para esta worktree. Corrigiram-se também caminhos do XML privado do runner. Não foi necessário alterar código de produto para resolver o ambiente.

Integração executada com `LF_MIDA_INTEGRATED_OFFLINE=1 node --import ./tools/mida-meet/test-support/offline-guard.mjs tools/mida-meet/scripts/test-platform-integration.mjs`. O harness exercitou HTTP Laravel, fila database, API Node e Edge/Playwright reais, com fornecedores/contas/assets sintéticos e ligações externas recusadas. Validou duas reuniões, comandos e transcrição isolados, playback 2D/3D, restart/outbox sem duplicação, atas, PDFs e downloads originais, hashes/ACK/release, estados financeiros/reconciliação e permissões. Os recursos externos bloqueados produziram mensagens `ERR_FAILED` na consola; não houve erros JavaScript de página nem falhas de asserções.

Segurança: scanner oficial descarregado do release GitHub com SHA-256 do arquivo conferido; nenhum componente foi instalado no produto. Comandos: `gitleaks git . --log-opts=origin/main..HEAD --redact=100` e `gitleaks dir <export-isolado-do-diff> --redact=100`. A revisão abrange também segredos adicionados e removidos no histórico. O scanner não substitui a revisão manual de configurações, dados pessoais e tipos de ficheiro. Foram classificados como sintéticos os tokens/passwords de testes, contas `@synthetic.test`, fixtures JSON/JSONL de replay e tarifas financeiras; não são credenciais ou ledgers operacionais. Não foram encontrados dumps, media de reuniões, logs, configurações privadas ou dados de clientes no conjunto publicável. Segredos/configurações de servidores e ficheiros locais ignorados não foram lidos nem qualificados.

Evidência anterior reutilizada para código inalterado: [Fases 1](lf-100512-phase1-validation.md) e [2](lf-100512-phase2-validation.md), qualificação operacional local do worker (209 testes), testes UX/PDF e validação administrativa Laravel/browser sobre dados sintéticos. Não se repetiu uma suite global sem relação com as junções. Falhas JS globais anteriormente reproduzidas na baseline não são apresentadas como falhas desta integração.

## Configuração de DEV numa instalação futura autorizada

Esta preparação não altera DEV e não instala o worker. Seguir [OPERATIONS.md](../tools/mida-meet/OPERATIONS.md), incluindo:

- Laravel app e scheduler com a mesma versão, storage privado, APP_KEY e nomes `MIDA_MEET_WORKER_URL`/`MIDA_MEET_WORKER_TOKEN`. URL/token vazios mantêm o worker não configurado.
- Worker Node 24 com `DATA_DIR` persistente e assets aprovados em `ASSETS_DIR` read-only; uma réplica até existir prova de locking/armazenamento partilhado.
- Manter `MIDA_MEET_INVITES=0`, `MIDA_MEET_LEGACY_ADMIN=0`, `MIDA_MEET_ALLOW_UNSIGNED_RECALL=0` e `MIDA_MEET_ALLOW_HTTP=0`; manter alertas externos bloqueados e o hold de captação em código.
- Preservar o driver de filas existente. O ensaio com fila database não autoriza mudar `QUEUE_CONNECTION=sync` globalmente; qualquer driver assíncrono exige consumidor supervisionado e timeouts compatíveis com o job de 600 segundos.
- Qualificar scheduler (purge/creates/copies/reconcile), volumes, UID, backups, secret store, HTTPS/WSS, assinatura e allowlists somente num passo operacional autorizado. Não executar sync/purge sobre DEV como teste de configuração.

Docker/Linux/Coolify, infraestrutura, preços/créditos reais, fornecedores e capacidade de impedir captação ainda não estão qualificados. Um healthcheck ou qualification PASS não é GO.

## Rollback

O rollback futuro tem de restaurar o par compatível Laravel/worker, gerações/schema e estado persistente. Parar intake, preservar outbox, manter egress real bloqueado e usar backups consistentes da DB, storage privado, DATA_DIR, assets e versões recuperáveis de segredos/APP_KEY. MyISAM exige consistência para além de `--single-transaction`.

Não executar migrations down, apagar volumes, usar o deploy standalone como instalação integrada ou voltar automaticamente à UX anterior ao hold. Demonstrar restauro e callbacks/artefactos sintéticos numa instância separada antes de qualquer autorização operacional.

## Decisões e bloqueios pendentes

André e responsáveis RGPD devem aprovar âmbito/base legal, informação prévia versionada, prova aceite e verificador, identidade dos participantes, validade, participantes posteriores, recusa/revogação e retenção da evidência. O [perfil RGPD](../tools/mida-meet/RGPD-PROPOSAL.md) é uma proposta; não há configurador/autoridade humana de aprovação implementados nesta entrega.

Também faltam confirmação da audiência financeira, tarifas/limites/alertas, conhecimento/assets aprovados, infraestrutura e rollback qualificados, e autorização operacional separada. É indispensável um mecanismo comprovado que impeça a captação no fornecedor antes da autorização. Não se presume essa capacidade nem se desbloqueia o código nesta entrega.

Recall/Azure reais, IMAP, gravações/transcrições reais e primeiro Zoom continuam NO-GO. Não houve contacto com esses serviços, gravações ou alterações de DEV/produção nesta consolidação.

## Proposta para o PR #587 — não enviada

> Implementação do worker incorporada na entrega consolidada do PR #588, incluindo as correções posteriores de integração, recuperação, proteção IMAP e bloqueio pré-captação. O head original `a1b3887e3` permanece na ancestralidade. Propõe-se encerrar este PR como substituído após publicação e verificação do #588 consolidado, sem merge separado. A revisão de código não autoriza ativação real; mantém-se NO-GO operacional.

Nenhum push, atualização de PR, encerramento de PR, merge remoto ou deploy foi efetuado.

## Atualização futura do PR #588 — somente após autorização

Executar na branch consolidada. Se main ou o head do PR avançarem, parar e avaliar a nova integração/validação; não forçar a publicação.

```powershell
git fetch origin
if ($LASTEXITCODE -ne 0) { throw 'Fetch falhou' }
git merge-base --is-ancestor origin/main HEAD
if ($LASTEXITCODE -ne 0) { throw 'Integrar e validar a nova main antes de publicar' }
git merge-base --is-ancestor origin/claude/LF-100512-mida-reunioes-plataforma HEAD
if ($LASTEXITCODE -ne 0) { throw 'O head do PR divergiu; nao fazer force push' }
git push origin refs/heads/codex/mida-meetings-pr588-consolidated-16oct:refs/heads/claude/LF-100512-mida-reunioes-plataforma
```

Este avanço normal atualiza a branch já associada ao PR #588, preservando os commits. A descrição deste documento e o encerramento proposto do #587 continuam pendentes de autorização de publicação.
