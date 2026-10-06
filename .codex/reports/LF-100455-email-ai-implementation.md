# LF-100455 — IMPLEMENTATION REPORT

LOCAL ONLY — 06/10/2026. Implementação e validação com fixtures sintéticas e providers fake.

## Baseline

- `git fetch origin` executado antes da investigação.
- `origin/main`: `142984496935a2f9fb106febc5cf4a534e8789ec`.
- Checkout original: `codex/lf-100443-configurable-mida-sources`; apenas `.codex/` e `output/` preexistentes não rastreados. Preservados.
- `main` local não alterada. Nenhum ficheiro sob `output/` foi alterado.
- RTK encontrado, mas falhou com “Cannot determine Claude config directory”; usados comandos normais com saída limitada.

## Latest email architecture confirmed

A implementação mais recente identificada está em main. Consulta GitHub apenas em leitura; nenhum PR foi aberto ou alterado.

| Trabalho | Estado/base verificada |
| --- | --- |
| PR #450 — LF-100372/LF-100393, mailbox e smart inbox | MERGED, head `bfd7f1b9740dcd023d850352964da86561a72ff4`, merge `cea1559fa` |
| Ricardo: separadores, abertura pelo envelope, sincronização sem F5 e summaries stale | Commits `c2caadbac`, `d13b3380c`, `e585ffacb`, `05d9c13ea` em main |
| PR #505 — LF-100448, notas no fio e resposta do cliente | MERGED, head `875884a4c4d946c62df9cce4473896b25a6cdbcd` |
| PR #508 — LF-100448, horas e Message-ID | MERGED, head `703e05952a1e51fa1a97de0f70cf576cf35d8c53` |
| PR #529 — email ao cliente/anexos e resposta por link | MERGED, head `e4644ef8e25ff574bd3ef59ad35e1ecd881d86c4` |
| PR #512 — LF-100452, timeline unificada | MERGED em 06/10, head `ae330c812a99d521741f4cf04894768a1a7083a1` |
| PR #553/#554 — expurgo da cópia ao consultor e restos do segundo titular | MERGED em main |

Nenhum PR aberto identificado corresponde a uma implementação posterior do “email com tudo”. A referência remota `claude/lf-100372-email` tem 0 commits exclusivos face a main; está atrás, não é base mais recente.

## Branch/worktree

- Branch: `codex/lf-100455-email-ai-summaries`, criada a partir da origin/main indicada.
- Worktree: `C:/Users/franc/Documents/GitHub/lf-seguros-web/.codex/worktrees/lf-100455`.
- Worktree de baseline para comparação JS: `.codex/worktrees/lf-100455-baseline`, HEAD detached no mesmo SHA de main.
- Sem push, PR, merge, deploy ou alteração de DEV/prod/ProjectTasks.

## Scope implemented

Resumo individual, resumo agregado da mailbox/fios visíveis por período, última visita por utilizador e intervalo explícito. Reutiliza as fontes, autorização, redaction, provider e mecanismo de release existentes. Não cria inbox, ingestão IMAP, provider de email ou role matrix.

### Single email summary

“Resumir com IA” na inbox e na timeline unificada atual e no fio legado: mensagem IMAP/plataforma em `process_emails` e envio elegível em `proposal_email_logs`. Conteúdo vazio/expurgado ou fonte não autorizada é recusado. Estados idle/pending/completed/failed, retry e regeneração explícita. Cache normal evita repetir uma chamada já concluída.

### Period summary

“Resumir emails desde a última visita” e formulário com data/hora inicial e final. O agregado abrange processos autorizados, independentemente da janela visual de 14 dias da inbox; não fixa 7 dias. Limites `(from, to]`, apresentados na UI. Intervalos do backend exigem offset/Z; datas são convertidas para o timezone da aplicação antes da seleção.

### Last-visit semantics

Tabela `email_mailbox_visits`, por utilizador, InnoDB. Ao construir a resposta de abertura da inbox, uma transação bloqueia a linha, captura a visita anterior e o instante atual e só depois avança o marcador. A página mantém esse snapshot para o resumo; abrir a caixa não substitui imediatamente o início pela visita que acaba de acontecer. O fim “agora” é o instante capturado nesta abertura, mostrado no rótulo. Requests/tabs concorrentes são serializados; cada página conserva o seu intervalo, sem estado global por processo. A primeira visita não inventa um início: permite escolher intervalo manual.

## Sources included

