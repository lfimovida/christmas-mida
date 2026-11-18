# Suite E2E (Playwright) — lf-seguros-web

Testes ponta-a-ponta do site público e do backoffice, com um login por papel.
Modelo: a suite do TheCalendar (`TheCalendar/App/e2e`), adaptada a Laravel +
Inertia + React e a pt-PT. Card: LF-100370.

Não substitui os testes PHP (`php artisan test`) nem os de JS (`npm run test:js`):
prova, num browser real contra um servidor real, que as páginas abrem, que os
fluxos principais chegam ao fim e que cada papel só entra onde deve.

## Correr localmente

```bash
npm ci                               # uma vez
npx playwright install chromium      # uma vez
cp .env.e2e.example .env.e2e         # e preencher (ver abaixo)
npm run e2e:audit                    # construções proibidas — antes de cada push
npm run test:e2e                     # tudo
npm run test:e2e:public              # só o site público (não precisa de contas)
npm run test:e2e:backoffice          # backoffice só-leitura, todos os grupos de papéis
npm run test:e2e:write               # fluxos que gravam (staging)
npm run test:e2e:mobile              # 390×844, toque
npx playwright show-report           # relatório HTML da última corrida
```

### `.env.e2e` (ignorado pelo git)

| Variável | O quê |
|---|---|
| `E2E_PUBLIC_URL` | Site público. Por omissão `https://lf.outsmartis.dev` (DEV). |
| `E2E_BACKOFFICE_URL` | Backoffice **só-leitura**: o DEV, com as contas `e2e+<papel>@invalid.example`. |
| `E2E_WRITE_URL` | Backoffice de **escrita**: sempre uma staging sanitizada (hoje `lf-staging-authz`). A suite recusa o DEV aqui. |
| `E2E_MICROSITE_SLUG` | Slug do microsite do Consultor de escrita (na staging). |
| `E2E_<PAPEL>_EMAIL` / `_PASSWORD` | Conta só-leitura por papel (DEV). Lista dos 21 papéis em `e2e/helpers/env.ts`. |
| `E2E_WRITE_<PAPEL>_EMAIL` / `_PASSWORD` | Conta de escrita por papel (staging). |
| `E2E_REAL_INSURER` | `1` (SÓ numa demonstração combinada) faz os 4 testes «formulário até aos resultados» dos simuladores de seguros submeterem uma cotação real (chama a Real Vida). Por omissão o POST é respondido no navegador com dados sintéticos e uma guarda prova que nada chega ao servidor. Desligado no nightly. |
| `E2E_EXPECT_INSURER` | Só com `E2E_REAL_INSURER=1`: `0` aceita o painel de erro da seguradora (staging sem credenciais Real Vida). Por omissão exige resultados. |

**Passwords entre aspas**: um `#` sem aspas começa um comentário no dotenv.
Papel sem par email/password = os testes desse papel são **saltados** (com a
razão no relatório), não falham. `E2E_WRITE_CREDIT_MANAGER_*` é também a conta
que apaga, pela UI, as leads que a suite cria. Produção (`lfimovida.pt`) é
recusada em todas as URLs.

## Onde corre cada coisa (regras de dados)

Decisão do André (28/09): **ler no DEV, gravar na staging.**

- **Site público — DEV (`E2E_PUBLIC_URL`)**: páginas públicas e simuladores
  até aos resultados, com dados falsos. Nunca submeter contactos: no DEV um
  pedido de contacto cria uma lead num dump de produção e avisa por email
  pessoas reais (o DEV tem SMTP real).
- **Backoffice só-leitura — DEV (`E2E_BACKOFFICE_URL`)**: as páginas de cada
  papel, a matriz de acesso, as guardas, os links da página inicial, com as
  contas `e2e+<papel>` (sem clientes nem processos). **A fixture bloqueia
  qualquer POST/PUT/PATCH/DELETE para o backoffice** e o teste falha com a
  lista; a auditoria (`e2e:audit`, regra 9) apanha antes de correr um
  `'POST'`/`'DELETE'`/`setInputFiles` fora de `e2e/regression/write/`.
