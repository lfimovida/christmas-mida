# Problemas conhecidos — `test.fail` activos

Cada entrada é um defeito real da app com um teste `test.fail('<id> — …')`
que o descreve. **Não se corrige a app neste PR.**

`test.fail` CORRE em todas as corridas e PASSA enquanto o defeito existir.
Quando alguém o corrigir, o teste fica VERMELHO («expected to fail, but
passed») — é o aviso: troca `test.fail` por `test` e apaga a entrada daqui.
(`test.fixme` não corre e nunca avisaria; a auditoria proíbe-o.) O
objectivo é esta lista chegar a zero.

Ids A–H: auditoria de UI LF-100369 (`/root/Shared/lf-seguros-estado/ui-audit/LISTA-CONSOLIDADA.md`,
27/09/2026, main `ccf67d2b5`). Ids `E2E-n`: encontrados por esta suite.

Todos foram corridos como `test` normal (27–28/09/2026) e falhavam; desde
28/09 são `test.fail`, por isso cada corrida volta a confirmar que o defeito
continua lá. Um `test.fail` que falhe por outra razão (ex.: staging em baixo)
também «passa» — por isso as falhas de ambiente aparecem noutros testes.

## Site público

| Id | Teste | O que falha hoje |
|---|---|---|
| A1/A2 | `regression/public/a11y.spec.ts` — contraste suficiente | axe `color-contrast`: 4 nós em /inicio, 16 em /simular-credito, 11 em /financiamento (texto branco sobre dourado, dourado sobre claro) |
| C1 | `regression/public/a11y.spec.ts` — campos do login e da recuperação têm `<label>` | axe `label` em /iniciar-sessao (2) e /recuperar-password (1) |
| C3 | `regression/public/a11y.spec.ts` — todos os links têm nome | o ícone do login (`a[href$="/iniciar-sessao"]`) não tem nome acessível |
| G1 | `regression/public/a11y.spec.ts` — `<h1>` na página inicial | /inicio não tem `<h1>` |
| G4 | `regression/public/homepage.spec.ts` — data fixa nas páginas legais | «Última atualização:» mostra sempre a data de hoje (`new Date()`) |
| D4 | `regression/public/simulators.spec.ts` — erro da seguradora mostra o bloco de contacto | com a seguradora a falhar (503 simulado) o painel de erro não oferece contacto; a lead perde-se |
| D7 | `regression/public/simulators.spec.ts` — Vida Habitação mostra os erros junto aos campos | valida um campo de cada vez, por toast |
| E7 | `regression/mobile/public-mobile.spec.ts` — aviso de cookies ≤ 30 % do ecrã | ocupa ~45–51 % de um ecrã 390×844 |

## Login e conta

| Id | Teste | O que falha hoje |
|---|---|---|
| B1 | `regression/write/auth/login.spec.ts` — foco visível | o foco muda a cor de uma borda inexistente e desenha um anel de 0 px |
| B2 | `regression/write/auth/login.spec.ts` — menu da conta pelo teclado | o gatilho é um `<div>` 24×24 sem nome nem papel de botão |
| C1 | `regression/write/auth/login.spec.ts` — campos com nome acessível | `getByLabel('Email')` não encontra o campo |
| C3 | `regression/write/auth/login.spec.ts` — «mostrar password» em pt-PT | o botão chama-se «Show password» |
| G9 | `regression/write/auth/login.spec.ts` — recuperação neutra | um email desconhecido recebe «Utilizador não está registado na nossa plataforma.» |
| E4 | `regression/mobile/backoffice-mobile.spec.ts` — gatilho do menu ≥ 44×44 | 24×24 |

## Backoffice