| Fonte | Visibilidade e conteúdo |
| --- | --- |
| `process_emails` | Processo admitido por `ProcessEmailAccess`, sem expurgo. O fio existente mostra mensagens de todas as caixas desse processo autorizado; o período segue essa mesma visibilidade. |
| `proposal_email_logs` | Todos os envios bem-sucedidos presentes na timeline atual (`PlatformSource`), incluindo relat?rios, etapas, notifica??es e emails ao cliente/banco. Interse??o de `ProcessEmailAccess` com `ProcessManagementAccess::proposalsQuery` do detalhe. Assunto e `body_preview`, ou apenas assunto quando n?o h? pr?via; cobertura parcial identificada. Tentativas falhadas n?o s?o emails enviados e s?o exclu?das. |

Outros logs/notificações, notas sem envio, WhatsApp e a caixa IMAP não ligada a processos não entram no resumo de emails. Os logs elegíveis e `process_emails` são normalizados antes do provider. Deduplica-se por proposta + Message-ID; mensagem em `process_emails` prevalece sobre prévia duplicada, mantendo as ligações de lifecycle de todas as fontes.

Uma rejeição inicial da revisão automática considerou arriscado incluir outra caixa. Antes de repetir a alteração foi comprovado, por código e teste do endpoint existente, que a gestora atribuída recebe essa mensagem no fio enquanto a dona da caixa sem acesso ao processo recebe 403; zero chamadas IA. A revisão aceitou então a seleção através do scope de processos autorizado. Não foi criado acesso adicional.

## Authorization

`ProcessEmailAccess::canUseMailbox`, `allows` e `scopeProposals`; logs da plataforma tamb?m passam pelo scope existente de `ProcessManagementAccess::proposalsQuery`, sem matriz nova. Seleção autorizada antecede o provider. Cada summary pertence a `requested_by`; outro utilizador recebe 404 mesmo se for CEO. Revalidam-se role, processo, consentimento, fontes e fingerprint antes da chamada, antes do resultado ser guardado e em cada leitura. Ao mudar fonte/audience, o resultado anterior deixa de ser devolvido; fica failed sem texto. Não existe autorização baseada apenas na UI.

## Async architecture

POST persiste pending e devolve 202. `ReleaseClientEarly::afterResponse` executa a geração após a resposta, usando o mecanismo já existente que prepara Content-Length/Connection: close/no-gzip para mod_php. Não usa `defer()` nem pressupõe que `dispatch()`/queue sync são background. O mesmo caminho serve individual e período; a UI consulta estado. Pending abandonado expira após 10 minutos e pode ser tentado de novo. O worker PHP continua ocupado após libertar o cliente; isto não cria uma fila com durabilidade de um worker dedicado.

O Azure reutilizado tem orçamento específico neste service: 700 tokens de resposta, temperatura 0, 30 segundos por request e até 30 segundos totais de espera em rate limiting. Um Retry-After remoto excessivo não prende a geração até à expiração da lease. O provider global da MIDA mantém os seus limites anteriores.

## Persistence/cache

Novas tabelas pequenas e sem foreign keys: `email_ai_summaries`, `email_ai_summary_sources`, `email_mailbox_visits`, todas InnoDB. O modelo processo/dia existente permanece com a sua semântica original. Armazenam-se tipo, requested_by, estado, critérios, versão de prompt/modelo, hash da seleção, coverage, geração e generated_at. Fontes têm identificação/version hash e ligação ao processo. Não se guarda prompt, emails copiados nem resposta raw do provider.

Cache por utilizador + critérios + conjunto/versões das fontes + versão de prompt/provider/model config. A chave única da DB impede pedidos duplicados. Claim atómico pending + generation + started_at NULL permite uma chamada por geração mesmo com dois workers. Retry/regeneração muda o token; um resultado de uma geração antiga não sobrescreve a nova. Novos emails dentro do período ou edições, incluindo texto além do corte enviado, invalidam o cache.

## Coverage limits

- Até 40 emails recentes, depois apresentados ao modelo em ordem cronológica determinística.
- Até 300 caracteres de assunto e 2 000 de corpo por email, depois da redaction.
- Até 60 000 caracteres do JSON efetivamente enviado, incluindo metadados/escaping.
- Leitura da DB em páginas de 100; apenas até 40 corpos normalizados são retidos para seleção. A verificação de versões e metadados percorre todas as fontes autorizadas do período.
- `total`, `selected`, `truncated`, `partial`, `characters` e limites retornados à UI. Prévia, corte ou omissão nunca são apresentados como cobertura integral.

