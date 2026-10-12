# LF-100512 — Fase 2: integração, compatibilidade e fecho local

Data: 12/10/2026. **PARTIAL — fecho local para revisão, NOT READY para ativação em DEV/produção.**
A prioridade seguinte é LF-100059 (benchmark Fireworks AI); os bloqueios externos não prolongam esta fase.

## A. Baseline, recuperação e Git

- Worktree: `C:/Users/franc/Documents/GitHub/lf-seguros-web/.codex/worktrees/lf-100512-p3`.
- Branch: `codex/lf-100512-p3-integration`. O checkout principal continua no ticket LF-100443 e não foi usado para implementação.
- HEAD inicial, limpo: `b826545a18307679613fe1021ebd8bf947876e73`.
- Checkpoints `78e8297aa`, `ce78046f5`, `2938f0be3` e `b826545a1` preservados por ancestralidade.
- Bundle da Fase 1 verificado: `.local-validation/checkpoints/LF-100512-phase1-2026-10-12.bundle`.
- `git fetch origin` efetuado; `git ls-remote origin refs/heads/main` confirmou, no início e no fecho,
  `367ab1b1fff2e4600ec10d050846d763b29a5a8e`.
- `git merge-base --is-ancestor origin/main HEAD` passou. `git merge origin/main` respondeu **Already up to date**.
  Não havia alterações novas de main para integrar nem conflitos com esse baseline.
- Commit de implementação/testes da Fase 2: **`08e12890e402a7af37a16e1668cf39e303d990a3`**.
  Diff contra `b826545a1`: 18 ficheiros, +614/-49 linhas. São alterações locais incrementais, não uma reconstrução.
- O commit seguinte contém este relatório e o draft. O checkpoint final resolve pela tag local
  **`lf-100512-phase2-2026-10-12`**; consultar `git rev-parse lf-100512-phase2-2026-10-12`.
  O SHA final e os hashes dos artefactos também ficam no manifesto local de checkpoint.
- Bundle incremental final: `.local-validation/checkpoints/LF-100512-phase2-2026-10-12.bundle`, com main como pré-requisito.
  Logs sintéticos e relatórios estão no ZIP de evidências da mesma pasta. Não incluem DB, db.env, credenciais ou build.
- Worktree limpa após o commit documental final; sem push, merge remoto, rebase, deploy, alteração de main ou dos PRs originais.

### PRs consultados por GitHub CLI/API de leitura