| Id | Teste | O que falha hoje |
|---|---|---|
| D1 | `regression/rede/known-ui-bugs.spec.ts` — recusa mostra a razão | Consultor em /comissoes/gerar volta à página inicial sem mensagem (o flash de erro não é desenhado) |
| F1 | `regression/rede/known-ui-bugs.spec.ts` — um `<h1>` por página | nenhuma página do backoffice tem `<h1>` |
| G5 | `regression/rede/known-ui-bugs.spec.ts` — título da página inicial | «Grupo L&F - Homepage» |
| G7 | `regression/rede/known-ui-bugs.spec.ts` — menu sem «Em breve» | a página inicial oferece /calendario, que abre «Em breve» |
| D10 | `regression/write/rede/microsite-lead.spec.ts` — `required` no microsite | nome/telefone/email/interesse sem `required` |
| E3 | `regression/mobile/backoffice-mobile.spec.ts` — pesquisa das Comissões ≥ 16 px | 14 px (o iOS faz zoom) |
| E2E-1 (LF-100377) | `regression/rede/known-ui-bugs.spec.ts` (só-leitura: é um GET) — /processos/criar recusado ao Consultor | o hub não lhe mostra «Criar Novo Processo», mas o GET por URL abre o formulário (200); o POST dá 403 (`ProcessManagementController::store`, `$canCreateProcesso` por papel) e o ecrã não diz nada. Não é falta de estrutura: a decisão é só pelo papel, igual no `create()` e no `store()` — o `create()` é que não recusa. |
| E2E-2 (LF-100378) | `regression/write/rede/leads-centre.spec.ts` — SuperAdmin abre a lead de um Consultor | SuperAdmin está em `LeadController::LEAD_ADMIN_ROLES` (pode apagar) mas não em `Lead::COMPANY_WIDE_ROLES`; `visibleScopeIds()` dá-lhe a estrutura dele (vazia) e o detalhe responde 403 «Esta lead não pertence à sua estrutura.». Não é falta de ligação da conta: nenhum SuperAdmin supervisiona a rede. Decidir: empresa-toda, ou sair de LEAD_ADMIN_ROLES. |

## Ruído de consola tolerado (não é `test.fail`)

Em `KNOWN_NOISE` (`e2e/helpers/page-errors.helper.ts`), cada um com id. O smoke
ignora estas mensagens; apaga a entrada quando o problema for corrigido.

| Id | Padrão | Porquê |
|---|---|---|
| G10 | `fonts.cdnfonts.com`, `ERR_BLOCKED_BY_RESPONSE.NotSameOrigin` | ligação partida à fonte cdnfonts em todas as páginas |
| H5 | 404 de imagens em `/storage/homepage/…` (só 404, só esse caminho) | imagens da página inicial do backoffice em falta em dev e staging |
| H5-bancos | 404 de `/storage/bancos/…` | logótipos dos bancos em `/bancos-mutuantes` não existem na staging (apareceu quando o H5 foi estreitado) |
| H5-academia | `/academia/modulos/videos/<id>` com 404 | vídeos dos módulos não existem na staging (ficheiros não vêm no dump) |
| media-abort | `.mp4` abortado | o browser interrompe o vídeo da página inicial ao navegar |
| env-network | `net::ERR_NETWORK_CHANGED` | ambiente, não app: numa máquina com Docker o Chromium cancela pedidos quando as interfaces de rede mudam |

## Regras de axe desligadas nos testes de acessibilidade

`regression/public/a11y.spec.ts` (`KNOWN_RULES`): `color-contrast` (A1/A2),
`link-in-text-block` (A2), `link-name` (C3), `label` (C1). Os restantes
critérios WCAG 2.1 AA são exigidos já.

## Observações sem teste (a decidir)

- **D6** («3 cliques = 3 POSTs» no login) **não se reproduz** em `ccf67d2b5`
  com o servidor atrasado 2 s: o botão fica bloqueado. Ficou um teste normal
  a guardar esse comportamento (`regression/write/auth/login.spec.ts`).
- **Formando**: o assistente de financiamento diz «Proposta de financiamento
  emitida com sucesso!» e nada é gravado — `MockModeService` põe o Formando
  sempre em modo de simulação. É por desenho (o hub avisa «Dados não são
  reais»); fica registado porque a mensagem de sucesso não o diz.
- **Conta arquivada a meio da sessão sai sem razão**: `User::syncRoles` →
  `endAllSessions()` apaga as sessões da conta quando passa a Inactive
  (SESSION_DRIVER=database). No pedido seguinte o utilizador cai no login
  SEM a frase «O seu user está inativo, contate o suporte» — essa só aparece
  quando a sessão sobrevive ao arquivo (e aí é o EnsureUserIsActive que a
  mostra). Nota de produto, sem teste.
- **Sem confirmação depois de «Arquivar Utilizador»**: o POST
  `/equipa/{id}/arquivar` devolve o flash «Utilizador arquivado com
  sucesso!», mas `Staff/Edit.jsx` faz um segundo `router.visit` no onSuccess
  e nenhuma página mostra o flash: o CEO não vê confirmação. Nota de
  produto, sem teste.