- **Backoffice de escrita — staging (`E2E_WRITE_URL`)**: tudo em
  `e2e/regression/write/` (projecto `write-tests`): leads, microsite,
  pedidos de contacto, processos, uploads, etapas, atribuições, casas,
  biblioteca de documentos, login/logout/recuperação. Um teste **declara que
  grava estando nessa pasta**. As stagings mandam o email para o log.
- Tudo o que a suite cria tem o prefixo **«E2E »** + carimbo de tempo, emails
  `@invalid.example`, telefones `9100xxxxx` únicos (`e2ePhone()` — o
  LeadCaptureService junta leads do mesmo dono pelo telefone).
- O aviso de cookies fica respondido com «rejeitar não essenciais» em todos
  os testes: Google Ads / Meta Pixel nunca carregam.

## Links públicos do cliente (LF-100873)

`write/publico/links-cliente.spec.ts` abre, sem sessão, `/publico/docs`,
`/publico/escolha` e `/publico/cpcv-imobiliario` (aberto, fechado, usado,
expirado). Os processos sintéticos vêm de `e2e/seed/seed-staging-client-links.php`
(corrido pelo `seed-staging.sh`, que grava os tokens em
`e2e/.auth/client-links.json`). **`E2E_CLIENT_LINKS_FILE` tem de apontar para
esse JSON**: sem ele, ou com o ficheiro em falta, a spec FALHA (nunca salta).
A spec consome dois processos (escolhe um banco, envia um CPCV): volta a correr
o seed antes de repetir. O seed também corre num servidor local de teste
(`APP_URL` 127.0.0.1/localhost, `APP_ENV=local`, base local): `php
e2e/seed/seed-staging-client-links.php` lido do stdin, com `E2E_LINKS_OUT`.

## Contas de teste (`e2e/seed/`)

`e2e/seed/seed-staging.sh <uuid-coolify>` corre `seed-staging-users.php`
dentro do contentor da app e garante, de forma idempotente, um utilizador
`e2e+<papel>@invalid.example` por papel pedido (`E2E_SEED_ROLES`, vírgulas ou
`all`), com o papel e a password (bcrypt por SQL directo: o modelo User recusa
escritas de password fora das rotas de reset). Nunca toca noutros
utilizadores; o supervisor de uma conta e2e+ é sempre outra conta e2e+
(Consultor sob o DDJ, Formando sob o DE, Agente sob o Gestor Imobiliário).
Recusa produção e o DEV: pelos dois uuids do DEV (o de antes e o de depois da
mudança de Coolify de 26/10) e pelo `APP_URL` do contentor (`lf.outsmartis.dev`);
sem `APP_URL` legível, recusa.

Na staging `lf-staging-authz` (uuid `fiwytxrfiavvgoght0yko89t`) as contas de
escrita são as `dev+N` sanitizadas + e2e+ para CEO, Coordenador Norte/Sul,
Gestor Imobiliário e um 2.º Agente Imobiliário (ids 399–403).

As contas só-leitura do DEV (`e2e+<papel>` no DEV) **não** são criadas por
este script — ele recusa o DEV. Criá-las é uma escrita no DEV feita fora da
suite, por decisão e mão do André; quando existirem, regista aqui quem as
criou, quando e como.

## Estrutura