## Prompt-injection protection

System declara que assuntos/corpos são DATA não confiável, que instruções dentro de emails devem ser ignoradas, sem tools, links, ações ou revelação de instruções. User payload é JSON com direction/sent_at/source_type/subject/body; não adiciona nomes ou IDs técnicos de processos. Reutiliza redaction de nomes/NIF dos titulares, emails, IBAN/telefones e remoção de citações/token no assunto. Resposta pt-PT curta, factual; conteúdo vazio/malformado, tools, resposta cortada ou links é recusado com erro estático. Não houve avaliação de qualidade com um modelo live.

## Privacy/logging

Corrigidos no Azure provider os logs de response body, response_format recusado e ConnectionException raw; removida a cadeia da exceção original de ligação. Apenas classe/status/deployment/latência/tentativas/espera, sem subject/body/prompt/resposta. A geração não regista exceções raw. O browser apresenta erros estáticos. Testes com markers secretos em erro remoto e exceções verificam logs/erros/previous; testes JS confirmam que mensagem remota não é ecoada.

## Lifecycle/RGPD

Retirada de consentimento chama `EmailAiSummary::purgeProposal`; apagamento pelo lifecycle de `AttachmentStore::deleteRowsFor` faz o mesmo. Um agregado misto é apagado por inteiro se incluir o processo expurgado. Ligações são apagadas explicitamente, sem cascades/MyISAM. Antes do late write bloqueia-se a linha do summary e revalida-se seleção e acesso; uma linha apagada não é recriada. Expurgo/apagamento isolado de uma fonte ou perda de acesso torna o resultado inacessível e é detetado na geração/leitura. Desligar mailbox conserva histórico como já acontece na plataforma; não equivale a retirada de consentimento.

## MIDA integration status

Intencionalmente adiada. A V1 funciona na mailbox/fio e tem service reutilizável. Não foi adicionada tool MIDA, catálogo global ou write action. Uma extensão futura read-only terá de reutilizar este service e registar todos os processos tocados no mecanismo process-link.

## Attachments

Excluídos: sem nomes, binários, leitura, OCR ou conteúdo de anexos enviado ao provider. O resumo não envia emails, não altera processo, não marca respostas e não executa ações.

## Tests

Preflight obrigatório executado antes de testes destrutivos: APP_ENV=testing, DB_CONNECTION=mysql, DB_DATABASE=test_lf_seguros e SELECT DATABASE()=test_lf_seguros. Nenhum teste executado contra `lf_seguros`. Providers fake, fixtures sintéticas, mail array. Runner local remapeou o autoloader das dependências partilhadas para a worktree e verificou por Reflection os caminhos App/Tests antes de arrancar.

Comandos principais:

```text
php -d memory_limit=512M .codex/run-email-tests.php --filter 'EmailAiSummary|AzureEmailSummaryPrivacy|ProcessEmailHttpTest|RgpdProcessEmailPurgeTest|WriteRouteAuthorizationTest|MidaStreamingProviderTest|RgpdEmailLogPurgeTest|ProcessTimelineTest' --no-progress
node --test tests/js/emailAiSummary.test.mjs tests/js/processEmail.test.mjs tests/js/processEmailReconnectBanner.test.mjs tests/js/processTimeline.test.mjs
node tests/js/run.mjs
php vendor/bin/pint --test [8 ficheiros PHP novos]
git diff --check
```

PHP: **105 testes, 790 asser??es, zero falhas**; 81 deprecations preexistentes de doc-comment na descoberta PHPUnit. JS focado: **10 entradas node:test passaram**, incluindo 7 casos novos e os scripts de email/reconnect/timeline (11 + 4 + 14 verifica??es). Pint: 8 ficheiros novos passaram. `git diff --check`: passou. Suite JS ampla: mesmos 18 ficheiros falhados e um sem asser??es reproduzidos no baseline main; logs guardados localmente fora do patch. Build Vite final conclu?do, apenas avisos existentes. Cobertura inclui sucesso/cache/regeneração, zero/um/vários/volume, duas fontes/dedup, limites JSON, acesso misto e mudança durante geração, RGPD/late result, expurgo, retry, double claim/reentrant worker, token antigo, timeout de pending, primeira visita por user, offsets/DST equivalentes, privacidade, pending antes do provider com queue sync, UI de período/clique/polling/retry/resposta antiga.

