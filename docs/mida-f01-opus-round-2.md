# LF-100444 — Ronda 2 das revisões Opus

Estado: **NOT READY**. Este relatório distingue correções demonstradas de lacunas
que continuam a bloquear a conclusão da F01. Não autoriza merge, deploy, #561
nem implementação de Email Context V1.

Revisões consultadas integralmente:
[Opus 1](https://github.com/lfimovida/lf-seguros-web/pull/589#issuecomment-6081909479)
e [Opus 2](https://github.com/lfimovida/lf-seguros-web/pull/589#issuecomment-6081950179).
Tip revisto: `2a8aba20a2053d09c3f7f481c5dc62849209289b`.
Base comparada: `3669d321062f225807da92556c61d856ab97ccef`.

## Findings e evidência

| Finding | Severidade | Solução/evidência | Estado |
| --- | --- | --- | --- |
| Reporting global | HIGH 1 | Laravel/Sentry original fora de MIDA; reporter MIDA existente, scoped, com classe/stack seguras. Testes de evento externo, captura SDK dentro do scope e unhandled MIDA. | Corrigido |
| Memórias apagam histórico | HIGH 2 | Retirada da associação por data; purge apenas com `memory_ids` explícitos. Remember/forget/eviction preservam 22 mensagens e título independentes; invalidam dependentes e tokens antigos. | Corrigido nas operações normais; lacuna RGPD legada abaixo |
| Colaboradores Inactive | HIGH 3 | Matching e atualização sobre `DB::table`/conteúdo bruto; seis cenários Active/Inactive/eliminado × withdrawal/hard-delete com MyISAM, incluindo mensagens independentes e outro utilizador. | Corrigido |
| Custo por processo | HIGH 4 | Listas com apresentação determinística, fragmentos/links por processo e deduplicação; 1 chamada para 1/10/20/51 processos (limite de apresentação 50). Carry só da última resposta, excluído no follow-up genérico testado. | Parcial: outros pedidos privados continuam com geração por processo |
| Regressões anteriores | HIGH 5 | Utilizadores fictícios sem dependências não exigem `User::find(owner)`; razões 403 constantes reutilizadas, mensagens arbitrárias continuam ocultas. | 27 regressões originais corrigidas; quatro failures legados persistem |
| Streaming | MED 1 | Deltas incrementais em conversa nova sem dependências; verifica dono/estado antes de emitir; teste de cancelamento entre deltas. Histórico/fragmentos/memórias permanecem buffered. | Parcial: streaming privado incremental pendente |
| N+1 | MED 2 | Históricos preparados em lote; owners/roles, lifecycles, memórias e permissões por processo carregados em lote com o mesmo scope existente. Sem cache entre pedidos. | Cobertura com 22 mensagens e 1/22 processos, comparação de queries |
| Lock global | MED 3 | Timeout reduzido de 10 para 2 s; erro operacional seguro e reporting; testes de nesting, duas ligações físicas, timeout e release após erro. | Parcial: lock continua por base |
| Fence e rollback | MED 4 | Suspensão durável antes do delete, plano técnico conservado até cleanup; rollback revalida só bytes active com versão nova; CAS impede undo de withdrawal; lease por processo e reconciliação explícita. | Corrigido; provas MyISAM/concorrência/recuperação abaixo |
| Remoção de segundo titular | MED 5 | Mesma coordenação para mudança da fonte; preserva B/gerais e histórico/memórias independentes; transação externa determina outcome. | Corrigido; indivisibilidade por processo em V1 documentada |
| Metadata de observabilidade | MED 6 | Classe, stack sem args/código fonte, ferramenta/etapa permitidas, HTTP/streaming e ids técnicos positivos; sem prompts, request, breadcrumbs SQL ou valores privados. | Corrigido |
| Retry de deadlock | LOW 1 | QueryException sanitizado para MySQL 1205/1213; teste executa retry real do mecanismo Laravel, sem SQL/bindings originais. | Corrigido |
| Erros operacionais | LOW 2 | Mensagens fixas distintas para deadline, indisponibilidade, throttling, contexto/conversa indisponível e lock ocupado. Erros desconhecidos não refletem o texto privado. | Corrigido |
| Retenção de lifecycles | LOW 3 | Sem prazo inventado e sem compactação; critérios futuros precisam de política aprovada e ausência comprovada de dependências/escritores. | Documentado em `mida-f01-lifecycle.md` |
| Runner local | LOW 4 | Runner `.codex` não acompanha o PR; comandos PHPUnit equivalentes e preflight documentados abaixo. | Documentado |

## Histórico legado opaco: decisão que falta

Quatro datasets de
`MidaRgpdProvenanceTest::test_completed_memory_response_and_opaque_legacy_are_redacted_but_b_fragments_survive`
esperam apagar `LEGACY_OPAQUE_MEMORY_A_B`, criado depois de uma memória privada,
mas sem links, identificadores textuais ou `memory_ids`. A nova lógica deixa esse
registo intacto. Derivados com proveniência explícita são expurgados.

Reintroduzir o critério temporal repõe um mecanismo capaz de apagar histórico
independente. Não foi alterado o teste para esconder o conflito. Falta decidir e
validar uma abordagem para legado cuja dependência real não está registada;
não se assume que toda mensagem posterior depende de qualquer memória anterior.
Esta limitação impede declarar o expurgo completo e a bateria verde.

## Coordenação de delete e segundo titular — implementação de 10/10

A revisão automática de 09/10 rejeitou propostas incompletas; não foram aplicadas.
A implementação de 10/10 coordena explicitamente os dois callers de delete e a
remoção do titular. `beginErasure`, `finishErasure`, `rollbackErasure`,
`reconcileErasure` e `invalidateProcess` estão implementados no store existente.
Não se reinstalaram APIs rejeitadas sem contexto/ownership. A coordenação é:

1. Lease de operação por processo, numa conexão independente, e lock global
   existente apenas durante as transições curtas de lifecycle/cleanup. Nenhum
   abrange Azure. A granularidade completa de MED 3 continua pendente.
2. Antes do delete, gravar uma versão de fence de operação numa ligação
   independente e bloquear leitura/escrita da fonte em eliminação. Conservar a
   descoberta e os bytes até conhecer o resultado do delete; não purgar
   irreversivelmente MyISAM durante `collectFor()`.
3. Depois do commit, finalizar fence durável e limpeza idempotente. A fence
   prévia cobre a janela entre commit e cleanup. Uma falha mantém a fonte
   inacessível, com operação identificável e possibilidade de repetição.
4. Num rollback legítimo, verificar por leitura atual que a fonte existe e não
   foi retirada, que o fence ainda pertence à mesma operação e que não há
   revogação posterior. Restaurar acesso com **nova versão**, rejeitando tokens
   antigos; revalidar apenas os fragmentos preexistentes que nunca foram
   expurgados. Não reconstruir conteúdo purged nem restaurar a versão antiga.
   Em fonte MyISAM já eliminada, não presumir que o rollback a repôs.
5. Segundo titular: invalidar os derivados do processo alterado sob a mesma
   coordenação. Fragmentos de outros processos/gerais sobrevivem. Fragmentos
   mistos do mesmo processo são indivisíveis em V1; não adivinhar a parte do
   primeiro titular nem criar proveniência por titular sem desenho aprovado.

As reproduções locais de ontem passaram: 2 testes, 5 assertions. A prova focada
de lifecycle de 10/10 passou com 10 testes e 52 assertions, incluindo InnoDB e
MyISAM, rollback externo, CAS contra withdrawal mais recente, cleanup parcial,
reconciliação após perda de conexão e lease/release em duas conexões físicas.
As provas finais, incluindo memória do titular e processo já retirado,
passaram com 124 testes / 1215 assertions. A bateria ampla está contabilizada abaixo.
Não há implementação de proveniência por titular: fragmentos do mesmo processo
continuam indivisíveis, como no âmbito V1; fragmentos B/gerais sobrevivem.

## Validação e reprodução

Todos os testes destrutivos usam `APP_ENV=testing`, `DB_CONNECTION=mysql` e
`DB_DATABASE=test_lf_seguros`, com `DB_HOST`, `DB_PORT`, `DB_DATABASE`,
`DB_USERNAME`, `DB_PASSWORD` exportados da configuração local. Os valores de
credenciais não são registados. O runner verifica `SELECT DATABASE()` antes de
iniciar PHPUnit e recusa config cache ou uma base diferente. As baterias usam a
mesma base **sequencialmente**.

Num checkout com autoload Composer próprio e sem config cache, exportar as cinco
variáveis da ligação de testes, desativar credenciais live e verificar a ligação:

```powershell
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'mysql'
$env:DB_DATABASE = 'test_lf_seguros'
$env:DB_URL = ''
# DB_HOST, DB_PORT, DB_USERNAME, DB_PASSWORD: configuração privada da base isolada.
if (Test-Path bootstrap/cache/config.php) { throw 'Config cache presente: parar.' }
@'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = $app['db']->connection();
$selected = $db->selectOne('SELECT DATABASE() AS db')->db;
if (!$app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'test_lf_seguros' || $selected !== 'test_lf_seguros') {
    throw new RuntimeException('Ligação de testes não isolada: parar.');
}
echo 'testing / mysql / test_lf_seguros confirmado'.PHP_EOL;
'@ | php
if ($LASTEXITCODE -ne 0) { throw 'Preflight falhou: não executar PHPUnit.' }
```

Parar se os valores não forem `testing`, `mysql`, `test_lf_seguros`.
Pré-requisitos: assets Vite para testes que renderizam páginas e extensão PDO
SQLite para o harness **existente** `MidaChatLoopTest`, que força internamente
`:memory:`. Este harness não substitui nenhuma validação MySQL/MyISAM da F01.

Comandos equivalentes, sem depender do runner não versionado:

```powershell
npm.cmd run build
php -d memory_limit=512M -d extension=pdo_sqlite vendor/bin/phpunit --filter 'Rgpd|Mida' --stop-on-error
php -d memory_limit=512M -d extension=pdo_sqlite vendor/bin/phpunit --filter 'Rgpd|Mida' --log-junit round-2.xml
php -d memory_limit=512M -d extension=pdo_sqlite vendor/bin/phpunit --filter 'MidaRoundTwoChatTest|MidaHistoryBatchTest|MidaMemoryHistoryRegressionTest|MidaArchivedOwnerPurgeTest|MidaFragmentStoreTest|MidaRgpdProvenanceTest|MidaProcessLinkTest|RgpdRetentionInventoryTest|CreditBankStagesRoleGuardTest|MidaPrivacyTest|MidaPrivateQueriesTest|MidaF01ErrorPathsTest|MidaStreamTest'
```

Os testes `ComposeEnvDefaultsTest` executam `/usr/bin/env -i` e não funcionam no
PowerShell Windows desta execução; os mesmos cinco errors foram reproduzidos em
`main`. Não foi substituído MySQL por SQLite para os contornar.

### Resultados registados

- Tip original, bateria completa: 808 testes, 7190 assertions, 84 failures,
  5 errors, 2 skipped; 2 warnings e 81 deprecations.
- Main, antes dos assets: 747 testes, 6761 assertions, 57 failures, 5 errors,
  2 skipped; 2 warnings e 81 deprecations.
- Comparação nominal JUnit: os 27 failures exclusivos da F01 são os 26 do
  ChatLoop e o role guard 403 reportados pelos revisores.
- Prova observabilidade/history/retry inicial: 14 testes, 68 assertions,
  zero failures/errors; fixture 22 fragmentos/um processo: 355 queries individuais,
  10 em lote, 19 no show (duas ligações, `SHOW SESSION STATUS`). Estes números
  dizem respeito à mesma fixture sintética, não à fixture privada do revisor.
- Build F01: `npm.cmd run build` passou; frontend da F01 e main é idêntico.
  Warnings existentes de imagens não resolvidas e chunks superiores a 500 kB.
- Prova final focada (`--stop-on-error`): 103 testes, 1103 assertions,
  zero failures/errors/skipped, 81 deprecations. Inclui SSE, cancelamento,
  autorização, history batching e timeout/release/nesting de locks MySQL.
  Com 1 e 22 processos distintos, 22 mensagens: 355 queries individuais,
  10 em lote e 19 no show em ambos os datasets.
- Main, com assets: 747 testes, 7413 assertions, 1 failure, 5 errors, 2 skipped;
  2 warnings e 81 deprecations. O failure é
  `MidaVisualProductionAuditTest::test_new_requests_detect_same_size_and_mtime_corruption`.
  Os cinco errors são ComposeEnvDefaultsTest/Windows.
- Reproduções locais MED 4/MED 5: 2 testes, 5 assertions, 2 failures esperados;
  confirmou-se fence revogado após rollback e fragmento do titular removido
  ainda visível. Não são provas de correção.
- Mutação isolada de sanitização: 9 testes, 30 assertions, 3 failures detetam o
  bypass de `boundedEvent`. Mutação temporal de memória: 3 testes, 4 assertions,
  3 failures detetam o expurgo indevido. Cópias `.codex` e autoloads explícitos
  só nos processos de mutação; aplicação intacta, sem DSNs/providers reais.
- PHP lint: 20 ficheiros, zero erros. Pint: 19 ficheiros passam; o controller
  ProcessManagementController tem a mesma falha de estilo em main e na branch
  (apenas uma constante tornou-se pública). Não se reformataram milhares de
  linhas alheias à F01.
- JS: `npm.cmd run test:js` executou 158 ficheiros; 80 node:test/837 casos e
  78 scripts/1222 assertions impressas. Onze ficheiros falham, com a mesma
  lista reproduzida em main; fontes e testes JS idênticos. Não se declaram verdes.
- F01, bateria final com assets: 835 testes, 8058 assertions, 5 failures,
  5 errors, 2 skipped; 2 warnings e 81 deprecations. São 823 testes sem
  failure/error/skip. Os 27 failures originais exclusivos da F01 não reaparecem.
  Quatro failures adicionais a main são os datasets de
  `MidaRgpdProvenanceTest::test_completed_memory_response_and_opaque_legacy_are_redacted_but_b_fragments_survive`;
  o restante failure e os cinco errors também existem em main. O histórico
  legado opaco, sem dependências identificáveis, continua uma lacuna; não se
  repôs a heurística temporal que eliminava mensagens independentes.
- Execução interrompida por pedido do utilizador em 09/10/2026, com checkpoint
  e commit WIP apenas local. MED 4 e MED 5 continuam reproduzidos e não
  corrigidos. F01 **NOT READY**; nenhuma publicação do checkpoint.

### Retoma e provas de 10/10/2026

- Preflight ampliado confirmou endpoint local porta 3306, MariaDB 11.4.12,
  testing/mysql/test_lf_seguros e SELECT DATABASE(). Antes dos testes, zero
  linhas em users/proposals/account_holders/mida_messages/process_emails/leads;
  sem dados reais. As cinco DB_* foram exportadas, sem imprimir credenciais.
- As duas reproduções preservadas de ontem passaram: 2 testes / 5 assertions.
- Diagnóstico específico: 10 testes / 52 assertions, zero failures/errors;
  inclui InnoDB/MyISAM, duas conexões, lease/release, rollback externo,
  withdrawal mais recente, cleanup parcial e reconciliação após perda de conexão.
- Focada final com stop-on-error: 124 testes / 1215 assertions, zero
  failures/errors/skips, 81 deprecations. Acrescenta expurgo da memória do
  segundo titular, preservação da memória do primeiro/geral e histórico
  independente, proteção contra escrita tardia e processo já retirado.
- Bateria completa: **847 testes / 8121 assertions; 835 sem failure/error/skip,
  5 failures, 5 errors, 2 skipped, 2 warnings e 81 deprecations**.
  Os 27 failures originais exclusivos da F01 continuam ausentes. Comparação
  nominal com o checkpoint: zero novos failures/errors. Comparação com main:
  continuam os quatro failures de legado opaco, além do failure visual e cinco
  errors Compose/Windows que também existem em main. **Não está verde.**
- Histórico de 22 mensagens: 355 queries individuais → 11 em lote / 20 no show,
  com 1 e 22 processos. A query adicional verifica operações duráveis pendentes.
- PHP lint: 9 PHP desta fase, zero erros. Pint --test: 6 ficheiros focados passam;
  os três ficheiros legacy (dois controllers/SecondHolderService) falham também
  em main. Sem reformatar o conteúdo alheio à F01. git diff --check passou.
- Mutação isolada da comparação da fonte: 1 teste / 1 assertion / 1 failure,
  zero errors. O teste deteta a reaparição de PRIVATE_A após rollback MyISAM
  quando se ignora a alteração da fonte; código da aplicação não modificado.
- Assets Vite confirmados; build/JS e baseline main de 09/10 reutilizados porque
  fontes, refs e assets necessários não mudaram. Sem nova validação live Azure.

Comandos locais exatos e artefactos de 10/10 estão no relatório não versionado
`.codex/reports/LF-100444-retoma-10-10-2026.md`. O runner auditado é local;
os comandos PHPUnit equivalentes acima continuam reproduzíveis num checkout
com autoload próprio e a base isolada confirmada. MED 4/MED 5 estão corrigidos,
mas HIGH 4, MED 1, MED 3 e a decisão RGPD legada mantêm F01 **NOT READY**.

## Dependências

Proveniência, fragmentos, lifecycles, fences, process links e proteções de escrita
tardia continuam presentes. Email Context V1 deve respeitar estes contratos e
não depender do heurístico temporal removido. As lacunas de recuperação e de
granularidade têm de ser resolvidas antes de reutilizar os contratos em novos
fluxos. #561 e Email Context V1 não fazem parte deste diff e não foram alterados.