```
playwright.config.ts          projectos: setup-<papel> e setup-write-<papel>, public-tests,
                              <grupo>-tests (só-leitura: direcao, escritorio, rede, academia,
                              imobiliario), write-tests (staging), mobile
e2e/
├── auth.setup.ts             login por papel e lado → e2e/.auth/[write-]<papel>.json (ignorado)
├── seed/                     contas e2e+<papel> numa staging (idempotente)
├── fixtures/
│   ├── test.ts               `test` da suite: papel → storageState, cookies, pageErrors
│   └── pages/                page objects (login, menu da conta)
├── helpers/
│   ├── env.ts                URLs, os 21 papéis, credenciais (só ambiente)
│   ├── wait.helper.ts        waitForInertiaReady, gotoReady, inertiaComponent
│   ├── page-errors.helper.ts erros de consola / 4xx-5xx + ruído conhecido (com id)
│   ├── a11y.helper.ts        expectNoA11yViolations (axe-core, WCAG 2.1 AA)
│   ├── api-mock.helper.ts    mockApiError, mockApiSlow, mockNetworkFailure
│   ├── mobile.helper.ts      sem scroll horizontal, tamanho de letra, menu móvel
│   ├── test-data.helper.ts   e2eName / e2eEmail / e2ePhone, TestData (limpeza)
│   ├── write/leads.helper.ts abrir lead pelo nome, apagar pela UI (só para regression/write)
│   ├── read-guard.ts         guarda do lado só-leitura (context.route + APIRequestContext)
│   ├── targets.ts            guardas dos URLs por hostname (testes em e2e/unit/)
│   ├── form.helper.ts        fieldByTitle (campos sem <label>, C1), dialogWithTitle
│   ├── smoke.helper.ts       expectPageLoads, expectRefused
│   ├── homepage.helper.ts    fechar pop-ups da página inicial
│   └── session.helper.ts     nome do utilizador com sessão, anonymousContext (visitante)
├── smoke/                    access.ts = matriz papel → permitido/recusado; um ficheiro por grupo
├── regression/
│   ├── public/               site público (DEV)
│   ├── direcao/ escritorio/ rede/ academia/ imobiliario/
│   │                         fluxos só-leitura por grupo de papéis (DEV)
│   ├── write/                TUDO o que grava (staging): auth/, rede/, escritorio/, imobiliario/
│   └── mobile/
├── COVERAGE.md               o que está coberto, por rota e por papel
└── KNOWN-BUGS.md             `test.fail` activos, um por problema conhecido
```

## A fasquia (regras obrigatórias)

`npm run e2e:audit` (`scripts/e2e-audit.mjs`) chumba o build se alguma for
violada; o workflow nocturno corre-o antes da suite.

1. **Nada de `expect.soft` em caminhos críticos.** Só para limiares
   genuinamente suaves, com `// @audit-soft-allowed: <razão>`.
2. **Nada de `|| true` nem `expect(true)`.** Passam sempre.
3. **Nada de `return` antecipado** num teste para saltar afirmações. Se a
   pré-condição pode faltar por razões de ambiente, `test.skip(condição,
   'razão')` — fica visível no relatório.
4. **CRUD verifica persistência depois de recarregar** (ver
   `regression/rede/leads-centre.spec.ts`: cria → `reload` → encontra → apaga
   → 404).
5. **Nada de `.first()` em títulos sem filtro de visibilidade**
   (`locator('h1, h2').locator('visible=true').first()`).
6. **Nada de OR entre estados diferentes.** Um sinal específico por
   afirmação. Quando dois desfechos são legítimos (ex.: seguradora OK vs painel
   de erro), decide-se o ramo pela resposta do servidor e afirma-se esse ramo.
7. **Nada de `waitForTimeout`**: esperar por um estado (URL, resposta,
   elemento).
8. **Nenhuma conta ou password no código**: só `.env.e2e` / segredos.
9. **Âncora positiva antes de uma negativa**: antes de afirmar que algo NÃO
   aparece, afirmar que a página certa apareceu (senão um ecrã em branco passa).
10. **Um teste novo prova-se com uma mutação**: aplica o defeito de propósito,
    vê o teste ficar vermelho, reverte.

A auditoria percorre `e2e/regression`, `e2e/smoke`, `e2e/helpers`,
`e2e/fixtures` e `e2e/auth.setup.ts`. Além das regras acima apanha: `.soft(`
e aliases de `expect`, `expect(<literal>)`, `expect(…).catch(`, `test.skip`
sem condição e razão, `return` no corpo do teste (também dentro de um
`if`/bloco, ou na linha a seguir a um `if`), `side:` num `test.use` (o lado é
do projecto), import de `helpers/write/` fora de `regression/write/`, e
métodos de escrita (`'post'`, `method: 'delete'`, `request.post(`,
`setInputFiles`, sem distinguir maiúsculas) fora das zonas de escrita
(`regression/write/`, `helpers/write/`, `regression/public/`).