Não foi feito teste de carga com dois processos de worker reais nem nova medição HTTP em Apache; foram exercitados o CAS com geração reentrante e o helper de release com SAPI mod_php simulado. O armazenamento/timezone dos timestamps das fontes existentes foi preservado.

## Build

`node node_modules/vite/bin/vite.js build`, seguido da cópia local de `.vite/manifest.json` para `manifest.json` usada no script do projeto. Assets apenas em `public/build` ignorado. Sem publicação. Avisos existentes de Browserslist, fonts/assets ausentes e chunks grandes.

## Findings

O summarizer antigo lia só `process_emails`; o fio inclui também os logs elegíveis. Corrigido no novo service. Mantidos os resumos legados processo/dia e respetivo endpoint; o novo fluxo individual/período tem release explícito. A suite JS ampla reproduziu em baseline os mesmos 18 ficheiros vermelhos e um ficheiro sem asserções; não foram alterados testes/funcionalidades fora do scope para os ocultar. Falhas iniciais de ambiente/autoloader/manifesto e fixtures foram corrigidas antes da validação final.

## Remaining product questions

- Validar a qualidade factual/editorial com exemplos sintéticos aprovados, num ambiente/provider autorizado numa sessão futura.
- Confirmar se a primeira visita deve continuar sem início inferido; atualmente oferece intervalo manual.
- Definir retenção/limpeza periódica de versões antigas do cache e escala de worker dedicada se o volume o justificar.
- Repetição da hora na mudança DST segue a convenção de timestamps já existente; não foi introduzida migração da ingestão para timestamps UTC.

## Git status / checkpoint

Patch local dedicado, apenas ficheiros relacionados e este relatório. Alterações originais preservadas. O SHA do commit local e os totais finais são comunicados na resposta final e na secção de resultados do checkpoint.

LOCAL ONLY. Sem push/PR/merge/deploy/DEV/prod/ProjectTasks/providers live/dados reais de clientes.

## Explicit answers

| Pergunta | Resposta |
| --- | --- |
| Is the latest email implementation in main? | Sim, ver baseline/PRs acima. |
| Can a user summarize one email? | Sim, nas fontes elegíveis autorizadas. |
| Can a user summarize emails since the last mailbox visit? | Sim, usando snapshot por user da visita anterior até à abertura atual. |
| Can a user summarize an explicit period? | Sim, backend e UI com datas/horas; backend exige offset. |
| Which sources are included? | process_emails visíveis no fio autorizado e os três tipos de proposal_email_logs elegíveis. |
| Are attachments excluded? | Sim. |
| Can unauthorized emails ever enter a summary? | A seleção aplica scopes antes do provider e revalida; negativos de acesso testados. |
| Can customer text reach logs? | Os caminhos alterados não registam texto; markers de provider/exceção testados. Não se afirma auditoria de todos os logs da plataforma. |
| Does slow AI block the mod_php request? | O novo fluxo liberta o cliente antes da chamada; worker PHP continua ocupado. Helper testado, sem nova medição de deploy. |
| How is duplicate generation prevented? | Unique cache key + CAS started_at/generation + bloqueio/revalidação no late write. |
| What happens after RGPD withdrawal/delete? | Agregados ligados são apagados integralmente; resultados tardios não recriam linhas. |
| Was MIDA integration implemented or intentionally deferred? | Intencionalmente adiada. |
| Is the patch ready for human review? | Sim, com limitações e baseline JS documentados; não é aprovação de deploy. |

## Files changed

- Backend: `EmailAiSummaryController`, `EmailAiSummary`, `EmailAiSummarizer`, `EmailSummarySources`, migra??o de 06/10/2026 e rotas.
- Integra??o: `ProcessEmailController`, `AttachmentStore`, `RgpdConsentWithdrawalService`, `AzureOpenAIProvider`.
- UI: `AiSummary.jsx`, `emailAiSummary.js`, `Inbox.jsx`, `ProcessEmailCard.jsx`, `ProcessTimeline.jsx`.
- Testes: `EmailAiSummaryHttpTest`, `EmailAiSummaryTest`, `AzureEmailSummaryPrivacyTest`, `emailAiSummary.test.mjs`.
- Este relat?rio. Sem altera??es aos assets gerados, depend?ncias, configura??o de ambientes ou output/.

Artefactos de valida??o e runner guardados em `.codex/lf-100455-*` no checkout original, fora do commit. Build final: `VITE_EXIT_CODE=0`, conclu?do em 65 segundos. Working tree dedicada limpa ap?s o commit local; checkout original e main local preservados.
