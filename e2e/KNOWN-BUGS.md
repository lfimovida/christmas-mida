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
| A1/A2 | `regression/public/a11y.spec.ts` — contraste suficiente | 27/10 (main `4d9f14374`): em /inicio já só falha `link-in-text-block` (A2: o link para www.asf.com.pt distingue-se só pela cor); o teste pára na 1.ª página, /simular-credito e /financiamento por re-medir |
| E7 | `regression/mobile/public-mobile.spec.ts` — aviso de cookies ≤ 30 % do ecrã | 27/10: 338 px de 844 (40 %); era ~45–51 % |

## Backoffice

| Id | Teste | O que falha hoje |
|---|---|---|
| LF-100694 | `smoke/rede.smoke.spec.ts` — Formando(a) › «LF-100694 — defeito conhecido: a página inicial ainda oferece /organograma» (de `KNOWN_WRONG_HOME_LINKS` em `smoke/access.ts`; teste normal que afirma o defeito, não `test.fail`) | 09/11 (main 28a63449e): o cartão «Organograma» aparece ao Formando (entra por `VisibilityScope::ROLES`); o André disse que não é intencional. Quando o card fechar, apagar a entrada de `KNOWN_WRONG_HOME_LINKS` e esta linha |

## Corrigidos (saíram desta lista a 27/10/2026, LF-100566)

Todos corrigidos no LF-100369 (auditoria de UI v2) e medidos verdes na staging
e no DEV em main `4d9f14374`; os testes passaram a `test` normal:
C1, C3, G1, G4, D4, D7 (site público); B1, B2, C1, C3, G9, E4 (login e conta);
D1, F1, G5, G7, D10, E3 (backoffice). **E2E-2 (LF-100378)** foi decidido no
LF-100491 (06/10): o SuperAdmin saiu de `LeadController::LEAD_ADMIN_ROLES`; o
teste guarda agora a recusa (403) em vez de esperar o acesso.

Sete destes (B1, B2, D4, E3, F1, G9 e o C1 do login) continuavam «a falhar» só
por causa do teste (localizador antigo, ou um pop-up aberto a tapar a página): um
`test.fail` que falha pela razão errada esconde a correcção. Antes de dar um
`test.fail` como «ainda partido», ler a mensagem de erro.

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

`regression/public/a11y.spec.ts` (`KNOWN_RULES`): `color-contrast` (A1/A2) e
`link-in-text-block` (A2). `link-name` (C3) e `label` (C1) voltaram a ser
exigidas a 27/10. Os restantes critérios WCAG 2.1 AA são exigidos já.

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