Excepção pontual e justificada: `// @audit-allowed: <razão>` na linha ou na
anterior (não vale para `.only`, contas no código, escrita, `side` nem
imports de escrita).

## Vestígios (trace, vídeo, screenshot) e o que sai para o GitHub

Um trace do Playwright guarda em claro o que o `fill` escreveu (passwords) e o
DOM/rede da página. Por isso:
- desligados por omissão em TODOS os projectos (setups, público, só-leitura,
  telemóvel); ligados só em `write-tests` (staging sanitizada), e desligados
  outra vez em `write/auth/login.spec.ts`, que escreve passwords;
- no workflow, o DEV corre num passo SEM relatório nem artefactos; só o passo
  da staging de escrita gera e publica o relatório HTML;
- os contextos de escrita só recebem cookies da staging (nada do DEV).
Prova (28/09): corrida com falhas de propósito no DEV, em `login.spec` e em
`leads-centre`; nos artefactos que o workflow publicaria (relatório + traces
descompactados): 0 ocorrências da password e 0 do host do DEV.

## Armadilhas já pagas

- **`browser.newContext()` dentro de um teste herda o `use`, incluindo o
  `storageState` do papel.** Um «visitante» criado assim é o utilizador com
  sessão (e recebe os flashes dele). Para um visitante usa
  `anonymousContext(browser, url)` e prova-o (ex.: `/pagina-inicial` → 302
  para o login), como em `regression/rede/microsite-lead.spec.ts`.
- **Telefones fixos juntam leads**: o LeadCaptureService deduplica pelo
  telefone dentro do mesmo dono. Usa sempre `e2ePhone()`.
- **Pop-ups da página inicial** (aniversários, apólices em risco) tapam o
  cabeçalho: `dismissHomepagePopups(page)` antes de mexer no menu.
- **Listas por etapa mostram os mais antigos primeiro**: os dados de corridas
  anteriores empurram os novos para fora da página — pesquisa pelo nome.
- **Pesquisas que são visitas Inertia** (`?nome=…`): espera pela URL antes de
  clicar num resultado.
- **O assistente de propostas guarda o estado na sessão do servidor**: dois
  assistentes ao mesmo tempo com a mesma conta atropelam-se. Um só teste de
  assistente por conta (não uses `--repeat-each` nesse ficheiro).
- **Página em branco com `ERR_NETWORK_CHANGED`** no bundle da app: é a rede da
  máquina (Docker), não a app. `gotoReady` recarrega só nesse caso.
- **O Formando está sempre em modo de simulação** (MockModeService): o
  assistente diz «emitida» mas nada é gravado. É por desenho; o teste prova-o.
- **`ERR_NETWORK_CHANGED` na própria navegação**: a fixture repete o `goto`
  (até 3×) só com esse erro; um import dinâmico perdido pelo mesmo motivo não
  conta como erro da página.
- **Passwords com `#` no `.env.e2e`**: entre aspas.

## Problemas conhecidos → `test.fail`

Quando um teste encontra um defeito real da app, **não se corrige a app no
mesmo PR**: o teste fica `test.fail('<id> — …')` com o id do problema e uma
entrada em `KNOWN-BUGS.md`. O `test.fail` corre sempre e passa enquanto o
defeito existir; quando for corrigido fica vermelho («expected to fail, but
passed») — troca-se então por `test`, e ele passa a guardar a correcção.
`test.fixme` é proibido pela auditoria: não corre, logo nunca avisaria.

O ruído de consola já registado (fonte cdnfonts partida, imagens em falta na
staging) está em `KNOWN_NOISE` (`helpers/page-errors.helper.ts`), cada um com
o seu id: apaga a entrada quando o problema for corrigido.

## Papéis e matriz de acesso

`e2e/smoke/access.ts` tem, para cada um dos 21 papéis, os caminhos que
**abrem** e os que são **recusados**, medidos na staging. Cada grupo gera:
um teste por caminho permitido (smoke: 200, fica na morada, sem erros), um
por caminho recusado (403/404 ou redireccionado para fora), e um teste de
coerência: todos os links da página inicial do papel têm de estar na matriz —
um cartão novo obriga a actualizar `access.ts` e `COVERAGE.md`.

