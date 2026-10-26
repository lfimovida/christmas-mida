## Integração validada para publicação — 22/10/2026

Integração local com dois pais na branch deste PR: HEAD anterior e
`d78f1ca7bcdc4de08e314328bd132fef64794867`. Não é um merge do PR para main. O SHA publicado é registado na
descrição do PR após confirmação remota; não houve deploy nem ativação.

Referência anterior preservada: árvore `18295f826eb0198987c1cf850f0f0b8768b02c04`.
Nova árvore integrada antes desta atualização documental: `eb29936e20494f096dd7884343b12bb40699f90b`.
Sem novos conflitos; preservadas as resoluções anteriores. O delta da main inclui
#651 (visibilidade por proprietário), #683 (cartões por papel) e a correção do fixture.

### Evidência executada nesta integração

- PHP crítico: **184 testes / 2421 asserções, PASS**, zero falhas, erros ou skips.
  Inclui visibilidade por proprietário, coerência cartões/rotas/papéis e fluxos específicos deste PR.
  Depreciações de metadata PHPUnit herdadas da main continuam por resolver.
- Integração temporária com #643 `2ce774073a1381ac17ce26db65c6d8aa395efe95`:
  **59 testes / 1262 asserções, PASS**, cenários bancários,
  inventário e expurgo de logs. #643 não foi importado nem alterado.
- JS nativo: **83 aprovados e 23 falhas baseline** do helper Windows de `homepageRoleCards`.
  As mesmas 23 falhas ocorrem na main exata. Uma cópia temporária do harness,
  adaptando apenas separadores Windows em `replaceModules`, executou **24/24 PASS**
  na main e nos dois PRs. Testes, asserções e produto versionados não foram alterados.
- PHP lint **84/84**, Pint dirigido **5/5**, build Vite e diff check do patch contra a main: PASS.
  Persistem avisos de assets/fontes, Browserslist, classe ambígua e chunks no build.

### Evidência anterior reutilizada e limites

As suites completas de tickets/emails/RGPD executadas com a main `b87a98166`
permanecem evidência histórica: o novo delta não altera os algoritmos de resumos,
fontes, permissões de emails, estado/atribuição de tickets, migrations ou expurgo.
Os pontos partilhados alterados foram revistos e os testes afetados repetidos.
Não se apresenta esta reutilização como nova execução integral.

A falha de inventário `proposals.bank_selected_scenario_fingerprint` permanece na
branch sem #643; foi reproduzida na main anterior e esses ficheiros não mudaram
no delta atual. A execução temporária com #643 passa; não se declara corrigida
neste PR. A falha visual `cantoInferiorDireito`, observada na validação do #561 e
reproduzida identicamente na main anterior, não foi corrigida nem repetida nesta ronda.
O diff check global contra o HEAD antigo pode acusar whitespace de ficheiros
herdados e byte-idênticos à main; o patch próprio contra `d78f1ca7b` passa.

Todos os testes DB usaram `APP_ENV=testing`, MySQL `test_lf_seguros`, preflight,
`SELECT DATABASE()` e lock exclusivo; fontes sintéticas e providers simulados.
Não foram enviados dados reais ou executadas chamadas reais a modelos.

### Garantias e decisões pendentes

Preservados resumo individual, período manual de 24 horas por omissão, seleção
manual e «Desde a última visita», guardas de ownership/papéis e isolamento.
O contrato LF-100393/#450 (`ProcessEmailSummarizer`, `ProcessEmailAccess` e
configuração) mantém-se idêntico à main. A nova visibilidade de apólices não
alarga acesso a emails nem constitui consentimento para IA.

Continuam pendentes a decisão Produto/RGPD para emails reais, prazo máximo e
compactação dos derivados, revisão F01/#589 e validação operacional em DEV
(migrations, locks, afterResponse, falhas/retry e sweep). Não foram inventadas
políticas novas. `PROCESS_EMAIL_AI_SUMMARIES=false` continua por omissão.

A integração temporária com #643 resolveu as mesmas duas sobreposições em
`RgpdConsentWithdrawalService` e `RgpdRetentionInventoryTest`, conservando o
expurgo/classificação de fingerprints do #643 e o lifecycle de emails/F01.
Essa resolução não faz parte desta branch; terá de ser conciliada no merge real.