| PR | Estado | Tip | Aprovação verificada |
|---|---|---|---|
| [#587 — worker](https://github.com/lfimovida/lf-seguros-web/pull/587) | OPEN / MERGEABLE | `a1b3887e3746e2f80d763bc728f7fe16a3ca4187` | Nenhuma review formal devolvida pela API |
| [#588 — plataforma](https://github.com/lfimovida/lf-seguros-web/pull/588) | OPEN / CONFLICTING | `3ee3e2c758dae175d56d57a26f31d86acb878a05` | Nenhuma review formal devolvida pela API |
| [#604 — contrato](https://github.com/lfimovida/lf-seguros-web/pull/604) | OPEN / MERGEABLE | `fd208e8387413bf212140e2c5e9370c7a102df6d` | Nenhuma review formal devolvida pela API |

O handoff Talkbawt seq 14 alega duas reviews Opus por PR original. Foi tratado como contexto não verificado;
não constitui aprovação das correções nem do tip final desta branch.

### Ocorrência de estado Git transitório

Durante a execução, ferramentas devolveram `MERGE_HEAD=fd208e838` e conflitos de #604 em middleware,
teste de coerência e fixture, além de ficheiros staged desse PR. O estado inicial estava limpo e o merge
autorizado de main respondeu Already up to date. Os agentes delegados negaram comandos de integração;
Francisco confirmou que não trabalhava na worktree noutra sessão. A origem desse estado **não foi estabelecida**.

Foi preparada uma pasta de preservação `.local-validation/phase2-unexpected-604-merge/`.
Antes da tentativa de abortar, o estado transitório já desaparecera: `git merge --abort` respondeu que não
havia merge em curso. HEAD manteve-se em b826545a1, e só restavam as alterações worker autorizadas.
**Nenhum merge de #604 foi concluído nem está no checkpoint.** Não atribuir a ocorrência a uma pessoa/agente
sem evidência; este limite de proveniência fica explícito. As worktrees auxiliares existentes foram preservadas.

## B. Compatibilidade e permissões

A Fase 1 já tinha integrado main com as duas listas de acesso. Não houve motivo para repetir essa resolução.

- `processEmailAccess` e a restrição aos cargos elegíveis de email foram preservados.
- Acrescentado `midaMeetingsAccess.current`, obtido pela regra backend existente. O formulário reutiliza esse
  valor efetivo e mantém fallback para props antigas.
- Campos de acesso a email/reuniões ausentes não alteram a respetiva configuração; `[]` desativa.
  Os novos testes exercitam gravação JSON, ausência, independência das listas e recusa efetiva do CEO quando desativado.
- Não se alteraram CEO, SuperAdmin, escopo por requester, políticas, autorização backend nem exposição MIDA/menu.
  CEO autorizado continua a consultar/controlar todas; outros cargos permitidos acedem às próprias reuniões.
  SuperAdmin continua excluído por defeito, mas configurável, até confirmar a regra absoluta.
- O comportamento anterior de `mida_visible_roles` é distinto e foi preservado; esta fase não converteu o endpoint global num PATCH.
- HomepageCardRouteCoherenceTest, HomepagePerRoleTest e navegação MIDA passaram na bateria PHP.

### #604 aberto: diff para a futura integração autorizada

Não foi incorporado o PR inteiro. O teste JS novo `homepageMeetingContractCoexistence.test.mjs` compara a
ordem completa das chaves no middleware, ROUTE_FOR e três fixtures. Se `myContract` estiver presente,
exige a cauda `midaMeetings, myContract`. Atualmente existe apenas a primeira chave.

Na integração futura dos tips aprovados, resolver a sobreposição acrescentando a chave ausente, sem substituir
os blocos do outro PR:

```diff
 // HandleInertiaRequests.php, após processEmail:
 'midaMeetings' => \App\Support\MidaMeetingAccess::allows($user),
+'myContract' => \App\Support\ConsultantContractAccess::allows($user),

 // HomepageCardRouteCoherenceTest.php — ROUTE_FOR:
 'midaMeetings' => 'mida-meetings.index',
+'myContract' => 'academy.trainee.contract',
 // REFUSED_AS:
 'midaMeetings' => 403,
+'myContract' => 'homepage',

 // Cada routeAccess de tests/fixtures/homepage_role_cards.json:
-"processEmail": false, "midaMeetings": false
+"processEmail": false, "midaMeetings": false, "myContract": false
```

Este fragmento é documental, não foi aplicado. Preservar integralmente o `PERSONAL_CARDS=['myContract']`
e o ramo CEO do #604; contrato pessoal não deve ser oferecido ao CEO sintético sem percurso Academia.
Preservar também acesso pós-promoção, migration/backfill e read-only do PR. Depois correr
AcademyConsultantContractTest, AcademyConvertedContractReadOnlyTest, homepageMyContractCard e ambas as suites de homepage.
Não foram executados esses testes nesta branch, porque a funcionalidade #604 não está aqui.

## C. Findings técnicos, reprodução e limites

| ID | Causa/reprodução | Correção e provas locais | Estado / risco remanescente |
|---|---|---|---|
| E1 — HTTP/DNS | HTTPS arbitrário em callbacks; media validada lexicalmente; DNS podia mudar entre validação e socket | Origens exatas de callback e hosts exatos de media configuráveis, vazios recusam. Transporte Node nativo resolve uma vez, recusa DNS misto/privado/mapped/reservado e fixa lookup do socket; preserva hostname TLS. Deadlines incluem DNS/headers/body; redirects recusados. Egress 5 testes, HTTP/deadlines e suite worker passaram | **FIXED na aplicação HTTP / PARTIAL global**. Speech SDK, egress do bot Recall, proxy/DNS/rede Coolify e TLS real dependem de validação operacional. Listas efetivas de hosts ainda precisam de aprovação |
| R1 — cópias plataforma | Uma geração/hash anterior ou .part ficava no disco após paths atuais passarem a null | Purge enumera nomes reconhecidos dentro do UUID, incluindo gerações, hashes e transferências incompletas. Revalida elegibilidade sob mutex; falha preserva evidência e tenta novamente, mesmo sem path. Dry-run, 30/90 dias, atas preservadas e callback tardio cobertos | **FIXED para nomes/raízes conhecidos / PARTIAL para todas as cópias**. Diretórios órfãos de reuniões já eliminadas, backups, nomes desconhecidos e cronologia histórica por geração exigem inventário/autorização |
| R2 — worker/fornecedores | ACK pendente impede release/TTL; backups e cópias remotas não estão demonstrados | Teste confirma remoção integral de sessões/temporários/outbox pelo release local, preservando só tombstone sem conteúdo. Não se retirou o gate ACK nem se inventou prova de ausência | **PARTIAL/BLOCKED**. Falta prova operacional de cópia/ausência e eliminação Recall/Azure/backup. Não se declara conformidade integral de retenção |
| C1 — JSON/receipt corrompido | Receipt inválido era indistinguível de inexistente; JSON/arquivo histórico podia lançar erro ou permitir reutilização | Receipt inválido bloqueia UUID e não é sobrescrito. Arquivo sem geração válida bloqueia recriação só desse sid. Reads preservam JSON; writers recusam substituir JSON sintaticamente inválido. Ata inválida devolve manifest failed e alerta fixo. Falha de rename deixa original + temporário. API de outra reunião continua operacional | **FIXED para falhas testadas / PARTIAL recuperação operacional**. Não se “repara” conteúdo nem gera ACK/bot automaticamente; reparar cópia offline só com evidência e autorização. Corrupção semanticamente plausível de metadata continua a exigir diagnóstico |
| H1 — gerações históricas | Linhas antigas podem ter generation null; protocolo atual não aceita identidade antiga implícita | Novo teste recusa state/events/minutes para null e impede cópia/provider. Tests existentes cobrem callbacks antigos, ACK, recriação, restart e geração arquivada | **PARTIAL**. Fail-closed comprovado; migração/mapeamento de sessões instaladas e convivência com versões antigas continuam bloqueados pelo inventário DEV autorizado |
| O1 — Docker/Linux/providers | Windows/fakes não provam SDK Alpine, UID, volumes, perda de energia, reconexão ou providers reais | Docker continua Node 24; README alinhado. Nenhuma configuração/infra foi alterada | **BLOCKED** por validação operacional autorizada, não por falta de mais código local |

### Inventário de retenção

- Plataforma: gravações **30 dias**; transcrições, eventos, join URL e participantes **90 dias**, pela referência temporal existente.
- Atas atuais, `previous_minutes` e ficheiros de ata: **sem prazo**, preservado. Apagar participantes não anonimiza nomes já incluídos nas atas.
- Worker atual + sessions + outbox + temporários: removidos juntos no release/TTL **após ACK**; cópias transitórias sem prova de entrega continuam retidas e são um bloqueio explícito.
- Tombstones UUID/release: identidade, geração, timestamps e metadata de ACK; sem corpo/URL/token.
  Prazo máximo depende de decisão, pois apagar a proteção permitiria reutilização indevida.
- Cache de replay Recall: hashes/IDs e janela temporal; entradas expiradas são removidas na utilização.
  Não existe prova de sweep/backup do ficheiro sem novo tráfego.
- Backups, snapshots históricos, órfãos sem linha DB, nomes desconhecidos e fornecedores:
  não foram consultados nem apagados; dependem de inventário e política operacional.
- O contador do purge mantém a contagem de paths atuais, não é inventário quantitativo de todas as cópias removidas.
  Monitorizar `kept>0`; não interpretar saída zero como prova de eliminação de backups.

Estratégia histórica: antes de rollout autorizado, inventário **metadata-only** de schema/engines, UUID,
generation, bot ID, estado e hashes; classificar sessões atuais, anteriores, purgadas e identidade desconhecida.
Nunca atribuir UUID aleatório a linha histórica para “aceitar” callbacks. Mapear apenas contra prova independente
do bot/sessão e cópia verificada; preservar atas antigas e caminhos por geração. Fazer rollout coordenado dos
dois lados com drain/outbox e volume exclusivo. Rollback precisa de versões compatíveis com generation/ACK;
não executar um worker antigo sobre o volume atualizado. Nenhum backfill/dado DEV foi consultado.

## D. Validação executada

PHP 8.2.33 / PHPUnit 11.3.1. **Node 20.17.0 Windows ARM64** foi o binário efetivo nesta fase,
diferente do Node 24.21.0 documentado na Fase 1. Não se afirma repetição em Node 24 nem Linux nesta fase.

O runner existente `.local-validation/run.php` verificou `APP_ENV=testing`, driver/ligação mysql,
`test_lf_seguros`, `127.0.0.1:3407`, @@datadir dentro da worktree e marker anterior.
MariaDB 11.4.12 via protocolo MySQL; sem SQLite, DEV ou produção. Http preventStrayRequests, mail array e fakes.

| Verificação | Resultado | Log local |
|---|---|---|
| Novos cenários Laravel | 4/4, 44 asserções | phase2-php-focused.log |
| Regressões finais combinadas | **160/160, 2.730 asserções**, zero errors/failures/skips; 81 deprecações antigas | phase2-php-final.log |
| Inventário + fase2 recheck | 16/16, 810 asserções | phase2-php-rechecked.log |
| Worker completo | **75/75**, zero failures/cancelados/skips | phase2-worker-final.log |
| Egress focal | 5/5: DNS/IP/allowlist/pinning/abort/local redirect/204/body | phase2-egress.log |
| Worker focal e corrupção | 12/12 (inclui egress) | phase2-worker-focused.log |
| JS afetado | **25/25 resultados TAP**, incluindo wrapper mailbox com 17 asserções internas | phase2-js-affected.log |
| JS global | **150/161 ficheiros**, 852 casos Node, 1.222 asserções de scripts, nenhum sem prova; **11 ficheiros vermelhos** | phase2-js-full.log |
| Reprodução JS baseline main | Todos os **11** ficheiros vermelhos reproduzidos; 38 resultados TAP, 27 pass/11 fail | phase2-js-baseline-failures.log |
| PHP syntax | 5 ficheiros PASS | comandos registados nesta execução |
| Pint | 4/4 ficheiros próprios PASS; inventário legado falha também no conteúdo original b826 | phase2-pint-own.log / phase2-pint-baseline.log |
| JS syntax / diff | Ficheiros JS/MJS alterados, novos testes exercitados, git diff --check PASS | execução local |
| Vite build + manifest | Build e entrada resources/js/app.jsx verificados; warnings de assets/chunks | phase2-build-confirmed.log / phase2-build-exit.txt |

A bateria PHP inclui MidaMeetingsTest, MidaMeetingPhase1Test, MidaMeetingPhase2Test,
MidaMeetingArtifactIntegrityTest, HomepageCardRouteCoherenceTest, HomepagePerRoleTest,
MidaRoleNavigationTest, MidaNavigationDeliveryTest, ProcessEmailAccessRolesTest,
RgpdRetentionInventoryTest, MidaProcessLinkTest, capacidades/visibilidade que correspondem ao filtro.
MidaMeetingPhase1Test exercita MyISAM sem FKs e duas ligações PDO independentes, reentrância e release.
Locks/schema da Fase 1 não foram reescritos. Testes de eliminação de contas 8/8 pertencem à Fase 1 e não
foram repetidos: User/cleanup de contas não mudou nesta fase.

Comandos principais (usar RTK quando disponível):

```powershell
php .local-validation/run.php --preflight
php .local-validation/run.php '--filter=MidaMeetingsTest|MidaMeetingPhase1Test|MidaMeetingPhase2Test|MidaMeetingArtifactIntegrityTest|HomepageCardRouteCoherenceTest|HomepagePerRoleTest|MidaRoleNavigationTest|MidaNavigationDeliveryTest|ProcessEmailAccessRolesTest|RgpdRetentionInventoryTest|MidaProcessLinkTest|MidaCapability|MidaVisibility' --stop-on-error
# Em tools/mida-meet:
npm test
# Na raiz:
node --test tools/mida-meet/test/egress.test.mjs tools/mida-meet/test/store-phase2.test.mjs
node --test tests/js/midaMeetingsPages.test.mjs tests/js/homepageMidaDestinationCards.test.mjs tests/js/homepageRoleCards.test.mjs tests/js/homepageMeetingContractCoexistence.test.mjs tests/js/emailSettingsClientFacing.test.mjs tests/js/mailboxInbox.test.mjs
# NODE_OPTIONS=--test-reporter=tap:
node tests/js/run.mjs
npm run build
git diff --check
```

Falhas preexistentes demonstradas: cinco scripts Tailwind Windows ENOENT (avisoCookiesFixosAoFundo,
avisoCookiesReservaEspaco, cantoInferiorDireito, healthTotalCabeEmTelemovel, sininhoAvisoCookies);
idDocumentPurge/uploadDisabledNotice (ESM paths Windows); homepageReviewProposalsCard (descoberta Windows);
realEstateNotificationsClick (path JSX/esbuild). **propertyMissingPrice e propertyMissingRooms** falham neste
Node 20 por `navigator is not defined`, igualmente no baseline, explicando os dois resultados adicionais
face à Fase 1/Node 24. Não se corrigiu o harness geral neste ticket.

A primeira bateria PHP desta fase teve uma falha **nova do teste estático**, que ainda exigia whereNotNull
do path atual. Atualizado para exigir deleteCopies de ambos os tipos e manter corte/scheduler/events/ata.
O recheck e a bateria final passaram; a falha não foi classificada como baseline. A primeira suite worker
teve um teste que aceitava callback HTTPS arbitrário: atualizada fixture para origem explicitamente aprovada.
Os testes novos exigem recusa sem allowlist. Não foram enfraquecidas autenticação, replay, ACK ou isolamento.

## E. Decisions e fontes

Fontes consultadas: relatório técnico inicial, relatório Fase 1, README worker/raiz/KB,
código e testes locais, tips/corpos/diffs GitHub, e thread Talkbawt fornecida pelo utilizador.
Meta admitiu leitura sem limite; mensagens até seq 21 foram recebidas, com conteúdo relevante LF-100512 em seq 14.
**Não houve POST nem mensagem enviada.** A skill Talkbawt foi usada só para leitura e preparação.

ProjectsTasks/Decisions continua **inacessível nesta sessão**: não existe ferramenta dedicada/conector Notion
disponível, a pesquisa local só recupera relatórios/handoff, e o link original do card não foi fornecido.
Não se consultaram dados reais na plataforma para tentar compensar essa falta. As alegações da thread
(`verified=false`) não foram promovidas a decisões formais.

Confirmações ainda necessárias do André:

1. CEO pode consultar **e controlar** todas as reuniões? A thread assinala confirmação pendente.
2. SuperAdmin deve ser absolutamente excluído ou apenas por defeito? Código e frase do handoff divergem.
3. Confirmar no card/fonte formal a retenção sem prazo das atas e previous_minutes; fundamento/responsável RGPD,
   tratamento de cópias externas/backups e tombstones. O handoff atribui a escolha ao André, mas a fonte primária não foi lida.
4. Fontes KB/assets efetivamente aprovadas e critérios da exportação pública; não tratar 643 chunks históricos como autorização/critério fixo universal.
5. Critérios de GO do worker: hosts/DNS/egress aprovados, assinatura workspace, versões/rollout histórico,
   capacidade/budget, provas de cópia/ausência e retenção provider. Autorizações de publicação, infra/config e teste real são separadas.

## F. Estado de integração

**PARTIAL.** A branch contém a main remota verificada; compatibilidade atual e regressões locais estão fechadas,
#604 está preparado documentalmente com teste de ordem, e existe checkpoint recuperável.
O código é entregável para revisão adversarial Opus, mas isso não equivale a aprovação do tip nem a READY operacional.

**NOT READY para ativação**, até revisão adversarial do SHA final, decisões do André,
inventário/mapeamento histórico e validação operacional Docker/Linux/rede/fornecedores/retention.
A suite JS global continua vermelha pelas falhas reproduzidas. Não se declara toda a aplicação ou RGPD integralmente conforme.

## G. Próximas fases e publicação proposta

- KB: fase independente; definir contrato de snapshot/proveniência/fontes/embedding/limites/reload seguro,
  depois exportador Artisan público. Não exportar DB/clientes nem copiar protótipo automaticamente.
- Coolify: validar imagem Node 24/Speech SDK com fakes em Linux, UID/volumes/restart/readiness,
  allowlists/egress/logs, schema/engines instalados e rollout; só depois pedir GO concreto. Não ativar staging MIDA.
- Publicação: manter #587/#588 e #604 intactos. Após GO, preferir nova branch/PR de correções com baseline,
  dependências e sequência claros, ou commits incrementais nos originais **apenas se André autorizar**.
  Garantir que migration sem FKs e protocolo generation/ACK entram antes de qualquer ativação.
  Não manter uma janela de worker/plataforma incompatíveis; não force-push/rebase de terceiros.
- Rever o tip exato após qualquer mudança e reconciliar #604 apenas quando autorizado/integrado.
- Sem LF-100513, calendário, IMAP, protótipo ou Fireworks nesta fase.
  **Próximo trabalho prioritário: LF-100059 — benchmark Fireworks AI**, sem esperar pela ativação das reuniões.