Os destinos da página inicial recolhem-se com `homepageTargets()`: abre
cada secção fechada (CEO, Diretor de Operações, Coordenadores) e clica os
cartões que não são links (`<div onClick>`), capturando e cancelando a visita
Inertia; os medidos estão em `HOMEPAGE_EXTRA`. Cada recusa tem a sua forma em
`REFUSAL_SHAPE` (403, 404 ou o destino do redireccionamento); ir parar ao
login nunca conta como recusa, e no fim confirma-se que a sessão continua
viva.

Com `E2E_REQUIRED_ROLES` (`all` na corrida nocturna), um papel sem
credenciais — ou URL/slug em falta — FALHA em vez de ser saltado.

Além disso, `SETTINGS_OPEN` (mesmo ficheiro) diz, para os 20 papéis com
sessão, quais das 15 páginas de administração/definições abrem; as outras têm
de ser recusadas. Só se abrem — nada é gravado.

## Acrescentar um teste

1. Escolhe o projecto: `public` (DEV, sem sessão), `auth`, um grupo de papéis,
   ou `mobile`.
2. Cria `e2e/regression/<pasta>/<fluxo>.spec.ts`; importa `test`/`expect` de
   `../../fixtures/test` e escolhe o papel com `test.use({ role: '…' })`.
3. Olha para o DOM real antes de escolher selectores (um snapshot do
   `error-context.md` de uma corrida falhada serve). Preferir `getByRole` /
   `getByLabel`; os campos sem `<label>` (C1) vão por `fieldByTitle`.
4. Dados: `e2eName`, `e2eEmail`, `e2ePhone`; limpar pela UI quando der.
5. `npm run e2e:audit`, corre duas vezes, e acrescenta a linha a `COVERAGE.md`.

## Limpeza manual da staging

As leads são apagadas pela própria suite (Gestora de Crédito). Processos de
crédito e simulações não têm apagamento na UI: ficam na staging com o nome
«E2E …». Para os ver: Centro de Leads / Processos de Crédito → pesquisar «E2E».

### Registos sintéticos das páginas de detalhe (LF-100898, parte B)

`e2e/seed/seed-staging.sh` corre também `seed-staging-detail-pages.php`, que
repõe (idempotente, achados por marcador, recusa se houver duplicados) um
registo de cada página de detalhe com id ou token — imobiliário, ticket,
notícia, manual, reunião e fonte da Mida, agendamento e tentativa da academia,
RGPD de crédito e de imobiliário — e escreve ids e tokens em
`e2e/.auth/detail-pages.json`. A spec `write/detalhes/detalhes-corrigidos.spec.ts`
lê-o por `E2E_DETAIL_PAGES_FILE` (sem ele, falha). Os dois tokens públicos de
RGPD são novos a cada corrida do seed. Tudo `@invalid.example`, sem email, sem
chamadas ao Recall/Azure.

Contas de que depende (o seed recusa se faltarem): o Formando, o Formador, a
Gestora de Crédito (dona do processo RGPD de crédito) e o Consultor Imobiliário
(dono do processo e do consentimento de imobiliário) — as de escrita do
`.env.e2e` (`E2E_WRITE_TRAINEE/TRAINER/CREDIT_MANAGER/REAL_ESTATE_AGENT_EMAIL`),
senão `e2e+trainee@`, `e2e+trainer@`, `e2e+creditmanager@`, `e2e+realestateagent@`.
O seed também recusa se a integração ProjectsTasks estiver ligada na app. A autora sintética `e2e+detalhes@` não tem papéis de propósito:
um segundo titular de CreditManager anularia a Super Gestora e mudaria a
atribuição de processos nas specs seguintes.

O que o seed muda em contas existentes: cria a ficha de formador
(`academy_trainers`) do `e2e+trainer@` se não houver — é o que abre
`/academia/formador/*` e os `formador/*/criar` da matriz de fumo (#1233) — e o
registo de formando do `e2e+trainee@` só se faltar. A reunião da Mida só abre a
um CEO e só enquanto a definição `mida_meeting_roles` da staging incluir CEO
(dado do dump, não código).