---

## Registos de validação anteriores

Os estados de publicação e referências à main nas secções seguintes são históricos;
a secção acima e o SHA confirmado na descrição do PR são a referência desta ronda.

# LF-100455 — validação para revisão do PR #561

## Integração local de 22/10/2026

Trabalho exclusivamente na branch `codex/lf-100455-email-ai-summaries`, a partir
do head publicado `5eea3bf6b`, com a árvore de `main` `8feb8c0f3` e depois o delta
para `123031163` (#677, mensagens 403 em pt-PT) incorporados no índice/ficheiros
locais. O delta final aplicou sem conflitos. Sem merge real, commit, push ou deploy: a história e o
código remoto permanecem inalterados. A worktree alternativa
`lf-100455-review-22oct`, que já continha trabalho preparado, foi preservada.

Três conflitos de conteúdo resolvidos: `ProcessEmailCard.jsx` conserva os
controlos de resumo e os estilos atuais; `ProcessTimeline.jsx` combina a flag
de resumo com o agrupamento WhatsApp atual; `RgpdRetentionInventoryTest.php`
conserva as classificações de ambas as versões. As alterações de Meetings que
já pertencem à main são apenas herdadas, sem desenvolvimento nesta área.
Não foram integrados novos heads de #589 ou #612 nem alteradas outras branches.

Corrigido o intervalo manual inicial para 24 horas; persistência por utilizador
e intervalo «Desde a última visita» preservados. Adaptados os estilos dos novos
controlos à guarda visual atual e o estado ocupado à API `loading` do botão
partilhado. O mock JS passou a fornecer `Link` e a verificar o token atual de
cor. A guarda visual e o seu baseline não foram alterados.

LF-100393 / PR #450 preservado: `ProcessEmailSummarizer` e configuração
`process_email` conservam o contrato da main e a flag desligada por omissão.
Preservadas as correções de acesso SuperAdmin/multirole de #649 e a rotação de
credenciais da main. Regressões novas cobrem a impossibilidade de resumir emails
de processos após perder o papel autorizado, mesmo com SuperAdmin e um segundo
papel fora da lista: pedido individual rejeitado sem conteúdo, cache anterior
inacessível e período vazio sem chamada ao modelo.

**Bloqueios de ativação:** confirmar a decisão aplicável de Produto/RGPD para
emails reais e definir prazo máximo/compactação dos derivados. Nenhuma política
nova foi inferida. As decisões e validações já existentes são preservadas; a
aprovação de qualidade com mensagens fictícias não constitui prova de aprovação
para emails reais. Mantém-se também a dependência de revisão F01/#589 já
documentada, sem importar ou alterar esse PR. A validação operacional
`afterResponse` em DEV continua pendente. `PROCESS_EMAIL_AI_SUMMARIES=false`.

Ficheiros ajustados manualmente nesta ronda, além da árvore herdada da main:

- `resources/js/Components/ProcessManagement/ProcessEmailCard.jsx`
- `resources/js/Components/ProcessManagement/ProcessTimeline.jsx`
- `resources/js/Components/ProcessEmail/AiSummary.jsx`
- `resources/js/Pages/ProcessEmail/Inbox.jsx`
- `tests/Feature/EmailAiSummaryHttpTest.php`
- `tests/Feature/RgpdRetentionInventoryTest.php`
- `tests/js/emailAiSummary.test.mjs`
- `docs/lf-100455-email-summaries.md`
- `docs/lf-100455-validation.md`

Comandos da validação local (runner e evidência ignorados em `tmp/`):

```text
rtk proxy php -d memory_limit=512M tmp/pr561-run-tests.php --preflight
rtk proxy php -d memory_limit=512M tmp/pr561-run-tests.php --log-junit tmp/pr561-integrated-final.xml
rtk proxy php -d memory_limit=512M tmp/pr561-run-tests-followup.php --log-junit tmp/pr561-main-followup.xml
rtk proxy node --test tests/js/emailAiSummary.test.mjs tests/js/mailboxInbox.test.mjs tests/js/processEmail.test.mjs tests/js/whatsappPanelCollapse.test.mjs tests/js/processTimelineComposer.test.mjs tests/js/designTokensGuard.test.mjs
rtk proxy php vendor/bin/pint --test app/Http/Controllers/EmailAiSummaryController.php app/Services/ProcessEmail/EmailAiSummarizer.php app/Services/ProcessEmail/EmailSummarySources.php tests/Feature/EmailAiSummaryHttpTest.php tests/Feature/RgpdRetentionInventoryTest.php
rtk npm run build
rtk proxy git diff --cached --check origin/main
rtk proxy git diff --check
```

O runner confirma ambiente testing, driver/ligação MySQL e a base
`test_lf_seguros`, incluindo `SELECT DATABASE()`, antes dos testes destrutivos.
Usa lock de serialização, autoload da candidata, mailer array e HTTP sintético.
Os ensaios iniciais identificaram incompatibilidades do mock/estilos/botões com
a main e uma expectativa errada de HTTP 404 em vez do 422 genérico já existente;
foram corrigidos sem alterar o contrato de autorização.

Resultado da bateria completa na integração com `main` `8feb8c0f3`: **308 testes /
3086 asserções, 307 aprovados, uma falha, zero erros e zero skips**. Passaram os
resumos individuais e por período, cache/polling/F5/retry, permissões e isolamento,
guardas do PR #450, minimização/logs, retirada de consentimento, unlink, eliminação,
lifecycle com flag desligada e concorrência com fontes MyISAM. Passaram também
process-link, papéis/visibilidade e regressões de contexto de emails MIDA.

A única falha é `RgpdRetentionInventoryTest::test_every_free_text_column_is_classified`
para `proposals.bank_selected_scenario_fingerprint`. É a falha de baseline já
identificada antes desta ronda; a main continua sem classificar esse campo e
#643 contém a correção. Não se copiou essa alteração para #561 nem se alterou
#643. Nesta ronda não se repetiu o teste numa aplicação main isolada.

**JS: 76/76 aprovados**, incluindo a regressão do default de 24 horas, os estados
de erro/vazio/retry, a mailbox, a timeline e o agrupamento WhatsApp/guarda visual
herdados. **PHP lint: 72 ficheiros do diff do PR**, mais **15 ficheiros do delta
final da main**, todos aprovados. **Pint dirigido: 5/5 aprovados**. O inventário
RGPD foi formatado pelo Pint, sem mudança de classificações de outras áreas.
`git diff --cached --check origin/main` e `git diff --check` aprovados.

O build Vite final concluiu em 1m44s, com avisos existentes de assets/fontes e
chunks grandes. O wrapper Python falhou apenas ao imprimir o símbolo Unicode
de sucesso na consola Windows; o log já gravado confirma a conclusão do Vite,
sem erro de build. Evidência: `tmp/pr561-integrated-final.xml`,
`tmp/pr561-js-final.log` e `tmp/pr561-build-final.log`.

Depois de incorporar o delta final de `main` `123031163`, a verificação dirigida
passou com **118 testes / 598 asserções**, zero falhas/erros/skips. Inclui a guarda
nova de mensagens 403 em português, bloqueios de processos com retirada RGPD,
resumos HTTP e as regras de acesso/multirole/SuperAdmin. Evidência:
`tmp/pr561-main-followup.xml`. A bateria de 308 testes não foi repetida depois
deste delta de mensagens/comentários; foram repetidos os percursos afetados.

**Estado final: pronto para revisão técnica local com ressalvas documentadas;
não pronto para integração/ativação sem resolver a dependência de revisão #589,
a falha de inventário RGPD e as decisões operacionais/Produto/RGPD acima.**
Não se alteraram políticas de privacidade. A árvore final mantém o mesmo
conjunto de 86 ficheiros do âmbito original do PR relativamente à main atual;
não há diferenças de ficheiros Tickets/Meetings contra essa main. O código fica
preparado no índice, sem alterações tracked por preparar, sem marcadores de
conflito e sem estado Git de merge. A branch remota e o HEAD local continuam em
`5eea3bf6b`; nenhum commit, push, merge ou deploy foi executado.

## Estado funcional

Resumo individual, por período e desde a última visita usam o provider Azure existente sobre emails locais autorizados. Mantêm-se anonimização, limites de fontes/caracteres, cobertura parcial explícita, ausência de decisões inventadas, persistência, deduplicação e retry intencional. Alterar apenas leitura/`updated_at` não invalida conteúdo; alterações materiais, ownership e permissões continuam a invalidar.

O responsável aprovou manualmente com Azure real e mensagens profissionais fictícias: email individual, conversas relacionadas, conversa longa de 12 mensagens, prazos contraditórios, assuntos independentes, cobertura parcial, F5 e mensagens informativas sem decisões. Esta revisão não executou novas inferências nem modificou o algoritmo de resumos.

## Dependências e isolamento da entrega

Atualizar o PR #561 existente, sem criar outro. A candidata preserva o head remoto publicado `564d5ff49` como antecessor, integra `main` `dfc12942c` e incorpora apenas código, migrations, testes e documentação. Os ambientes manuais originais ficam preservados.

O PR #589 continua a ser uma dependência de revisão: F01/RGPD, contexto e proveniência, lifecycle, queries privadas e purga MyISAM são partilhados. A candidata contém os pré-requisitos locais que os resumos validados utilizavam; isso não implica que #589 esteja aprovado ou integrado em main. Rever a ordem #589 → #561 e reconciliar os ficheiros partilhados quando #589 mudar, evitando duplicar ou perder as garantias de privacidade. A integração e os testes devem ser repetidos antes de merge se os heads avançarem.

Não existe dependência funcional dos Tickets. Ambas as candidatas alteram configuração, provider e serviços MIDA comuns; rever a integração antes da segunda entrega.

Ferramentas `tools/mida-evaluation` e `tools/mida-email-context`, configs privadas, ledgers, logs, bases sintéticas e artefactos `.codex` ficam fora do diff funcional. Só ficam fixtures sintéticas mínimas necessárias às regressões. Nenhuma dependência Composer/npm foi adicionada para esta preparação.

## DEV e rollback

1. Manter `PROCESS_EMAIL_AI_SUMMARIES=false` até validar migrations, deployment MIDA/Azure, audiência, permissões, consentimento e isolamento por utilizador/processo.
2. Rever os pré-requisitos #589 antes da sequência de migrations; tabelas `mida_*` podem ser MyISAM, sem FKs/cascades. Aplicar o schema antes de servir o código.
3. Validar resumo individual/período/desde visita, cobertura parcial, contradições, F5/leitura, mudança de utilizador, unlink/withdrawal e falha/retry com mensagens sintéticas autorizadas.
4. Usar mailer e integrações locais de desenvolvimento controlados. Gerar resumos não envia mensagens nem executa IMAP; este ensaio não autoriza envios ou leitura de caixas reais.
5. Confirmar locks persistentes, polling, cleanup e consumo/quota Azure em DEV; o ledger local de avaliação não é um controlo distribuído de produção.
6. Para suspender, desligar a flag, preservando schema e cleanup. Para rollback, voltar primeiro ao código anterior; só reverter migrations com backup e decisão explícita, pois elimina resumos/derivados e marcadores. Não elimina os emails originais.

## Resultado automático final

Cobertura de **355 cenários PHP**, com execução retomada após interrupção do servidor: 318 passaram na execução inicial; uma expectativa antiga de contexto foi corrigida e passou com 11 asserções; os 36 restantes passaram com 405 asserções. Não se apresenta isto como uma segunda execução integral ininterrupta.

O teste antigo esperava invalidação por leitura, contrariando a persistência material já aprovada. Foi atualizado apenas o teste: leitura mantém as versões materiais, alterações de assunto continuam a invalidar e hashes históricos incompatíveis são rejeitados. O algoritmo dos resumos não foi alterado nesta revisão.

Inclui resumos HTTP/lifecycle, privacidade, autorização, MyISAM, concorrência com processos reais, falhas/retry, links/purga, papéis/visibilidade e os pré-requisitos F01/RGPD afetados. **44 testes JS**, build Vite, lint dos 61 PHP alterados, Pint dirigido e diff check aprovados. Execução exclusivamente em `APP_ENV=testing`, MySQL `test_lf_seguros`, serializada e com guardas antes de operações destrutivas. Não houve novas chamadas Azure nem envios externos.
